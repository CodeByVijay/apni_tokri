<?php

declare(strict_types=1);

/**
 * Shop listing: collections, filters, homepage links, empty search preserved.
 *
 * php scripts/run-in-disposable-db.php scripts/test-shop-listing.php
 * VT_SHOP_HOLD=1 keeps the temporary server up until /tmp/vt-shop-stop exists.
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/scripts/lib/test_script_safety.php';

$fail = 0;
function shopOk(bool $cond, string $message): void
{
    global $fail;
    echo ($cond ? 'OK' : 'FAIL') . ': ' . $message . "\n";
    if (!$cond) {
        $fail++;
    }
}

TestScriptSafety::assertDisposableDatabaseOrAbort();
Install::ensureConnection();
$pdo = Database::pdo();
$tok = bin2hex(random_bytes(3));

$insertCat = $pdo->prepare(
    'INSERT INTO categories (name, slug, status, show_on_homepage, sort_order) VALUES (?, ?, ?, 1, ?)'
);
$insertCat->execute(['Shop Cat A ' . $tok, 'shop-cat-a-' . $tok, 'published', 1]);
$catA = (int) $pdo->lastInsertId();
$insertCat->execute(['Shop Cat B ' . $tok, 'shop-cat-b-' . $tok, 'published', 2]);
$catB = (int) $pdo->lastInsertId();

$insertProduct = $pdo->prepare(
    'INSERT INTO products (category_id, name, slug, sku, product_type, status, is_featured, is_bestseller, is_new_arrival)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$insertVariant = $pdo->prepare(
    'INSERT INTO product_variants (product_id, name, sku, price, sale_price, stock_qty, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)'
);

$created = [];
$seq = 0;
$addProduct = static function (
    string $name,
    int $categoryId,
    string $status,
    int $featured,
    int $best,
    int $new,
    array $variants
) use ($pdo, $insertProduct, $insertVariant, $tok, &$seq, &$created): string {
    $seq++;
    $slug = 'shop-item-' . $tok . '-' . $seq;
    $insertProduct->execute([
        $categoryId,
        $name,
        $slug,
        'SHOP-' . $tok . '-' . $seq,
        'fresh',
        $status,
        $featured,
        $best,
        $new,
    ]);
    $pid = (int) $pdo->lastInsertId();
    $v = 0;
    foreach ($variants as $variant) {
        $v++;
        $insertVariant->execute([
            $pid,
            (string) $variant['name'],
            'SHOPV-' . $tok . '-' . $seq . '-' . $v,
            $variant['price'],
            $variant['sale'],
            $variant['stock'],
            $variant['active'],
        ]);
    }
    $created[$name] = $slug;

    return $slug;
};

$variant = static function (string $name, float $price, int $stock, int $active = 1, ?float $sale = null): array {
    return ['name' => $name, 'price' => $price, 'sale' => $sale, 'stock' => $stock, 'active' => $active];
};

for ($i = 1; $i <= 8; $i++) {
    $cat = $i % 2 === 0 ? $catB : $catA;
    $variants = [$variant('500 g', 100 + ($i * 10), 20)];
    if ($i === 8) {
        $variants[] = $variant('1 kg', 100 + ($i * 10) + 5, 12);
    }
    $addProduct(sprintf('ShopBest %02d %s', $i, $tok), $cat, 'published', 0, 1, 0, $variants);
}
$addProduct('ShopBest OOS ' . $tok, $catA, 'published', 0, 1, 0, [$variant('500 g', 50, 0)]);
$addProduct('ShopBest Inactive ' . $tok, $catB, 'published', 0, 1, 0, [$variant('500 g', 60, 15, 0)]);
$addProduct('ShopBest Draft ' . $tok, $catA, 'draft', 0, 1, 0, [$variant('500 g', 70, 20)]);
$addProduct('ShopBest Sale ' . $tok, $catB, 'published', 0, 1, 0, [$variant('500 g', 400, 20, 1, 200)]);
for ($i = 1; $i <= 8; $i++) {
    $cat = $i % 2 === 0 ? $catA : $catB;
    $addProduct(sprintf('ShopNew %02d %s', $i, $tok), $cat, 'published', 0, 0, 1, [$variant('500 g', 30 + $i, 18)]);
}
$addProduct('ShopNew Archived ' . $tok, $catA, 'archived', 0, 0, 1, [$variant('500 g', 33, 10)]);
$addProduct('ShopPlain ' . $tok, $catB, 'published', 0, 0, 0, [$variant('500 g', 45, 9)]);
for ($i = 1; $i <= 7; $i++) {
    $cat = $i % 2 === 0 ? $catB : $catA;
    $addProduct(sprintf('ShopFeat %02d %s', $i, $tok), $cat, 'published', 1, 0, 0, [$variant('500 g', 50 + $i, 14)]);
}
$addProduct('ShopFeat OOS ' . $tok, $catA, 'published', 1, 0, 0, [$variant('500 g', 40, 0)]);

CatalogueGateway::reset();

$best = catalogue_shop_products('bestsellers');
$bestNames = array_column($best, 'name');
shopOk(count(array_filter($bestNames, static fn (string $n): bool => str_starts_with($n, 'ShopBest '))) === 11, 'published bestsellers include stock, sale, out-of-stock and inactive (11)');
shopOk(!in_array('ShopBest Draft ' . $tok, $bestNames, true), 'draft bestseller excluded');
$newNames = array_column(catalogue_shop_products('new'), 'name');
shopOk(count(array_filter($newNames, static fn (string $n): bool => str_starts_with($n, 'ShopNew '))) === 8, 'eight published new arrivals');
shopOk(!in_array('ShopNew Archived ' . $tok, $newNames, true), 'archived new arrival excluded');
$featNames = array_column(catalogue_shop_products('featured'), 'name');
shopOk(count(array_filter($featNames, static fn (string $n): bool => str_starts_with($n, 'ShopFeat '))) === 8, 'eight published featured products');
$homeBest = catalogue_home_eligible_products(app_catalogue()->productsWithFlag('bestseller', PHP_INT_MAX), 5);
shopOk(count($homeBest) === 5, 'homepage bestseller shelf stays capped at five eligible products');
shopOk(count(catalogue_home_eligible_products(app_catalogue()->productsWithFlag('new', PHP_INT_MAX), 5)) === 5, 'homepage new-arrival shelf stays capped at five');

$demoBest = catalogue_shop_products_from(DemoCatalogue::instance(), 'bestsellers');
$demoLimited = DemoCatalogue::instance()->productsWithFlag('bestseller', 2);
shopOk(count($demoBest) === 4 && count($demoLimited) === 2, 'demo catalogue shop list is uncapped');
shopOk(count(catalogue_shop_products_from(DemoCatalogue::instance(), 'new')) === 2, 'demo new arrivals use the demo catalogue');
shopOk(count(catalogue_shop_products_from(DemoCatalogue::instance(), 'all')) === count(DemoCatalogue::instance()->products()), 'demo all-products list is the demo catalogue');

$sorted = catalogue_listing_sort(catalogue_listing_apply_availability($best, 'in_stock'), 'price_asc');
shopOk(str_starts_with((string) $sorted[0]['name'], 'ShopBest 01'), 'in-stock price ascending starts at the lowest price');
shopOk(!in_array('ShopBest OOS ' . $tok, array_column($sorted, 'name'), true), 'in-stock filter removes out-of-stock bestsellers');
shopOk(!in_array('ShopBest Inactive ' . $tok, array_column($sorted, 'name'), true), 'in-stock filter removes inactive-variant bestsellers');

$meta = SeoResolver::forShopListing('bestsellers', false);
shopOk(str_contains((string) $meta->robots, 'index, follow'), 'clean bestseller listing is indexable');
shopOk(str_contains((string) $meta->canonicalUrl, '/shop?collection=bestsellers'), 'bestseller canonical keeps the collection');
$featMeta = SeoResolver::forShopListing('featured', false);
shopOk(str_contains((string) $featMeta->canonicalUrl, '/shop?collection=featured'), 'featured canonical keeps the collection');
$filteredMeta = SeoResolver::forShopListing('bestsellers', true);
shopOk(str_contains((string) $filteredMeta->robots, 'noindex, follow'), 'filtered listing is noindex');
shopOk($filteredMeta->canonicalUrl === $meta->canonicalUrl, 'filtered listing canonical stays on the clean collection URL');
shopOk(str_contains((string) SeoResolver::forShopListing('all', false)->canonicalUrl, '/shop') && !str_contains((string) SeoResolver::forShopListing('all', false)->canonicalUrl, 'collection='), 'all-products canonical has no collection query');

if (method_exists(SeoSitemap::class, 'resetCollectMemo')) {
    SeoSitemap::resetCollectMemo();
}
$locs = array_column(SeoSitemap::collectIndexableUrls(), 'loc');
shopOk(in_array(SeoResolver::forShopListing('all', false)->canonicalUrl, $locs, true), 'sitemap lists /shop');
shopOk(in_array(SeoResolver::forShopListing('bestsellers', false)->canonicalUrl, $locs, true), 'sitemap lists bestsellers');
shopOk(in_array(SeoResolver::forShopListing('new', false)->canonicalUrl, $locs, true), 'sitemap lists new arrivals');
shopOk(in_array(SeoResolver::forShopListing('featured', false)->canonicalUrl, $locs, true), 'sitemap lists featured products');
shopOk(!in_array(SeoUrl::absolute('/shop?collection=bestsellers&sort=price_asc'), $locs, true), 'sitemap omits sorted shop URLs');

$basePath = url_base();
$port = 8913;
$router = sys_get_temp_dir() . '/vt-shop-router-' . getmypid() . '.php';
$root = APNI_TOKRI_ROOT;
file_put_contents($router, '<?php
$root = ' . var_export($root, true) . ';
$prefix = ' . var_export($basePath, true) . ';
$uri = (string) parse_url($_SERVER["REQUEST_URI"] ?? "/", PHP_URL_PATH);
if ($prefix !== "" && str_starts_with($uri, $prefix)) {
    $uri = substr($uri, strlen($prefix));
    if ($uri === "") {
        $uri = "/";
    }
}
$qs = (string) ($_SERVER["QUERY_STRING"] ?? "");
$_SERVER["REQUEST_URI"] = $uri . ($qs !== "" ? "?" . $qs : "");
$file = $root . $uri;
if ($uri !== "/" && is_file($file) && !str_ends_with(strtolower($file), ".php")) {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $types = ["css" => "text/css; charset=UTF-8", "js" => "text/javascript; charset=UTF-8", "svg" => "image/svg+xml", "png" => "image/png", "jpg" => "image/jpeg", "jpeg" => "image/jpeg", "webp" => "image/webp", "ico" => "image/x-icon", "woff" => "font/woff", "woff2" => "font/woff2"];
    if (isset($types[$ext])) {
        header("Content-Type: " . $types[$ext]);
    }
    readfile($file);
    return true;
}
require $root . "/scripts/dev-php-router.php";
');

$serverLog = sys_get_temp_dir() . '/vt-shop-server-' . getmypid() . '.log';
$server = proc_open(
    ['php', '-S', '127.0.0.1:' . $port, '-t', $root, $router],
    [
        1 => ['file', $serverLog, 'w'],
        2 => ['file', $serverLog, 'w'],
    ],
    $pipes,
    $root
);
shopOk(is_resource($server), 'temporary shop server started');
$origin = 'http://127.0.0.1:' . $port . $basePath;
$cookie = sys_get_temp_dir() . '/vt-shop-cookies-' . getmypid() . '.txt';

$http = static function (string $path) use ($origin, $cookie): array {
    $ch = curl_init($origin . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $raw = is_string($raw) ? $raw : '';
    $split = strpos($raw, "\r\n\r\n");
    $headers = $split === false ? $raw : substr($raw, 0, $split);
    $body = $split === false ? '' : substr($raw, $split + 4);

    return ['status' => $status, 'headers' => $headers, 'body' => $body];
};

$ready = false;
for ($try = 0; $try < 30; $try++) {
    $ping = $http('/');
    if ($ping['status'] === 200) {
        $ready = true;
        break;
    }
    usleep(100000);
}
shopOk($ready, 'temporary server answers the homepage');

$titles = static function (string $html): array {
    preg_match_all('/class="at-product-card__title[^"]*"[^>]*>(.*?)<\/a>/', $html, $m);

    return array_map(static fn (string $t): string => trim(html_entity_decode(strip_tags($t), ENT_QUOTES)), $m[1] ?? []);
};
$sectionTitles = static function (string $html, string $heading): array {
    $start = strpos($html, '>' . $heading . '<');
    if ($start === false) {
        return [];
    }
    $next = strpos($html, '<h2', $start + 10);
    $slice = $next === false ? substr($html, $start) : substr($html, $start, $next - $start);
    preg_match_all('/class="at-product-card__title[^"]*"[^>]*>(.*?)<\/a>/', $slice, $m);

    return array_map(static fn (string $t): string => trim(html_entity_decode(strip_tags($t), ENT_QUOTES)), $m[1] ?? []);
};

if ($ready) {
    $home = $http('/');
    $homeBestTitles = $sectionTitles($home['body'], 'Best sellers');
    $homeNewTitles = $sectionTitles($home['body'], 'New arrivals');
    shopOk(count($homeBestTitles) === 5, 'homepage renders five bestseller cards');
    shopOk(count($homeNewTitles) === 5, 'homepage renders five new-arrival cards');
    shopOk(in_array('ShopBest 06 ' . $tok, $titles($http('/shop?collection=bestsellers')['body']), true), 'bestseller listing includes the sixth product');
    shopOk(str_contains($home['body'], $basePath . '/shop?collection=bestsellers'), 'homepage bestseller Browse all points at the collection');
    shopOk(str_contains($home['body'], $basePath . '/shop?collection=new'), 'homepage new-arrival Browse all points at the collection');
    shopOk(!preg_match('#href="[^"]*/search\?q=#', $home['body']), 'homepage browse links do not target empty search');
    $homeFeatTitles = $sectionTitles($home['body'], 'Featured products');
    shopOk(count($homeFeatTitles) === 5, 'homepage renders five featured cards');
    shopOk(
        str_contains($home['body'], $basePath . '/shop?collection=featured'),
        'homepage featured Browse all points at the collection when more featured products exist'
    );
    $featuredPos = strpos($home['body'], '>Featured products<');
    if ($featuredPos !== false) {
        $featuredNext = strpos($home['body'], '<h2', $featuredPos + 10);
        $featuredSlice = $featuredNext === false ? substr($home['body'], $featuredPos) : substr($home['body'], $featuredPos, $featuredNext - $featuredPos);
        shopOk(
            substr_count($featuredSlice, 'at-link-arrow') === 1,
            'featured shelf shows a single Browse all link matching other showcase shelves'
        );
    }

    $all = $http('/shop');
    shopOk($all['status'] === 200, '/shop returns 200');
    shopOk(str_contains($all['body'], '<h1 class="at-h1">All products</h1>'), 'all-products heading');
    shopOk(in_array('ShopPlain ' . $tok, $titles($all['body']), true), 'all-products listing includes an unflagged published product');
    shopOk(!in_array('ShopBest Draft ' . $tok, $titles($all['body']), true), 'all-products listing hides drafts');
    shopOk(str_contains($all['body'], 'name="robots" content="index, follow"'), 'all-products robots index, follow');
    shopOk(str_contains($all['body'], 'rel="canonical"'), 'all-products has a canonical URL');
    shopOk(str_contains($all['body'], 'BreadcrumbList'), 'all-products emits breadcrumb metadata');
    shopOk(str_contains($all['body'], 'Shop collections'), 'collection navigation is present');

    $bestPage = $http('/shop?collection=bestsellers');
    $bestPageTitles = $titles($bestPage['body']);
    shopOk(count(array_filter($bestPageTitles, static fn (string $n): bool => str_starts_with($n, 'ShopBest '))) >= 8, 'bestseller page lists more than the homepage shelf');
    shopOk(in_array('ShopBest OOS ' . $tok, $bestPageTitles, true), 'out-of-stock bestseller stays on the unfiltered collection');
    shopOk(str_contains($bestPage['body'], 'at-price__was'), 'sale price still renders the compare-at price');
    shopOk(str_contains($bestPage['body'], 'at-product-card__options'), 'multi-variant product keeps the Options link');
    shopOk(str_contains($bestPage['body'], 'js-demo-add-cart'), 'single-variant product keeps Add to cart');
    shopOk(str_contains($bestPage['body'], 'Best sellers'), 'bestseller heading');
    shopOk(str_contains($bestPage['body'], 'name="collection" value="bestsellers"'), 'filter form keeps the bestseller collection');

    $stock = $http('/shop?collection=bestsellers&availability=in_stock');
    $stockTitles = $titles($stock['body']);
    shopOk(!in_array('ShopBest OOS ' . $tok, $stockTitles, true), 'availability filter hides out-of-stock products');
    shopOk(str_contains($stock['body'], 'name="collection" value="bestsellers"'), 'availability filter keeps the collection');
    shopOk(str_contains($stock['body'], 'noindex, follow'), 'filtered collection is noindex');
    shopOk(!str_contains($stock['body'], 'BreadcrumbList'), 'filtered collection does not emit indexable breadcrumb JSON-LD');

    $asc = $titles($http('/shop?collection=bestsellers&availability=in_stock&sort=price_asc')['body']);
    shopOk(($asc[0] ?? '') === 'ShopBest 01 ' . $tok, 'price low to high is applied inside the collection');
    $desc = $titles($http('/shop?collection=bestsellers&availability=in_stock&sort=price_desc')['body']);
    shopOk(str_starts_with($desc[0] ?? '', 'ShopBest Sale'), 'price high to low is applied inside the collection');
    $newest = $titles($http('/shop?sort=newest')['body']);
    shopOk(str_starts_with($newest[0] ?? '', 'ShopNew'), 'newest sort leads with new arrivals');

    $newPage = $http('/shop?collection=new');
    shopOk(count(array_filter($titles($newPage['body']), static fn (string $n): bool => str_starts_with($n, 'ShopNew '))) === 8, 'new arrivals page lists all eight');
    shopOk(!str_contains($newPage['body'], 'ShopNew Archived'), 'new arrivals page hides the archived product');

    $featPage = $http('/shop?collection=featured');
    $featPageTitles = $titles($featPage['body']);
    shopOk(count(array_filter($featPageTitles, static fn (string $n): bool => str_starts_with($n, 'ShopFeat '))) === 8, 'featured page lists all eight');
    shopOk(in_array('ShopFeat OOS ' . $tok, $featPageTitles, true), 'out-of-stock featured stays on the unfiltered collection');
    shopOk(str_contains($featPage['body'], 'Featured products'), 'featured heading');
    shopOk(str_contains($featPage['body'], 'name="collection" value="featured"'), 'filter form keeps the featured collection');

    $bad = $http('/shop?collection=nope');
    shopOk($bad['status'] === 404, 'invalid collection returns 404');
    shopOk(str_contains($bad['body'], 'Collection not found'), 'invalid collection explains the miss');
    shopOk(str_contains($bad['body'], 'Browse all products'), 'invalid collection links to the full catalogue');
    $alias = $http('/shop?collection=all');
    shopOk($alias['status'] === 302 && str_contains($alias['headers'], $basePath . '/shop'), 'collection=all redirects to /shop');
    $bogusSort = $http('/shop?collection=new&sort=nope');
    shopOk($bogusSort['status'] === 200 && str_contains($bogusSort['body'], 'noindex, follow'), 'invalid sort is noindex and still renders');
    shopOk(count($titles($bogusSort['body'])) === 8, 'invalid sort falls back to the collection');

    $pdo->exec('UPDATE products SET is_bestseller = 0 WHERE is_bestseller = 1');
    $emptyBest = $http('/shop?collection=bestsellers');
    shopOk(str_contains($emptyBest['body'], 'No bestsellers available right now.'), 'empty bestseller collection has its own message');
    shopOk(str_contains($emptyBest['body'], 'Browse all products'), 'empty bestseller collection links to all products');
    shopOk(!str_contains($emptyBest['body'], 'No products match your filters.'), 'empty collection is not described as a filter miss');
    $homeAfter = $http('/');
    shopOk(!str_contains($homeAfter['body'], '>Best sellers<'), 'zero bestsellers hides the homepage shelf');
    shopOk(str_contains($homeAfter['body'], $basePath . '/shop?collection=new'), 'new arrivals Browse all remains');
    $pdo->exec("UPDATE products SET is_bestseller = 1 WHERE slug LIKE " . $pdo->quote('shop-item-' . $tok . '-%') . " AND name LIKE 'ShopBest %' AND status = 'published'");

    $pdo->exec(
        "UPDATE products SET is_featured = 0 WHERE slug LIKE "
        . $pdo->quote('shop-item-' . $tok . '-%')
        . " AND name LIKE " . $pdo->quote('ShopFeat %')
    );
    $fewFeatSlugs = array_filter([
        $created['ShopFeat 01 ' . $tok] ?? null,
        $created['ShopFeat 02 ' . $tok] ?? null,
        $created['ShopFeat 03 ' . $tok] ?? null,
    ]);
    $pdo->exec(
        'UPDATE products SET is_featured = 1 WHERE slug IN ('
        . implode(',', array_map(static fn (string $s): string => $pdo->quote($s), $fewFeatSlugs))
        . ')'
    );
    CatalogueGateway::reset();
    $homeFewFeat = $http('/');
    $fewPos = strpos($homeFewFeat['body'], '>Featured products<');
    shopOk($fewPos !== false, 'featured shelf remains when three or fewer products fit the homepage cap');
    if ($fewPos !== false) {
        $fewNext = strpos($homeFewFeat['body'], '<h2', $fewPos + 10);
        $fewSlice = $fewNext === false ? substr($homeFewFeat['body'], $fewPos) : substr($homeFewFeat['body'], $fewPos, $fewNext - $fewPos);
        shopOk(!str_contains($fewSlice, 'at-link-arrow'), 'featured shelf hides Browse all when the collection fits the homepage cap');
    }

    $filteredEmpty = $http('/shop?collection=new&availability=in_stock');
    shopOk(!str_contains($filteredEmpty['body'], 'No new arrivals available right now.'), 'in-stock new arrivals are not an empty collection');

    $search = $http('/search?q=');
    shopOk(str_contains($search['body'], 'What are you looking for?'), 'empty search prompt is unchanged');
    shopOk(substr_count($search['body'], 'at-product-card__title') === 0, 'empty search does not list products');
    shopOk(str_contains($search['body'], 'name="robots" content="noindex, follow"'), 'empty search stays noindex');
    $found = $http('/search?q=' . rawurlencode('ShopBest 01 ' . $tok));
    shopOk(str_contains($found['body'], 'ShopBest 01 ' . $tok), 'product name search still returns a match');
    shopOk(str_contains($home['body'], 'ShopBest 01 ' . $tok), 'search suggestion index includes catalogue products');

    $catPage = $http('/category/shop-cat-a-' . $tok);
    shopOk($catPage['status'] === 200 && str_contains($catPage['body'], 'Shop Cat A'), 'category pages still list their own products');

    if (preg_match('/name="csrf-token" content="([^"]+)"/', $all['body'], $csrfMatch)) {
        $ch = curl_init($origin . '/ajax/cart/add');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_COOKIEJAR => $cookie,
            CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_POSTFIELDS => http_build_query([
                '_csrf_token' => html_entity_decode($csrfMatch[1], ENT_QUOTES),
                'product_slug' => $created['ShopBest 01 ' . $tok],
                'variant_id' => (string) $pdo->query('SELECT v.id FROM product_variants v INNER JOIN products p ON p.id = v.product_id WHERE p.slug = ' . $pdo->quote($created['ShopBest 01 ' . $tok]) . ' LIMIT 1')->fetchColumn(),
                'qty' => 1,
            ]),
            CURLOPT_TIMEOUT => 20,
        ]);
        $addRaw = curl_exec($ch);
        $addStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $addBody = is_string($addRaw) ? $addRaw : '';
        $added = $addStatus === 200 && str_contains($addBody, '"success":true');
        shopOk($added, 'Add to cart from a shop product succeeds');
        if (!$added) {
            echo 'ADD status=' . $addStatus . ' body=' . substr($addBody, 0, 400) . "\n";
        }
    } else {
        shopOk(false, 'Add to cart from a shop product succeeds');
    }
}

if (getenv('VT_SHOP_HOLD') === '1' && $ready && $fail === 0) {
    echo "HOLD " . $origin . " token=" . $tok . "\n";
    $stop = sys_get_temp_dir() . '/vt-shop-stop';
    @unlink($stop);
    $deadline = time() + 900;
    while (!is_file($stop) && time() < $deadline) {
        sleep(1);
    }
}

if (is_resource($server)) {
    proc_terminate($server);
    proc_close($server);
}
@unlink($router);
@unlink($cookie);
@unlink($serverLog);

echo $fail === 0 ? "ALL PASSED\n" : ($fail . " FAILED\n");
exit($fail === 0 ? 0 : 1);
