<?php

declare(strict_types=1);

/**
 * HTTP acceptance: product edit validation summary, tab badges, preserved POST values.
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_BASE') ?: 'http://localhost/veggie_tokri'), '/');
$email = trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: 'admin@apnitokri.local'));
$pass = (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: 'Admin12345');

function vuxOk(bool $c, string $m): void
{
    echo ($c ? 'OK' : 'FAIL') . ': ' . $m . PHP_EOL;
    if (!$c) {
        exit(1);
    }
}

function vuxCookieJar(): string
{
    return sys_get_temp_dir() . '/at_vux_' . getmypid() . '.txt';
}

function vuxReq(string $method, string $url, array $opts = []): array
{
    $ch = curl_init($url);
    $jar = vuxCookieJar();
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_TIMEOUT => 60,
    ]);
    if (isset($opts['post'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['post']);
    }
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $body];
}

$pdo = Database::pdo();
if (!$pdo) {
    fwrite(STDERR, "Database unavailable.\n");
    exit(2);
}
$pid = (int) ($pdo->query('SELECT id FROM products ORDER BY id DESC LIMIT 1')->fetchColumn() ?: 0);
vuxOk($pid > 0, 'fixture product id');

$csrfField = Csrf::fieldName();
$loginPage = vuxReq('GET', $base . '/admin/login');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $loginPage['body'], $loginCsrfM);
vuxOk(!empty($loginCsrfM[1]), 'login CSRF');
$login = vuxReq('POST', $base . '/admin/login', [
    'post' => http_build_query([$csrfField => $loginCsrfM[1], 'email' => $email, 'password' => $pass]),
]);
vuxOk($login['code'] === 302, 'admin login');

$editGet = vuxReq('GET', $base . '/admin/products/edit?id=' . $pid);
vuxOk($editGet['code'] === 200, 'product edit loads');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $editGet['body'], $csrfM);
vuxOk(!empty($csrfM[1]), 'CSRF token');
$csrf = $csrfM[1];

preg_match_all('/name="variant_id\[\]"\s+value="([^"]*)"/', $editGet['body'], $vidM);
preg_match_all('/name="variant_name\[\]"/', $editGet['body'], $vnM);
vuxOk(($vidM[1] ?? []) !== [], 'variant ids in form');

$badName = 'UX Validation Rename ' . bin2hex(random_bytes(2));
$fields = [
    'action' => 'save',
    $csrfField => $csrf,
    'id' => (string) $pid,
    'name' => $badName,
    'slug' => '',
    'sku' => 'DUPE-SKU-FOR-UX-TEST',
    'category_id' => '',
    'status' => 'published',
    'product_type' => 'cut',
    'pricing_present' => '1',
];
// Force duplicate SKU against another product
$otherSku = (string) $pdo->query('SELECT sku FROM products WHERE id != ' . $pid . ' AND sku IS NOT NULL AND sku != "" LIMIT 1')->fetchColumn();
if ($otherSku !== '') {
    $fields['sku'] = $otherSku;
}

$n = count($vidM[1]);
$fields['variant_id'] = $vidM[1];
$fields['variant_name'] = array_fill(0, $n, '250 g');
$fields['variant_price'] = array_fill(0, $n, '');
$fields['variant_sale'] = array_fill(0, $n, '');
$fields['variant_stock'] = array_fill(0, $n, '10');

$postBody = http_build_query($fields);
$res = vuxReq('POST', $base . '/admin/products/edit?id=' . $pid, ['post' => $postBody]);
vuxOk($res['code'] === 200, 'failed save re-renders edit page (no redirect)');
vuxOk(str_contains($res['body'], 'at-product-edit-validation'), 'validation summary rendered');
vuxOk(str_contains($res['body'], 'Fix issue'), 'Fix issue action present');
vuxOk(str_contains($res['body'], 'at-tab-error-badge'), 'tab error badge present');
vuxOk(str_contains($res['body'], Security::escape($badName)), 'submitted product name preserved');
vuxOk(str_contains($res['body'], 'data-at-validation-issues'), 'validation issues JSON on form');

@unlink(vuxCookieJar());
echo "PRODUCT EDIT VALIDATION UX OK\n";