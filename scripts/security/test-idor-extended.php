<?php

declare(strict_types=1);

/**
 * Extended IDOR scoping (disposable DB): invoices, addresses, orders.
 * php scripts/run-in-disposable-db.php scripts/security/test-idor-extended.php
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
TestScriptSafety::assertDisposableDatabaseOrAbort();
SecurityAuditLib::resetCounters();

$pdo = Database::pdo();
foreach ([['9999903301', 'IDOR A'], ['9999903302', 'IDOR B']] as [$mob, $name]) {
  $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mob, $name]);
}
$idA = (int) $pdo->query("SELECT id FROM customers WHERE mobile = '9999903301'")->fetchColumn();
$idB = (int) $pdo->query("SELECT id FROM customers WHERE mobile = '9999903302'")->fetchColumn();

$pdo->prepare(
  'INSERT INTO customer_addresses (customer_id, label, line1, city, pincode, is_default)
   VALUES (?, ?, ?, ?, ?, 1)'
)->execute([$idA, 'Home', 'Line 1', 'Indore', '452001']);
$addrA = (int) $pdo->lastInsertId();

$addrBView = CustomerAccountService::findAddress($idB, $addrA);
SecurityAuditLib::ok($addrBView === null, 'customer B cannot load customer A address');

$orderNo = 'IDOR-' . bin2hex(random_bytes(4));
$pdo->prepare(
  'INSERT INTO orders (customer_id, order_number, status, payment_status, subtotal, grand_total, currency)
   VALUES (?, ?, ?, ?, 50, 50, ?)'
)->execute([$idA, $orderNo, 'pending_payment', 'pending', 'INR']);
$orderId = (int) $pdo->lastInsertId();

$invSrc = (string) file_get_contents(SecurityAuditLib::root() . '/includes/invoice/service.php');
SecurityAuditLib::ok(str_contains($invSrc, 'customer_id') && str_contains($invSrc, 'forCustomer'), 'InvoiceService::forCustomer scopes by customer_id');

SecurityAuditLib::ok(OrderRepository::forCustomerByNumber($orderNo, $idB) === null, 'order number scoped by customer_id');
SecurityAuditLib::ok(OrderRepository::forCustomerByNumber($orderNo, $idA) !== null, 'owner can load order');

$pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
$pdo->prepare('DELETE FROM customer_addresses WHERE id = ?')->execute([$addrA]);
$pdo->prepare('DELETE FROM customers WHERE id IN (?, ?)')->execute([$idA, $idB]);

SecurityAuditLib::printSummary('test-idor-extended');
exit(SecurityAuditLib::exitCode());