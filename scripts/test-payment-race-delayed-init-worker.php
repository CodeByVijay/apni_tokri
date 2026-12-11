<?php

declare(strict_types=1);

/**
 * Worker: initiate payment with delayed mocked Razorpay HTTP (separate process).
 *
 * Usage: php8.3 scripts/test-payment-race-delayed-init-worker.php <orderId> <orderNo> <mobile> <midAction>
 * midAction: none | cancel | expire
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$orderId = (int) ($argv[1] ?? 0);
$orderNo = (string) ($argv[2] ?? '');
$mobile = (string) ($argv[3] ?? '');
$midAction = (string) ($argv[4] ?? 'none');

if ($orderId <= 0 || $orderNo === '') {
    fwrite(STDERR, "missing args\n");
    exit(2);
}

AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'razorpay');
AppSettings::set('razorpay.enabled', '1');
AppSettings::set('razorpay.key_id', 'rzp_test_race0000000000');
AppSettings::set('razorpay.key_secret', 'race_test_secret', true);
AppSettings::resetCache();

PaymentHttp::$testHandler = static function (
    string $method,
    string $url,
    ?array $jsonBody,
    array $headers,
    ?string $basicUser,
    ?string $basicPass
) use ($orderId, $midAction, $orderNo): array {
    if (strtoupper($method) === 'POST' && str_contains($url, 'razorpay.com/v1/orders')) {
        $flag = sys_get_temp_dir() . '/apni_race_gw_' . $orderId;
        file_put_contents($flag, '1');
        usleep(700000);
        if ($midAction === 'cancel') {
            OrderCancellationService::cancelForPaymentTimeout($orderId);
        } elseif ($midAction === 'expire') {
            $pdo = Database::pdo();
            $pdo->prepare('UPDATE orders SET payment_expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?')
                ->execute([$orderId]);
        }

        return [
            'ok' => true,
            'status' => 200,
            'body' => json_encode([
                'id' => 'order_race_' . substr(hash('sha256', $orderNo), 0, 12),
                'expire_at' => (int) ($jsonBody['expire_at'] ?? (time() + 900)),
            ], JSON_THROW_ON_ERROR),
            'json' => [
                'id' => 'order_race_' . substr(hash('sha256', $orderNo), 0, 12),
                'expire_at' => (int) ($jsonBody['expire_at'] ?? (time() + 900)),
            ],
        ];
    }

    return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null, 'error' => 'unexpected'];
};

$result = PaymentService::initiateForOrder($orderId, $orderNo, 100.0, $mobile);
echo json_encode($result, JSON_UNESCAPED_UNICODE) . PHP_EOL;