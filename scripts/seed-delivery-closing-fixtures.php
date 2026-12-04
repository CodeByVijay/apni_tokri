<?php

declare(strict_types=1);

/**
 * Isolated fixtures for closing verification (local apni_tokri). Restores zone fees on shutdown.
 *
 * php8.3 scripts/seed-delivery-closing-fixtures.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/guest-location-http.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$out = getenv('AT_CLOSING_FIXTURE_OUT') ?: '/tmp/at-closing-fixtures.json';
$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$otp = '482910';
glEnsureFixedTestOtp($otp);
$pdo = Database::pdo();
$tag = 'CLZ_' . bin2hex(random_bytes(3));
$pdo->exec('DELETE FROM customer_otp_attempts');

$pinA = '452010';
$pinB = '453001';
$probeA = DeliveryService::evaluatePincode($pinA);
$probeB = DeliveryService::evaluatePincode($pinB);
if (empty($probeA['serviceable']) || empty($probeB['serviceable'])) {
    fwrite(STDERR, "Pincodes {$pinA}/{$pinB} must be serviceable\n");
    exit(1);
}

$zoneAId = (int) ($probeA['zone']['id'] ?? 0);
$backup = [];
if ($zoneAId > 0) {
    $backup[$zoneAId] = $pdo->query('SELECT flat_fee, free_above FROM delivery_zones WHERE id = ' . $zoneAId)->fetch(PDO::FETCH_ASSOC);
}

$feeA = 50.0;
$feeB = 85.0;
if ($zoneAId > 0) {
    $pdo->prepare('UPDATE delivery_zones SET flat_fee = ?, free_above = 9999 WHERE id = ?')->execute([$feeA, $zoneAId]);
}

$pdo->prepare(
    'INSERT INTO delivery_zones (name, zone_kind, match_type, match_value, flat_fee, free_above, is_active, sort_order)
     VALUES (?, ?, ?, ?, ?, ?, 1, 999)'
)->execute([$tag . ' West 4530', 'pincode', 'pincode_prefix', '4530', $feeB, 9999]);
$tempZoneBId = (int) $pdo->lastInsertId();
DeliveryConfig::resetCache();
$probeB2 = DeliveryService::evaluatePincode($pinB);
if (empty($probeB2['serviceable']) || abs((float) ($probeB2['zone']['flat_fee'] ?? 0) - $feeB) > 0.01) {
    fwrite(STDERR, "Temporary 4530 zone did not apply to {$pinB}\n");
    exit(1);
}

// Zone cleanup runs from verify-delivery-closing-acceptance.php (fixtures must persist for browser).

$mobile = '9688' . substr((string) time(), -6);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, $tag]);
$cid = (int) $pdo->query('SELECT id FROM customers WHERE mobile=' . $pdo->quote($mobile))->fetchColumn();

function clzAddr(PDO $pdo, int $cid, string $label, string $area, string $pin, int $def): int
{
    $pdo->prepare(
        'INSERT INTO customer_addresses (customer_id, label, line1, house_number, street, area, city, state, pincode, is_default, receiver_name, receiver_phone, location_confirmed_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
    )->execute([$cid, $label, 'Ln 1', '10', 'St', $area, 'Indore', 'Madhya Pradesh', $pin, $def, 'Rcvr', '9876543210']);

    return (int) $pdo->lastInsertId();
}

$homeId = clzAddr($pdo, $cid, 'Home', $tag . ' Central', $pinA, 1);
$westId = clzAddr($pdo, $cid, 'Office', $tag . ' West', $pinB, 0);
CustomerDeliverySelection::recordExplicitSavedSelection($cid, $westId);

$variantRow = $pdo->query(
    "SELECT pv.id, p.slug FROM product_variants pv INNER JOIN products p ON p.id = pv.product_id
     WHERE p.status = 'published' AND pv.is_active = 1 AND pv.stock_qty > 0
     ORDER BY pv.stock_qty DESC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$variantId = (int) ($variantRow['id'] ?? 0);
$productSlug = (string) ($variantRow['slug'] ?? '');
if ($variantId <= 0) {
    fwrite(STDERR, "No in-stock published variant for closing fixtures\n");
    exit(1);
}

$auth = glHttpOtpLoginReturning($base, $mobile, $otp);
if (!$auth['ok']) {
    fwrite(STDERR, "OTP login failed for closing fixtures\n");
    exit(1);
}

$payload = [
    'tag' => $tag,
    'base' => $base,
    'customerId' => $cid,
    'mobile' => $mobile,
    'cookieJar' => $auth['jar'],
    'variantId' => $variantId,
    'productSlug' => $productSlug,
    'pinA' => $pinA,
    'pinB' => $pinB,
    'areaCentral' => $tag . ' Central',
    'areaWest' => $tag . ' West',
    'addrHomeId' => $homeId,
    'addrWestId' => $westId,
    'feeA' => $feeA,
    'feeB' => $feeB,
    'zoneAId' => $zoneAId,
    'zoneBId' => $tempZoneBId,
    'otp' => $otp,
    'zoneBackup' => $backup,
];

file_put_contents($out, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "Wrote {$out}\nSEED_CLOSING_OK\n";