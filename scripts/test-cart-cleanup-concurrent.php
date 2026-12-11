<?php

declare(strict_types=1);

/**
 * Multi-process concurrent payment cart cleanup acceptance.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-cart-cleanup-concurrent.php
 */
ob_start();
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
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
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
disposable_apply_migration_file($pdo, $dbName, dirname(__DIR__) . '/database/migrations/1.54.0_customer_cart_events.sql');
CartActivityService::resetReadyCache();
AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();
$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
DeliveryConfig::resetCache();

$phpBin = defined('PHP_BINARY') && PHP_BINARY !== '' ? PHP_BINARY : 'php8.3';
$worker = dirname(__DIR__) . '/scripts/test-cart-cleanup-concurrent-worker.php';
$env = getenv();
if (!is_array($env)) {
    $env = [];
}

$spawnPair = static function (array $cmds) use ($phpBin, $env, $ok): array {
    $procs = [];
    foreach ($cmds as $cmd) {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $p = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__), $env);
        if (!is_resource($p)) {
            $ok(false, 'proc_open failed');
            return ['exit' => [1, 1], 'json' => []];
        }
        fclose($pipes[0]);
        $procs[] = ['p' => $p, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }
    $results = [];
    foreach ($procs as $proc) {
        $out = stream_get_contents($proc['stdout']);
        $err = stream_get_contents($proc['stderr']);
        fclose($proc['stdout']);
        fclose($proc['stderr']);
        $exit = proc_close($proc['p']);
        if ($err !== '') {
            fwrite(STDERR, $err);
        }
        $results[] = ['exit' => $exit, 'json' => json_decode(trim((string) $out), true)];
    }

    return $results;
};

$pdo->exec("INSERT INTO categories (name, slug) VALUES ('V', 'cc-" . bin2hex(random_bytes(2)) . "')");
$cat = (int) $pdo->lastInsertId();
$slug = 'cc-p-' . bin2hex(random_bytes(2));
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'T', ?, 'T', 'published')")
    ->execute([$cat, $slug]);
$pid = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 40, 200, 1)')
    ->execute([$pid, '500g', 'C500']);
$vid = (int) $pdo->lastInsertId();
$stockStart = (int) $pdo->query('SELECT stock_qty FROM product_variants WHERE id = ' . $vid)->fetchColumn();

$makeCustomer = static function () use ($pdo): array {
    $mobile = '9812888' . random_int(100, 999);
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([
        $mobile,
        'Conc',
    ]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default, receiver_name, receiver_phone)
         VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)'
    )->execute([$id, 'H', 'L1', 'Indore', 'MP', '452010', 'Conc User', $mobile]);

    return ['id' => $id, 'address_id' => (int) $pdo->lastInsertId()];
};

ob_start();
AppSession::start(App::config()['session'] ?? []);
$cust = $makeCustomer();
CustomerAuth::loginById($cust['id']);
CartService::add($slug, (string) $vid, 6);
$placed = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $cust['address_id'],
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'Concurrent Test',
    'customer_email' => 'c@example.invalid',
]);
ob_end_clean();
$ok(!empty($placed['ok']), 'checkout place order' . (empty($placed['message']) ? '' : ' — ' . $placed['message']));
$orderNo = (string) ($placed['order_number'] ?? '');
$orderId = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($orderNo))->fetchColumn();
$pay = $pdo->query('SELECT idempotency_key, amount FROM payments WHERE order_id = ' . $orderId . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$idem = (string) ($pay['idempotency_key'] ?? '');
$amt = (float) ($pay['amount'] ?? 0);
$cartId = (int) $pdo->query('SELECT id FROM carts WHERE customer_id = ' . $cust['id'] . ' LIMIT 1')->fetchColumn();
$qtyOf = static function () use ($pdo, $cartId, $vid): int {
    $v = $pdo->query('SELECT quantity FROM cart_items WHERE cart_id = ' . $cartId . ' AND variant_id = ' . $vid)->fetchColumn();

    return $v === false ? 0 : (int) $v;
};

// Concurrent duplicate payment callbacks.
$barrier = sys_get_temp_dir() . '/at_cc_barrier_' . bin2hex(random_bytes(4));
@unlink($barrier);
$cmdBase = escapeshellarg($phpBin) . ' ' . escapeshellarg($worker);
$pair = $spawnPair([
    $cmdBase . ' pay ' . escapeshellarg($orderNo) . ' ' . escapeshellarg($idem) . ' ' . escapeshellarg((string) $amt)
        . ' ' . escapeshellarg($barrier) . ' w1',
    $cmdBase . ' pay ' . escapeshellarg($orderNo) . ' ' . escapeshellarg($idem) . ' ' . escapeshellarg((string) $amt)
        . ' ' . escapeshellarg($barrier) . ' w2',
]);
file_put_contents($barrier, 'go');
usleep(200000);
@unlink($barrier);
if (empty($pair[0]['json']['ok']) || empty($pair[1]['json']['ok'])) {
    fwrite(STDERR, 'worker0=' . json_encode($pair[0]['json']) . ' worker1=' . json_encode($pair[1]['json']) . PHP_EOL);
}
$ok(!empty($pair[0]['json']['ok']) && !empty($pair[1]['json']['ok']), 'dual payment callbacks both succeed');
$payCount = (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE order_id = ' . $orderId)->fetchColumn();
$ok($payCount === 1, 'single payment row');
$stockAfterPay = (int) $pdo->query('SELECT stock_qty FROM product_variants WHERE id = ' . $vid)->fetchColumn();
$orderQty = (int) $pdo->query('SELECT quantity FROM order_items WHERE order_id = ' . $orderId . ' LIMIT 1')->fetchColumn();
$ok($stockAfterPay === $stockStart - $orderQty, 'stock decremented exactly once');
$ok($qtyOf() === 0, 'cart cleanup after concurrent pay (ordered 6)');
$marker = $pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $orderId)->fetchColumn();
$ok($marker !== null && $marker !== false, 'cleanup marker set once');
$purchEv = (int) $pdo->query(
    "SELECT COUNT(*) FROM customer_cart_events WHERE order_id = {$orderId} AND event_type = 'purchased_lines_removed'"
)->fetchColumn();
$ok($purchEv <= 1, 'at most one purchased_lines_removed event per variant path');

$pdo->prepare('UPDATE orders SET cart_lines_removed_at = NULL WHERE id = ?')->execute([$orderId]);
$pdo->prepare('UPDATE cart_items SET quantity = 6 WHERE cart_id = ? AND variant_id = ?')->execute([$cartId, $vid]);
$barrier3 = sys_get_temp_dir() . '/at_cc_barrier3_' . bin2hex(random_bytes(4));
@unlink($barrier3);
$pair3 = $spawnPair([
    $cmdBase . ' cleanup ' . $orderId . ' ' . $cust['id'] . ' ' . escapeshellarg($barrier3) . ' d1',
    $cmdBase . ' cleanup ' . $orderId . ' ' . $cust['id'] . ' ' . escapeshellarg($barrier3) . ' d2',
]);
file_put_contents($barrier3, 'go');
usleep(200000);
@unlink($barrier3);
$ok($pair3[0]['exit'] === 0 && $pair3[1]['exit'] === 0, 'dual concurrent cleanup workers exit 0');
$ok($qtyOf() === 0, 'dual concurrent cleanup: final cart qty correct');
$ok($pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $orderId)->fetchColumn() !== null, 'dual concurrent cleanup: single marker');

