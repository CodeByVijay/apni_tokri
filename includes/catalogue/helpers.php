<?php

declare(strict_types=1);

/** True when the active catalogue is the static demo dataset (local dev only). */
function storefront_uses_demo_catalogue(): bool
{
    return function_exists('app_catalogue') && app_catalogue()->isDemo();
}

/** Production storefront with schema but no published public products yet. */
function storefront_catalogue_coming_soon(): bool
{
    return AppEnvironment::isProduction()
        && Install::isSchemaReady()
        && !StorefrontReadiness::cataloguePublished();
}

/** Format INR amounts for display (storefront, cart, checkout, invoices). */
function catalogue_format_price(float $amount): string
{
    $amount = round(max(0.0, $amount), 2);
    $whole = abs($amount - round($amount)) < 0.00001;

    return '₹' . number_format($whole ? round($amount) : $amount, $whole ? 0 : 2, '.', ',');
}

/**
 * Whether order summary should show an applied coupon (server-validated totals only).
 *
 * @param array<string, mixed> $totals
 */
function catalogue_cart_coupon_applied(array $totals): bool
{
    $code = trim((string) ($totals['coupon_code'] ?? ''));
    $discount = (float) ($totals['coupon_discount'] ?? 0);

    return $code !== '' && $discount > 0;
}

/**
 * Homepage / category tile image URL (DB cover → legacy slug map → neutral placeholder).
 *
 * @param array<string, mixed> $cat
 */
function catalogue_category_tile_image(array $cat): string
{
    $path = isset($cat['image_path']) ? trim((string) $cat['image_path']) : '';
    if ($path !== '') {
        return asset_url(ltrim($path, '/'));
    }

    static $map = [
        'vegetables' => 'p-tomato-2.jpg',
        'fruits' => 'p-apple.jpg',
        'cut' => 'p-salad.jpg',
        'pickles' => 'p-pickle.jpg',
    ];
    $slug = isset($cat['slug']) ? (string) $cat['slug'] : '';
    if ($slug !== '' && isset($map[$slug])) {
        return asset_url('assets/images/demo/' . $map[$slug]);
    }

    return asset_url('assets/images/demo/placeholder-category.svg');
}

/**
 * Accessible alt text for a category tile image.
 *
 * @param array<string, mixed> $cat
 */
function catalogue_category_tile_image_alt(array $cat): string
{
    $name = isset($cat['name']) ? trim((string) $cat['name']) : '';

    return $name !== '' ? $name : 'Category';
}

/**
 * @param array<string, mixed> $variant
 * @return array{display: float, regular: float, on_sale: bool}
 */
function catalogue_variant_prices(array $variant): array
{
    $regular = (float) ($variant['price'] ?? 0);
    $sale = isset($variant['sale_price']) && $variant['sale_price'] !== null
        ? (float) $variant['sale_price']
        : null;
    $onSale = $sale !== null && $sale > 0 && $sale < $regular;

    return [
        'display' => $onSale ? $sale : $regular,
        'regular' => $regular,
        'on_sale' => $onSale,
    ];
}

/** @param array<string, mixed> $product */
function catalogue_default_variant(array $product): ?array
{
    $variants = $product['variants'] ?? [];
    if ($variants === []) {
        return null;
    }

    return $variants[0];
}

/**
 * Sellable state of one public variant: sellable stock, per-order cap, minimum
 * per order, whether it can be purchased at its required minimum, and whether
 * the homepage qty=1 quick-add may be used. Min-quantity variants are
 * purchasable but must not be added with qty=1.
 *
 * @param array<string, mixed> $variant public catalogue variant array
 * @return array{prices: array, stock: int, order_cap: int, order_min: int, purchasable: bool, can_quick_add: bool}
 */
