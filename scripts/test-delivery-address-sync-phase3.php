<?php

declare(strict_types=1);

/**
 * Phase 3 address sync — edit/delete/default + fallback (local DB).
 * php8.3 scripts/test-delivery-address-sync-phase3.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
$pass = 0;
$ok = static function (bool $c, string $l) use (&$fail, &$pass): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if ($c) {
        ++$pass;
    } else {
        ++$fail;
    }
};

if (!CustomerDeliverySelection::schemaReady()) {
    fwrite(STDERR, "last_selected schema required\n");
    exit(1);
}

$pdo = Database::pdo();
$zone = '452010';
$tag = 'P3SYNC_' . bin2hex(random_bytes(2));
$mobile = '9822' . substr((string) time(), -6);

function p3Insert(PDO $pdo, int $cid, string $label, string $area, int $def, string $pin): int
{
    $pdo->prepare(
        'INSERT INTO customer_addresses (customer_id, label, line1, house_number, street, area, city, state, pincode, is_default)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$cid, $label, '1, St', '1', 'St', $area, 'Indore', 'Madhya Pradesh', $pin, $def]);

    return (int) $pdo->lastInsertId();
}

$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, $tag]);
$cid = (int) $pdo->query('SELECT id FROM customers WHERE mobile=' . $pdo->quote($mobile))->fetchColumn();
$homeId = p3Insert($pdo, $cid, 'Home', 'Home P3', 1, $zone);
$officeId = p3Insert($pdo, $cid, 'Office', 'Office P3', 0, $zone);

CustomerDeliverySelection::recordExplicitSavedSelection($cid, $officeId);
$_SESSION = [];
CustomerAuth::loginById($cid);
CustomerDeliverySelection::onCustomerAuthenticated($cid);
DeliverySessionAddress::store(
    DeliverySessionAddress::refreshServiceability(
        DeliverySessionAddress::snapshotFromSavedRow(CustomerService::address($officeId, $cid))
    )
);
CustomerDeliverySelection::recordExplicitSavedSelection($cid, $officeId);

$ok(DeliverySessionAddress::selectedAddressId() === $officeId, 'fixture: Office selected in session');

$post = [
    'label_type' => 'Office',
    'label_custom' => '',
    'house_number' => '9',
    'street' => 'Edited Street',
    'area' => 'Office P3 Edited',
    'addr_city' => 'Indore',
    'addr_state' => 'Madhya Pradesh',
    'pincode' => $zone,
    'latitude' => '22.7196',
    'longitude' => '75.8577',
    'location_confirmed' => '1',
    'receiver_name' => 'Test',
    'receiver_phone' => '9876543210',
    'address_confirmed' => '1',
];
$res = CustomerAccountService::updateAddress($cid, $officeId, $post);
$ok(!empty($res['ok']), 'update selected address');
$newOfficeId = (int) ($res['id'] ?? $officeId);
$ok(DeliverySessionAddress::selectedAddressId() === $newOfficeId, 'session refreshed to updated address id');
$cur = DeliverySessionAddress::current();
$ok(($cur['area'] ?? '') === 'Office P3 Edited', 'session snapshot has edited area');
$last = (int) $pdo->query('SELECT last_selected_address_id FROM customers WHERE id=' . $cid)->fetchColumn();
$ok($last === $newOfficeId, 'last_selected remapped after archive-edit');

$unrelatedId = p3Insert($pdo, $cid, 'Other', 'Unrelated P3', 0, $zone);
$resUnrel = CustomerAccountService::updateAddress($cid, $unrelatedId, array_merge($post, ['area' => 'Unrelated Only']));
$ok(!empty($resUnrel['ok']) && DeliverySessionAddress::selectedAddressId() === $newOfficeId, 'edit unrelated leaves selection');

CustomerAccountService::setDefault($cid, $unrelatedId);
$ok(DeliverySessionAddress::selectedAddressId() === $newOfficeId, 'default change does not replace explicit selection');

CustomerDeliverySelection::clearLastSelectedForCustomer($cid);
DeliverySessionAddress::clear();
DeliveryAddressSync::afterDefaultChanged($cid);
$ok(DeliverySessionAddress::selectedAddressId() === $unrelatedId, 'afterDefault hydrates default when session empty');

DeliverySessionAddress::store(
    DeliverySessionAddress::refreshServiceability(
        DeliverySessionAddress::snapshotFromSavedRow(CustomerService::address($newOfficeId, $cid))
    )
);
CustomerDeliverySelection::recordExplicitSavedSelection($cid, $newOfficeId);
CustomerAccountService::deleteAddress($cid, $newOfficeId);
$ok(DeliverySessionAddress::selectedAddressId() !== $newOfficeId, 'delete selected clears stale session ref');
$ok(DeliverySessionAddress::selectedAddressId() === $homeId || DeliverySessionAddress::current() !== null, 'fallback after delete selected');

$lastAfter = $pdo->query('SELECT last_selected_address_id FROM customers WHERE id=' . $cid)->fetchColumn();
$ok($lastAfter === null, 'last_selected cleared on delete (archive)');

CustomerAuth::logout();
$pdo->exec('DELETE FROM customer_addresses WHERE customer_id=' . $cid);
$pdo->exec('DELETE FROM customers WHERE id=' . $cid);

echo PHP_EOL . "P3_SYNC_SUMMARY pass={$pass} fail={$fail}" . PHP_EOL;
exit($fail > 0 ? 1 : 0);