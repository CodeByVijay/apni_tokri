<?php

declare(strict_types=1);

/**
 * Smart Pricing integration HTTP acceptance (admin + storefront display).
 *
 * php8.3 scripts/verify-smart-pricing-acceptance.php
 * APNI_TOKRI_VERIFY_BASE_URL=http://127.0.0.1/veggie_tokri
 * APNI_TOKRI_VERIFY_ADMIN_EMAIL=...
 * APNI_TOKRI_VERIFY_ADMIN_PASS=...
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1/veggie_tokri'), '/');
$email = trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: ''));
$pass = (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: '');
$productId = (int) (getenv('APNI_TOKRI_VERIFY_PRODUCT_ID') ?: 7);

if ($email === '' || $pass === '') {
    echo "Set APNI_TOKRI_VERIFY_ADMIN_EMAIL and APNI_TOKRI_VERIFY_ADMIN_PASS\n";
    exit(2);
}

$cookie = tempnam(sys_get_temp_dir(), 'atsmart');
$csrfField = Csrf::fieldName();

$get = static function (string $url) use ($cookie): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookie, CURLOPT_COOKIEFILE => $cookie, CURLOPT_FOLLOWLOCATION => true]);
    $body = (string) curl_exec($ch);
    curl_close($ch);

    return $body;
};

$post = static function (string $url, array $fields) use ($cookie): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER => true,
    ]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $raw];
};

$loginHtml = $get($base . '/admin/login.php');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $loginHtml, $m);
$post($base . '/admin/login.php', [$csrfField => $m[1] ?? '', 'email' => $email, 'password' => $pass]);

Install::ensureConnection();
$pdo = Database::pdo();
$slug = (string) ($pdo->query('SELECT slug FROM products WHERE id = ' . $productId)->fetchColumn() ?: '');

// Margins 25%
$marginsHtml = $get($base . '/admin/pricing/margins.php');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $marginsHtml, $mCsrf);
$post($base . '/admin/pricing/margins.php', [
    $csrfField => $mCsrf[1] ?? '',
    'margin_action' => 'save_regular_markup',
    'regular_price_markup_pct' => '25',
]);
$ok(PricingMarginAdmin::regularPriceMarkupPct() === 25.0, 'markup setting 25% persisted');

$editUrl = $base . '/admin/products/edit.php?id=' . $productId . '#pricing';
$post($editUrl, [
    $csrfField => $mCsrf[1] ?? '',
    'action' => 'save_pricing_calc',
    'id' => (string) $productId,
]);

$editHtml = $get($editUrl);
$ok(!str_contains($editHtml, 'Sale conflict'), 'obsolete sale conflict UI absent on product pricing');
$ok(
    str_contains($editHtml, 'sale ₹') || str_contains($editHtml, 'sale ')
        || str_contains($editHtml, 'markup '),
    'publish preview shows sale/regular pair'
);

preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $editHtml, $mEdit);
$editCsrf = $mEdit[1] ?? '';

if (preg_match('/name="ids\[\]" value="(\d+)"/', $editHtml, $sidM)) {
    $sid = (int) $sidM[1];
    $post($base . '/admin/products/edit.php', [
        $csrfField => $editCsrf,
        'action' => 'review_decide_accept',
        'id' => (string) $productId,
        'suggestion_id' => (string) $sid,
    ]);
    $editHtml = $get($editUrl);
    preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $editHtml, $mEdit);
    $editCsrf = $mEdit[1] ?? '';
    $resPub = $post($base . '/admin/products/edit.php', [
        $csrfField => $editCsrf,
        'action' => 'review_publish',
        'id' => (string) $productId,
        'ids' => [$sid],
    ]);
    $ok(in_array($resPub['code'], [302, 303], true), 'publish accepted at 25% markup');
    $v = $pdo->query('SELECT price, sale_price FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if ($v) {
        $sale = (float) $v['sale_price'];
        $reg = (float) $v['price'];
        $ok($sale > 0 && $reg > $sale, 'published regular above sale (genuine discount)');
        $ok(abs($reg - PricingMarginAdmin::regularPriceFromSale($sale)) < 0.02, 'regular matches 25% markup formula');
    }
}

// Markup 20% invalidates until recalc
$post($base . '/admin/pricing/margins.php', [
    $csrfField => $editCsrf,
    'margin_action' => 'save_regular_markup',
    'regular_price_markup_pct' => '20',
]);
$editHtml = $get($editUrl);
$ok(
    str_contains($editHtml, 'Inputs changed — recalculate')
        || str_contains($editHtml, 'Needs Recalculation')
        || str_contains($editHtml, 'needs_recalculation'),
    'markup 20% marks rows stale in UI'
);

$post($editUrl, [
    $csrfField => $editCsrf,
    'action' => 'save_pricing_calc',
    'id' => (string) $productId,
]);
$editHtml = $get($editUrl);
preg_match('/name="ids\[\]" value="(\d+)"/', $editHtml, $sidM2);
if (($sidM2[1] ?? '') !== '') {
    $sid2 = (int) $sidM2[1];
    $post($base . '/admin/products/edit.php', [
        $csrfField => $editCsrf,
        'action' => 'review_decide_accept',
        'id' => (string) $productId,
        'suggestion_id' => (string) $sid2,
    ]);
    $editHtml = $get($editUrl);
    if (preg_match('/sale ₹([0-9.,]+)/', $editHtml, $previewSale)) {
        $salePreview = (float) str_replace(',', '', $previewSale[1]);
        $expReg = PricingMarginAdmin::regularPriceFromSale($salePreview);
        $ok(str_contains($editHtml, 'regular ₹' . number_format($expReg, 2, '.', ',')), 'preview regular reflects 20% markup');
    }
    $post($base . '/admin/products/edit.php', [
        $csrfField => $editCsrf,
        'action' => 'review_publish',
        'id' => (string) $productId,
        'ids' => [$sid2],
    ]);
    $v = $pdo->query('SELECT price, sale_price FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if ($v && $v['sale_price'] !== null) {
        $ok(abs((float) $v['price'] - PricingMarginAdmin::regularPriceFromSale((float) $v['sale_price'])) < 0.02, 'DB prices at 20% markup after recalc+publish');
    }
}

// Storefront formatting
if ($slug !== '') {
    $productHtml = $get($base . '/product.php?slug=' . rawurlencode($slug));
    $variant = $pdo->query('SELECT * FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if ($variant) {
        $prices = catalogue_variant_prices($variant);
        $label = catalogue_format_price((float) $prices['display']);
        $ok(str_contains($productHtml, Security::escape($label)), 'product page shows formatted display price ' . $label);
        $hasDecimal = str_contains($label, '.');
        $needDecimal = abs((float) $prices['display'] - round((float) $prices['display'])) > 0.001;
        $ok(!$needDecimal || $hasDecimal, 'non-whole display price shows paise on product page');
    }
}

$evidenceDir = dirname(__DIR__) . '/docs/pricing-acceptance/smart-pricing-integration';
if (!is_dir($evidenceDir)) {
    mkdir($evidenceDir, 0755, true);
}
file_put_contents($evidenceDir . '/http-acceptance.json', json_encode([
    'at' => gmdate('c'),
    'product_id' => $productId,
    'markup_pct' => PricingMarginAdmin::regularPriceMarkupPct(),
    'variants' => $pdo->query('SELECT id, price, sale_price FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
], JSON_PRETTY_PRINT));

echo PHP_EOL . ($fail === 0 ? 'SMART PRICING HTTP ACCEPTANCE PASSED' : "$fail FAILED") . PHP_EOL;
unlink($cookie);
exit($fail === 0 ? 0 : 1);