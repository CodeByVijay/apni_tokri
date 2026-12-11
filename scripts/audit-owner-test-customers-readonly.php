<?php

declare(strict_types=1);

/**
 * Read-only audit — owner test customers (ids 1 & 7 by mobile).
 *
 *   php scripts/audit-owner-test-customers-readonly.php
 *   php scripts/audit-owner-test-customers-readonly.php --json
 *
 * Output: storage/owner-test-customers-cleanup-dry-run.json
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/owner_test_customer_cleanup_lib.php';
require_once __DIR__ . '/includes/owner_test_gateway_verify_lib.php';

owner_test_assert_cli_only();

$jsonStdout = in_array('--json', $argv ?? [], true);

$pdo = Database::pdo();
$resolved = owner_test_resolve_customers($pdo);
if (!$resolved['ok']) {
    fwrite(STDERR, "ABORT: customer resolution failed:\n");
    foreach ($resolved['errors'] as $e) {
        fwrite(STDERR, " - {$e}\n");
    }
    exit(1);
}

$customerIds = $resolved['customer_ids'];
$planBundle = owner_test_cleanup_plan_maybe_gateway_verified($pdo, $customerIds);
$plan = $planBundle['plan'];
$gatewayReport = $planBundle['report'];
$privacyDiagnostics = owner_test_customer_privacy_retention_diagnostics($pdo, $customerIds, $resolved['customers']);

$otherCustomerOrderTouch = 0;
if (owner_test_table_exists($pdo, 'orders')) {
    $ph = implode(',', array_map('intval', $customerIds));
    $allTargetOrders = array_merge($plan['retain']['order_ids'], $plan['delete']['order_ids']);
    if ($allTargetOrders !== []) {
        $oin = implode(',', array_map('intval', $allTargetOrders));
        $otherCustomerOrderTouch = (int) $pdo->query(
            "SELECT COUNT(*) FROM orders WHERE id IN ({$oin}) AND customer_id NOT IN ({$ph})"
        )->fetchColumn();
    }
}

$report = [
    'generated_at_ist' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format(DateTimeInterface::ATOM),
    'database' => (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
    'app_env' => App::env(),
    'database_role' => (string) (App::config()['database']['role'] ?? ''),
    'policy' => [
        'preserve_accounts' => true,
        'preserve_invoices' => true,
        'preserve_captured_payments_invoices_refunds_and_financial_records' => true,
        'retain_ambiguous_or_unresolved_gateway_activity' => true,
        'delete_unpaid_test_orders_only_after_payment_evidence_review' => true,
        'clear_addresses_carts_recovery_support_test_otp_sessions' => true,
        'cancel_pending_notifications' => true,
        'no_sequence_or_auto_increment_reset' => true,
        'no_inventory_restock' => true,
    ],
    'customers' => $resolved['customers'],
    'order_classification_summary' => $plan['order_classification_summary'],
    'retention' => $plan['retain'],
    'deletion' => $plan['delete'],
    'customer_privacy_retention' => $privacyDiagnostics,
    'gateway_verification' => $gatewayReport !== null ? [
        'source' => owner_test_gateway_verify_json_path(),
        'applied_to_plan' => $planBundle['gateway_verified'],
        'execution_ready' => $gatewayReport['execution_ready'] ?? false,
        'post_gateway_plan_summary' => $gatewayReport['post_gateway_plan_summary'] ?? null,
        'retained_document_snapshots' => $gatewayReport['retained_document_snapshots'] ?? null,
        'blocking_issues' => $gatewayReport['blocking_issues'] ?? [],
    ] : [
        'applied_to_plan' => false,
        'note' => 'Run php scripts/verify-owner-test-customers-gateway-readonly.php before execute.',
    ],
    'customer_row_updates' => $plan['post_customer_row_updates'],
    'safety' => [
        'orders_outside_customer_scope' => $otherCustomerOrderTouch,
        'other_customers_touched' => $otherCustomerOrderTouch > 0 ? 'STOP' : 'none_expected',
    ],
    'execution' => [
        'backup_required' => true,
        'execute_env' => 'APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1',
        'backup_ack_env' => 'APNI_TOKRI_OWNER_TEST_CLEANUP_BACKUP_ACK=1',
        'gateway_verify_cmd' => 'php scripts/verify-owner-test-customers-gateway-readonly.php',
        'dry_run_cmd' => 'php scripts/execute-owner-test-customers-cleanup.php --dry-run --require-gateway-verify',
        'execute_cmd' => 'APNI_TOKRI_OWNER_TEST_CLEANUP_BACKUP_ACK=1 APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1 php scripts/execute-owner-test-customers-cleanup.php --execute --require-gateway-verify',
    ],
];

$encoded = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
if ($encoded === false) {
    fwrite(STDERR, "JSON encode failed.\n");
    exit(1);
}

if ($jsonStdout) {
    fwrite(STDOUT, $encoded . PHP_EOL);
} else {
    $outPath = dirname(__DIR__) . '/storage/owner-test-customers-cleanup-dry-run.json';
    file_put_contents($outPath, $encoded . PHP_EOL);
    fwrite(STDOUT, "Wrote {$outPath}\n");
    $summary = $plan['order_classification_summary'] ?? [];
    fwrite(STDOUT, sprintf(
        "Orders: %d financial (retain), %d ambiguous (retain), %d unpaid test (deletable)\n",
        (int) ($summary['financial'] ?? 0),
        (int) ($summary['ambiguous_retained'] ?? 0),
        (int) ($summary['unpaid_test_deletable'] ?? 0)
    ));
    fwrite(STDOUT, sprintf(
        "Retention: %d invoices, %d consents, %d marketing prefs (customer rows preserved)\n",
        (int) ($plan['retain']['counts']['invoices'] ?? 0),
        (int) ($plan['retain']['counts']['customer_registration_consents'] ?? 0),
        (int) ($plan['retain']['counts']['customer_marketing_preferences'] ?? 0)
    ));
    fwrite(STDOUT, sprintf(
        "Deletion (estimated rows): %d (incl. %d unpaid test orders)\n",
        (int) ($plan['delete']['estimated_total_rows'] ?? 0),
        count($plan['delete']['order_ids'])
    ));
    if ($planBundle['gateway_verified']) {
        fwrite(STDOUT, "Gateway verification: applied to plan (see gateway_verification in JSON).\n");
        fwrite(STDOUT, sprintf(
            "execution_ready=%s\n",
            ($gatewayReport['execution_ready'] ?? false) ? 'yes' : 'NO'
        ));
    } else {
        fwrite(STDOUT, "Gateway verification: not loaded — run verify-owner-test-customers-gateway-readonly.php\n");
    }
    if (($privacyDiagnostics['investigation_notes'] ?? []) !== []) {
        fwrite(STDOUT, "Privacy row notes:\n");
        foreach ($privacyDiagnostics['investigation_notes'] as $note) {
            fwrite(STDOUT, " - {$note}\n");
        }
    }
}

exit(0);