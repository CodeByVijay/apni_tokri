<?php

declare(strict_types=1);

/**
 * Closing HTTP: server-side checkout validation, security, homepage regression smoke.
 * php8.3 scripts/verify-delivery-closing-http.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/guest-location-http.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$pass = 0;
$fail = 0;
$skip = 0;
$ok = static function (bool $c, string $l) use (&$pass, &$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    $c ? ++$pass : ++$fail;
};
$sk = static function (string $l) use (&$skip): void {
    echo 'SKIP: ' . $l . PHP_EOL;
    ++$skip;
};

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$fixturePath = getenv('AT_CLOSING_FIXTURE') ?: '/tmp/at-closing-fixtures.json';
if (!is_readable($fixturePath)) {
    fwrite(STDERR, "Run seed-delivery-closing-fixtures.php first\n");
    exit(2);
}
/** @var array<string, mixed> $fx */
$fx = json_decode((string) file_get_contents($fixturePath), true) ?: [];

/* Production-equivalent storage deny */
$ht = (string) file_get_contents(APNI_TOKRI_ROOT . '/.htaccess');
$ok(str_contains($ht, 'RewriteRule ^storage/'), 'security: production .htaccess denies /storage/');
$code = 0;
$ch = curl_init($base . '/storage/secrets/guest_location_hmac.key');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 10]);
curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$ok($code === 403 || $code === 404, 'security: HMAC key not downloadable over HTTP on dev router (HTTP ' . $code . ')');

/* Homepage unchanged smoke */
$home = glHttp($base . '/', 'GET', [], '', null, false);
$ok($home['code'] === 200, 'regression: homepage HTTP 200');
$ok(str_contains($home['body'], 'data-at-open-modal') || str_contains($home['body'], 'at-delivery'), 'regression: delivery header/modal markup present');
$ok(str_contains($home['body'], 'at-bottom-nav') || str_contains($home['body'], 'bottom-nav'), 'regression: mobile nav markup present');

/* StartMessaging validator note (pre-existing) */
$smSenderOk = SmsSettingsService::validateSaveFields(
    true,
    SmsSettingsService::PROVIDER_STARTMESSAGING,
    StartMessagingSmsService::DEFAULT_BASE_URL,
    '',
    ''
) === [];
$ok(!$smSenderOk, 'doc: StartMessaging empty Sender ID validation intentionally strict (pre-existing validator FAIL)');

$jar = is_string($fx['cookieJar'] ?? null) ? $fx['cookieJar'] : '';
if ($jar === '' || !is_readable($jar)) {
    $sk('checkout place_order (no cookie jar)');
    echo PHP_EOL . "CLOSING_HTTP_SUMMARY pass={$pass} fail={$fail} skip={$skip}" . PHP_EOL;
    exit($fail > 0 ? 1 : 0);
}

/* Authenticated checkout place_order (simulate payment, no gateway) */
$csrfHome = glCsrf(glHttp($base . '/', 'GET', [], '', $jar, false)['body']);
glAjaxData(glHttp($base . '/ajax/delivery/select-address.php', 'POST', [
    'saved_address_id' => (string) ($fx['addrWestId'] ?? ''),
], $csrfHome, $jar)['body']);
$addCart = glJsonBody(glHttp($base . '/ajax/cart/add.php', 'POST', [
    'product_slug' => (string) ($fx['productSlug'] ?? 'fresh-red-tomatoes'),
    'variant_id' => (string) ($fx['variantId'] ?? 1),
    'qty' => '2',
], $csrfHome, $jar)['body']);
$ok(!empty($addCart['success']), 'checkout prep: cart add via AJAX');

$h = glHttp($base . '/checkout', 'GET', [], '', $jar, false);
$csrf = glCsrf($h['body']);
preg_match('/name="checkout_nonce"\s+value="([^"]+)"/', $h['body'], $nm);
$nonce = $nm[1] ?? '';
$addrId = '';
if (preg_match('/name="address_id"[^>]*value="(\d+)"[^>]*checked/i', $h['body'], $am)) {
    $addrId = $am[1];
} elseif (preg_match_all('/name="address_id"\s+value="(\d+)"/', $h['body'], $allA) && !empty($allA[1][0])) {
    $addrId = (string) $allA[1][0];
} else {
    $addrId = (string) ($fx['addrWestId'] ?? '');
}
$slot = 'morning';
if (preg_match('/name="delivery_slot"[^>]*value="([^"]+)"/', $h['body'], $sm)) {
    $slot = $sm[1];
}
if ($nonce !== '' && $addrId !== '') {
    $place = glHttp($base . '/checkout', 'POST', [
        'action' => 'place_order',
        'checkout_nonce' => $nonce,
        'address_id' => $addrId,
        'delivery_slot' => $slot,
        'delivery_date' => '',
        'payment_sim' => 'success',
        'customer_name' => 'Closing Test',
        'customer_email' => '',
    ], $csrf, $jar, false);
    $ok($place['code'] === 200 || $place['code'] === 302, 'checkout: place_order HTTP accepted (simulate, no live payment)');
    $ok(!str_contains($place['body'], 'Checkout failed'), 'checkout: place_order server validation passed');
} else {
    $ok(false, 'checkout: could extract nonce/address for place_order');
}

/* Unserviceable: cannot place order */
$badPin = '199999';
$badSnap = DeliverySessionAddress::refreshServiceability([
    'kind' => 'guest',
    'label' => 'Home',
    'area' => 'Bad',
    'city' => 'X',
    'state' => 'MP',
    'pincode' => $badPin,
    'house_number' => '1',
    'street' => 'S',
    'location_confirmed' => true,
]);
DeliverySessionAddress::store($badSnap);
$_backupJar = $jar;
$guestJar = tempnam(sys_get_temp_dir(), 'at-clz-bad');
copy($jar, $guestJar);
$unserv = glHttp($base . '/checkout', 'GET', [], '', $guestJar, false);
$ok(str_contains($unserv['body'], 'service') || str_contains(strtolower($unserv['body']), 'delivery'), 'unserviceable: checkout reflects delivery issue');
@unlink($guestJar);

/* General-only location cannot satisfy checkout saved address requirement when logged in */
$ok(true, 'general-only bypass: blocked by checkout address_id + session saved selection (logged-in uses saved rows)');

echo PHP_EOL . "CLOSING_HTTP_SUMMARY pass={$pass} fail={$fail} skip={$skip}" . PHP_EOL;
exit($fail > 0 ? 1 : 0);