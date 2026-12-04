<?php

declare(strict_types=1);

/**
 * Phase 1 guest location memory — unit checks (no disposable DB required).
 * CLI: php8.3 scripts/test-guest-location-phase1.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

function p1Ok(bool $cond, string $msg): void
{
    fwrite(STDOUT, ($cond ? 'OK' : 'FAIL') . ' ' . $msg . "\n");
    if (!$cond) {
        exit(1);
    }
}

$snap = [
    'kind' => 'guest',
    'label' => 'Home',
    'receiver_name' => 'Vijay',
    'receiver_phone' => '9876543210',
    'house_number' => '42B',
    'street' => 'Secret Lane',
    'area' => 'Vijay Nagar',
    'city' => 'Indore',
    'state' => 'Madhya Pradesh',
    'pincode' => '452010',
    'latitude' => 22.7196,
    'longitude' => 75.8577,
    'location_confirmed' => true,
];

$general = GuestLocationRemember::generalPayloadFromSnapshot($snap);
p1Ok($general !== null, 'general payload built from guest snapshot');
p1Ok($general !== null && !isset($general['house_number']), 'payload omits house_number');
p1Ok($general !== null && !isset($general['receiver_phone']), 'payload omits receiver_phone');
p1Ok($general !== null && ($general['pincode'] ?? '') === '452010', 'payload keeps pincode');
p1Ok($general !== null && ($general['area'] ?? '') === 'Vijay Nagar', 'payload keeps area');

$bad = $snap;
$bad['area'] = '';
$bad['city'] = '';
p1Ok(GuestLocationRemember::generalPayloadFromSnapshot($bad) === null, 'reject snapshot without area/city');

$saved = $snap;
$saved['kind'] = 'saved';
p1Ok(GuestLocationRemember::generalPayloadFromSnapshot($saved) !== null, 'general fields extractable from any snapshot shape');

p1Ok(DeliveryLocationUx::isEligibleShoppingPage() === false, 'eligible page helper is false under CLI SAPI');

p1Ok(GuestLocationRemember::maxAgeSeconds() === 30 * 86400, 'default max age 30 days');

fwrite(STDOUT, "ALL PASS\n");