function catalogue_variant_order_state(array $variant): array
{
    $prices = catalogue_variant_prices($variant);
    $variantId = trim((string) ($variant['id'] ?? ''));
    $stock = max(0, (int) ($variant['stock'] ?? 0));
    $orderCap = 0;
    $orderMin = CartQuantityRules::DEFAULT_MIN_PER_ORDER;

    $quantityCheck = ['ok' => false, 'cap' => 0, 'min' => $orderMin];
    if (AppEnvironment::usePersistedStorefront()) {
        if (ctype_digit($variantId) && (int) $variantId > 0) {
            try {
                $dbVariantId = (int) $variantId;
                $stock = InventoryService::availableQty($dbVariantId);
                $orderMin = CartQuantityRules::minPerOrderForVariantId($dbVariantId);
                $quantityCheck = CartQuantityRules::validateForVariantId($dbVariantId, $orderMin);
            } catch (Throwable $e) {
                $stock = 0;
            }
        } else {
            $stock = 0;
        }
    } else {
        $orderMin = CartQuantityRules::minPerOrderFromCatalogueVariant($variant);
        $quantityCheck = CartQuantityRules::validateForCatalogueVariant($variant, $orderMin);
    }
    $orderCap = (int) ($quantityCheck['cap'] ?? 0);
    $orderMin = (int) ($quantityCheck['min'] ?? $orderMin);
    $purchasable = $prices['display'] > 0 && !empty($quantityCheck['ok']);

    return [
        'prices' => $prices,
        'stock' => $stock,
        'order_cap' => $orderCap,
        'order_min' => $orderMin,
        'purchasable' => $purchasable,
        'can_quick_add' => $purchasable && $orderMin <= 1,
    ];
}

/**
 * Resolve a requested variant id (?variant_id=) to a purchasable public variant
 * of the product. Returns null when the id is missing, unknown to the product,
 * or cannot be ordered at its required minimum — callers keep the default.
 *
 * @param array<string, mixed> $product public catalogue product array
 * @param mixed $rawId raw request value
 */
function catalogue_variant_from_request(array $product, mixed $rawId): ?array
{
    if (!is_string($rawId) && !is_int($rawId)) {
        return null;
    }
    $requestedId = trim((string) $rawId);
    if ($requestedId === '' || strlen($requestedId) > 64) {
        return null;
    }
    foreach ($product['variants'] ?? [] as $variant) {
        if ((string) ($variant['id'] ?? '') !== $requestedId) {
            continue;
        }
        $state = catalogue_variant_order_state($variant);

        return $state['purchasable'] ? $variant : null;
    }

    return null;
}

/** @param array<string, mixed> $product */
function catalogue_is_in_stock(array $product): bool
{
    foreach ($product['variants'] ?? [] as $v) {
        if ((int) ($v['stock'] ?? 0) > 0) {
            return true;
        }
    }

    return false;
}

/**
 * Homepage shelf eligibility: has an active variant with a positive price and stock.
 *
 * @param array<string, mixed> $product public catalogue array
 */
function catalogue_is_home_eligible(array $product): bool
{
    foreach ($product['variants'] ?? [] as $v) {
        $prices = catalogue_variant_prices($v);
        if ($prices['display'] > 0 && (int) ($v['stock'] ?? 0) > 0) {
            return true;
        }
    }

    return false;
}

/**
 * @param list<array<string, mixed>> $products
 * @return list<array<string, mixed>>
 */
function catalogue_home_eligible_products(array $products, int $limit = 5): array
{
    $out = [];
    foreach ($products as $p) {
        if (catalogue_is_home_eligible($p)) {
            $out[] = $p;
            if (count($out) >= $limit) {
                break;
            }
        }
    }

    return $out;
}

/**
 * Public shop collections. One listing page serves every key.
 *
 * @return array<string, array{heading: string, description: string, meta_description: string, empty_title: string, empty_message: string}>
 */
