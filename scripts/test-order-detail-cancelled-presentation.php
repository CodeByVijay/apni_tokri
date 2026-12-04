<?php

declare(strict_types=1);

/**
 * Customer order-details presentation — cancelled orders suppress active delivery estimates.
 *
 * php scripts/run-in-disposable-db.php scripts/test-order-detail-cancelled-presentation.php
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
$mobile = '9811999' . random_int(100, 999);
$pdo->prepare('DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?))')
    ->execute([$mobile]);
$pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'Status Pres']);
$custId = (int) $pdo->lastInsertId();

$deliveryDate = '2026-12-05';
$insert = static function (string $status, string $payStatus) use ($pdo, $custId, $deliveryDate): array {
    $no = 'VT-PRES-' . bin2hex(random_bytes(3));
    $pdo->prepare(
        'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total,
         payment_status, delivery_date, placed_at)
         VALUES (?, ?, ?, 100, 0, 0, 100, ?, ?, NOW())'
    )->execute([$no, $custId, $status, $payStatus, $deliveryDate]);
    $id = (int) $pdo->lastInsertId();
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
    $stmt->execute([$id]);

    return ['row' => $stmt->fetch(PDO::FETCH_ASSOC), 'number' => $no];
};

$cancelledPending = $insert(OrderStatus::CANCELLED, 'pending');
$confirmedPaid = $insert(OrderStatus::CONFIRMED, 'paid');

$enrich = static function (array $orderRow) use ($custId): array {
    $base = [
        'id' => (string) $orderRow['order_number'],
        'status' => OrderRepository::publicStatus(
            (string) $orderRow['status'],
            (string) $orderRow['payment_status']
        ),
    ];

    return CustomerOrderDetailService::enrich($orderRow, $base, $custId);
};

$cancelView = $enrich($cancelledPending['row']);
$ok(
    ($cancelView['overview']['status_public'] ?? '') === OrderStatus::CANCELLED,
    'cancelled public status'
);
$ok(
    array_key_exists('expected_delivery', $cancelView['overview'] ?? [])
    && $cancelView['overview']['expected_delivery'] === null,
    'cancelled overview expected_delivery suppressed'
);
$ok(
    CustomerOrderDetailService::orderPaymentStatusLabel('pending') === 'Pending',
    'payment label helper unchanged'
);
$cs = $cancelView['current_status'] ?? [];
$ok(($cs['when_label'] ?? null) === null && ($cs['when_value'] ?? null) === null, 'cancelled current_status no scheduled copy');
$ok(
    ($cancelView['delivery']['delivery_date'] ?? '') === $deliveryDate,
    'delivery block still has historical delivery_date'
);

$activeView = $enrich($confirmedPaid['row']);
$ok(
    ($activeView['overview']['expected_delivery'] ?? '') === $deliveryDate,
    'confirmed order keeps expected_delivery'
);

$css = file_get_contents(APNI_TOKRI_ROOT . '/assets/css/apni-tokri.css') ?: '';
$ok(
    !preg_match('/at-order-detail__badges--header\s*\.at-status\s*\{\s*display:\s*none/i', $css),
    'CSS does not hide header order status pill on mobile'
);

echo PHP_EOL . 'test-order-detail-cancelled-presentation pass=' . ($fail === 0 ? 'yes' : 'no') . ' fail=' . $fail . PHP_EOL;
exit($fail === 0 ? 0 : 1);