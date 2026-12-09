<?php

declare(strict_types=1);

/**
 * Fresh install verification: production SQL import inside disposable DB (same as live install bundle).
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-fresh-install-production-sql.php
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
$lines = [];
$ok = static function (bool $c, string $m) use (&$fail, &$lines): void {
    $lines[] = ($c ? 'OK' : 'FAIL') . ': ' . $m;
    if (!$c) {
        ++$fail;
    }
};

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);

$ok($dbName !== '' && str_starts_with($dbName, 'apni_tokri_tmp_'), 'running on disposable database');
$ok(Install::installedSchemaVersion() === Install::SCHEMA_VERSION, 'schema_version ' . Install::SCHEMA_VERSION);
$ok(SubscriptionPhase3Schema::phase3Ready(), 'subscription phase3 schema on fresh install');
$ok(CartRecoverySchema::ready(), 'cart recovery schema on fresh install');
$ok(!CartRecoverySettings::enabled(), 'cart recovery disabled by default on fresh install');
$ok(
    (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_cart_events'"
    )->fetchColumn() === 1,
    'customer_cart_events table'
);
$ok(CartActivityService::cleanupColumnsReady($pdo), 'order cleanup columns');
$ok(CartActivityService::cleanupPendingColumnReady($pdo), 'cart_lines_cleanup_pending column');

$cleanupActive = AppSettings::get('commerce.cart_cleanup_active');
$ok($cleanupActive === '0', 'bundled SQL sets cleanup paused for upgrade safety');
AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::resetCache();
$ok(CartService::cartCleanupProcessingEnabled(), 'cleanup can be activated');

$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
DeliveryConfig::resetCache();
AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();

$pdo->exec("INSERT INTO categories (name, slug) VALUES ('Fresh', 'fresh-" . bin2hex(random_bytes(2)) . "')");
$catId = (int) $pdo->lastInsertId();
$slug = 'fresh-tomato-' . bin2hex(random_bytes(2));
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'Tomato', ?, 'T1', 'published')")
    ->execute([$catId, $slug]);
$pid = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 40, 100, 1)')
    ->execute([$pid, '500 g', 'T500']);
$vid = (int) $pdo->lastInsertId();

$mobile = '98111' . random_int(10000, 99999);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'Fresh']);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default, receiver_name, receiver_phone)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)'
)->execute([$custId, 'H', 'L1', 'Indore', 'MP', '452010', 'Fresh User', $mobile]);
$addrId = (int) $pdo->lastInsertId();

AppSession::start(App::config()['session'] ?? []);
CustomerAuth::loginById($custId);
CartService::add($slug, (string) $vid, 3);
$placed = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $addrId,
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'Fresh User',
    'customer_email' => 'fresh@example.invalid',
]);
$ok(!empty($placed['ok']), 'fresh DB storefront checkout');
$orderNo = (string) ($placed['order_number'] ?? '');
$orderId = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($orderNo))->fetchColumn();
$pay = $pdo->query('SELECT idempotency_key, amount FROM payments WHERE order_id = ' . $orderId)->fetch(PDO::FETCH_ASSOC);
$res = PaymentService::completePayment($orderNo, 'simulate', 'f_p', 'f_g', (float) $pay['amount'], 'INR', (string) $pay['idempotency_key'], 'f_e');
$ok(!empty($res['ok']), 'simulated payment on fresh install');
$ok($pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $orderId)->fetchColumn() !== null, 'exactly-once cleanup marker');
$evt = (int) $pdo->query('SELECT COUNT(*) FROM customer_cart_events WHERE customer_id = ' . $custId)->fetchColumn();
$ok($evt >= 2, 'cart activity events recorded on fresh install');

ob_end_clean();
foreach ($lines as $line) {
    echo $line . PHP_EOL;
}
echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);