<?php

declare(strict_types=1);

/**
 * Disposable DB: 1.55.0 upgrade, rollback, re-apply.
 * php8.3 scripts/run-in-disposable-db.php scripts/test-migration-155-disposable.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/install/sql_importer.php';

$root = dirname(__DIR__);
$pdo = Database::pdo();
$ok = static function (bool $cond, string $label): void {
    fwrite(STDOUT, ($cond ? 'OK' : 'FAIL') . ": {$label}\n");
    if (!$cond) {
        exit(1);
    }
};

$before = Install::installedSchemaVersion();
foreach (['1.54.0_customer_cart_events.sql', '1.54.1_order_cart_cleanup_reservations.sql'] as $pre) {
    if (!str_contains((string) $before, '1.54') && !str_contains((string) $before, '1.55')) {
        InstallSqlImporter::importFile($pdo, $root . '/database/migrations/' . $pre);
    }
}
if (!CartActivityService::tableReady($pdo)) {
    InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.54.0_customer_cart_events.sql');
}
if (!CartActivityService::cleanupReservationsTableReady($pdo)) {
    InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.54.1_order_cart_cleanup_reservations.sql');
}
$before = Install::installedSchemaVersion();
$ok(
    $before === '1.54.1-order-cart-cleanup-reservations' || $before === '1.54.0-customer-cart-events',
    'prerequisite schema 1.54.x (got ' . (string) $before . ')'
);

$imp = InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.55.0_cart_recovery_phase3.sql');
$ok(!empty($imp['ok']), 'apply 1.55.0' . (empty($imp['message']) ? '' : ' — ' . $imp['message']));
$ok(Install::installedSchemaVersion() === '1.55.0-cart-recovery-phase3', 'schema_version 1.55.0');
$ok(CartRecoverySchema::ready(), 'tables ready');
CartRecoveryTemplateSeeder::ensureDefaults();
$ok(CartRecoveryTemplateRepository::countAll() >= 36, 'seed 36 localized templates');

$rollback = InstallSqlImporter::importFile($pdo, $root . '/database/migrations/rollback/1.55.0_cart_recovery_phase3_rollback.sql');
$ok(!empty($rollback['ok']), 'rollback');
$ok(Install::installedSchemaVersion() === '1.54.1-order-cart-cleanup-reservations', 'rollback schema');

$re = InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.55.0_cart_recovery_phase3.sql');
$ok(!empty($re['ok']), 're-apply 1.55.0');
$ok(Install::installedSchemaVersion() === '1.55.0-cart-recovery-phase3', 'final schema');

echo "ALL_OK\n";
exit(0);