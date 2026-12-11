<?php

declare(strict_types=1);

/**
 * Concurrent cancellation / expiry during mocked gateway create (separate processes).
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-payment-initiate-cancel-race-concurrent.php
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

$runRace = static function (string $label, string $midAction) use ($ok, &$fail): void {
    $pdo = Database::pdo();
    $mobile = '9811777' . random_int(100, 999);
    $pdo->prepare('DELETE FROM payments WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?))')
        ->execute([$mobile]);
    $pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
    $pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'RaceC']);
    $custId = (int) $pdo->lastInsertId();
    $no = 'AT-RC-' . bin2hex(random_bytes(2));
    $exp = (new DateTimeImmutable('+20 minutes'))->format('Y-m-d H:i:s');
    $pdo->prepare(
        'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, payment_expires_at, placed_at)
         VALUES (?, ?, ?, 100,0,0,100, ?, ?, NOW())'
    )->execute([$no, $custId, OrderStatus::PENDING_PAYMENT, 'pending', $exp]);
    $orderId = (int) $pdo->lastInsertId();

    $phpBin = defined('PHP_BINARY') && PHP_BINARY !== '' ? PHP_BINARY : 'php8.3';
    $worker = escapeshellarg($phpBin) . ' ' . escapeshellarg(
        dirname(__DIR__) . '/scripts/test-payment-race-delayed-init-worker.php'
    ) . ' ' . (int) $orderId . ' ' . escapeshellarg($no) . ' ' . escapeshellarg($mobile) . ' ' . escapeshellarg($midAction);

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    $proc = proc_open($worker, $descriptors, $pipes, dirname(__DIR__), $env);
    if (!is_resource($proc)) {
        $ok(false, $label . ' — worker start');
        ++$fail;

        return;
    }
    fclose($pipes[0]);
    if ($midAction === 'none') {
        $flag = sys_get_temp_dir() . '/apni_race_gw_' . $orderId;
        $waitUntil = microtime(true) + 4.0;
        while (!is_file($flag) && microtime(true) < $waitUntil) {
            usleep(25000);
        }
        OrderCancellationService::cancelForPaymentTimeout($orderId);
        @unlink($flag);
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    if ($stderr !== '') {
        fwrite(STDERR, $stderr);
    }
    $ok($exit === 0, $label . ' — worker exit 0');
    $decoded = json_decode(trim((string) $stdout), true);
    $ok(is_array($decoded), $label . ' — worker JSON');
    $ok(empty($decoded['ok']), $label . ' — initiate not ok for customer');
    $ok(empty($decoded['checkout']), $label . ' — no checkout payload');

    $pay = $pdo->prepare('SELECT status, gateway_order_id, metadata_json FROM payments WHERE order_id = ? ORDER BY id DESC LIMIT 1');
    $pay->execute([$orderId]);
    $row = $pay->fetch(PDO::FETCH_ASSOC);
    if ($midAction === 'none' || $midAction === 'cancel' || $midAction === 'expire') {
        $ok(is_array($row), $label . ' — payment row exists for reconciliation');
        if (is_array($row)) {
            $meta = (string) ($row['metadata_json'] ?? '');
            $ok(
                ($row['status'] ?? '') === 'failed' && (str_contains($meta, 'withheld_from_customer') || trim((string) ($row['gateway_order_id'] ?? '')) !== ''),
                $label . ' — gateway id preserved; session withheld'
            );
        }
    }
};

$pdo = Database::pdo();
AppSettings::set('payment.test_mode', '1');
AppSettings::resetCache();

$runRace('parent cancel during gateway', 'none');
$runRace('worker cancel during gateway', 'cancel');
$runRace('worker expiry during gateway', 'expire');

// Cancellation before allocation (still required)
$mobile = '9811666' . random_int(100, 999);
$pdo->prepare('DELETE FROM payments WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?))')->execute([$mobile]);
$pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'Pre']);
$custId = (int) $pdo->lastInsertId();
$no = 'AT-PRE-' . bin2hex(random_bytes(2));
$exp = (new DateTimeImmutable('+10 minutes'))->format('Y-m-d H:i:s');
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, payment_expires_at, placed_at)
     VALUES (?, ?, ?, 100,0,0,100, ?, ?, NOW())'
)->execute([$no, $custId, OrderStatus::PENDING_PAYMENT, 'pending', $exp]);
$orderId = (int) $pdo->lastInsertId();
OrderCancellationService::cancelForPaymentTimeout($orderId);
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();
$init = PaymentService::initiateForOrder($orderId, $no, 100.0, $mobile);
$ok(empty($init['ok']), 'cancel before allocate blocked');

echo PHP_EOL . ($fail === 0 ? 'Concurrent race checks passed.' : "{$fail} failure(s).") . PHP_EOL;
exit($fail === 0 ? 0 : 1);