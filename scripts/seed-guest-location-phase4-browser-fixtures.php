<?php

declare(strict_types=1);

/**
 * Prepare Playwright cookie jars for Phase 4 authenticated browser tests.
 * php8.3 scripts/seed-guest-location-phase4-browser-fixtures.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/guest-location-http.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$outJson = getenv('AT_P4_FIXTURE_OUT') ?: '/tmp/at-phase4-browser-fixtures.json';
$pdo = Database::pdo();
$otp = '482910';
glEnsureFixedTestOtp($otp);
$pin = '452010';
$tag = 'P4BR_' . bin2hex(random_bytes(2));
$mobileWith = '9855' . substr((string) time(), -6);
$mobileWithout = '9856' . substr((string) ((int) time() + 2), -6);

$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobileWith, $tag . ' WithLoc']);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobileWithout, $tag . ' NoLoc']);
$cWith = (int) $pdo->query('SELECT id FROM customers WHERE mobile=' . $pdo->quote($mobileWith))->fetchColumn();
$cWithout = (int) $pdo->query('SELECT id FROM customers WHERE mobile=' . $pdo->quote($mobileWithout))->fetchColumn();

$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, house_number, street, area, city, state, pincode, is_default)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
)->execute([$cWith, 'Home', 'L1', '1', 'St', 'P4 Browser Home Area', 'Indore', 'Madhya Pradesh', $pin]);

$jarWith = '';
$jarWithout = '';
$authWith = glHttpOtpLoginReturning($base, $mobileWith, $otp);
if ($authWith['ok']) {
    $jarWith = $authWith['jar'];
}
$authWithout = glHttpOtpLoginReturning($base, $mobileWithout, $otp);
if ($authWithout['ok']) {
    $jarWithout = $authWithout['jar'];
}

$payload = [
    'base' => $base,
    'tag' => $tag,
    'cookieJarWithLocation' => $jarWith,
    'cookieJarWithoutLocation' => $jarWithout,
    'areaWithLocation' => 'P4 Browser Home Area',
    'otpMobile' => $mobileWith,
    'otpCode' => $otp,
];

file_put_contents($outJson, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "Wrote {$outJson}\n";
echo $authWith['ok'] && $authWithout['ok'] ? "SEED_OK\n" : "SEED_PARTIAL\n";
exit($authWith['ok'] && $authWithout['ok'] ? 0 : 1);