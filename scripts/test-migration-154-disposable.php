<?php

declare(strict_types=1);

/**
 * Disposable DB: 1.54.0 upgrade, rollback, re-apply; preserve core commerce rows.
 * php8.3 scripts/run-in-disposable-db.php scripts/test-migration-154-disposable.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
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
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);

$ordersBefore = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
$cartsBefore = (int) $pdo->query('SELECT COUNT(*) FROM carts')->fetchColumn();

require_once $root . '/includes/install/sql_importer.php';
$paidStmt = $pdo->query("SELECT COUNT(*) FROM orders WHERE payment_status = 'paid'");
$paidBefore = (int) $paidStmt->fetchColumn();

InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.54.0_customer_cart_events.sql');
CartActivityService::resetReadyCache();

$ok(CartActivityService::tableReady($pdo), 'migrate: customer_cart_events exists');
$ok(CartActivityService::cleanupColumnsReady($pdo), 'migrate: order cleanup columns exist');
$ok(Install::installedSchemaVersion() === '1.54.0-customer-cart-events', 'schema_version 1.54.0');
$exempt = (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE payment_status = \'paid\' AND cart_lines_cleanup_exempt = 1')->fetchColumn();
$ok($exempt === $paidBefore, 'legacy paid orders marked cleanup exempt');
$ok((int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn() === $ordersBefore, 'orders row count preserved');
$ok((int) $pdo->query('SELECT COUNT(*) FROM carts')->fetchColumn() === $cartsBefore, 'carts row count preserved');

$evtCount = (int) $pdo->query('SELECT COUNT(*) FROM customer_cart_events')->fetchColumn();
$ok($evtCount === 0, 'new migration starts with empty events');

InstallSqlImporter::importFile($pdo, $root . '/database/migrations/rollback/1.54.0_customer_cart_events_rollback.sql');
CartActivityService::resetReadyCache();
$ok(!CartActivityService::tableReady($pdo), 'rollback drops events table');
$ok(Install::installedSchemaVersion() === '1.53.0-customer-last-selected-address', 'rollback schema_version');

$reapply = InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.54.0_customer_cart_events.sql');
CartActivityService::resetReadyCache();
$ok(!empty($reapply['ok']), 're-apply import: ' . (string) ($reapply['message'] ?? 'ok'));
$ok(CartActivityService::tableReady($pdo), 're-apply migration');
$afterReapply = (int) $pdo->query('SELECT COUNT(*) FROM customer_cart_events')->fetchColumn();
$ok($afterReapply === 0, 're-apply does not restore rolled-back events');

$cleanupPaused = AppSettings::get('commerce.cart_cleanup_active');
$ok($cleanupPaused === '0' || $cleanupPaused === 0, 'migration sets cart_cleanup_active=0 for deploy gate');
$pendingBefore = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE payment_status != 'paid'")->fetchColumn();
$anyCust = (int) $pdo->query('SELECT id FROM customers ORDER BY id ASC LIMIT 1')->fetchColumn();
$ok($anyCust > 0, 'fresh disposable has customers for pending-order probe');
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at)
     VALUES (?, ?, ?, 10,0,0,10,?,NOW())'
)->execute(['AT-PEND-MIG-' . bin2hex(random_bytes(2)), $anyCust > 0 ? $anyCust : 1, 'pending', 'pending']);
$pendRow = $pdo->query("SELECT cart_lines_cleanup_exempt FROM orders WHERE payment_status = 'pending' ORDER BY id DESC LIMIT 1")->fetchColumn();
$ok((int) $pendRow === 0, 'pending order not marked cleanup exempt');
$ok((int) $pdo->query("SELECT COUNT(*) FROM orders WHERE payment_status != 'paid'")->fetchColumn() >= $pendingBefore, 'pending orders preserved across migration');

$sv = Install::installedSchemaVersion();
$ok($sv === '1.54.0-customer-cart-events', 'upgrade ends at schema 1.54.0');

echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);