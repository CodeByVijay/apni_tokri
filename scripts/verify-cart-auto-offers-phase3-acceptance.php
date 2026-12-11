<?php

declare(strict_types=1);

/**
 * Phase 3 final acceptance: calculations, privacy, HTTP/AJAX cart, optional browser screenshots.
 *
 * CLI: php8.3 scripts/verify-cart-auto-offers-phase3-acceptance.php [--cleanup] [--keep-seed] [--screenshots]
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$cleanup = in_array('--cleanup', $argv ?? [], true);
$keepSeed = in_array('--keep-seed', $argv ?? [], true);
$screenshots = in_array('--screenshots', $argv ?? [], true);
$fail = 0;
$pass = 0;
$skip = 0;
$ok = static function (bool $c, string $l) use (&$fail, &$pass): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if ($c) {
        ++$pass;
    } else {
        ++$fail;
    }
};
$sk = static function (string $l) use (&$skip): void {
    echo 'SKIP: ' . $l . PHP_EOL;
    ++$skip;
};

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "Schema not ready\n");
    exit(1);
}

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$marker = 'P3_ACCEPT_' . bin2hex(random_bytes(3));
$pdo = Database::pdo();
$tmpdir = sys_get_temp_dir() . '/at-p3-accept-' . $marker;

/** @return list<int> */
function cleanupMarkerOffers(PDO $pdo, string $marker): array
{
    $ids = [];
    foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $row) {
        $id = (int) $row['id'];
        $ids[] = $id;
        OfferRepository::deleteForAdmin($id);
    }

    return $ids;
}

if ($cleanup) {
    $n = count(cleanupMarkerOffers($pdo, 'P3_ACCEPT_'));
    echo "Cleaned {$n} P3_ACCEPT_* offers\n";
    exit(0);
}

/** @param resource $ch */
function curlWithJar($ch, string $url, string $method = 'GET', array $post = [], string $csrf = ''): array
{
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    curl_setopt($ch, CURLOPT_USERAGENT, 'P3Acceptance/1.0');
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        $fields = $post;
        if ($csrf !== '') {
            $fields['_csrf_token'] = $csrf;
        }
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    } else {
        curl_setopt($ch, CURLOPT_HTTPGET, true);
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['code' => $code, 'body' => is_string($body) ? $body : ''];
}

function extractCsrf(string $html): string
{
    if (preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/i', $html, $m)) {
        return $m[1];
    }

    return '';
}

