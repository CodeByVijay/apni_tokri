<?php

declare(strict_types=1);

/**
 * Worker for concurrent cart cleanup / payment tests.
 *
 * pay:       php ... pay <orderNo> <idempotency> <amount> <barrier> <workerId> <custId>
 * cleanup:   php ... cleanup <orderId> <custId> <barrier> <workerId>
 * add:       php ... add <custId> <productSlug> <variantId> <barrier>
 * update:    php ... update <custId> <variantId> <qty> <barrier>
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$mode = (string) ($argv[1] ?? '');

$waitBarrier = static function (string $path): void {
    if ($path === '') {
        return;
    }
    $until = microtime(true) + 10.0;
    while (!is_file($path) && microtime(true) < $until) {
        usleep(3000);
    }
    usleep(20000);
};

$out = ['mode' => $mode, 'ok' => false, 'error' => ''];

try {
    AppSettings::set('commerce.cart_cleanup_active', '1');
    AppSettings::resetCache();
    if ($mode === 'pay') {
        $orderNo = (string) ($argv[2] ?? '');
        $idempotency = (string) ($argv[3] ?? '');
        $amount = (float) ($argv[4] ?? 0);
        $barrier = (string) ($argv[5] ?? '');
        $workerId = (string) ($argv[6] ?? 'w');
        $waitBarrier($barrier);
        $res = PaymentService::completePayment(
            $orderNo,
            'simulate',
            'cp_' . $workerId,
            'gw_' . $workerId,
            $amount,
            'INR',
            $idempotency,
            'evt_' . $workerId
        );
        $out['ok'] = !empty($res['ok']);
        $out['idempotent'] = !empty($res['idempotent']);
        if (!$out['ok']) {
            $out['error'] = (string) ($res['message'] ?? 'payment failed');
        }
    } elseif ($mode === 'cleanup') {
        $orderId = (int) ($argv[2] ?? 0);
        $custId = (int) ($argv[3] ?? 0);
        $barrier = (string) ($argv[4] ?? '');
        $waitBarrier($barrier);
        CartService::removeLinesForPaidOrder($orderId, $custId);
        $out['ok'] = true;
    } elseif ($mode === 'add') {
        $custId = (int) ($argv[2] ?? 0);
        $slug = (string) ($argv[3] ?? '');
        $vid = (string) ($argv[4] ?? '');
        $barrier = (string) ($argv[5] ?? '');
        $waitBarrier($barrier);
        ob_start();
        AppSession::start(App::config()['session'] ?? []);
        CustomerAuth::loginById($custId);
        $r = CartService::add($slug, $vid, 1);
        ob_end_clean();
        $out['ok'] = !empty($r['ok']);
    } elseif ($mode === 'update') {
        $custId = (int) ($argv[2] ?? 0);
        $vid = (string) ($argv[3] ?? '');
        $qty = (int) ($argv[4] ?? 0);
        $barrier = (string) ($argv[5] ?? '');
        $waitBarrier($barrier);
        ob_start();
        AppSession::start(App::config()['session'] ?? []);
        CustomerAuth::loginById($custId);
        $r = CartService::updateQty($vid, $qty);
        ob_end_clean();
        $out['ok'] = !empty($r['ok']);
    } else {
        $out['error'] = 'unknown mode';
    }
} catch (Throwable $e) {
    $out['error'] = $e->getMessage();
    $out['sqlstate'] = (string) $e->getCode();
}

echo json_encode($out, JSON_UNESCAPED_UNICODE) . PHP_EOL;
exit(!empty($out['ok']) ? 0 : 1);