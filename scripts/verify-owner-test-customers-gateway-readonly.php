<?php

declare(strict_types=1);

/**
 * Temporary CLI — read-only gateway verification for owner test customer cleanup.
 *
 *   php scripts/verify-owner-test-customers-gateway-readonly.php
 *   php scripts/verify-owner-test-customers-gateway-readonly.php --json
 *
 * Writes: storage/owner-test-customers-gateway-verify.json
 * No database mutations; GET-only gateway calls via RazorpayGateway / CashfreeGateway.
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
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
$basePlan = owner_test_build_cleanup_plan($pdo, $customerIds);

$verifyOrderIds = [];
foreach ($basePlan['retain']['orders_ambiguous'] ?? [] as $row) {
    $verifyOrderIds[(int) $row['id']] = true;
}
$deletableWithRefs = 0;
foreach ($basePlan['delete']['orders_unpaid_test'] ?? [] as $row) {
    $oid = (int) $row['id'];
    $payments = owner_test_live_payments_for_order($pdo, $oid);
    if (owner_test_order_has_gateway_reference($payments)) {
        $verifyOrderIds[$oid] = true;
        ++$deletableWithRefs;
    }
}

$orderVerifications = [];
$ordersById = [];
foreach (owner_test_orders_for_customers($pdo, $customerIds) as $o) {
    $ordersById[(int) $o['id']] = $o;
}

foreach (array_keys($verifyOrderIds) as $orderId) {
    $orderId = (int) $orderId;
    $orderRow = $ordersById[$orderId] ?? null;
    if ($orderRow === null) {
        continue;
    }
    $dbClass = owner_test_classify_order($pdo, $orderId);
    $payments = owner_test_live_payments_for_order($pdo, $orderId);
    $gatewayEvidence = owner_test_fetch_gateway_evidence_for_order($orderRow, $payments);
    $merge = owner_test_merge_db_and_gateway_decisions($dbClass, $gatewayEvidence);
    $orderVerifications[] = [
        'order_id' => $orderId,
        'order_number' => (string) ($orderRow['order_number'] ?? ''),
        'customer_id' => (int) ($orderRow['customer_id'] ?? 0),
        'db_decision' => $dbClass['decision'],
        'db_reasons' => $dbClass['reasons'],
        'gateway_decision' => $gatewayEvidence['gateway_decision'],
        'gateway_reasons' => $gatewayEvidence['gateway_reasons'],
        'gateway_api_errors' => $gatewayEvidence['api_errors'],
        'final_decision' => $merge['final_decision'],
        'final_reasons' => $merge['reasons'],
        'gateway_evidence' => $gatewayEvidence,
        'verified_at_ist' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format(DateTimeInterface::ATOM),
    ];
}

usort($orderVerifications, static fn (array $a, array $b) => $a['order_id'] <=> $b['order_id']);

$mergedPlan = owner_test_build_cleanup_plan_with_gateway_verification($pdo, $customerIds, $orderVerifications);
$snapshotCheck = owner_test_verify_retained_invoice_and_order_snapshots(
    $pdo,
    $customerIds,
    $mergedPlan['retain']['order_ids'] ?? []
);

$blocking = [];
foreach ($orderVerifications as $v) {
    if (($v['gateway_api_errors'] ?? []) !== [] && ($v['final_decision'] ?? '') === 'retain_ambiguous') {
        $blocking[] = 'Order ' . $v['order_number'] . ': gateway API error — retained ambiguous.';
    }
}
if (!$snapshotCheck['address_cleanup_safe']) {
    foreach ($snapshotCheck['issues'] as $issue) {
        $blocking[] = $issue;
    }
}
$expectedVerify = count($verifyOrderIds);
if (count($orderVerifications) < $expectedVerify) {
    $blocking[] = 'Verification incomplete: expected ' . $expectedVerify . ' orders, recorded ' . count($orderVerifications) . '.';
}

$summary = $mergedPlan['order_classification_summary'] ?? [];
$report = [
    'generated_at_ist' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format(DateTimeInterface::ATOM),
    'database' => (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
    'app_env' => App::env(),
    'customer_ids' => $customerIds,
    'verification_scope' => [
        'ambiguous_orders_db' => count($basePlan['retain']['orders_ambiguous'] ?? []),
        'deletable_with_gateway_refs' => $deletableWithRefs,
        'orders_gateway_checked' => count($orderVerifications),
    ],
    'pre_gateway_plan_summary' => $basePlan['order_classification_summary'] ?? [],
    'post_gateway_plan_summary' => $summary,
    'order_verifications' => $orderVerifications,
    'merged_cleanup_plan' => $mergedPlan,
    'retained_document_snapshots' => $snapshotCheck,
    'execution_ready' => $blocking === [],
    'blocking_issues' => $blocking,
    'next_steps' => [
        'audit' => 'php scripts/audit-owner-test-customers-readonly.php',
        'dry_run' => 'php scripts/execute-owner-test-customers-cleanup.php --dry-run --require-gateway-verify',
        'execute' => 'APNI_TOKRI_OWNER_TEST_CLEANUP_BACKUP_ACK=1 APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1 php scripts/execute-owner-test-customers-cleanup.php --execute --require-gateway-verify',
    ],
];

$encoded = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
if ($encoded === false) {
    fwrite(STDERR, "JSON encode failed.\n");
    exit(1);
}

$outPath = owner_test_gateway_verify_json_path();
file_put_contents($outPath, $encoded . PHP_EOL);

if ($jsonStdout) {
    fwrite(STDOUT, $encoded . PHP_EOL);
} else {
    fwrite(STDOUT, "Wrote {$outPath}\n");
    fwrite(STDOUT, sprintf(
        "Pre-gateway:  %d financial, %d ambiguous, %d deletable\n",
        (int) ($basePlan['order_classification_summary']['financial'] ?? 0),
        (int) ($basePlan['order_classification_summary']['ambiguous_retained'] ?? 0),
        (int) ($basePlan['order_classification_summary']['unpaid_test_deletable'] ?? 0)
    ));
    fwrite(STDOUT, sprintf(
        "Post-gateway: %d financial, %d ambiguous, %d deletable (est. %d rows)\n",
        (int) ($summary['financial'] ?? 0),
        (int) ($summary['ambiguous_retained'] ?? 0),
        (int) ($summary['unpaid_test_deletable'] ?? 0),
        (int) ($mergedPlan['delete']['estimated_total_rows'] ?? 0)
    ));
    fwrite(STDOUT, sprintf(
        "Snapshots: %d invoices OK, execution_ready=%s\n",
        (int) ($snapshotCheck['invoices_with_delivery_address_snapshot'] ?? 0),
        $report['execution_ready'] ? 'yes' : 'NO'
    ));
    if ($blocking !== []) {
        fwrite(STDOUT, "Blocking issues:\n");
        foreach ($blocking as $b) {
            fwrite(STDOUT, " - {$b}\n");
        }
    }
}

exit($report['execution_ready'] ? 0 : 2);