function catalogue_shop_collections(): array
{
    $site = class_exists('SeoUrl') ? SeoUrl::siteName() : 'the store';

    return [
        'all' => [
            'heading' => 'All products',
            'description' => 'Everything currently in the store.',
            'meta_description' => 'Browse every product currently available from ' . $site . '.',
            'empty_title' => 'No products available right now.',
            'empty_message' => 'Please check back shortly.',
        ],
        'bestsellers' => [
            'heading' => 'Best sellers',
            'description' => 'Customer favourites from across the store.',
            'meta_description' => 'Shop best sellers — customer favourites from ' . $site . '.',
            'empty_title' => 'No bestsellers available right now.',
            'empty_message' => 'Browse the full catalogue while this shelf is being updated.',
        ],
        'new' => [
            'heading' => 'New arrivals',
            'description' => 'Just added to the store.',
            'meta_description' => 'See the newest products added to ' . $site . '.',
            'empty_title' => 'No new arrivals available right now.',
            'empty_message' => 'Browse the full catalogue while new items are on the way.',
        ],
        'featured' => [
            'heading' => 'Featured products',
            'description' => 'Hand-picked highlights from across the store.',
            'meta_description' => 'Shop featured products — hand-picked favourites from ' . $site . '.',
            'empty_title' => 'No featured products available right now.',
            'empty_message' => 'Browse the full catalogue while this shelf is being updated.',
        ],
    ];
}

/** Storefront path for a shop collection. Unknown keys resolve to the full catalogue. */
function catalogue_shop_url(string $collection): string
{
    $base = url_base() . '/shop';
    if ($collection === 'bestsellers' || $collection === 'new' || $collection === 'featured') {
        return $base . '?collection=' . $collection;
    }

    return $base;
}

/**
 * Published, publicly visible products for a shop collection.
 * Database catalogues use ProductRepository::publishedProductsWithFlag().
 * Demo catalogues use the gateway flag list with no homepage cap.
 *
 * @return list<array<string, mixed>>
 */
function catalogue_shop_products(string $collection): array
{
    return catalogue_shop_products_from(app_catalogue(), $collection);
}

/**
 * @return list<array<string, mixed>>
 */
function catalogue_shop_products_from(object $catalogue, string $collection): array
{
    if ($collection === 'bestsellers' || $collection === 'new' || $collection === 'featured') {
        $flag = match ($collection) {
            'bestsellers' => 'bestseller',
            'new' => 'new',
            default => 'featured',
        };
        if ($catalogue instanceof DbCatalogue) {
            return ProductRepository::publishedProductsWithFlag($flag, $flag === 'new');
        }

        return $catalogue->productsWithFlag($flag, PHP_INT_MAX);
    }

    return $catalogue->products();
}

/**
 * @param list<array<string, mixed>> $products
 * @return list<array<string, mixed>>
 */
function catalogue_listing_apply_availability(array $products, string $availability): array
{
    if ($availability !== 'in_stock') {
        return array_values($products);
    }

    return array_values(array_filter($products, 'catalogue_is_in_stock'));
}

/**
 * Same sort options as the category listing. Relevance is alphabetical by name.
 *
 * @param list<array<string, mixed>> $products
 * @return list<array<string, mixed>>
 */
function catalogue_listing_sort(array $products, string $sort): array
{
    usort($products, static function (array $a, array $b) use ($sort): int {
        $va = catalogue_default_variant($a);
        $vb = catalogue_default_variant($b);
        $pa = $va ? catalogue_variant_prices($va)['display'] : 0;
        $pb = $vb ? catalogue_variant_prices($vb)['display'] : 0;
        if ($sort === 'price_asc') {
            return $pa <=> $pb;
        }
        if ($sort === 'price_desc') {
            return $pb <=> $pa;
        }
        if ($sort === 'newest') {
            $na = in_array('new', $a['flags'] ?? [], true) ? 1 : 0;
            $nb = in_array('new', $b['flags'] ?? [], true) ? 1 : 0;

            return $nb <=> $na;
        }

        return strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });

    return $products;
}

/** @param array<string, mixed> $variant */
function catalogue_stock_label(array $variant): ?string
{
    $stock = (int) ($variant['stock'] ?? 0);
    $low = (int) ($variant['low_stock'] ?? 5);
    if ($stock <= 0) {
        return 'Out of stock';
    }
    if ($stock <= $low) {
        return 'Low stock';
    }

    return null;
}

/** @param array<string, mixed> $product */
function catalogue_product_url(array $product): string
{
    return url_base() . '/product/' . rawurlencode((string) $product['slug']);
}

/** @param array<string, mixed> $category */
function catalogue_category_url(array $category): string
{
    return url_base() . '/category/' . rawurlencode((string) $category['slug']);
}

/**
 * Published storefront category by slug (ignores show_on_homepage; excludes hidden/unpublished).
 *
 * @return array<string, mixed>|null
 */
