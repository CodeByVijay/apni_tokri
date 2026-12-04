<?php

declare(strict_types=1);

/**
 * Cashfree order_expiry_time hotfix — PG minimum > 15 minutes vs local payment_expires_at cap.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-payment-cashfree-expiry-hotfix.php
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
$mobile = '9811666' . random_int(100, 999);
$pdo->prepare('DELETE FROM payments WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?))')->execute([$mobile]);
$pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'CfExp']);
$custId = (int) $pdo->lastInsertId();

$now = DeliveryConfig::now();
$localWindowMinutes = UnpaidOrderExpiryService::windowMinutes();
$deadline15 = $now->modify('+' . $localWindowMinutes . ' minutes');
$no15 = 'AT-CFEXP-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, payment_expires_at, placed_at)
     VALUES (?, ?, ?, 100,0,0,100, ?, ?, NOW())'
)->execute([
    $no15,
    $custId,
    OrderStatus::PENDING_PAYMENT,
    'pending',
    $deadline15->format('Y-m-d H:i:s'),
]);
$orderId15 = (int) $pdo->lastInsertId();
$row15 = $pdo->query('SELECT * FROM orders WHERE id = ' . $orderId15)->fetch(PDO::FETCH_ASSOC);

$secs = StorefrontPaymentDeadline::cashfreeOrderExpirySecondsFromNow($row15);
$ok($secs > 15 * 60, 'cashfree expiry strictly more than 15 minutes from initiation');
$ok(
    $secs >= StorefrontPaymentDeadline::CASHFREE_MIN_ORDER_EXPIRY_MINUTES * 60 - 5,
    'cashfree expiry at least ~16 minutes floor'
);
$cfExp15 = StorefrontPaymentDeadline::cashfreeOrderExpiryForOrder($row15);
if ($localWindowMinutes <= StorefrontPaymentDeadline::CASHFREE_MIN_ORDER_EXPIRY_MINUTES) {
    $ok($cfExp15->getTimestamp() > $deadline15->getTimestamp(), 'PG expiry exceeds local payment_expires_at when CF minimum > local window');
}

$deadlineLong = $now->modify('+45 minutes');
$noLong = 'AT-CFEXP-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, payment_expires_at, placed_at)
     VALUES (?, ?, ?, 100,0,0,100, ?, ?, NOW())'
)->execute([
    $noLong,
    $custId,
    OrderStatus::PENDING_PAYMENT,
    'pending',
    $deadlineLong->format('Y-m-d H:i:s'),
]);
$rowLong = $pdo->query('SELECT * FROM orders WHERE id = (SELECT MAX(id) FROM orders WHERE customer_id = ' . $custId . ')')->fetch(PDO::FETCH_ASSOC);
$cfLong = StorefrontPaymentDeadline::cashfreeOrderExpiryForOrder($rowLong);
$ok($cfLong <= $deadlineLong->modify('+1 second'), 'longer local deadline still caps PG expiry when above CF minimum');

$capturedCfIso = null;
PaymentHttp::$testHandler = static function (string $method, string $url, ?array $jsonBody) use (&$capturedCfIso, $no15): array {
    if (!str_contains($url, 'cashfree.com') && !str_contains($url, 'sandbox.cashfree.com')) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null];
    }
    $capturedCfIso = (string) ($jsonBody['order_expiry_time'] ?? '');
    try {
        $sent = new DateTimeImmutable($capturedCfIso);
        $seconds = $sent->getTimestamp() - DeliveryConfig::now()->getTimestamp();
        if ($seconds <= 15 * 60) {
            return [
                'ok' => false,
                'status' => 400,
                'body' => '{"code":"order_expiry_time_invalid","message":"order_expiry_time : Expiry time should be more than 15 min and less than 30 days"}',
                'json' => [
                    'code' => 'order_expiry_time_invalid',
                    'message' => 'order_expiry_time : Expiry time should be more than 15 min and less than 30 days',
                ],
            ];
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'status' => 400, 'body' => '', 'json' => ['code' => 'order_expiry_time_invalid']];
    }

    return [
        'ok' => true,
        'status' => 200,
        'body' => '{"cf_order_id":"cf_hotfix","payment_session_id":"sess_hotfix"}',
        'json' => [
            'cf_order_id' => 'cf_hotfix',
            'payment_session_id' => 'sess_hotfix',
            'order_expiry_time' => $capturedCfIso,
        ],
    ];
};

AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'cashfree');
AppSettings::set('cashfree.enabled', '1');
AppSettings::set('cashfree.app_id', 'cf_app_hotfix_test');
AppSettings::set('cashfree.secret_key', 'cf_secret_hotfix', true);
AppSettings::resetCache();

$expBefore = (string) $pdo->query('SELECT payment_expires_at FROM orders WHERE id = ' . $orderId15)->fetchColumn();
$init = PaymentService::initiateForOrder($orderId15, $no15, 100.0, $mobile);
$ok(!empty($init['ok']), 'cashfree initiate ok with default local window (mock PG)');
$expAfter = (string) $pdo->query('SELECT payment_expires_at FROM orders WHERE id = ' . $orderId15)->fetchColumn();
$ok($expBefore === $expAfter, 'payment_expires_at unchanged after successful init');

try {
    $sent = new DateTimeImmutable($capturedCfIso ?? '');
    $ok($sent->getTimestamp() - DeliveryConfig::now()->getTimestamp() > 15 * 60, 'HTTP order_expiry_time strictly > 15 minutes');
} catch (Throwable $e) {
    $ok(false, 'parse captured order_expiry_time');
}

$capped = StorefrontPaymentDeadline::capSessionExpiryToOrderDeadline($row15, $cfExp15);
$ok($capped <= $deadline15, 'slot/session cap still uses local payment_expires_at');

PaymentHttp::$testHandler = null;

echo PHP_EOL . ($fail === 0 ? 'Cashfree expiry hotfix checks passed.' : "{$fail} failure(s).") . PHP_EOL;
exit($fail === 0 ? 0 : 1);