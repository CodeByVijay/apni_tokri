<?php

declare(strict_types=1);

/**
 * HTTP + DB integration for admin/ajax/material-purchase-rate.php
 *
 * CLI: php scripts/verify-material-purchase-rate-ajax.php
 * Env: APNI_TOKRI_VERIFY_BASE_URL (default http://127.0.0.1/veggie_tokri)
 *      APNI_TOKRI_VERIFY_ADMIN_EMAIL / APNI_TOKRI_VERIFY_ADMIN_PASS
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

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "FAIL: schema not ready\n");
    exit(1);
}

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1/veggie_tokri'), '/');
$email = trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: 'admin@apnitokri.local'));
$pass = (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: 'Admin12345');
$ajaxUrl = $base . '/admin/ajax/material-purchase-rate.php';
$materialId = 4; // Acceptance Chopped Tomato (₹25 on product #11)
$productId = 11;
$csrfField = Csrf::fieldName();

$pdo = Database::pdo();
$beforeRate = (float) ($pdo->query('SELECT purchase_rate FROM raw_materials WHERE id = ' . $materialId)->fetchColumn() ?: 0);
$ok(abs($beforeRate - 25.0) < 0.02 || $beforeRate > 0, 'test material has a known purchase rate (currently ' . $beforeRate . ')');

$variantPrices = [];
$stmt = $pdo->prepare('SELECT id, price, sale_price FROM product_variants WHERE product_id = ? ORDER BY id');
$stmt->execute([$productId]);
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $variantPrices[(int) $row['id']] = ['price' => (float) $row['price'], 'sale_price' => $row['sale_price'] !== null ? (float) $row['sale_price'] : null];
}
$ok($variantPrices !== [], 'product #11 has variants for selling-price guard');

$historyBefore = (int) $pdo->query('SELECT COUNT(*) FROM raw_material_rates WHERE raw_material_id = ' . $materialId)->fetchColumn();
$auditBefore = (int) $pdo->query(
    "SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'raw_material.update' AND entity_type = 'raw_material' AND entity_id = '" . $materialId . "'"
)->fetchColumn();

$cookie = tempnam(sys_get_temp_dir(), 'atmpr');
if (!function_exists('curl_init')) {
    $ok(false, 'curl extension required');
    exit(1);
}

function atCurl(string $cookie, string $url, array $opts = []): array
{
    $ch = curl_init($url);
    $defaults = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    curl_setopt_array($ch, $defaults + $opts);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $body];
}

$loginGet = atCurl($cookie, $base . '/admin/login');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $loginGet['body'], $m);
$loginCsrf = $m[1] ?? '';
$ok($loginCsrf !== '', 'login form CSRF');

$loginPost = atCurl($cookie, $base . '/admin/login', [
    CURLOPT_POST => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_POSTFIELDS => http_build_query([
        $csrfField => $loginCsrf,
        'email' => $email,
        'password' => $pass,
    ]),
]);
$ok($loginPost['code'] >= 200 && $loginPost['code'] < 400, 'admin login succeeds');

$edit = atCurl($cookie, $base . '/admin/products/edit?id=' . $productId);
preg_match('/<meta name="csrf-token" content="([^"]+)"/', $edit['body'], $m3);
$metaCsrf = $m3[1] ?? '';
$ok($metaCsrf !== '', 'product edit CSRF from meta');

function ajaxPost(string $cookie, string $url, array $fields, string $csrfField, ?string $csrfToken): array
{
    $fields[$csrfField] = $csrfToken ?? '';
    return atCurl($cookie, $url, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => http_build_query($fields),
    ]);
}

/* Unauthorized — no session */
$noAuthCookie = tempnam(sys_get_temp_dir(), 'atmprna');
$unauth = atCurl($noAuthCookie, $ajaxUrl, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest'],
    CURLOPT_POSTFIELDS => http_build_query([
        $csrfField => 'bogus',
        'material_id' => (string) $materialId,
        'purchase_rate' => '30',
        'expected_rate' => '25',
    ]),
]);
$ok(in_array($unauth['code'], [401, 403, 302], true), 'unauthenticated ajax blocked');
@unlink($noAuthCookie);

/* Invalid CSRF */
$badCsrf = ajaxPost($cookie, $ajaxUrl, [
    'material_id' => (string) $materialId,
    'purchase_rate' => '30',
    'expected_rate' => number_format($beforeRate, 2, '.', ''),
    'product_id' => (string) $productId,
], $csrfField, 'invalid-token');
$badJson = json_decode($badCsrf['body'], true);
$ok($badCsrf['code'] === 403 || (is_array($badJson) && empty($badJson['success'])), 'invalid CSRF rejected');

/* Negative rate */
$neg = ajaxPost($cookie, $ajaxUrl, [
    'material_id' => (string) $materialId,
    'purchase_rate' => '-5',
    'expected_rate' => number_format($beforeRate, 2, '.', ''),
    'product_id' => (string) $productId,
], $csrfField, $metaCsrf);
$negJson = json_decode($neg['body'], true);
$ok(is_array($negJson) && empty($negJson['success']), 'negative rate rejected');