function catalogue_public_category(string $slug): ?array
{
    $slug = trim($slug);
    if ($slug === '') {
        return null;
    }
    $cat = demo_catalogue()->category($slug);

    return $cat !== null ? $cat : null;
}

/** Category page URL when slug is publicly visible; null otherwise. */
function catalogue_category_url_for_slug(string $slug): ?string
{
    $cat = catalogue_public_category($slug);

    return $cat !== null ? catalogue_category_url($cat) : null;
}

/**
 * First published category slug for hero CTAs: homepage tiles, then nav, then any published.
 */
function catalogue_primary_category_slug(): ?string
{
    $home = catalogue_homepage_categories();
    if ($home !== []) {
        return (string) $home[0]['slug'];
    }
    $tree = catalogue_nav_tree();
    if ($tree !== []) {
        return (string) $tree[0]['slug'];
    }
    foreach (demo_catalogue()->categories() as $c) {
        return (string) $c['slug'];
    }

    return null;
}

/** Storefront URL for primary shopping CTA (real DB slug, not demo placeholders). */
function catalogue_primary_category_url(): string
{
    $slug = catalogue_primary_category_slug();
    if ($slug !== null && $slug !== '') {
        return url_base() . '/category/' . rawurlencode($slug);
    }

    return url_base() . '/search';
}

/**
 * Merge in-stock catalogue products for slugs that resolve to published categories (skips missing slugs).
 *
 * @param list<string> $slugs
 * @return list<array<string, mixed>>
 */
function catalogue_products_in_public_categories(array $slugs): array
{
    $out = [];
    foreach ($slugs as $slug) {
        if (catalogue_public_category((string) $slug) === null) {
            continue;
        }
        $out = array_merge($out, demo_catalogue()->productsInCategory((string) $slug));
    }

    return $out;
}

/** First slug in list that is a published category (for section “view all” links). */
function catalogue_first_public_category_slug(array $slugs): ?string
{
    foreach ($slugs as $slug) {
        if (catalogue_public_category((string) $slug) !== null) {
            return (string) $slug;
        }
    }

    return null;
}

/** Public navigation tree: top-level categories with nested 'children' (hidden/ancestor-hidden excluded). */
function catalogue_nav_tree(): array
{
    if (app_catalogue() instanceof DbCatalogue) {
        return CategoryRepository::navigationTree();
    }
    $out = [];
    foreach (app_catalogue()->categories() as $c) {
        $c['children'] = [];
        $out[] = $c;
    }

    return $out;
}

/** Homepage category tiles: visible AND "show on homepage". */
function catalogue_homepage_categories(): array
{
    if (app_catalogue() instanceof DbCatalogue) {
        return CategoryRepository::homepage();
    }

    return app_catalogue()->categories();
}

/** Visible child categories of a category (DB catalogue only). */
function catalogue_child_categories(array $category): array
{
    if (app_catalogue() instanceof DbCatalogue && isset($category['id'])) {
        return CategoryRepository::visibleChildren((int) $category['id']);
    }

    return [];
}

/** Ancestor trail, root first (DB catalogue only). */
function catalogue_category_trail(array $category): array
{
    if (app_catalogue() instanceof DbCatalogue && isset($category['id'])) {
        return CategoryRepository::ancestors((int) $category['id']);
    }

    return [];
}

/** Localised display name for a nav category node. */
function catalogue_nav_label(array $node): string
{
    static $hi = [
        'vegetables' => 'सब्ज़ियाँ',
        'fruits' => 'फल',
        'cut' => 'कटा हुआ',
        'pickles' => 'अचार और पापड़',
    ];
    if (Lang::locale() === 'hi') {
        return (string) ($node['name_hi'] ?? $hi[$node['slug']] ?? $node['name']);
    }

    return (string) $node['name'];
}

/** True when $slug is this node or any descendant. */
function catalogue_nav_contains(array $node, string $slug): bool
{
    if ($slug === '') {
        return false;
    }
    if ((string) $node['slug'] === $slug) {
        return true;
    }
    foreach ($node['children'] ?? [] as $c) {
        if (catalogue_nav_contains($c, $slug)) {
            return true;
        }
    }

    return false;
}

