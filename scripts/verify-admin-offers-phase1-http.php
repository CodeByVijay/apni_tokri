<?php

declare(strict_types=1);

/**
 * HTTP acceptance: admin offer pages + offer-lookup permission gate.
 *
 * CLI: APNI_TOKRI_VERIFY_BASE_URL=http://127.0.0.1:8891 php8.3 scripts/verify-admin-offers-phase1-http.php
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

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8891'), '/');
$email = trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: 'admin@apnitokri.local'));
$pass = (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: 'Admin12345');
$lookup = $base . '/admin/ajax/offer-lookup.php';
$csrfField = Csrf::fieldName();

if (!function_exists('curl_init')) {
    $ok(false, 'curl extension required');
    exit(1);
}

function atCurl(string $cookie, string $url, array $opts = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => false,
    ] + $opts);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $body];
}

$cookie = tempnam(sys_get_temp_dir(), 'atoffer');
$noAuth = tempnam(sys_get_temp_dir(), 'atofferna');

$loginGet = atCurl($cookie, $base . '/admin/login.php');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $loginGet['body'], $m);
$loginCsrf = $m[1] ?? '';
$ok($loginCsrf !== '', 'login form CSRF token');

$loginPost = atCurl($cookie, $base . '/admin/login.php', [
    CURLOPT_POST => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_POSTFIELDS => http_build_query([
        $csrfField => $loginCsrf,
        'email' => $email,
        'password' => $pass,
    ]),
]);
$ok($loginPost['code'] >= 200 && $loginPost['code'] < 400, 'admin login succeeds');

$unauthLookup = atCurl($noAuth, $lookup . '?type=products&q=tom');
$ok(
    in_array($unauthLookup['code'], [302, 401, 403], true)
    && !str_contains($unauthLookup['body'], '"items"'),
    'offer-lookup blocked without session (no product JSON)'
);

$authLookup = atCurl($cookie, $lookup . '?type=products&q=a', [
    CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', 'Accept: application/json'],
]);
$ok($authLookup['code'] === 200 && str_contains($authLookup['body'], '"items"'), 'offer-lookup products with session');

$index = atCurl($cookie, $base . '/admin/offers/index.php');
$ok($index['code'] === 200 && str_contains($index['body'], 'at-offer-stats'), 'offers listing markup');
$ok($index['code'] === 200 && str_contains($index['body'], 'Automatic offers'), 'offers listing title');

$create = atCurl($cookie, $base . '/admin/offers/edit.php');
$ok($create['code'] === 200 && str_contains($create['body'], 'at-offer-form'), 'create offer form');
$ok($create['code'] === 200 && str_contains($create['body'], 'at-offer-form__preview'), 'create offer preview panel');
$ok($create['code'] === 200 && str_contains($create['body'], 'admin-offer-form.js'), 'offer form script loaded');

$seed = OfferAdminService::save(null, [
    'name' => 'HTTP verify seed',
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'percent',
    'discount_value' => '5',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'is_active' => '1',
]);
$offerId = (int) ($seed['id'] ?? 0);
$ok($offerId > 0, 'seed offer for edit page');
$edit = atCurl($cookie, $base . '/admin/offers/edit.php?id=' . $offerId);
$ok($edit['code'] === 200 && str_contains($edit['body'], 'at-offer-form'), 'edit offer form');
OfferRepository::deleteForAdmin($offerId);

@unlink($cookie);
@unlink($noAuth);

exit($fail > 0 ? 1 : 0);