<?php

declare(strict_types=1);

/**
 * Signed cookie round-trip (CLI, uses $_COOKIE injection; no HTTP).
 * php8.3 scripts/test-guest-location-cookie-roundtrip.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$_SESSION = [];
unset($_SESSION[DeliverySessionAddress::SESSION_KEY], $_SESSION['delivery_check_pin']);

$snap = [
    'kind' => 'guest',
    'label' => 'Home',
    'receiver_name' => 'Secret Name',
    'receiver_phone' => '9999999999',
    'house_number' => '99',
    'street' => 'Private Street',
    'area' => 'Test Area',
    'city' => 'Indore',
    'state' => 'Madhya Pradesh',
    'pincode' => '452010',
    'latitude' => 22.7196,
    'longitude' => 75.8577,
    'location_confirmed' => true,
];

GuestLocationRemember::persistFromSnapshot($snap);
if (!isset($_COOKIE[GuestLocationRemember::COOKIE_NAME])) {
    fwrite(STDERR, "FAIL: cookie not set in \$_COOKIE after persist\n");
    exit(1);
}

$raw = $_COOKIE[GuestLocationRemember::COOKIE_NAME];
if (str_contains($raw, 'Secret') || str_contains($raw, 'Private') || str_contains($raw, '9999')) {
    fwrite(STDERR, "FAIL: cookie appears to contain private fields\n");
    exit(1);
}

// Restore runs only under web SAPI; verify via local HTTP like production bootstrap.
$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$guestRaw = $_COOKIE[GuestLocationRemember::COOKIE_NAME] ?? '';
if ($guestRaw === '') {
    fwrite(STDERR, "FAIL: no guest cookie to round-trip\n");
    exit(1);
}
$jar = tempnam(sys_get_temp_dir(), 'at-guest-rt-');
if ($jar === false) {
    fwrite(STDERR, "FAIL: tempnam\n");
    exit(1);
}
$host = parse_url($base, PHP_URL_HOST) ?: '127.0.0.1';
file_put_contents($jar, "# Netscape HTTP Cookie File\n{$host}\tFALSE\t/\tFALSE\t1999999999\t" . GuestLocationRemember::COOKIE_NAME . "\t{$guestRaw}\n");
$ch = curl_init($base . '/');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_COOKIEFILE => $jar,
    CURLOPT_TIMEOUT => 25,
    CURLOPT_USERAGENT => 'GuestLocRoundTrip/1.0',
]);
$body = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
@unlink($jar);
if ($code !== 200 || !is_string($body) || !preg_match('/<span[^>]+data-at-loc-title[^>]*>([^<]+)</', $body, $m)) {
    fwrite(STDERR, "FAIL: HTTP restore did not render header (code={$code}, DB/zones may be unavailable)\n");
    exit(2);
}
$title = html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
if ($title !== 'Test Area') {
    fwrite(STDERR, "FAIL: restored header title mismatch (got {$title})\n");
    exit(1);
}
// Privacy: cookie blob must not contain fields stripped from general payload.
if (str_contains($guestRaw, 'Secret') || str_contains($guestRaw, 'Private') || str_contains($guestRaw, '9999')) {
    fwrite(STDERR, "FAIL: cookie appears to contain private fields\n");
    exit(1);
}

fwrite(STDOUT, "OK cookie round-trip without private fields\n");