/**
 * Desktop menu markup (nested <ul>, any depth). CSS opens menus on hover/focus; JS flips near viewport edges.
 *
 * @param list<array<string, mixed>> $nodes
 */
function catalogue_render_desktop_nav(array $nodes, string $currentSlug, bool $isCategoryPage, int $depth = 0): string
{
    $base = url_base();
    $html = '';
    foreach ($nodes as $n) {
        $kids = $n['children'] ?? [];
        $slug = (string) $n['slug'];
        $active = $isCategoryPage && $currentSlug === $slug;
        $inPath = $isCategoryPage && catalogue_nav_contains($n, $currentSlug);
        $href = $base . '/category/' . rawurlencode($slug);
        $html .= '<li class="at-dnav__item' . ($kids !== [] ? ' has-children' : '') . '" data-depth="' . $depth . '">';
        $html .= '<a class="at-dnav__link at-focusable' . ($active ? ' is-active' : ($inPath ? ' is-in-path' : '')) . '" href="' . Security::escape($href) . '"'
            . ($kids !== [] ? ' aria-haspopup="true"' : '') . ($active ? ' aria-current="page"' : '') . '>'
            . '<span>' . Security::escape(catalogue_nav_label($n)) . '</span>';
        if ($kids !== []) {
            $html .= $depth === 0
                ? '<svg class="at-dnav__chev" viewBox="0 0 20 20" width="14" height="14" aria-hidden="true" focusable="false"><path d="M5 7.5l5 5 5-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>'
                : '<svg class="at-dnav__arrow" viewBox="0 0 20 20" width="14" height="14" aria-hidden="true" focusable="false"><path d="M7.5 5l5 5-5 5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
        }
        $html .= '</a>';
        if ($kids !== []) {
            $html .= '<ul class="at-dnav__menu' . ($depth > 0 ? ' at-dnav__menu--nested' : '') . '">'
                . catalogue_render_desktop_nav($kids, $currentSlug, $isCategoryPage, $depth + 1) . '</ul>';
        }
        $html .= '</li>';
    }

    return $html;
}

/**
 * Mobile accordion markup. Parent link stays clickable; a separate 44px toggle expands children (no hover).
 *
 * @param list<array<string, mixed>> $nodes
 */
function catalogue_render_mobile_nav(array $nodes, string $currentSlug, bool $isCategoryPage, int $depth = 0): string
{
    static $seq = 0;
    $base = url_base();
    $html = '';
    foreach ($nodes as $n) {
        $kids = $n['children'] ?? [];
        $slug = (string) $n['slug'];
        $active = $isCategoryPage && $currentSlug === $slug;
        $open = $kids !== [] && $isCategoryPage && catalogue_nav_contains($n, $currentSlug) && !$active;
        $href = $base . '/category/' . rawurlencode($slug);
        $label = catalogue_nav_label($n);
        $html .= '<div class="at-macc" style="--d:' . $depth . '"><div class="at-macc__row">'
            . '<a class="at-drawer-link at-macc__link at-focusable' . ($active ? ' is-active' : '') . '" href="' . Security::escape($href) . '"'
            . ($active ? ' aria-current="page"' : '') . '>' . Security::escape($label) . '</a>';
        if ($kids !== []) {
            $id = 'at-macc-' . (++$seq);
            $html .= '<button type="button" class="at-macc__toggle at-focusable" data-at-macc-toggle aria-expanded="' . ($open ? 'true' : 'false') . '" aria-controls="' . $id . '"'
                . ' aria-label="' . Security::escape($label) . ' sub-categories">'
                . '<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false"><path d="M5 7.5l5 5 5-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button></div>'
                . '<div class="at-macc__panel" id="' . $id . '"' . ($open ? '' : ' hidden') . '>'
                . catalogue_render_mobile_nav($kids, $currentSlug, $isCategoryPage, $depth + 1) . '</div></div>';
        } else {
            $html .= '</div></div>';
        }
    }

    return $html;
}

