<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

Security::sendSecurityHeaders(Security::isHttps());

$collections = catalogue_shop_collections();
$collectionRaw = isset($_GET['collection']) && is_string($_GET['collection']) ? trim($_GET['collection']) : '';
if ($collectionRaw === 'all') {
    header('Location: ' . catalogue_shop_url('all'), true, 302);
    exit;
}
if ($collectionRaw !== '' && !isset($collections[$collectionRaw])) {
    http_response_code(404);
    layout_public_start(['seo' => SeoResolver::notFound(), 'activeNav' => '']);
    require APNI_TOKRI_ROOT . '/includes/partials/demo-banner.php';
    $emptyTitle = 'Collection not found';
    $emptyMessage = 'That shop link is not valid. Browse the full catalogue instead.';
    $emptyActionHref = catalogue_shop_url('all');
    $emptyActionLabel = 'Browse all products';
    require APNI_TOKRI_ROOT . '/includes/partials/empty-state.php';
    layout_public_end();
    exit;
}

$collection = $collectionRaw === '' ? 'all' : $collectionRaw;
$definition = $collections[$collection];

$sortAllowed = ['relevance', 'price_asc', 'price_desc', 'newest'];
$availabilityAllowed = ['all', 'in_stock'];
$sortRaw = isset($_GET['sort']) && is_string($_GET['sort']) ? $_GET['sort'] : 'relevance';
$availabilityRaw = isset($_GET['availability']) && is_string($_GET['availability']) ? $_GET['availability'] : 'all';
$sort = in_array($sortRaw, $sortAllowed, true) ? $sortRaw : 'relevance';
$availability = in_array($availabilityRaw, $availabilityAllowed, true) ? $availabilityRaw : 'all';
$listingFiltered = $sort !== 'relevance'
    || $availability !== 'all'
    || !in_array($sortRaw, $sortAllowed, true)
    || !in_array($availabilityRaw, $availabilityAllowed, true);

$demoLoading = StorefrontDesignPreview::allowsLoadingPreview()
    && isset($_GET['demo'])
    && $_GET['demo'] === 'loading';

$unfiltered = catalogue_shop_products($collection);
$products = catalogue_listing_sort(
    catalogue_listing_apply_availability($unfiltered, $availability),
    $sort
);

$loadCatalogueJs = true;
$GLOBALS['loadCatalogueJs'] = true;
$seoShop = SeoResolver::forShopListing($collection, $listingFiltered);
$heading = (string) $definition['heading'];
layout_public_start([
    'seo' => $seoShop,
    'jsonLd' => $listingFiltered ? null : SeoStructuredData::forShopPage($heading, $seoShop),
    'activeNav' => '',
    'loadCategoryMobileCss' => true,
]);
require APNI_TOKRI_ROOT . '/includes/partials/demo-banner.php';

$shopUrl = catalogue_shop_url($collection);
$base = url_base();
?>
<div class="at-pagehead">
    <div class="at-container pb-6">
        <nav class="at-breadcrumb" aria-label="Breadcrumb">
            <a href="<?= Security::escape($base) ?>/">Home</a><span class="sep">/</span>
            <span aria-current="page"><?= Security::escape($heading) ?></span>
        </nav>
        <h1 class="at-h1"><?= Security::escape($heading) ?></h1>
        <?php
        $productCount = count($products);
        $countLine = $productCount . ' product' . ($productCount === 1 ? '' : 's');
        if (storefront_uses_demo_catalogue()) {
            $countLine .= ' · sample catalogue';
        }
        ?>
        <p class="mt-1 at-muted text-sm"><?= Security::escape((string) $definition['description']) ?></p>
        <p class="mt-1 at-muted text-sm"><?= Security::escape($countLine) ?></p>
    </div>
</div>

<div class="at-container py-6 md:py-8">
    <div class="at-shop-collections">
        <nav class="at-catnav mb-4" aria-label="Shop collections">
            <?php foreach ($collections as $key => $item): ?>
                <a href="<?= Security::escape(catalogue_shop_url($key)) ?>" class="at-focusable<?= $key === $collection ? ' is-active' : '' ?>"<?= $key === $collection ? ' aria-current="page"' : '' ?>><?= Security::escape((string) $item['heading']) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>
    <form method="get" action="<?= Security::escape($base) ?>/shop" class="at-toolbar" aria-label="Filter products">
        <?php if ($collection !== 'all'): ?>
            <input type="hidden" name="collection" value="<?= Security::escape($collection) ?>">
        <?php endif; ?>
        <div class="at-filter-bar">
            <label class="text-sm font-semibold" for="availability">Show</label>
            <select id="availability" name="availability" class="at-select at-focusable" onchange="this.form.submit()">
                <option value="all" <?= $availability === 'all' ? 'selected' : '' ?>>All items</option>
                <option value="in_stock" <?= $availability === 'in_stock' ? 'selected' : '' ?>>In stock only</option>
            </select>
            <?php if ($listingFiltered): ?>
                <a href="<?= Security::escape($shopUrl) ?>" class="at-link-arrow !text-sm at-focusable">Clear</a>
            <?php endif; ?>
        </div>
        <div class="at-filter-bar">
            <label class="text-sm font-semibold" for="sort">Sort by</label>
            <select id="sort" name="sort" class="at-select at-focusable" onchange="this.form.submit()">
                <option value="relevance" <?= $sort === 'relevance' ? 'selected' : '' ?>>Relevance</option>
                <option value="price_asc" <?= $sort === 'price_asc' ? 'selected' : '' ?>>Price: low to high</option>
                <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Price: high to low</option>
                <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest</option>
            </select>
        </div>
    </form>

    <div class="mt-6">
        <?php if ($demoLoading): ?>
            <?php $skeletonCount = 8;
            require APNI_TOKRI_ROOT . '/includes/partials/loading-skeleton.php'; ?>
        <?php elseif ($unfiltered === [] && storefront_catalogue_coming_soon()): ?>
            <?php
            $emptyTitle = 'Products coming soon';
            $emptyMessage = 'We\'re preparing our catalogue. Please check back shortly.';
            unset($emptyActionHref, $emptyActionLabel);
            require APNI_TOKRI_ROOT . '/includes/partials/empty-state.php';
            ?>
        <?php elseif ($unfiltered === []): ?>
            <?php
            $emptyTitle = (string) $definition['empty_title'];
            $emptyMessage = (string) $definition['empty_message'];
            if ($collection === 'all') {
                unset($emptyActionHref, $emptyActionLabel);
            } else {
                $emptyActionHref = catalogue_shop_url('all');
                $emptyActionLabel = 'Browse all products';
            }
            require APNI_TOKRI_ROOT . '/includes/partials/empty-state.php';
            ?>
        <?php elseif ($products === []): ?>
            <?php
            $emptyTitle = 'No products match your filters.';
            $emptyMessage = 'Try another availability option, or clear the filters.';
            $emptyActionHref = $shopUrl;
            $emptyActionLabel = 'Clear filters';
            require APNI_TOKRI_ROOT . '/includes/partials/empty-state.php';
            ?>
        <?php else: ?>
            <?php $variantPickerCards = true; require APNI_TOKRI_ROOT . '/includes/partials/product-grid.php'; ?>
        <?php endif; ?>
    </div>
</div>
<?php layout_public_end();
