<?php

declare(strict_types=1);

/**
 * Browser-level regression: product Cost & pricing Quick Setup must not fatal on submit.
 * Exercises the real admin HTTP stack (login → POST save_pricing_calc).
 *
 * CLI: php scripts/verify-admin-product-pricing-quick-setup.php
 * Env: APNI_TOKRI_VERIFY_BASE_URL (default http://127.0.0.1/veggie_tokri)
 *      APNI_TOKRI_VERIFY_ADMIN_EMAIL / APNI_TOKRI_VERIFY_ADMIN_PASS (optional; skips HTTP if unset)
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
function vpOk(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}

$editPhp = file_get_contents(dirname(__DIR__) . '/admin/products/edit.php') ?: '';
vpOk(!preg_match('/ProductCosting::ingredients\s*\(/', $editPhp), 'edit.php does not call missing ProductCosting::ingredients()');
vpOk(str_contains($editPhp, 'save_pricing_calc'), 'edit.php handles save_pricing_calc action');
vpOk(str_contains($editPhp, 'ProductPricingAdmin::'), 'edit.php uses ProductPricingAdmin pipeline');
vpOk(is_file(dirname(__DIR__) . '/includes/pricing/product_pricing_admin.php'), 'ProductPricingAdmin class file exists');

$panel = file_get_contents(dirname(__DIR__) . '/includes/partials/admin/product-pricing-panel.php') ?: '';
vpOk(str_contains($panel, 'Save &amp; calculate prices'), 'pricing panel exposes Save & calculate button');
vpOk(str_contains($panel, 'data-at-pricing-advanced'), 'pricing panel has advanced section toggle');

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1/veggie_tokri'), '/');
$email = trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: ''));
$pass = (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: '');

if ($email === '' || $pass === '') {
    echo "SKIP: set APNI_TOKRI_VERIFY_ADMIN_EMAIL and APNI_TOKRI_VERIFY_ADMIN_PASS for HTTP browser regression\n";
    echo ($fail === 0 ? 'STATIC OK' : "STATIC FAILURES: $fail") . PHP_EOL;
    exit($fail === 0 ? 0 : 1);
}

if (!function_exists('curl_init')) {
    vpOk(false, 'curl extension required for HTTP regression');
    exit(1);
}

$cookie = tempnam(sys_get_temp_dir(), 'atvp');
$ch = curl_init($base . '/admin/login.php');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_COOKIEJAR => $cookie,
    CURLOPT_COOKIEFILE => $cookie,
    CURLOPT_FOLLOWLOCATION => true,
]);
$loginHtml = (string) curl_exec($ch);
curl_close($ch);

vpOk($loginHtml !== '' && !str_contains($loginHtml, 'Something went wrong'), 'admin login page loads');

if (!preg_match('/name="([^"]+)"\s+value="([^"]+)"/', $loginHtml, $csrfLogin) && !preg_match('/name="' . preg_quote(Csrf::fieldName(), '/') . '"[^>]*value="([^"]+)"/', $loginHtml, $csrfLogin2)) {
    // Csrf::field on login
}
$csrfField = Csrf::fieldName();
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $loginHtml, $mCsrf);
$csrfToken = $mCsrf[1] ?? '';
vpOk($csrfToken !== '', 'CSRF token on login form');

$ch = curl_init($base . '/admin/login.php');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query([
        $csrfField => $csrfToken,
        'email' => $email,
        'password' => $pass,
    ]),
    CURLOPT_COOKIEJAR => $cookie,
    CURLOPT_COOKIEFILE => $cookie,
    CURLOPT_FOLLOWLOCATION => true,
]);
curl_exec($ch);
$loginCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
vpOk($loginCode >= 200 && $loginCode < 400, 'admin login HTTP ' . $loginCode);

$pdo = Database::pdo();
$productId = (int) ($pdo->query(
    "SELECT p.id FROM products p
     INNER JOIN product_variants v ON v.product_id = p.id
     WHERE p.name LIKE '%Tomato%' OR p.slug LIKE '%tomato%'
     GROUP BY p.id HAVING COUNT(v.id) >= 2
     ORDER BY p.id LIMIT 1"
)->fetchColumn() ?: 0);
if ($productId <= 0) {
    $productId = (int) ($pdo->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
}
vpOk($productId > 0, 'test product id for HTTP save');
if ($productId <= 0) {
    @unlink($cookie);
    exit($fail === 0 ? 0 : 1);
}

$variants = $pdo->query('SELECT id, name FROM product_variants WHERE product_id = ' . $productId)->fetchAll(PDO::FETCH_ASSOC);
$tomatoId = (int) ($pdo->query("SELECT id FROM raw_materials WHERE name LIKE '%Tomato%' AND is_active = 1 LIMIT 1")->fetchColumn() ?: 0);
if ($tomatoId <= 0) {
    $tomatoId = (int) ($pdo->query('SELECT id FROM raw_materials WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
}

$ch = curl_init($base . '/admin/products/edit.php?id=' . $productId);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_COOKIEJAR => $cookie,
    CURLOPT_COOKIEFILE => $cookie,
    CURLOPT_FOLLOWLOCATION => true,
]);
$editHtml = (string) curl_exec($ch);
curl_close($ch);
vpOk($editHtml !== '' && !str_contains($editHtml, 'Something went wrong'), 'product edit page loads without fatal error');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $editHtml, $mEditCsrf);
$editCsrf = $mEditCsrf[1] ?? '';
vpOk($editCsrf !== '', 'CSRF on product edit form');

$post = [
    'action' => 'save_pricing_calc',
    'pricing_save_mode' => 'save_pricing_calc',
    'id' => (string) $productId,
    $csrfField => $editCsrf,
    'pricing_present' => '1',
    'simple_mode' => '1',
    'simple_material' => (string) $tomatoId,
    'simple_wastage' => '15',
];
foreach ($variants as $v) {
    $vid = (int) $v['id'];
    $guess = ProductPricingAdmin::guessPackFromVariantName((string) $v['name']);
    $post['vcost[' . $vid . '][qty]'] = $guess['qty'] ?? '250';
    $post['vcost[' . $vid . '][qty_unit]'] = $guess['unit'] ?? 'g';
    $post['vcost[' . $vid . '][recipe_multiplier]'] = '1';
    $post['vcost[' . $vid . '][packaging_charge]'] = '10';
    $post['vcost[' . $vid . '][prep_charge]'] = '5';
}

$ch = curl_init($base . '/admin/products/edit.php?id=' . $productId);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query($post),
    CURLOPT_COOKIEJAR => $cookie,
    CURLOPT_COOKIEFILE => $cookie,
    CURLOPT_FOLLOWLOCATION => false,
]);
$saveBody = (string) curl_exec($ch);
$saveCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

vpOk($saveCode === 302 || ($saveCode === 200 && !str_contains($saveBody, 'Something went wrong')), 'Quick Setup POST does not return generic 500 (HTTP ' . $saveCode . ')');
vpOk(!str_contains($saveBody, 'Call to undefined method'), 'response does not expose PHP fatal text');

if ($saveCode === 302) {
    $ch = curl_init($base . '/admin/products/edit.php?id=' . $productId);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    curl_exec($ch);
    curl_close($ch);
}
$sugCount = (int) $pdo->query(
    'SELECT COUNT(*) FROM price_suggestions WHERE product_id = ' . (int) $productId
        . " AND status IN ('pending','accepted','custom','needs_configuration')"
)->fetchColumn();
vpOk($sugCount >= min(1, count($variants)), 'save_pricing_calc persisted price suggestion rows (' . $sugCount . ')');

@unlink($cookie);

echo ($fail === 0 ? 'ALL OK' : "FAILURES: $fail") . PHP_EOL;
exit($fail === 0 ? 0 : 1);