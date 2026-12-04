<?php

declare(strict_types=1);

/**
 * Payment eligibility — cancelled / expired storefront orders (disposable DB, simulate gateway).
 *
 * php scripts/run-in-disposable-db.php scripts/test-payment-eligibility-cancelled.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();
TestScriptSafety::assertSafeToMutateSettings();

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

$mobileOwner = '9811000' . random_int(100, 999);
$mobileOther = '9811001' . random_int(100, 999);
$pdo->prepare('DELETE FROM payments WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile IN (?, ?)))')
    ->execute([$mobileOwner, $mobileOther]);
$pdo->prepare('DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile IN (?, ?)))')
    ->execute([$mobileOwner, $mobileOther]);
$pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile IN (?, ?))')->execute([$mobileOwner, $mobileOther]);
$pdo->prepare('DELETE FROM customers WHERE mobile IN (?, ?)')->execute([$mobileOwner, $mobileOther]);

$pdo->prepare('INSERT INTO customers (mobile, name, email, is_active) VALUES (?, ?, ?, 1)')
    ->execute([$mobileOwner, 'Pay Elig Owner', 'pay-elig-owner@example.invalid']);
$ownerId = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO customers (mobile, name, email, is_active) VALUES (?, ?, ?, 1)')
    ->execute([$mobileOther, 'Pay Elig Other', 'pay-elig-other@example.invalid']);
$otherId = (int) $pdo->lastInsertId();

$insertOrder = static function (
    string $suffix,
    string $status,
    string $payStatus,
    ?string $expiresAt
) use ($pdo, $ownerId): array {
    $no = 'AT-PEL-' . $suffix . '-' . bin2hex(random_bytes(2));
    $pdo->prepare(
        'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total,
         payment_status, payment_expires_at, placed_at, created_at)
         VALUES (?, ?, ?, 100, 0, 0, 100, ?, ?, NOW(), NOW())'
    )->execute([$no, $ownerId, $status, $payStatus, $expiresAt]);
    $id = (int) $pdo->lastInsertId();

    return ['id' => $id, 'order_number' => $no];
};

$openExp = (new DateTimeImmutable('+10 minutes'))->format('Y-m-d H:i:s');
$closedExp = (new DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:s');

$active = $insertOrder('ACT', OrderStatus::PENDING_PAYMENT, 'pending', $openExp);
$cancelled = $insertOrder('CAN', OrderStatus::CANCELLED, 'pending', $openExp);
$expired = $insertOrder('EXP', OrderStatus::PENDING_PAYMENT, 'pending', $closedExp);
$failedOpen = $insertOrder('FAIL', OrderStatus::PAYMENT_FAILED, 'failed', $openExp);
$failedClosed = $insertOrder('FFEX', OrderStatus::PAYMENT_FAILED, 'failed', $closedExp);
$paid = $insertOrder('PAID', OrderStatus::CONFIRMED, 'paid', $openExp);

$load = static function (int $orderId) use ($pdo): array {
    $st = $pdo->prepare('SELECT * FROM orders WHERE id = ? LIMIT 1');
    $st->execute([$orderId]);

    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
};

$ok(PaymentService::storefrontPaymentEligibility($load((int) $active['id']))['eligible'], '1 active unpaid eligible');
$ok(!PaymentService::storefrontPaymentEligibility($load((int) $cancelled['id']))['eligible'], '2 auto-cancelled blocked');
$ok(
    PaymentService::storefrontPaymentEligibility($load((int) $cancelled['id']))['code'] === 'cancelled',
    '2b cancelled code'
);
$ok(!PaymentService::storefrontPaymentEligibility($load((int) $expired['id']))['eligible'], '5 expired pending blocked');
$ok(
    PaymentService::storefrontPaymentEligibility($load((int) $expired['id']))['code'] === 'payment_window_closed',
    '5b expired code'
);
$ok(PaymentService::storefrontPaymentEligibility($load((int) $failedOpen['id']))['eligible'], '6 failed within window eligible');
$ok(!PaymentService::storefrontPaymentEligibility($load((int) $failedClosed['id']))['eligible'], '7 failed outside window blocked');
$ok(!PaymentService::storefrontPaymentEligibility($load((int) $paid['id']))['eligible'], '8 paid order not eligible');

$payCountBefore = (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE order_id = ' . (int) $cancelled['id'])->fetchColumn();
$initBlocked = PaymentService::initiateForOrder(
    (int) $cancelled['id'],
    (string) $cancelled['order_number'],
    100.0,
    $mobileOwner
);
$payCountAfter = (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE order_id = ' . (int) $cancelled['id'])->fetchColumn();
$ok(empty($initBlocked['ok']), '11 initiateForOrder cancelled blocked');
$ok($payCountAfter === $payCountBefore, '20 no new payment row for blocked initiate');

$cross = PaymentRepository::orderByNumberForCustomer((string) $active['order_number'], $otherId);
$ok($cross === null, '12 cross-customer lookup rejected');

$initActive = PaymentService::initiateForOrder((int) $active['id'], (string) $active['order_number'], 100.0, $mobileOwner);
$ok(!empty($initActive['ok']), '1b initiate allowed for active order');

$pdo->prepare(
    "INSERT INTO payments (order_id, gateway, amount, currency, status, idempotency_key)
     VALUES (?, 'simulate', 100, 'INR', 'created', ?)"
)->execute([(int) $cancelled['id'], 'pay_' . $cancelled['order_number'] . '_stale']);
$_SESSION['checkout_payment'][(string) $cancelled['order_number']] = [
    'mode' => 'simulate',
    'token' => 'stale',
    'idempotency_key' => 'pay_' . $cancelled['order_number'] . '_stale',
];
$ok(!PaymentService::customerCanRetryStorefrontPayment($load((int) $cancelled['id'])), '9 stale session does not make eligible');

$cancelResult = OrderCancellationService::cancelByCustomer(
    $ownerId,
    (string) $active['order_number'],
    'ordered_by_mistake',
    '',
    'test-cancel-' . bin2hex(random_bytes(4))
);
$ok(!empty($cancelResult['ok']), '4 customer cancel succeeds');
$ok(!PaymentService::storefrontPaymentEligibility($load((int) $active['id']))['eligible'], '4b customer-cancelled blocked');

if (OrderEmailContext::shouldSendPendingPaymentEmail((int) $cancelled['id']) === false) {
    $ok(true, '17 pending payment email suppressed for cancelled');
} else {
    $ok(false, '17 pending payment email suppressed for cancelled');
}

$pdo->prepare(
    "INSERT INTO notification_queue (event_type, channel, recipient, recipient_ref, template_key, payload_json, status, idempotency_key, max_attempts)
     VALUES ('payment.failed', 'email', 'x@example.invalid', 'customer:1', 'payment.failed.email', '{}', 'pending', ?, 3)"
)->execute(['payment.failed:order:' . $cancelled['order_number'] . ':email']);
$failedJobId = (int) $pdo->lastInsertId();
$pdo->prepare("UPDATE notification_queue SET status = 'processing', lease_token = 't1' WHERE id = ?")->execute([$failedJobId]);
$skipped = NotificationQueueService::processJob($failedJobId);
$ok(!empty($skipped['skipped']), '17 queued payment.failed skipped after cancel');

$idem = 'pay_recon_' . $cancelled['order_number'];
$pdo->prepare(
    "INSERT INTO payments (order_id, gateway, amount, currency, status, idempotency_key)
     VALUES (?, 'simulate', 100, 'INR', 'pending', ?)"
)->execute([(int) $cancelled['id'], $idem]);
$recon = PaymentService::completePayment(
    (string) $cancelled['order_number'],
    'simulate',
    'gw_pay_late_' . $cancelled['order_number'],
    'gw_ord_late',
    100.0,
    'INR',
    $idem,
    'evt_late_1'
);
$ok(empty($recon['ok']) && !empty($recon['reconciliation']), '15 late capture routes to reconciliation');
$orderSt = (string) $pdo->query('SELECT status FROM orders WHERE id = ' . (int) $cancelled['id'])->fetchColumn();
$ok($orderSt === OrderStatus::CANCELLED, '15b order stays cancelled');
$exCount = (int) $pdo->query(
    'SELECT COUNT(*) FROM payment_completion_exceptions WHERE order_id = ' . (int) $cancelled['id']
)->fetchColumn();
$reconDup = PaymentService::completePayment(
    (string) $cancelled['order_number'],
    'simulate',
    'gw_pay_late_' . $cancelled['order_number'],
    'gw_ord_late',
    100.0,
    'INR',
    $idem,
    'evt_late_2'
);
$exCount2 = (int) $pdo->query(
    'SELECT COUNT(*) FROM payment_completion_exceptions WHERE order_id = ' . (int) $cancelled['id']
)->fetchColumn();
$ok($exCount >= 1 && $exCount2 === $exCount, '16 duplicate late callback idempotent exceptions');

unset($_SESSION['checkout_payment'][(string) $cancelled['order_number']]);

echo PHP_EOL . ($fail === 0 ? 'All payment eligibility checks passed.' : "{$fail} failure(s).") . PHP_EOL;
exit($fail === 0 ? 0 : 1);