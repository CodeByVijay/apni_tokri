<?php

declare(strict_types=1);

/**
 * Phase 4 — reconcile must not bump selection_epoch when the snapshot is unchanged.
 * php8.3 scripts/test-delivery-reconcile-stable-phase4.php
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

$pdo = Database::pdo();
$zone = '452010';
$mobile = '9844' . substr((string) time(), -6);
$tag = 'P4RECON_' . bin2hex(random_bytes(2));

$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, $tag]);
$cid = (int) $pdo->query('SELECT id FROM customers WHERE mobile=' . $pdo->quote($mobile))->fetchColumn();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, house_number, street, area, city, state, pincode, is_default)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
)->execute([$cid, 'Home', '1 St', '1', 'St', 'Recon Home', 'Indore', 'Madhya Pradesh', $zone]);
$addrId = (int) $pdo->lastInsertId();

$_SESSION = [];
CustomerAuth::loginById($cid);
$row = CustomerService::address($addrId, $cid);
$snap = DeliverySessionAddress::refreshServiceability(DeliverySessionAddress::snapshotFromSavedRow($row));
DeliverySessionAddress::store($snap);
$epoch0 = DeliverySessionAddress::selectionEpoch();

for ($i = 0; $i < 8; ++$i) {
    DeliveryAddressSync::reconcileActiveSessionForLoggedInCustomer();
}
$epoch1 = DeliverySessionAddress::selectionEpoch();
$ok($epoch0 === $epoch1 && $epoch0 > 0, 'reconcile x8: selection_epoch unchanged when address unchanged');

$pdo->exec('UPDATE customer_addresses SET area = ' . $pdo->quote('Recon Home Updated') . ' WHERE id = ' . $addrId);
DeliveryAddressSync::reconcileActiveSessionForLoggedInCustomer();
$row2 = CustomerService::address($addrId, $cid);
DeliverySessionAddress::store(
    DeliverySessionAddress::refreshServiceability(DeliverySessionAddress::snapshotFromSavedRow($row2))
);
$epoch2 = DeliverySessionAddress::selectionEpoch();
$ok($epoch2 > $epoch1, 'explicit store after DB edit bumps selection_epoch');

$pdo->exec('DELETE FROM customer_addresses WHERE customer_id = ' . $cid);
$pdo->exec('DELETE FROM customers WHERE id = ' . $cid);

echo PHP_EOL . "P4_RECONCILE_SUMMARY pass={$pass} fail={$fail}" . PHP_EOL;
exit($fail > 0 ? 1 : 0);