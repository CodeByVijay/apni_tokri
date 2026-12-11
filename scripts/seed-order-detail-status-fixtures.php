<?php

declare(strict_types=1);

/**
 * Order-details status presentation fixtures (local / disposable-friendly).
 *
 * php8.3 scripts/seed-order-detail-status-fixtures.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/guest-location-http.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
if (!Install::isSchemaReady()) {
    fwrite(STDERR, "FAIL: schema not ready\n");
    exit(1);
}

$out = getenv('AT_ORDER_STATUS_FIXTURE_OUT') ?: '/tmp/at-order-status-fixtures.json';
$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$otp = '123456';
glEnsureFixedTestOtp($otp);
$pdo = Database::pdo();
$tag = 'OSTAT' . bin2hex(random_bytes(2));

$mobile = '9699' . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
$cleanup = static function () use ($pdo, $tag, &$mobile): void {
    $pdo->prepare('DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE order_number LIKE ?)')->execute([$tag . '%']);
    $pdo->prepare('DELETE FROM orders WHERE order_number LIKE ?')->execute([$tag . '%']);
    if ($mobile !== '') {
        $pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
    }
};

$cleanup();
$pdo->prepare('INSERT INTO customers (mobile, name, email, is_active) VALUES (?, ?, ?, 1)')
    ->execute([$mobile, 'Status Fixture', 'ostat-' . $tag . '@example.invalid']);
$custId = (int) $pdo->lastInsertId();

$deliveryDate = '2026-12-10';
$expOpen = (new DateTimeImmutable('+25 minutes'))->format('Y-m-d H:i:s');
$expClosed = (new DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:s');

$mk = static function (string $suffix, string $status, string $pay, ?string $payExp = null) use (
    $pdo,
    $tag,
    $custId,
    $deliveryDate
): string {
    $no = $tag . '-' . $suffix;
  $cols = 'order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, delivery_date, placed_at';
  $vals = '?,?,?,?,0,0,100,?,?,NOW()';
    $params = [$no, $custId, $status, 100.0, $pay, $deliveryDate];
    if ($payExp !== null && UnpaidOrderExpiryService::columnReady()) {
        $cols .= ', payment_expires_at';
        $vals .= ',?';
        $params[] = $payExp;
    }
    $pdo->prepare("INSERT INTO orders ({$cols}) VALUES ({$vals})")->execute($params);
    $oid = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
         VALUES (?, 0, ?, ?, 1, 100, 100)'
    )->execute([$oid, 'Fixture veg', '1 kg']);

    return $no;
};

$orders = [
    'cancelled_pending' => $mk('CAN-PND', OrderStatus::CANCELLED, 'pending'),
    'cancelled_paid' => $mk('CAN-PAID', OrderStatus::CANCELLED, 'paid'),
    'pending_payment' => $mk('PND-PAY', OrderStatus::PENDING_PAYMENT, 'pending', $expOpen),
    'payment_failed' => $mk('PAY-FAIL', OrderStatus::PAYMENT_FAILED, 'failed', $expOpen),
    'confirmed' => $mk('CONF', OrderStatus::CONFIRMED, 'paid'),
    'preparing' => $mk('PREP', OrderStatus::PREPARING, 'paid'),
    'delivered' => $mk('DLV', OrderStatus::DELIVERED, 'paid'),
];

$jar = sys_get_temp_dir() . '/at-order-status-' . $tag . '.cookies';
$auth = glHttpOtpLoginReturning($base, $mobile, $otp, $jar);
if (!$auth['ok']) {
    $cleanup();
    fwrite(STDERR, "OTP login failed for status fixtures\n");
    exit(1);
}

$payload = [
    'tag' => $tag,
    'base' => $base,
    'mobile' => $mobile,
    'cookieJar' => $jar,
    'orders' => $orders,
    'deliveryDate' => $deliveryDate,
];

file_put_contents($out, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

echo "Wrote {$out}\nSEED_ORDER_STATUS_OK tag={$tag}\n";