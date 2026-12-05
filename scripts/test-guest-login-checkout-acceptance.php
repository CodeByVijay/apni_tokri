<?php

declare(strict_types=1);

/**
 * Acceptance — guest complete address survives OTP login and checkout resolution.
 * CLI: php scripts/run-in-disposable-db.php scripts/test-guest-login-checkout-acceptance.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$pdo = Database::pdo();
$zone = '452010';
$probe = DeliveryService::evaluatePincode($zone);
$ok(!empty($probe['serviceable']), "fixture pin {$zone} serviceable");

$guestPayload = [
    'address_type' => 'Home',
    'house_number' => '99',
    'street' => 'Acceptance Lane',
    'area' => 'Checkout Sync Area',
    'city' => 'Indore',
    'state' => 'Madhya Pradesh',
    'pincode' => $zone,
    'latitude' => '22.7197',
    'longitude' => '75.8577',
    'location_confirmed' => '1',
];

function accSelectGuest(array $input): void
{
    $v = DeliverySessionAddress::validate($input);
    if ($v['errors'] !== []) {
        throw new RuntimeException('invalid guest fixture');
    }
    DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability($v['clean']));
}

function accSimulateCheckoutSelectedId(int $customerId): ?string
{
    $addresses = CustomerAccountService::listAddresses($customerId);
    $validIds = array_map(static fn (array $a): string => (string) $a['id'], $addresses);
    $selectedAddressId = '';
    $sessionSelectedId = DeliverySessionAddress::selectedAddressRef();
    if ($sessionSelectedId !== null && in_array((string) $sessionSelectedId, $validIds, true)) {
        $selectedAddressId = (string) $sessionSelectedId;
    } elseif ($addresses !== []) {
        $selectedAddressId = (string) ($addresses[0]['id'] ?? '');
    }

    return $selectedAddressId !== '' ? $selectedAddressId : null;
}

// --- Scenario 1: new customer registration with guest address ---
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute(['9600123401']);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['9600123401', 'Acc New']);
$newId = (int) $pdo->query("SELECT id FROM customers WHERE mobile='9600123401'")->fetchColumn();
$_SESSION = [];
accSelectGuest($guestPayload);
CustomerAuth::loginById($newId);
CustomerDeliverySelection::onCustomerAuthenticated($newId);
DeliveryAddressSync::reconcileActiveSessionForLoggedInCustomer();
$ok(DeliverySessionAddress::selectedAddressId() !== null, 'S1: session has saved id after new-customer login');
$ok(count(CustomerAccountService::listAddresses($newId)) === 1, 'S1: one saved address created');
$ok(accSimulateCheckoutSelectedId($newId) === (string) DeliverySessionAddress::selectedAddressId(), 'S1: checkout would select migrated address');
$ref = new ReflectionMethod(CartService::class, 'resolveCheckoutAddress');
$ref->setAccessible(true);
$resolved = $ref->invoke(null, null);
$ok($resolved !== null && ($resolved['area'] ?? '') === 'Checkout Sync Area', 'S1: cart quote uses migrated address');

// --- Scenario 2: returning customer — guest explicit beats default ---
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute(['9600123402']);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['9600123402', 'Acc Returning']);
$retId = (int) $pdo->query("SELECT id FROM customers WHERE mobile='9600123402'")->fetchColumn();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, house_number, street, area, city, state, pincode, is_default, receiver_name, receiver_phone)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
)->execute([$retId, 'Home', '1 Old', '1', 'Old St', 'Other Default Area', 'Indore', 'Madhya Pradesh', $zone, 'Acc Returning', '9600123402']);
$_SESSION = [];
accSelectGuest($guestPayload);
CustomerAuth::loginById($retId);
CustomerDeliverySelection::onCustomerAuthenticated($retId);
$hdrArea = (string) (DeliverySessionAddress::current()['area'] ?? '');
$ok($hdrArea === 'Checkout Sync Area', 'S2: header/session keeps guest area not account default');
$sel = DeliverySessionAddress::selectedAddressId();
$row = $sel ? CustomerService::address($sel, $retId) : null;
$ok($row !== null && ($row['area'] ?? '') === 'Checkout Sync Area', 'S2: selected saved row matches guest');
$ok(accSimulateCheckoutSelectedId($retId) === (string) $sel, 'S2: checkout selected id matches header session');

// --- Scenario 3: general-only guest loses to account default (fresh account) ---
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute(['9600123403']);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['9600123403', 'Acc General']);
$genId = (int) $pdo->query("SELECT id FROM customers WHERE mobile='9600123403'")->fetchColumn();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, house_number, street, area, city, state, pincode, is_default, receiver_name, receiver_phone)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
)->execute([$genId, 'Home', '1 Old', '1', 'Old St', 'Other Default Area', 'Indore', 'Madhya Pradesh', $zone, 'Acc General', '9600123403']);
$_SESSION = [];
DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability([
    'kind' => 'guest',
    'area' => 'Coarse Only',
    'city' => 'Indore',
    'state' => 'Madhya Pradesh',
    'pincode' => $zone,
    'latitude' => 22.71,
    'longitude' => 75.85,
    'location_confirmed' => true,
]));
$beforeCount = (int) $pdo->query("SELECT COUNT(*) FROM customer_addresses WHERE customer_id={$genId}")->fetchColumn();
CustomerAuth::loginById($genId);
CustomerDeliverySelection::onCustomerAuthenticated($genId);
$afterCount = (int) $pdo->query("SELECT COUNT(*) FROM customer_addresses WHERE customer_id={$genId}")->fetchColumn();
$ok($beforeCount === $afterCount, 'S3: general guest does not insert address on login');
$ok((DeliverySessionAddress::current()['area'] ?? '') === 'Other Default Area', 'S3: account default wins over general guest pin');

// --- Scenario 4: repeated onCustomerAuthenticated does not duplicate ---
$_SESSION = [];
accSelectGuest($guestPayload);
CustomerDeliverySelection::onCustomerAuthenticated($retId);
$c4 = (int) $pdo->query("SELECT COUNT(*) FROM customer_addresses WHERE customer_id={$retId} AND area='Checkout Sync Area'")->fetchColumn();
CustomerDeliverySelection::onCustomerAuthenticated($retId);
$c4b = (int) $pdo->query("SELECT COUNT(*) FROM customer_addresses WHERE customer_id={$retId} AND area='Checkout Sync Area'")->fetchColumn();
$ok($c4 === 1 && $c4b === 1, 'S4: repeated auth does not duplicate equivalent address');

$pdo->exec("DELETE FROM customer_addresses WHERE customer_id IN ({$newId},{$retId},{$genId})");
$pdo->exec("DELETE FROM customers WHERE id IN ({$newId},{$retId},{$genId})");

echo ($fail === 0 ? 'ALL OK' : "FAILURES: {$fail}") . PHP_EOL;
exit($fail === 0 ? 0 : 1);