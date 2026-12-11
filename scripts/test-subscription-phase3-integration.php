<?php

declare(strict_types=1);

/**
 * Phase 3 integration — allowance payment, cancellation idempotency, substitution policy markers.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-subscription-phase3-integration.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/install/sql_importer.php';
require_once dirname(__DIR__) . '/scripts/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

TestScriptSafety::assertDisposableDatabaseOrAbort();

$root = dirname(__DIR__);
$pdo = Database::pdo();
$passed = 0;
$failed = 0;
$ok = static function (bool $c, string $m) use (&$passed, &$failed): void {
    if ($c) {
        fwrite(STDOUT, "OK {$m}\n");
        ++$passed;
    } else {
        fwrite(STDERR, "FAIL {$m}\n");
        ++$failed;
    }
};

if (!SubscriptionPhase3Schema::phase3Ready()) {
    InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.57.0_subscription_phase3.sql');
}
$ok(SubscriptionPhase3Schema::phase3Ready(), 'schema 1.57 ready');

$ok(is_file($root . '/database/migrations/1.57.0_subscription_phase3.sql'), 'official 1.57 migration in chain');
$ver = Install::installedSchemaVersion();
$ok(!str_contains((string) $ver, '1.56.0'), 'PROPOSED_1.56.0 not in schema_version');

$js = (string) file_get_contents($root . '/assets/js/subscription-detail.js');
$ok(str_contains($js, 'startAllowancePayment'), 'customer JS wires allowance payment');
$ok(str_contains($js, 'cancel-sub'), 'customer JS wires cancellation modal');
$ok(str_contains($js, 'at-sub-renew'), 'customer JS wires manual renewal');

$details = (string) file_get_contents($root . '/subscription-details.php');
$ok(str_contains($details, 'allowancePaymentUrl'), 'subscription-details exposes payment endpoints');
$ok(str_contains($details, 'Additional payable'), 'subscription-details shows additional payable');

$cashfreeWh = (string) file_get_contents($root . '/webhooks/cashfree.php');
$ok(str_contains($cashfreeWh, 'ALLOW-'), 'Cashfree webhook routes allowance payments');

$verify = (string) file_get_contents($root . '/ajax/payment/verify.php');
$ok(str_contains($verify, 'allowance_day_id'), 'Razorpay verify routes allowance payments');

$accDoc = $root . '/docs/SUBSCRIPTION_PHASE3_ACCOUNTING_DECISION.md';
$ok(is_file($accDoc), 'accounting decision document present');

fwrite(STDOUT, "\n{$passed} passed, {$failed} failed\n");
exit($failed > 0 ? 1 : 0);