function ajaxPost($ch, string $base, string $path, string $csrf, array $fields): ?array
{
    $r = curlWithJar($ch, $base . $path, 'POST', $fields, $csrf);
    if ($r['code'] !== 200) {
        return null;
    }
    try {
        $data = json_decode($r['body'], true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return null;
    }

    return is_array($data) ? $data : null;
}

$productSlug = 'fresh-red-tomatoes';
$productId = (int) ($pdo->query('SELECT id FROM products WHERE slug = ' . $pdo->quote($productSlug))->fetchColumn() ?: 0);
$catId = (int) ($pdo->query('SELECT category_id FROM products WHERE id = ' . (int) max(0, $productId))->fetchColumn() ?: 0);
$variantSmall = (int) ($pdo->query(
    'SELECT id FROM product_variants WHERE product_id = ' . $productId . ' AND is_active = 1 AND stock_qty > 0 ORDER BY id LIMIT 1'
)->fetchColumn() ?: 0);
$variantLarge = (int) ($pdo->query(
    'SELECT id FROM product_variants WHERE product_id = ' . $productId . ' AND is_active = 1 AND stock_qty > 0 ORDER BY id DESC LIMIT 1'
)->fetchColumn() ?: 0);
$other = $pdo->query(
    'SELECT p.slug, p.category_id, v.id AS variant_id, COALESCE(v.sale_price, v.price) AS unit_price
     FROM products p
     INNER JOIN product_variants v ON v.product_id = p.id AND v.is_active = 1 AND v.stock_qty > 0
     WHERE p.status = \'published\' AND p.category_id != ' . (int) $catId . '
     ORDER BY p.id LIMIT 1'
)->fetch(PDO::FETCH_ASSOC);
$otherSlug = is_array($other) ? (string) $other['slug'] : '';
$otherCatId = is_array($other) ? (int) $other['category_id'] : 0;
$otherVariant = is_array($other) ? (int) $other['variant_id'] : 0;
$otherPrice = is_array($other) ? (float) $other['unit_price'] : 0.0;

$customerA = (int) ($pdo->query('SELECT id FROM customers WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
$customerB = (int) ($pdo->query(
    'SELECT id FROM customers WHERE is_active = 1 AND id != ' . $customerA . ' ORDER BY id LIMIT 1'
)->fetchColumn() ?: 0);

$ok($productId > 0 && $variantSmall > 0, 'fixture: tomato product');
$ok($otherSlug !== '' && $otherVariant > 0, 'fixture: second-category product');

$vPrice = (float) ($pdo->query('SELECT COALESCE(sale_price, price) FROM product_variants WHERE id = ' . $variantSmall)->fetchColumn() ?: 0);

/* --- Independent calculation: full merch vs eligible subtotal --- */
$synthetic = [
    ['qty' => 2, 'unit_price' => 150.0, 'product_id' => $productId, 'category_id' => $catId, 'variant_id' => $variantSmall],
    ['qty' => 1, 'unit_price' => 200.0, 'product_id' => 999001, 'category_id' => $otherCatId > 0 ? $otherCatId : 999, 'variant_id' => 999001],
];
$postCat = [
    'name' => $marker . '_cat10min499',
    'scope' => 'category',
    'target_id' => (string) $catId,
    'discount_type' => 'percent',
    'discount_value' => '10',
    'min_cart_value' => '499',
    'priority' => '9990',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'stack_with_coupons' => '1',
    'is_active' => '1',
];
$catOfferId = (int) (OfferAdminService::save(null, $postCat)['id'] ?? 0);
OfferStorefront::resetProductCardIndex();
$merchSynth = 150.0 * 2 + 200.0;
$eligibleSynth = 300.0;
$expectedDisc = round($eligibleSynth * 0.10, 2);
$ok(abs($merchSynth - 500.0) < 0.01, 'synthetic: full merch subtotal ₹500');
$ok($merchSynth >= 499.0, 'synthetic: full merch meets ₹499 minimum');
$catRowForCalc = $catOfferId > 0 ? OfferRepository::find($catOfferId) : null;
$elSynth = $catRowForCalc !== null ? PromotionService::eligibleMerchandiseSubtotal($catRowForCalc, $synthetic) : 0.0;
$discSynth = $catRowForCalc !== null ? PromotionService::discountFromRow($catRowForCalc, $elSynth) : 0.0;
$ok(abs($elSynth - $eligibleSynth) < 0.02, 'synthetic: eligible subtotal ₹300 only');
$ok(abs($discSynth - $expectedDisc) < 0.02, 'synthetic: category discount ₹30 not ₹50 (10% on eligible only)');

$belowMin = [[
    'qty' => 1,
    'unit_price' => $vPrice,
    'product_id' => $productId,
    'category_id' => $catId,
    'variant_id' => $variantLarge > 0 ? $variantLarge : $variantSmall,
]];
$totalsBelow = PricingService::totalsFromLines($belowMin, null);
$ctxBelow = CartAutomaticOfferService::forCart($belowMin, null, $totalsBelow);
if ((float) ($totalsBelow['offer_discount'] ?? 0) === 0.0) {
    $ok(!empty($ctxBelow['unlock']) && empty($ctxBelow['applied']), 'unlock: shown below category min when no auto discount');
    $ok((float) ($ctxBelow['unlock']['shortfall'] ?? 0) > 0, 'unlock: positive shortfall below min');
} else {
    $sk('unlock below min on local DB (another active automatic offer applies — see disposable Phase 3 test)');
}

$ineligibleOnly = [[
    'qty' => 3,
    'unit_price' => 200.0,
    'product_id' => 999002,
    'category_id' => $otherCatId > 0 ? $otherCatId : 999,
    'variant_id' => 999002,
]];
$catRow = $catOfferId > 0 ? OfferRepository::find($catOfferId) : null;
$ok(
    $catRow !== null && PromotionService::eligibleMerchandiseSubtotal($catRow, $ineligibleOnly) <= 0,
    'unlock: category offer eligible subtotal zero without category items'
);

$postPriv = $postCat;
$postPriv['name'] = $marker . '_private';
$postPriv['customer_mode'] = OfferAdminService::CUSTOMERS_SELECTED;
$postPriv['customer_ids'] = $customerA > 0 ? [(string) $customerA] : [];
$privId = (int) (OfferAdminService::save(null, $postPriv)['id'] ?? 0);
$ok(!in_array($privId, array_column(OfferStorefront::visibleRows(null), 'id'), true), 'privacy: guest visibleRows excludes private');
if ($customerB > 0) {
    $ok(!in_array($privId, array_column(OfferStorefront::visibleRows($customerB), 'id'), true), 'privacy: unassigned customer excludes private');
}
if ($customerA > 0) {
    $ok(in_array($privId, array_column(OfferStorefront::visibleRows($customerA), 'id'), true), 'privacy: assignee includes private');
}

$postNoStack = [
    'name' => $marker . '_store_nostack',
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'fixed',
    'discount_value' => '15',
    'min_cart_value' => '',
    'priority' => '1',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'stack_with_coupons' => '0',
    'is_active' => '1',
];
$noStackId = (int) (OfferAdminService::save(null, $postNoStack)['id'] ?? 0);

/* --- HTTP cart + AJAX (real session) --- */
if (!function_exists('curl_init')) {
    $sk('HTTP cart (curl extension missing)');
} else {
    $cookieJar = tempnam(sys_get_temp_dir(), 'atp3ck');
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);

    $cartHtml = curlWithJar($ch, $base . '/cart')['body'];
    $csrf = extractCsrf($cartHtml);
    $ok($csrf !== '', 'HTTP: CSRF token on cart');

    $cartHtml = curlWithJar($ch, $base . '/cart')['body'];
    $csrf = extractCsrf($cartHtml) ?: $csrf;
    $ok(!str_contains($cartHtml, 'at-cart-auto-offer__block'), 'HTTP: empty cart has no auto-offer block');

    $add1 = ajaxPost($ch, $base, '/ajax/cart/add.php', $csrf, [
        'product_slug' => $productSlug,
        'variant_id' => (string) $variantSmall,
        'qty' => '2',
    ]);
    $ok($add1 !== null && !empty($add1['success']), 'HTTP: add eligible variant');

    $add2 = $otherSlug !== '' ? ajaxPost($ch, $base, '/ajax/cart/add.php', $csrf, [
        'product_slug' => $otherSlug,
        'variant_id' => (string) $otherVariant,
        'qty' => '1',
    ]) : null;
    $ok($add2 !== null && !empty($add2['success']), 'HTTP: add non-eligible category item');

    $updSeq = [];
    foreach ([3, 1, 4] as $q) {
        $lineKey = (string) $variantSmall;
        $res = ajaxPost($ch, $base, '/ajax/cart/update.php', $csrf, ['line_key' => $lineKey, 'qty' => (string) $q]);
        if ($res !== null && !empty($res['success']) && isset($res['data']['totals']['offer_discount'])) {
            $updSeq[] = (float) $res['data']['totals']['offer_discount'];
        }
    }
    $ok(count($updSeq) === 3, 'HTTP: rapid qty AJAX all returned totals');

    $finalAjax = ajaxPost($ch, $base, '/ajax/cart/update.php', $csrf, [
        'line_key' => (string) $variantSmall,
        'qty' => '4',
    ]);
    $totalsAjax = is_array($finalAjax['data'] ?? null) ? ($finalAjax['data']['totals'] ?? []) : [];
    $discAjax = (float) ($totalsAjax['offer_discount'] ?? 0);
    $ok($discAjax > 0, 'HTTP: offer discount applied after crossing threshold');
    $autoHtml = (string) ($finalAjax['data']['auto_offer_html'] ?? '');
    $ok(str_contains($autoHtml, 'applied!'), 'HTTP: auto_offer_html applied block in AJAX');
    $ok(!str_contains($autoHtml, $marker . '_private'), 'HTTP: private offer name absent in auto_offer_html');

    $cartPop = curlWithJar($ch, $base . '/cart')['body'];
    $ok(str_contains($cartPop, 'at-cart-auto-offer'), 'HTTP: cart page shows auto-offer block');
    $ok(str_contains($cartPop, 'data-cart-min-order'), 'HTTP: delivery min-order block still present');
    $ok(str_contains($cartPop, 'Automatic offer —'), 'HTTP: bill row prefix on populated cart');
    $ok(str_contains($cartPop, 'data-at-offers-wrap'), 'HTTP: coupon carousel wrapper intact');

    $checkoutHtml = curlWithJar($ch, $base . '/checkout')['body'];
    $ok(str_contains($checkoutHtml, 'data-cart-auto-offer-host') || str_contains($checkoutHtml, 'at-cart-auto-offer'), 'HTTP: checkout auto-offer host');

    if ($screenshots && is_dir($tmpdir) === false) {
        mkdir($tmpdir, 0755, true);
    }
    if ($screenshots) {
        putenv('AT_P3_COOKIE_JAR=' . $cookieJar);
        putenv('AT_P3_BASE=' . $base);
        putenv('AT_P3_OUT=' . $tmpdir);
        $nodeScript = dirname(__FILE__) . '/verify-cart-auto-offers-phase3-screens.mjs';
        if (is_file($nodeScript)) {
            $cmd = 'node ' . escapeshellarg($nodeScript) . ' 2>&1';
            $out = shell_exec($cmd) ?? '';
            echo trim($out) . PHP_EOL;
            $shots = glob($tmpdir . '/cart-*.png') ?: [];
            $ok(count($shots) >= 9, 'screenshots: captured ' . count($shots) . ' widths (expected 9)');
        } else {
            $sk('screenshots script missing');
        }
    }

    curl_close($ch);
    @unlink($cookieJar);
}

/* --- PHP cart engine: stack disabled --- */
$linesStack = $synthetic;
$totalsStack = PricingService::totalsFromLines($linesStack, 'INVALIDCODE');
$bestStack = PromotionService::bestAutomaticOffer($linesStack, null);
$stackFlag = !empty($bestStack['stack_with_coupons']);
if ($noStackId > 0 && ($bestStack['offer_id'] ?? 0) === $noStackId) {
    $ok($stackFlag === false, 'stack: no-stack offer exposes stack_with_coupons=false in engine');
}

if (!$keepSeed) {
    cleanupMarkerOffers($pdo, $marker);
    echo "Cleaned seeded offers ({$marker})\n";
} else {
    echo "Kept seed offers ({$marker}) cat={$catOfferId} priv={$privId} nostack={$noStackId}\n";
}

if ($screenshots && is_dir($tmpdir)) {
    array_map('unlink', glob($tmpdir . '/*') ?: []);
    @rmdir($tmpdir);
}

echo PHP_EOL . "Phase 3 acceptance: pass={$pass} fail={$fail} skip={$skip}\n";
exit($fail > 0 ? 1 : 0);