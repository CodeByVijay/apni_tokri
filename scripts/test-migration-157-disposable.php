<?php

declare(strict_types=1);

/**
 * Disposable DB: 1.57.0 upgrade, rollback guard, re-apply, schema objects.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-migration-157-disposable.php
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
if (!str_contains((string) $before, '1.57')) {
    if (!str_contains((string) $before, '1.55')) {
        foreach (['1.54.0_customer_cart_events.sql', '1.54.1_order_cart_cleanup_reservations.sql', '1.55.0_cart_recovery_phase3.sql'] as $pre) {
            InstallSqlImporter::importFile($pdo, $root . '/database/migrations/' . $pre);
        }
    }
    if (!SubscriptionPhase3Schema::phase3Ready()) {
        $imp = InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.57.0_subscription_phase3.sql');
        $ok(!empty($imp['ok']), 'apply 1.57.0' . (empty($imp['message']) ? '' : ' — ' . $imp['message']));
    }
}

$ok(Install::installedSchemaVersion() === '1.57.0-subscription-phase3', 'schema_version 1.57.0');
$ok(SubscriptionPhase3Schema::phase3Ready(), 'phase3 tables and basket columns');
$ok(
    (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscription_allowance_payments'")->fetchColumn() === 1,
    'subscription_allowance_payments exists'
);
$ok(
    (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscription_cancellation_requests'")->fetchColumn() === 1,
    'subscription_cancellation_requests exists'
);

$rollback = InstallSqlImporter::importFile($pdo, $root . '/database/migrations/rollback/1.57.0_subscription_phase3_rollback.sql');
$ok(!empty($rollback['ok']), 'rollback without captured allowance payments');
$ok(Install::installedSchemaVersion() === '1.55.0-cart-recovery-phase3', 'rollback schema 1.55');
SubscriptionPhase3Schema::resetDetectionCache();
$ok(!SubscriptionPhase3Schema::phase3Ready(), 'phase3 not ready after rollback');

$re = InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.57.0_subscription_phase3.sql');
$ok(!empty($re['ok']), 're-apply 1.57.0');
$ok(Install::installedSchemaVersion() === '1.57.0-subscription-phase3', 'final schema 1.57.0');

echo "ALL_OK\n";
exit(0);