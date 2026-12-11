<?php

declare(strict_types=1);

/**
 * HTTP acceptance: searchable ingredient dropdown assets and admin product edit wiring.
 *
 * CLI: php8.3 scripts/verify-searchable-ingredient-dropdown.php
 * Env: APNI_TOKRI_VERIFY_BASE_URL, APNI_TOKRI_VERIFY_ADMIN_EMAIL, APNI_TOKRI_VERIFY_ADMIN_PASS
 *      APNI_TOKRI_VERIFY_PRODUCT_ID (optional)
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
function sdOk(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}

$root = dirname(__DIR__);
$js = file_get_contents($root . '/assets/js/admin-searchable-select.js') ?: '';
sdOk($js !== '' && str_contains($js, 'at-ss-search'), 'admin-searchable-select.js defines visible search input');
sdOk(str_contains($js, 'No ingredients found'), 'empty state message present');
sdOk(str_contains($js, "position = 'fixed'") || str_contains($js, 'position="fixed"'), 'menu portaled with fixed positioning');

$layout = file_get_contents($root . '/includes/layout/admin.php') ?: '';
sdOk(str_contains($layout, 'admin-searchable-select.js'), 'admin layout loads searchable select script');

foreach (['includes/partials/admin/product-pricing-panel.php', 'includes/partials/admin/product-ingredients-picker.php'] as $rel) {
    $p = file_get_contents($root . '/' . $rel) ?: '';
    sdOk(str_contains($p, 'data-at-searchable-material'), $rel . ' marks material selects searchable');
    sdOk(str_contains($p, 'data-label'), $rel . ' exposes option data-label for search');
}

$adminJs = file_get_contents($root . '/assets/js/admin.js') ?: '';
sdOk(str_contains($adminJs, 'AtSearchableMaterialSelect.mountAll'), 'admin.js mounts searchable selects');
sdOk(str_contains($adminJs, '.at-ss-menu, .at-ss-list'), 'wheel scroll ignores searchable dropdown menus');

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1/veggie_tokri'), '/');
$email = trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: ''));
$pass = (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: '');
$productId = (int) (getenv('APNI_TOKRI_VERIFY_PRODUCT_ID') ?: 0);
if ($productId <= 0) {
    $idsFile = $root . '/docs/pricing-acceptance/local-fixture-ids.json';
    if (is_file($idsFile)) {
        $ids = json_decode((string) file_get_contents($idsFile), true) ?: [];
        $productId = (int) ($ids['chopped_tomato_product_id'] ?? 0);
    }
}
if ($productId <= 0) {
    $productId = 7;
}

if ($email === '' || $pass === '') {
    echo "SKIP: set admin credentials for HTTP checks\n";
    echo ($fail === 0 ? 'SEARCHABLE DROPDOWN STATIC OK' : "FAILURES: $fail") . PHP_EOL;
    exit($fail === 0 ? 0 : 1);
}

if (!function_exists('curl_init')) {
    sdOk(false, 'curl required');
    exit(1);
}

$csrfField = Csrf::fieldName();
$cookie = tempnam(sys_get_temp_dir(), 'atss');
$get = static function (string $url) use ($cookie): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookie, CURLOPT_COOKIEFILE => $cookie, CURLOPT_FOLLOWLOCATION => true]);
    $body = (string) curl_exec($ch);
    curl_close($ch);

    return $body;
};
$post = static function (string $url, array $fields) use ($cookie): void {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    curl_exec($ch);
    curl_close($ch);
};
$loginHtml = $get($base . '/admin/login.php');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $loginHtml, $mLogin);
$post($base . '/admin/login.php', [$csrfField => $mLogin[1] ?? '', 'email' => $email, 'password' => $pass]);
sdOk(true, 'admin login submitted');

$editHtml = $get($base . '/admin/products/edit.php?id=' . $productId);

sdOk(str_contains($editHtml, 'admin-searchable-select.js'), 'product edit page includes searchable select script');
sdOk(str_contains($editHtml, 'data-at-searchable-material'), 'product edit HTML includes searchable material markers');
sdOk(substr_count($editHtml, 'data-at-searchable-material') >= 2, 'multiple searchable selects on product edit (pricing + recipe/attributes)');

$matCount = (int) Database::pdo()->query('SELECT COUNT(*) FROM raw_materials WHERE is_active = 1')->fetchColumn();
sdOk($matCount >= 50, 'raw material dataset large enough for search (' . $matCount . ' active)');

echo ($fail === 0 ? 'SEARCHABLE INGREDIENT DROPDOWN HTTP OK' : "FAILURES: $fail") . PHP_EOL;
exit($fail === 0 ? 0 : 1);