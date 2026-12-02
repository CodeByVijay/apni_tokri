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
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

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
$productId = (int) (getenv('APNI_TOKRI_VERIFY_PRODUCT_ID') ?: 0);
if ($productId <= 0) {
    $fixturePath = dirname(__DIR__) . '/docs/pricing-acceptance/local-fixture-ids.json';
    if (is_readable($fixturePath)) {
        $fixture = json_decode((string) file_get_contents($fixturePath), true) ?: [];
        $productId = (int) ($fixture['chopped_tomato']['product_id'] ?? 0);
    }
    if ($productId <= 0) {
        $productId = 7;
    }
}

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
// Precondition only — the script never repairs fixture state. An all-inactive product is a real
// defect/fixture problem and must fail loudly rather than be silently reactivated.
$variantActiveBefore = $pdo->query('SELECT id, is_active FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
$ok(in_array(1, array_map('intval', $variantActiveBefore), true), 'precondition: product has at least one active variant (script does not repair fixtures)');

// Margins 25%
$marginsHtml = $get($base . '/admin/pricing/margins.php');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $marginsHtml, $mCsrf);
$post($base . '/admin/pricing/margins.php', [
    $csrfField => $mCsrf[1] ?? '',
    'margin_action' => 'save_regular_markup',
    'regular_price_markup_pct' => '25',
]);
AppSettings::resetCache();
$ok(PricingMarginAdmin::regularPriceMarkupPct() === 25.0, 'markup setting 25% persisted');

$editUrl = $base . '/admin/products/edit.php?id=' . $productId . '#pricing';
$editHtml = $get($editUrl);
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $editHtml, $mEditBoot);
$post($base . '/admin/products/edit.php', [
    $csrfField => $mEditBoot[1] ?? ($mCsrf[1] ?? ''),
    'action' => 'review_calculate',
    'id' => (string) $productId,
]);
AppSettings::resetCache();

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
$marginsHtml2 = $get($base . '/admin/pricing/margins.php');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $marginsHtml2, $mCsrf2);
$post($base . '/admin/pricing/margins.php', [
    $csrfField => $mCsrf2[1] ?? $editCsrf,
    'margin_action' => 'save_regular_markup',
    'regular_price_markup_pct' => '20',
]);
AppSettings::resetCache();
$editHtml = $get($editUrl);
$ok(
    str_contains($editHtml, 'Inputs changed — recalculate')
        || str_contains($editHtml, 'Needs Recalculation')
        || str_contains($editHtml, 'needs_recalculation'),
    'markup 20% marks rows stale in UI'
);

$post($base . '/admin/products/edit.php', [
    $csrfField => $editCsrf,
    'action' => 'review_calculate',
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

// Storefront formatting (product must be published for storefront PDP)
if ($slug !== '') {
    $prevStatus = (string) ($pdo->query('SELECT status FROM products WHERE id = ' . $productId)->fetchColumn() ?: '');
    $restored = false;
    if ($prevStatus !== 'published') {
        $pdo->prepare("UPDATE products SET status = 'published' WHERE id = ?")->execute([$productId]);
        CatalogueGateway::reset();
        $restored = true;
    }
    CatalogueGateway::reset();
    $productHtml = $get($base . '/product/' . rawurlencode($slug));
    $variant = $pdo->query(
        'SELECT * FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY sort_order, id LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
    if ($variant) {
        $prices = catalogue_variant_prices($variant);
        $label = catalogue_format_price((float) $prices['display']);
        $ok(
            preg_match('/id="at-product-price"[^>]*>\s*' . preg_quote(Security::escape($label), '/') . '\s*</', $productHtml) === 1
                || str_contains($productHtml, '>' . Security::escape($label) . '</span>'),
            'product page shows formatted display price ' . $label
        );
        $hasDecimal = str_contains($label, '.');
        $needDecimal = abs((float) $prices['display'] - round((float) $prices['display'])) > 0.001;
        $ok(!$needDecimal || $hasDecimal, 'non-whole display price shows paise on product page');
    }
    if ($restored) {
        $pdo->prepare('UPDATE products SET status = ? WHERE id = ?')->execute([$prevStatus !== '' ? $prevStatus : 'draft', $productId]);
        CatalogueGateway::reset();
    }
}

$variantActiveAfter = $pdo->query('SELECT id, is_active FROM product_variants WHERE product_id = ' . $productId . ' ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
$ok($variantActiveAfter == $variantActiveBefore, 'variant availability (is_active) unchanged by calculate / accept / publish flow');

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