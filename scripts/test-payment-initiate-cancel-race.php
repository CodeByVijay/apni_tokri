<?php

declare(strict_types=1);

/**
 * Cancellation vs initiate race — service-level (disposable DB).
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-payment-initiate-cancel-race.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $m . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$pdo = Database::pdo();
AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();

$mobile = '9811888' . random_int(100, 999);
$pdo->prepare('DELETE FROM payments WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?))')
    ->execute([$mobile]);
$pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'Race']);
$custId = (int) $pdo->lastInsertId();
$no = 'AT-RACE-' . bin2hex(random_bytes(2));
$exp = (new DateTimeImmutable('+10 minutes'))->format('Y-m-d H:i:s');
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, payment_expires_at, placed_at)
     VALUES (?, ?, ?, 100,0,0,100, ?, ?, NOW())'
)->execute([$no, $custId, OrderStatus::PENDING_PAYMENT, 'pending', $exp]);
$orderId = (int) $pdo->lastInsertId();

$before = (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE order_id = ' . $orderId)->fetchColumn();
OrderCancellationService::cancelForPaymentTimeout($orderId);
$afterCancel = (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE order_id = ' . $orderId)->fetchColumn();
$init = PaymentService::initiateForOrder($orderId, $no, 100.0, $mobile);
$afterInit = (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE order_id = ' . $orderId)->fetchColumn();

$ok((string) $pdo->query('SELECT status FROM orders WHERE id = ' . $orderId)->fetchColumn() === OrderStatus::CANCELLED, 'order cancelled before initiate retry');
$ok(empty($init['ok']), 'initiate blocked after cancel');
$ok($afterInit === $afterCancel && $afterCancel === $before, 'no payment row added after cancel');

echo PHP_EOL . ($fail === 0 ? 'Race service checks passed.' : "{$fail} failure(s).") . PHP_EOL;
exit($fail === 0 ? 0 : 1);