/** Single-variant quick add allowed when no ambiguity. */
function catalogue_can_quick_add(array $product): bool
{
    $variants = $product['variants'] ?? [];
    if (count($variants) !== 1) {
        return false;
    }

    return (int) ($variants[0]['stock'] ?? 0) > 0;
}

/** Ready-to-cook combo shelves (category slug; no per-card DB lookup). */
function catalogue_product_is_combo_deal(array $product): bool
{
    $slug = strtolower(trim((string) ($product['category_slug'] ?? '')));
    if ($slug === '') {
        return false;
    }

    return in_array($slug, ProductCosting::MULTI_INGREDIENT_CATEGORY_SLUGS, true);
}

/**
 * Product image promo badges (one dominant + optional secondaries; sold out rendered separately).
 *
 * @param array<string, mixed> $product
 * @param array{
 *   headline?: string,
 *   pack_hint?: string|null,
 *   limited_time?: bool,
 *   show_headline_on_image?: bool,
 * }|null $autoOffer
 * @return array{
 *   dominant: ?array{type: string, label: string},
 *   secondaries: list<array{type: string, label: string}>,
 * }
 */
function catalogue_product_card_promo_badges(
    bool $inStock,
    int $discountPct,
    array $product,
    ?array $autoOffer
): array {
    $flags = $product['flags'] ?? [];
    $isNew = in_array('new', $flags, true);
    $isBest = in_array('bestseller', $flags, true);
    $isCombo = catalogue_product_is_combo_deal($product);
    $limitedTime = !empty($autoOffer['limited_time']);
    $extraLabel = !empty($autoOffer['show_headline_on_image'])
        ? trim((string) ($autoOffer['headline'] ?? ''))
        : '';

    $dominantType = null;
    if (!$inStock) {
        $dominantType = null;
    } elseif ($discountPct > 0) {
        $dominantType = 'sale';
    } elseif ($limitedTime) {
        $dominantType = 'limited';
    } elseif ($extraLabel !== '') {
        $dominantType = 'extra';
    } elseif ($isNew) {
        $dominantType = 'new';
    } elseif ($isBest) {
        $dominantType = 'bestseller';
    } elseif ($isCombo) {
        $dominantType = 'combo';
    }

    $labelFor = static function (string $type) use ($discountPct, $extraLabel): string {
        return match ($type) {
            'sale' => (int) $discountPct . '% off',
            'limited' => 'Limited time',
            'extra' => $extraLabel,
            'new' => 'New',
            'bestseller' => 'Bestseller',
            'combo' => 'Combo deal',
            default => '',
        };
    };

    $dominant = null;
    if ($dominantType !== null) {
        $dominant = ['type' => $dominantType, 'label' => $labelFor($dominantType)];
    }

    $secondaries = [];
    if ($inStock) {
        $candidates = [];
        if ($discountPct > 0 && $dominantType !== 'sale') {
            $candidates[] = 'sale';
        }
        if ($limitedTime && $dominantType !== 'limited') {
            $candidates[] = 'limited';
        }
        if ($isNew && $dominantType !== 'new') {
            $candidates[] = 'new';
        }
        if ($isBest && $dominantType !== 'bestseller') {
            $candidates[] = 'bestseller';
        }
        if ($isCombo && $dominantType !== 'combo') {
            $candidates[] = 'combo';
        }
        foreach ($candidates as $type) {
            $secondaries[] = ['type' => $type, 'label' => $labelFor($type)];
        }
    }

    return ['dominant' => $dominant, 'secondaries' => $secondaries];
}

function catalogue_product_card_badge_class(string $type): string
{
    return match ($type) {
        'sale' => 'at-badge--sale',
        'limited' => 'at-badge--limited',
        'extra' => 'at-badge--info',
        'new' => 'at-badge--green',
        'bestseller' => 'at-badge--bestseller',
        'combo' => 'at-badge--neutral',
        default => 'at-badge--neutral',
    };
}

/**
 * @param array{dominant: ?array{type: string, label: string}, secondaries: list<array{type: string, label: string}>} $promo
 * @return array<string, mixed>
 */
function catalogue_product_card_promo_spec(array $promo): array
{
    return [
        'dominant' => $promo['dominant'],
        'secondaries' => $promo['secondaries'],
    ];
}
