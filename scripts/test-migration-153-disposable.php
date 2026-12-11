<?php

declare(strict_types=1);

/**
 * Disposable DB: 1.53.0 upgrade, rollback, re-apply; preserve customer/address/order rows.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-migration-153-disposable.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$pdo = Database::pdo();
$root = dirname(__DIR__);
require_once $root . '/includes/install/sql_importer.php';

$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['9699001122', 'Mig153']);
$cid = (int) $pdo->query("SELECT id FROM customers WHERE mobile='9699001122'")->fetchColumn();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, area, city, state, pincode, is_default) VALUES (?,?,?,?,?,?,?,1)'
)->execute([$cid, 'Home', '1', 'Area', 'Indore', 'MP', '452010']);
$aid = (int) $pdo->lastInsertId();
$ordersBefore = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();

$colBefore = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='last_selected_address_id'"
)->fetchColumn();
if ($colBefore === 0) {
    InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.53.0_customer_last_selected_address.sql');
}
$col = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='last_selected_address_id'"
)->fetchColumn();
$ok($col === 1, 'migrate: last_selected_address_id column exists');
$ok(Install::installedSchemaVersion() === '1.53.0-customer-last-selected-address', 'migrate: schema_version 1.53.0');

$pdo->prepare('UPDATE customers SET last_selected_address_id = ? WHERE id = ?')->execute([$aid, $cid]);
$cust = (int) $pdo->query('SELECT COUNT(*) FROM customers WHERE id=' . $cid)->fetchColumn();
$addr = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE id=' . $aid)->fetchColumn();
$ok($cust === 1 && $addr === 1, 'migrate: customer and address rows intact');

InstallSqlImporter::importFile($pdo, $root . '/database/migrations/rollback/1.53.0_customer_last_selected_address_rollback.sql');
$col2 = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='last_selected_address_id'"
)->fetchColumn();
$ok($col2 === 0, 'rollback: column removed');
$ok((int) $pdo->query('SELECT COUNT(*) FROM customers WHERE id=' . $cid)->fetchColumn() === 1, 'rollback: customer row intact');
$ok((int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE id=' . $aid)->fetchColumn() === 1, 'rollback: address row intact');

InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.53.0_customer_last_selected_address.sql');
$ok(
    (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='last_selected_address_id'"
    )->fetchColumn() === 1,
    're-apply: column restored'
);
$pdo->exec('DELETE FROM customer_addresses WHERE customer_id=' . $cid);
$pdo->exec('DELETE FROM customers WHERE id=' . $cid);
$ok((int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn() === $ordersBefore, 'orders count unchanged');

echo PHP_EOL . 'MIG153_SUMMARY fail=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);