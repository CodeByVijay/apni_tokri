<?php

declare(strict_types=1);

/**
 * Gateway expiry alignment with orders.payment_expires_at (mocked HTTP bodies).
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-payment-gateway-expiry-alignment.php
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
$mobile = '9811555' . random_int(100, 999);
$pdo->prepare('DELETE FROM payments WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?))')->execute([$mobile]);
$pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'Exp']);
$custId = (int) $pdo->lastInsertId();

$deadline = DeliveryConfig::now()->modify('+8 minutes');
$no = 'AT-EXP-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, payment_expires_at, placed_at)
     VALUES (?, ?, ?, 100,0,0,100, ?, ?, NOW())'
)->execute([$no, $custId, OrderStatus::PENDING_PAYMENT, 'pending', $deadline->format('Y-m-d H:i:s')]);
$orderId = (int) $pdo->lastInsertId();
$orderRow = $pdo->query('SELECT * FROM orders WHERE id = ' . $orderId)->fetch(PDO::FETCH_ASSOC);

$cfExp = StorefrontPaymentDeadline::cashfreeOrderExpiryForOrder($orderRow);
$ok(
    StorefrontPaymentDeadline::cashfreeOrderExpirySecondsFromNow($orderRow) > 15 * 60,
    'cashfree create expiry strictly more than 15 minutes'
);
$ok($cfExp >= DeliveryConfig::now()->modify('+16 minutes')->modify('-2 seconds'), 'cashfree create expiry meets PG floor');
$rzUnix = StorefrontPaymentDeadline::razorpayExpireAtUnixForOrder($orderRow);
$ok($rzUnix <= $deadline->getTimestamp() + 5, 'razorpay expire_at capped by local deadline');

$capturedExpireAt = null;
$capturedCfIso = null;
PaymentHttp::$testHandler = static function (string $method, string $url, ?array $jsonBody) use (&$capturedExpireAt, &$capturedCfIso, $no): array {
    if (str_contains($url, 'razorpay.com')) {
        $capturedExpireAt = (int) ($jsonBody['expire_at'] ?? 0);

        return [
            'ok' => true,
            'status' => 200,
            'body' => '{"id":"order_exp_rz"}',
            'json' => ['id' => 'order_exp_rz', 'expire_at' => $capturedExpireAt],
        ];
    }
    if (str_contains($url, 'cashfree.com') || str_contains($url, 'sandbox.cashfree.com')) {
        $capturedCfIso = (string) ($jsonBody['order_expiry_time'] ?? '');

        return [
            'ok' => true,
            'status' => 200,
            'body' => '{"cf_order_id":"cf1","payment_session_id":"sess_exp","order_expiry_time":"' . $capturedCfIso . '"}',
            'json' => [
                'cf_order_id' => 'cf1',
                'payment_session_id' => 'sess_exp',
                'order_expiry_time' => $capturedCfIso,
            ],
        ];
    }

    return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null];
};

AppSettings::set('payment.test_mode', '1');
AppSettings::set('razorpay.enabled', '1');
AppSettings::set('razorpay.key_id', 'rzp_test_exp00000000000');
AppSettings::set('razorpay.key_secret', 'exp_secret', true);
AppSettings::set('cashfree.enabled', '1');
AppSettings::set('cashfree.app_id', 'cf_app_exp_test');
AppSettings::set('cashfree.secret_key', 'cf_secret_exp', true);
AppSettings::resetCache();

AppSettings::set('payment.active_gateway', 'razorpay');
AppSettings::resetCache();
$initRz = PaymentService::initiateForOrder($orderId, $no, 100.0, $mobile);
$ok(!empty($initRz['ok']), 'razorpay initiate ok in window');
$ok($capturedExpireAt !== null && $capturedExpireAt <= $deadline->getTimestamp() + 5, 'razorpay HTTP expire_at matches cap');

$pdo->prepare('DELETE FROM payments WHERE order_id = ?')->execute([$orderId]);
AppSettings::set('payment.active_gateway', 'cashfree');
AppSettings::resetCache();
PaymentHttp::$testHandler = static function (string $method, string $url, ?array $jsonBody) use (&$capturedCfIso, $no): array {
    if (str_contains($url, 'cashfree.com') || str_contains($url, 'sandbox.cashfree.com')) {
        $capturedCfIso = (string) ($jsonBody['order_expiry_time'] ?? '');

        return [
            'ok' => true,
            'status' => 200,
            'body' => '{}',
            'json' => [
                'cf_order_id' => 'cf_exp',
                'payment_session_id' => 'sess_cf',
                'order_expiry_time' => $capturedCfIso,
            ],
        ];
    }

    return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null];
};
$initCf = PaymentService::initiateForOrder($orderId, $no, 100.0, $mobile);
$ok(!empty($initCf['ok']), 'cashfree initiate ok in window');
try {
    $sent = new DateTimeImmutable($capturedCfIso ?? 'now');
    $ok($sent->getTimestamp() - DeliveryConfig::now()->getTimestamp() > 15 * 60, 'cashfree HTTP order_expiry_time strictly > 15 minutes');
} catch (Throwable $e) {
    $ok(false, 'cashfree expiry parse');
}

// Retry near deadline — must not extend payment_expires_at
$pdo->prepare('UPDATE orders SET payment_expires_at = ? WHERE id = ?')
    ->execute([DeliveryConfig::now()->modify('+30 seconds')->format('Y-m-d H:i:s'), $orderId]);
$before = (string) $pdo->query('SELECT payment_expires_at FROM orders WHERE id = ' . $orderId)->fetchColumn();
$pdo->prepare('DELETE FROM payments WHERE order_id = ?')->execute([$orderId]);
$row2 = $pdo->query('SELECT * FROM orders WHERE id = ' . $orderId)->fetch(PDO::FETCH_ASSOC);
$ok(!StorefrontPaymentDeadline::remainingWindowSufficientForGateway($row2, 'cashfree'), 'too-short remaining blocks new cashfree session');
$after = (string) $pdo->query('SELECT payment_expires_at FROM orders WHERE id = ' . $orderId)->fetchColumn();
$ok($before === $after, 'local payment_expires_at unchanged on blocked retry');

PaymentHttp::$testHandler = null;

echo PHP_EOL . ($fail === 0 ? 'Gateway expiry alignment checks passed.' : "{$fail} failure(s).") . PHP_EOL;
exit($fail === 0 ? 0 : 1);