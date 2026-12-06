<?php

declare(strict_types=1);

/**
 * Owner test customer cleanup — CLI only; not web-accessible (/scripts/ denied).
 *
 * Default: --dry-run (prints plan counts, no mutations).
 *
 * Execute (after backup + explicit approval):
 *   APNI_TOKRI_OWNER_TEST_CLEANUP_BACKUP_ACK=1 \
 *   APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1 \
 *   php scripts/execute-owner-test-customers-cleanup.php --execute --require-gateway-verify
 *
 * Post-run artifact removal (production docroot):
 *   php scripts/remove-owner-test-cleanup-artifacts.php --execute
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/owner_test_customer_cleanup_lib.php';
require_once __DIR__ . '/includes/owner_test_gateway_verify_lib.php';

owner_test_assert_cli_only();

$execute = in_array('--execute', $argv ?? [], true);
$dryRun = !$execute || in_array('--dry-run', $argv ?? [], true);
$requireGatewayVerify = in_array('--require-gateway-verify', $argv ?? [], true);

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

if ($requireGatewayVerify || $execute) {
    if ($gatewayReport === null) {
        fwrite(STDERR, "ABORT: missing gateway verification. Run:\n  php scripts/verify-owner-test-customers-gateway-readonly.php\n");
        exit(1);
    }
    if (!($gatewayReport['execution_ready'] ?? false)) {
        fwrite(STDERR, "ABORT: gateway verification blocking_issues present (execution_ready=false).\n");
        foreach ($gatewayReport['blocking_issues'] ?? [] as $issue) {
            fwrite(STDERR, " - {$issue}\n");
        }
        exit(1);
    }
    if (!$planBundle['gateway_verified']) {
        fwrite(STDERR, "ABORT: gateway verification JSON invalid or incomplete.\n");
        exit(1);
    }
}

$subCount = owner_test_count_customer_column($pdo, 'customer_subscriptions', $customerIds);
if ($subCount > 0) {
    fwrite(STDERR, "ABORT: {$subCount} customer_subscriptions row(s) present — resolve manually before this script.\n");
    exit(1);
}

$log = static function (string $line) use ($dryRun): void {
    fwrite(STDOUT, ($dryRun ? '[dry-run] ' : '[live] ') . $line . PHP_EOL);
};

$summary = $plan['order_classification_summary'] ?? [];
$log('Customers: ' . implode(',', $customerIds));
$log('Financial orders (retain): ' . (int) ($summary['financial'] ?? 0));
$log('Ambiguous orders (retain): ' . (int) ($summary['ambiguous_retained'] ?? 0));
$log('Unpaid test orders (delete): ' . (int) ($summary['unpaid_test_deletable'] ?? 0));
$log('Estimated deletions: ' . (int) ($plan['delete']['estimated_total_rows'] ?? 0));
if ($planBundle['gateway_verified']) {
    $log('Plan source: gateway-verified merged plan');
}

if ($dryRun) {
    fwrite(STDOUT, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(0);
}

if (getenv('APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE') !== '1') {
    fwrite(STDERR, "Refusing --execute: set APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1\n");
    exit(1);
}
if (getenv('APNI_TOKRI_OWNER_TEST_CLEANUP_BACKUP_ACK') !== '1') {
    fwrite(STDERR, "Refusing --execute: set APNI_TOKRI_OWNER_TEST_CLEANUP_BACKUP_ACK=1 after database backup\n");
    exit(1);
}

$deleteOrderIds = $plan['delete']['order_ids'];
$cartIds = owner_test_cart_ids($pdo, $customerIds);
$contacts = owner_test_customer_contact_refs($pdo, $customerIds);

try {
    Database::transaction(static function (PDO $pdo) use ($customerIds, $deleteOrderIds, $cartIds, $contacts, $log): void {
        $phC = implode(',', array_map('intval', $customerIds));

        // Pending notifications — do not send
        if (owner_test_table_exists($pdo, 'notification_queue')) {
            $clauses = [];
            $params = [];
            if ($contacts['recipient_refs'] !== []) {
                $ph = implode(',', array_fill(0, count($contacts['recipient_refs']), '?'));
                $clauses[] = "recipient_ref IN ({$ph})";
                foreach ($contacts['recipient_refs'] as $r) {
                    $params[] = $r;
                }
            }
            foreach (['emails' => $contacts['emails'], 'mobiles' => $contacts['mobiles']] as $batch) {
                if ($batch === []) {
                    continue;
                }
                $ph = implode(',', array_fill(0, count($batch), '?'));
                $clauses[] = "recipient IN ({$ph})";
                foreach ($batch as $v) {
                    $params[] = $v;
                }
            }
            if ($clauses !== []) {
                $sql = 'DELETE FROM notification_queue WHERE status IN (\'pending\',\'processing\') AND (' . implode(' OR ', $clauses) . ')';
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $log('notification_queue pending removed: ' . $stmt->rowCount());
            }
        }

        $pdo->exec("UPDATE customers SET last_selected_address_id = NULL WHERE id IN ({$phC})");
        $log('customers.last_selected_address_id cleared');

        foreach (['cart_recovery_attributions', 'cart_recovery_reminders', 'customer_cart_events'] as $t) {
            if (!owner_test_table_exists($pdo, $t)) {
                continue;
            }
            $n = $pdo->exec("DELETE FROM `{$t}` WHERE customer_id IN ({$phC})");
            $log("{$t} deleted: " . (int) $n);
        }

        if ($cartIds !== [] && owner_test_table_exists($pdo, 'cart_items')) {
            $phCart = implode(',', array_map('intval', $cartIds));
            $n = $pdo->exec("DELETE FROM cart_items WHERE cart_id IN ({$phCart})");
            $log('cart_items deleted: ' . (int) $n);
        }
        if (owner_test_table_exists($pdo, 'carts')) {
            $n = $pdo->exec("DELETE FROM carts WHERE customer_id IN ({$phC})");
            $log('carts deleted: ' . (int) $n);
        }

        if (owner_test_table_exists($pdo, 'customer_addresses')) {
            $n = $pdo->exec("DELETE FROM customer_addresses WHERE customer_id IN ({$phC})");
            $log('customer_addresses deleted: ' . (int) $n);
        }

        if (owner_test_table_exists($pdo, 'customer_otp_attempts') && $contacts['mobiles'] !== []) {
            $ph = implode(',', array_fill(0, count($contacts['mobiles']), '?'));
            $stmt = $pdo->prepare("DELETE FROM customer_otp_attempts WHERE mobile IN ({$ph})");
            $stmt->execute($contacts['mobiles']);
            $log('customer_otp_attempts deleted: ' . $stmt->rowCount());
        }

        foreach ([
            'customer_remember_tokens',
            'customer_notifications',
            'customer_coupon_assignments',
            'offer_customer_assignments',
            'device_push_registrations',
            'push_notification_logs',
            'product_reviews',
            'meta_capi_events',
        ] as $t) {
            if (!owner_test_table_exists($pdo, $t)) {
                continue;
            }
            $n = $pdo->exec("DELETE FROM `{$t}` WHERE customer_id IN ({$phC})");
            $log("{$t} deleted: " . (int) $n);
        }

        if (owner_test_table_exists($pdo, 'support_tickets')) {
            $n = $pdo->exec("DELETE FROM support_tickets WHERE customer_id IN ({$phC})");
            $log('support_tickets deleted: ' . (int) $n);
        }

        if (owner_test_table_exists($pdo, 'coupon_usages')) {
            if ($deleteOrderIds !== []) {
                $phO = implode(',', array_map('intval', $deleteOrderIds));
                $n = $pdo->exec("DELETE FROM coupon_usages WHERE order_id IN ({$phO})");
                $log('coupon_usages (by deletable order) deleted: ' . (int) $n);
            }
            $phCu = implode(',', array_fill(0, count($customerIds), '?'));
            $stmt = $pdo->prepare("DELETE FROM coupon_usages WHERE customer_id IN ({$phCu}) AND order_id IS NULL");
            $stmt->execute($customerIds);
            $log('coupon_usages (customer orphan) deleted: ' . $stmt->rowCount());
        }

        if ($deleteOrderIds !== []) {
            $phO = implode(',', array_map('intval', $deleteOrderIds));
            $n = $pdo->exec(
                "DELETE FROM orders WHERE id IN ({$phO}) AND customer_id IN ({$phC})"
            );
            $log('orders (unpaid test only) deleted: ' . (int) $n);
        }
    });
} catch (Throwable $e) {
    fwrite(STDERR, 'ROLLBACK: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$after = owner_test_build_cleanup_plan($pdo, $customerIds);
$afterSummary = $after['order_classification_summary'] ?? [];
$log(
    'After — financial: ' . (int) ($afterSummary['financial'] ?? 0)
    . ', ambiguous: ' . (int) ($afterSummary['ambiguous_retained'] ?? 0)
    . ', unpaid test left: ' . (int) ($afterSummary['unpaid_test_deletable'] ?? 0)
);
fwrite(STDOUT, "OK cleanup complete. Run remove-owner-test-cleanup-artifacts.php on production when verified.\n");
exit(0);