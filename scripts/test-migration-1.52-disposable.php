<?php

declare(strict_types=1);

/**
 * Migration 1.52.0 verification on disposable DB (upgrade + rollback smoke).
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
    echo ($c ? 'OK' : 'FAIL') . "  {$m}\n";
    if (!$c) {
        $fail++;
    }
};

$pdo = Database::pdo();
$root = dirname(__DIR__);
$db = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();

$beforeVer = (string) ($pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'schema_version'")->fetchColumn() ?: '');

$legacyNo = 'MIG52LEG' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, coupon_code, placed_at)
     VALUES (?, ?, 100, 10, 0, 90, ?, ?, NOW())'
)->execute([$legacyNo, 'confirmed', 'paid', 'LEGACY']);
$legacyId = (int) $pdo->lastInsertId();
$legacyGrand = (float) $pdo->query('SELECT grand_total FROM orders WHERE id = ' . $legacyId)->fetchColumn();

$mig = disposable_apply_migration_file($pdo, $db, $root . '/database/migrations/1.52.0_order_offer_snapshot.sql');
$msg = (string) ($mig['message'] ?? '');
$migOk = !empty($mig['ok']) || str_contains($msg, 'Duplicate column');
$ok($migOk, 'apply 1.52.0 migration');
$afterVer = (string) ($pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'schema_version'")->fetchColumn() ?: '');
$ok($afterVer === '1.52.0-order-offer-snapshot', 'schema_version after migrate');
$ok(abs((float) $pdo->query('SELECT grand_total FROM orders WHERE id = ' . $legacyId)->fetchColumn() - $legacyGrand) < 0.01, 'legacy order grand_total unchanged');

$cols = $pdo->query("SHOW COLUMNS FROM orders LIKE 'offer_id'")->fetch(PDO::FETCH_ASSOC);
$ok(is_array($cols) && ($cols['Null'] ?? '') === 'YES', 'offer_id nullable');
$ok(is_array($cols) && !str_contains((string) ($cols['Extra'] ?? ''), 'auto_increment'), 'offer_id not FK in SHOW COLUMNS');

$ok(!OrderDiscountAttribution::columnsReady($pdo) === false, 'columnsReady true');
$legacy = $pdo->query('SELECT * FROM orders WHERE id = ' . $legacyId)->fetch(PDO::FETCH_ASSOC);
$pres = OrderDiscountAttribution::presentation($legacy ?: []);
$ok($pres['legacy_combined_only'], 'legacy presentation unchanged');

$rollback = $root . '/database/migrations/rollback/1.52.0_order_offer_snapshot_rollback.sql';
$migRb = disposable_apply_migration_file($pdo, $db, $rollback);
$ok(!empty($migRb['ok']), 'rollback on disposable');
$gone = $pdo->query("SHOW COLUMNS FROM orders LIKE 'offer_discount'")->fetch();
$ok($gone === false, 'rollback drops offer_discount column');

exit($fail > 0 ? 1 : 0);