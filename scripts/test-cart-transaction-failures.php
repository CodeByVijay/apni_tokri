<?php

declare(strict_types=1);

/**
 * php8.3 scripts/run-in-disposable-db.php scripts/test-cart-transaction-failures.php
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

$pdo->exec("INSERT INTO categories (name, slug) VALUES ('V', 'tx-" . bin2hex(random_bytes(2)) . "')");
$cat = (int) $pdo->lastInsertId();
$slug = 'tx-p-' . bin2hex(random_bytes(2));
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'T', ?, 'T', 'published')")
    ->execute([$cat, $slug]);
$pid = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 40, 50, 1)')
    ->execute([$pid, '500g', 'T500']);
$vid = (int) $pdo->lastInsertId();

$mobile = '9812555' . random_int(100, 999);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'Tx']);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default, receiver_name, receiver_phone)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)'
)->execute([$custId, 'H', 'L1', 'Indore', 'MP', '452010', 'Tx User', $mobile]);
$addrId = (int) $pdo->lastInsertId();
$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
DeliveryConfig::resetCache();

// Recoverable history insert error does not roll back cart mutation.
$pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$custId]);
$cartId = (int) $pdo->lastInsertId();
Database::transaction(static function () use ($pdo, $cartId, $custId, $vid): void {
    $pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,2,40)')->execute([$cartId, $vid]);
    CartActivityService::insertInOpenTransaction($pdo, [
        'customer_id' => $custId,
        'cart_id' => $cartId,
        'variant_id' => $vid,
        'event_type' => CartActivityService::TYPE_PRODUCT_ADDED,
        'dedupe_key' => 'tx-dup',
        'qty_before' => 0,
        'qty_after' => 2,
    ]);
    CartActivityService::insertInOpenTransaction($pdo, [
        'customer_id' => $custId,
        'cart_id' => $cartId,
        'variant_id' => $vid,
        'event_type' => CartActivityService::TYPE_PRODUCT_ADDED,
        'dedupe_key' => 'tx-dup',
        'qty_before' => 0,
        'qty_after' => 2,
    ]);
});
$lineQty = (int) $pdo->query('SELECT quantity FROM cart_items WHERE cart_id = ' . $cartId)->fetchColumn();
$evtDup = (int) $pdo->query("SELECT COUNT(*) FROM customer_cart_events WHERE dedupe_key = 'tx-dup'")->fetchColumn();
$ok($lineQty === 2, 'recoverable duplicate history does not roll back cart row');
$ok($evtDup === 1, 'duplicate history insert suppressed');

// Failed cart mutation returns ok=false (invalid variant).
ob_start();
AppSession::start(App::config()['session'] ?? []);
CustomerAuth::loginById($custId);
$bad = CartService::add($slug, '999999', 1);
ob_end_clean();
$ok(empty($bad['ok']), 'failed cart add returns ok=false');

// Payment committed while cleanup throws — payment remains paid; marker unset; retry succeeds.
$pdo->prepare('DELETE FROM cart_items WHERE cart_id = ?')->execute([$cartId]);
ob_start();
CartService::add($slug, (string) $vid, 4);
$placed = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $addrId,
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'Tx User',
    'customer_email' => 'tx@example.invalid',
]);
ob_end_clean();
$orderNo = (string) ($placed['order_number'] ?? '');
$orderId = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($orderNo))->fetchColumn();
$ok($orderId > 0, 'checkout produced order for payment txn test');
$payRow = $orderId > 0
    ? $pdo->query('SELECT idempotency_key, amount FROM payments WHERE order_id = ' . $orderId)->fetch(PDO::FETCH_ASSOC)
    : false;
$idem = is_array($payRow) ? (string) $payRow['idempotency_key'] : '';
$amt = is_array($payRow) ? (float) $payRow['amount'] : 0.0;
AppSettings::set('commerce.cart_cleanup_active', '0');
AppSettings::resetCache();
$qtyBeforePay = (int) $pdo->query('SELECT quantity FROM cart_items WHERE cart_id = ' . $cartId . ' AND variant_id = ' . $vid)->fetchColumn();
$res = PaymentService::completePayment($orderNo, 'simulate', 'p_tx1', 'g_tx1', $amt, 'INR', $idem, 'ev1');
$ok(!empty($res['ok']), 'payment complete succeeds while cleanup paused');
$qtyAfterPay = (int) $pdo->query('SELECT quantity FROM cart_items WHERE cart_id = ' . $cartId . ' AND variant_id = ' . $vid)->fetchColumn();
$ok($qtyAfterPay === $qtyBeforePay, 'cleanup paused: cart unchanged after payment commit');
$ok($pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $orderId)->fetchColumn() === null, 'no fabricated marker while cleanup paused');
PaymentService::completePayment($orderNo, 'simulate', 'p_tx1', 'g_tx1', $amt, 'INR', $idem, 'ev2-idem');
$ok(
    (string) $pdo->query('SELECT payment_status FROM orders WHERE id = ' . $orderId)->fetchColumn() === 'paid',
    'idempotent payment still paid when cleanup deferred'
);
AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::resetCache();
PaymentService::completePayment($orderNo, 'simulate', 'p_tx1', 'g_tx1', $amt, 'INR', $idem, 'ev3-idem');
$after = (int) $pdo->query('SELECT quantity FROM cart_items WHERE cart_id = ' . $cartId . ' AND variant_id = ' . $vid)->fetchColumn();
$ok($after === 0, 'cleanup retry via idempotent callback after re-enable');
$ok($pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $orderId)->fetchColumn() !== null, 'cleanup marker after retry');
$ok(
    !CartActivityService::countsTowardCustomerInactivity(CartActivityService::TYPE_COUPON_CLEARED_INVALID),
    'coupon invalidation excluded from inactivity clock'
);

// Concurrent cleanup retries: one marker, no double subtract.
$phpBin = defined('PHP_BINARY') && PHP_BINARY !== '' ? PHP_BINARY : 'php8.3';
$worker = dirname(__DIR__) . '/scripts/test-cart-cleanup-concurrent-worker.php';
$bar = sys_get_temp_dir() . '/at_tx_cleanup_' . bin2hex(random_bytes(3));
@unlink($bar);
$cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($worker);
$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$procs = [];
foreach (['a', 'b'] as $w) {
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $p = proc_open(
        $cmd . ' cleanup ' . $orderId . ' ' . $custId . ' ' . escapeshellarg($bar) . ' ' . $w,
        $descriptors,
        $pipes,
        dirname(__DIR__),
        $env
    );
    $procs[] = ['p' => $p, 'out' => $pipes[1], 'err' => $pipes[2]];
}
file_put_contents($bar, '1');
usleep(200000);
@unlink($bar);
foreach ($procs as $proc) {
    if (is_resource($proc['p'])) {
        fclose($proc['out']);
        fclose($proc['err']);
        proc_close($proc['p']);
    }
}
$postQty = (int) $pdo->query('SELECT quantity FROM cart_items WHERE cart_id = ' . $cartId . ' AND variant_id = ' . $vid)->fetchColumn();
$ok($postQty === 0, 'concurrent cleanup workers leave cart correct');
$ok(
  (int) $pdo->query("SELECT COUNT(*) FROM customer_cart_events WHERE order_id = {$orderId} AND event_type = 'purchased_lines_removed'")->fetchColumn() <= 1,
  'concurrent cleanup: no duplicate purchased_lines_removed'
);

echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);