// Concurrent add during cleanup on a separate paid order.
$pdo->prepare('UPDATE cart_items SET quantity = 5 WHERE cart_id = ? AND variant_id = ?')->execute([$cartId, $vid]);
if ((int) $pdo->query('SELECT COUNT(*) FROM cart_items WHERE cart_id = ' . $cartId)->fetchColumn() === 0) {
    $pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,5,40)')->execute([$cartId, $vid]);
}
$orderNo2 = 'AT-CC2-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt)
     VALUES (?, ?, ?, 80,0,0,80,?,NOW(),0)'
)->execute([$orderNo2, $cust['id'], 'confirmed', 'paid']);
$orderId2 = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($orderNo2))->fetchColumn();
$pdo->prepare(
    'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
     VALUES (?, ?, ?, ?, 2, 40, 80)'
)->execute([$orderId2, $vid, 'T', '500g']);
$orderQty2 = 2;

$barrier2 = sys_get_temp_dir() . '/at_cc_barrier2_' . bin2hex(random_bytes(4));
@unlink($barrier2);
$pair2 = $spawnPair([
    $cmdBase . ' cleanup ' . $orderId2 . ' ' . $cust['id'] . ' ' . escapeshellarg($barrier2) . ' c1',
    $cmdBase . ' add ' . $cust['id'] . ' ' . escapeshellarg($slug) . ' ' . $vid . ' ' . escapeshellarg($barrier2),
]);
file_put_contents($barrier2, 'go');
usleep(250000);
@unlink($barrier2);
$ok($pair2[0]['exit'] === 0, 'concurrent cleanup worker exit 0');
$finalQty = $qtyOf();
$expectedAfterCleanup = max(0, 5 - $orderQty2);
$ok($finalQty >= $expectedAfterCleanup, 'cart qty not below post-cleanup floor');
$ok($pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $orderId2)->fetchColumn() !== null, 'cleanup marker after concurrent cleanup');

// Historical exempt callback.
$legCust = $makeCustomer();
$pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$legCust['id']]);
$legCart = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,4,40)')->execute([$legCart, $vid]);
$legNo = 'AT-LEG-C-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt)
     VALUES (?, ?, ?, 40,0,0,40,?,NOW(),1)'
)->execute([$legNo, $legCust['id'], 'confirmed', 'paid']);
$legId = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($legNo))->fetchColumn();
CartService::removeLinesForPaidOrder($legId, $legCust['id']);
$ok(
    (int) $pdo->query('SELECT quantity FROM cart_items WHERE cart_id = ' . $legCart)->fetchColumn() === 4,
    'historical exempt paid callback does not change cart'
);

// No matching cart lines — marker only.
$emptyCust = $makeCustomer();
$emptyNo = 'AT-EMPTY-C-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt)
     VALUES (?, ?, ?, 40,0,0,40,?,NOW(),0)'
)->execute([$emptyNo, $emptyCust['id'], 'confirmed', 'paid']);
$emptyId = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($emptyNo))->fetchColumn();
$pdo->prepare(
    'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
     VALUES (?, ?, ?, ?, 2, 40, 80)'
)->execute([$emptyId, $vid, 'T', '500g']);
CartService::removeLinesForPaidOrder($emptyId, $emptyCust['id']);
$ok($pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $emptyId)->fetchColumn() !== null, 'no cart lines still sets marker');

echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);