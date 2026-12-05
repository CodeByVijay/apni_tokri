<?php

declare(strict_types=1);

/**
 * Hybrid zone serviceability — pincode + coordinates must agree (disposable / dev DB).
 *
 * php8.3 scripts/test-delivery-serviceability-hybrid.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$pass = 0;
$fail = 0;
$ok = static function (bool $c, string $l) use (&$pass, &$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if ($c) {
        ++$pass;
    } else {
        ++$fail;
    }
};

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "Schema not ready\n");
    exit(2);
}

$pdo = Database::pdo();
$prevMode = (string) (AppSettings::get('delivery.zone_resolution_mode') ?? 'pincode_legacy');
$store = DeliveryConfig::store();
$storeLat = (float) ($store['latitude'] ?? 0);
$storeLon = (float) ($store['longitude'] ?? 0);

$zoneName = 'TSVC-Hybrid-4520';
$pdo->exec('UPDATE delivery_zones SET is_active = 0');
$pdo->prepare('DELETE FROM delivery_zones WHERE name = ?')->execute([$zoneName]);
$pdo->prepare(
    'INSERT INTO delivery_zones (name, zone_kind, match_type, match_value, min_distance_km, max_distance_km,
     flat_fee, free_above, sort_order, is_active, pincode_required)
     VALUES (?, \'hybrid\', \'pincode_prefix\', \'4520\', 0, 15, 40, 499, 50, 1, 1)'
)->execute([$zoneName]);
DeliveryConfig::resetCache();
AppSettings::set('delivery.zone_resolution_mode', 'distance_hybrid');

$pin = '452011';

$atStore = DeliveryService::evaluatePincode($pin, $storeLat, $storeLon);
$ok(!empty($atStore['serviceable']), 'hybrid: pin + store coordinates serviceable');

$pinOnly = DeliveryService::evaluatePincode($pin);
$ok(empty($pinOnly['serviceable']) && !empty($pinOnly['requires_map_pin']), 'hybrid: pin-only requires map pin');

$covAtStore = DeliveryService::coverageValidationForAddress($pin, $storeLat, $storeLon);
$ok($covAtStore['ok'] === true, 'coverage helper: serviceable at store');

$covPinOnly = DeliveryService::coverageValidationForAddress($pin);
$ok($covPinOnly['ok'] === false && ($covPinOnly['field'] ?? '') === 'location', 'coverage helper: pin-only maps to location field');

$v = AddressInput::validate([
    'label_type' => 'Home',
    'house_number' => '1',
    'street' => 'Test',
    'area' => 'Area',
    'addr_city' => 'Indore',
    'addr_state' => 'MP',
    'pincode' => $pin,
    'receiver_name' => 'Test User',
    'receiver_phone' => '9876543210',
    'address_confirmed' => '1',
    'latitude' => (string) $storeLat,
    'longitude' => (string) $storeLon,
    'location_confirmed' => '1',
]);
$ok($v['errors'] === [], 'AddressInput: structured save passes with pin + store coords');

$v2 = AddressInput::validate([
    'label_type' => 'Home',
    'house_number' => '1',
    'street' => 'Test',
    'area' => 'Area',
    'addr_city' => 'Indore',
    'addr_state' => 'MP',
    'pincode' => $pin,
    'receiver_name' => 'Test User',
    'receiver_phone' => '9876543210',
    'address_confirmed' => '1',
]);
$ok(isset($v2['errors']['location']) && !isset($v2['errors']['pincode']), 'AddressInput: manual pin without coords asks for map location (not false pin rejection)');

$farLat = $storeLat + 0.5;
$far = DeliveryService::evaluatePincode($pin, $farLat, $storeLon);
$ok(empty($far['serviceable']) && empty($far['requires_map_pin']), 'hybrid: far coords outside band rejected as coverage');

$pdo->prepare('DELETE FROM delivery_zones WHERE name = ?')->execute([$zoneName]);
DeliveryConfig::resetCache();
AppSettings::set('delivery.zone_resolution_mode', $prevMode);

echo PHP_EOL . ($fail === 0 ? 'ALL OK' : 'FAILURES: ' . $fail) . PHP_EOL;
exit($fail > 0 ? 1 : 0);