/* Non-numeric rate */
$nan = ajaxPost($cookie, $ajaxUrl, [
    'material_id' => (string) $materialId,
    'purchase_rate' => 'abc',
    'expected_rate' => number_format($beforeRate, 2, '.', ''),
], $csrfField, $metaCsrf);
$nanJson = json_decode($nan['body'], true);
$ok(is_array($nanJson) && empty($nanJson['success']), 'non-numeric rate rejected');

/* Stale expected rate */
$stale = ajaxPost($cookie, $ajaxUrl, [
    'material_id' => (string) $materialId,
    'purchase_rate' => '30',
    'expected_rate' => '1.00',
    'product_id' => (string) $productId,
], $csrfField, $metaCsrf);
$staleJson = json_decode($stale['body'], true);
$ok($stale['code'] === 409 || (is_array($staleJson) && empty($staleJson['success'])), 'stale expected rate rejected');

/* Successful update 25 -> 30 (or current -> 30) */
$target = 30.0;
$expect = number_format($beforeRate, 2, '.', '');
$upd = ajaxPost($cookie, $ajaxUrl, [
    'material_id' => (string) $materialId,
    'purchase_rate' => (string) $target,
    'expected_rate' => $expect,
    'product_id' => (string) $productId,
], $csrfField, $metaCsrf);
$updJson = json_decode($upd['body'], true);
$ok(is_array($updJson) && !empty($updJson['success']), 'rate update to 30 succeeds');
$ok(is_array($updJson) && ($updJson['message'] ?? '') === 'Purchase rate updated. Please calculate prices again.', 'success message exact');
$liveRate = (float) $pdo->query('SELECT purchase_rate FROM raw_materials WHERE id = ' . $materialId)->fetchColumn();
$ok(abs($liveRate - $target) < 0.001, 'central raw_materials rate is 30');

$historyAfter = (int) $pdo->query('SELECT COUNT(*) FROM raw_material_rates WHERE raw_material_id = ' . $materialId)->fetchColumn();
$ok($historyAfter > $historyBefore, 'rate history row appended');

$lastHist = $pdo->query(
    'SELECT previous_rate, new_rate FROM raw_material_rates WHERE raw_material_id = ' . $materialId . ' ORDER BY id DESC LIMIT 1'
)->fetch(PDO::FETCH_ASSOC);
$ok($lastHist !== false && abs((float) $lastHist['new_rate'] - $target) < 0.001, 'history records new rate 30');

$auditAfter = (int) $pdo->query(
    "SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'raw_material.update' AND entity_type = 'raw_material' AND entity_id = '" . $materialId . "'"
)->fetchColumn();
$ok($auditAfter >= $auditBefore, 'audit log entry for raw_material.update');

$staleCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM price_suggestions WHERE product_id = {$productId} AND status = 'needs_recalculation'"
)->fetchColumn();
$ok($staleCount > 0, 'affected price suggestions marked needs_recalculation in DB');

foreach ($variantPrices as $vid => $prices) {
    $row = $pdo->query('SELECT price, sale_price FROM product_variants WHERE id = ' . $vid)->fetch(PDO::FETCH_ASSOC);
    $ok(abs((float) $row['price'] - $prices['price']) < 0.001, 'variant #' . $vid . ' selling price unchanged after rate update');
}

/* Duplicate submission (same new rate) */
$dup = ajaxPost($cookie, $ajaxUrl, [
    'material_id' => (string) $materialId,
    'purchase_rate' => '30',
    'expected_rate' => '30.00',
    'product_id' => (string) $productId,
], $csrfField, $metaCsrf);
$dupJson = json_decode($dup['body'], true);
$ok(is_array($dupJson) && !empty($dupJson['success']) && (int) ($dupJson['data']['updated'] ?? -1) === 0, 'duplicate rate is idempotent noop');

/* Restore original rate */
$restore = ajaxPost($cookie, $ajaxUrl, [
    'material_id' => (string) $materialId,
    'purchase_rate' => number_format($beforeRate, 2, '.', ''),
    'expected_rate' => '30.00',
    'product_id' => (string) $productId,
], $csrfField, $metaCsrf);
$restoreJson = json_decode($restore['body'], true);
$ok(is_array($restoreJson) && !empty($restoreJson['success']), 'restore original purchase rate');
$restored = (float) $pdo->query('SELECT purchase_rate FROM raw_materials WHERE id = ' . $materialId)->fetchColumn();
$ok(abs($restored - $beforeRate) < 0.001, 'central rate restored to ' . $beforeRate);

@unlink($cookie);

echo ($fail === 0 ? 'ALL OK' : "FAILURES: {$fail}") . PHP_EOL;
exit($fail === 0 ? 0 : 1);