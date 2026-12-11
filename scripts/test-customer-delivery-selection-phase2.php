<?php

declare(strict_types=1);

/**
 * Phase 2 — last-selected address, login/logout restoration (local DB).
 * php8.3 scripts/test-customer-delivery-selection-phase2.php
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

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "Schema not ready\n");
    exit(1);
}
$ok(CustomerDeliverySelection::schemaReady(), 'schema: last_selected_address_id column');

$pdo = Database::pdo();
$zone = '452010';
$probe = DeliveryService::evaluatePincode($zone);
$ok(!empty($probe['serviceable']), "fixture pin {$zone} serviceable");

$tag = 'P2DL_' . bin2hex(random_bytes(3));
$mobileA = '9800' . substr((string) time(), -6);
$mobileB = '9811' . substr((string) time(), -6);

function p2Cleanup(PDO $pdo, string $tag): void
{
    foreach ($pdo->query("SELECT id FROM customers WHERE mobile LIKE '980%' OR mobile LIKE '981%'") as $row) {
        $id = (int) $row['id'];
        $pdo->exec('DELETE FROM customer_addresses WHERE customer_id = ' . $id);
        $pdo->exec('DELETE FROM customers WHERE id = ' . $id);
    }
}

p2Cleanup($pdo, $tag);

$pdo->prepare('INSERT INTO customers (mobile, name, email, is_active) VALUES (?, ?, NULL, 1)')->execute([$mobileA, $tag . ' A']);
$pdo->prepare('INSERT INTO customers (mobile, name, email, is_active) VALUES (?, ?, NULL, 1)')->execute([$mobileB, $tag . ' B']);
$cA = (int) $pdo->query("SELECT id FROM customers WHERE mobile=" . $pdo->quote($mobileA))->fetchColumn();
$cB = (int) $pdo->query("SELECT id FROM customers WHERE mobile=" . $pdo->quote($mobileB))->fetchColumn();

function p2InsertAddr(PDO $pdo, int $cid, string $label, string $area, int $isDefault): int
{
    $pdo->prepare(
        'INSERT INTO customer_addresses (customer_id, label, line1, house_number, street, area, city, state, pincode, is_default, receiver_name, receiver_phone)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$cid, $label, '1, Street', '1', 'Street', $area, 'Indore', 'Madhya Pradesh', '452010', $isDefault, 'Test', '9876543210']);

    return (int) $pdo->lastInsertId();
}

$homeId = p2InsertAddr($pdo, $cA, 'Home', 'Home Area P2', 1);
$officeId = p2InsertAddr($pdo, $cA, 'Office', 'Office Area P2', 0);
$ok($homeId > 0 && $officeId > 0, 'fixture: Home default + Office secondary');

CustomerDeliverySelection::recordExplicitSavedSelection($cA, $officeId);
$last = (int) $pdo->query('SELECT last_selected_address_id FROM customers WHERE id = ' . $cA)->fetchColumn();
$ok($last === $officeId, 'last_selected stores Office without changing is_default');
$def = (int) $pdo->query('SELECT is_default FROM customer_addresses WHERE id = ' . $homeId)->fetchColumn();
$ok($def === 1, 'Home remains default after Office selected');

$_SESSION = [];
CustomerAuth::loginById($cA);
CustomerDeliverySelection::onCustomerAuthenticated($cA);
$cur = DeliverySessionAddress::current();
$ok(($cur['kind'] ?? '') === 'saved' && DeliverySessionAddress::selectedAddressId() === $officeId, 'login restores last selected Office not Home default');

$_SESSION = [];
CustomerAuth::loginById($cA);
CustomerDeliverySelection::onCustomerAuthenticated($cA);
$title = $cur !== null ? DeliverySessionAddress::title($cur) : '';
$officeTitle = DeliverySessionAddress::title(DeliverySessionAddress::snapshotFromSavedRow(CustomerService::address($officeId, $cA)));
$ok(DeliverySessionAddress::title(DeliverySessionAddress::current() ?? []) === $officeTitle, 'session title matches Office area');

$pdo->exec('UPDATE customer_addresses SET archived_at = NOW() WHERE id = ' . $officeId);
$_SESSION = [];
DeliverySessionAddress::clear();
CustomerAuth::loginById($cA);
CustomerDeliverySelection::onCustomerAuthenticated($cA);
$cur = DeliverySessionAddress::current();
$ok(DeliverySessionAddress::selectedAddressId() === $homeId, 'deleted last-selected falls back to default Home');

$pdo->prepare('UPDATE customers SET last_selected_address_id = ? WHERE id = ?')->execute([$officeId, $cA]);
$_SESSION = [];
DeliverySessionAddress::clear();
CustomerAuth::loginById($cA);
CustomerDeliverySelection::onCustomerAuthenticated($cA);
$ok(DeliverySessionAddress::selectedAddressId() === $homeId, 'invalid last-selected id cleared and default used');

$bOnly = p2InsertAddr($pdo, $cB, 'Work', 'Customer B Area', 1);
CustomerDeliverySelection::recordExplicitSavedSelection($cB, $bOnly);
$_SESSION = [];
CustomerAuth::loginById($cA);
DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability([
    'kind' => 'saved',
    'source_address_id' => $homeId,
    'source_address_ref' => (string) $homeId,
    'label' => 'Home',
    'area' => 'Home Area P2',
    'city' => 'Indore',
    'state' => 'Madhya Pradesh',
    'pincode' => $zone,
    'address_type' => 'Home',
]));
CustomerAuth::logout();
CustomerAuth::loginById($cB);
CustomerDeliverySelection::onCustomerAuthenticated($cB);
$ok(DeliverySessionAddress::selectedAddressId() === $bOnly, 'different account login restores only B last selected');

$guestGeneral = [
    'kind' => 'guest',
    'area' => 'Cookie General P2',
    'city' => 'Indore',
    'state' => 'Madhya Pradesh',
    'pincode' => $zone,
    'latitude' => 22.7196,
    'longitude' => 75.8577,
    'location_confirmed' => true,
];
$_SESSION = [];
DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability($guestGeneral));
$before = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=' . $cA)->fetchColumn();
CustomerAuth::loginById($cA);
CustomerDeliverySelection::onCustomerAuthenticated($cA);
$after = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=' . $cA)->fetchColumn();
$ok($before === $after, 'incomplete/general guest cookie location does not insert address on login');
$ok(DeliverySessionAddress::selectedAddressId() === $homeId, 'account priority over guest general on login');

$_SESSION = [];
CustomerAuth::loginById($cA);
CustomerDeliverySelection::onCustomerAuthenticated($cA);
$ok(DeliverySessionAddress::current() !== null, 'pre-logout: delivery session present');
CustomerService::logout();
$ok(!isset($_SESSION[DeliverySessionAddress::SESSION_KEY]), 'logout clears delivery session snapshot');
$raw = $_COOKIE[GuestLocationRemember::COOKIE_NAME] ?? '';
$ok($raw !== '' && !str_contains($raw, 'Street') && !str_contains($raw, '9876543210'), 'logout retains coarse guest cookie only');

CustomerAuth::logout();
p2Cleanup($pdo, $tag);

echo PHP_EOL . "P2_UNIT_SUMMARY pass={$pass} fail={$fail}" . PHP_EOL;
exit($fail > 0 ? 1 : 0);