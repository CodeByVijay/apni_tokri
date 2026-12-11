<?php

declare(strict_types=1);

/**
 * Temporary owner-test gateway verification (CLI maintenance only).
 * Read-only gateway APIs; no DB writes; no secrets in output.
 */

require_once __DIR__ . '/owner_test_customer_cleanup_lib.php';

function owner_test_gateway_verify_json_path(): string
{
    return dirname(__DIR__, 2) . '/storage/owner-test-customers-gateway-verify.json';
}

/** @return array<string, mixed>|null */
function owner_test_load_gateway_verification_report(): ?array
{
    $path = owner_test_gateway_verify_json_path();
    if (!is_readable($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    try {
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return null;
    }

    return is_array($data) ? $data : null;
}

/**
 * @return array{plan: array<string, mixed>, report: array<string, mixed>|null, gateway_verified: bool}
 */
function owner_test_cleanup_plan_maybe_gateway_verified(PDO $pdo, array $customerIds): array
{
    $report = owner_test_load_gateway_verification_report();
    if ($report === null) {
        return [
            'plan' => owner_test_build_cleanup_plan($pdo, $customerIds),
            'report' => null,
            'gateway_verified' => false,
        ];
    }
    $verifications = $report['order_verifications'] ?? [];
    if (!is_array($verifications) || $verifications === []) {
        $merged = $report['merged_cleanup_plan'] ?? null;

        return [
            'plan' => is_array($merged)
                ? $merged
                : owner_test_build_cleanup_plan($pdo, $customerIds),
            'report' => $report,
            'gateway_verified' => is_array($merged),
        ];
    }

    return [
        'plan' => owner_test_build_cleanup_plan_with_gateway_verification($pdo, $customerIds, $verifications),
        'report' => $report,
        'gateway_verified' => true,
    ];
}

function owner_test_mask_gateway_id(?string $id): ?string
{
    if ($id === null) {
        return null;
    }
    $id = trim($id);
    if ($id === '') {
        return null;
    }
    $len = strlen($id);
    if ($len <= 8) {
        return '***';
    }

    return substr($id, 0, 4) . '…' . substr($id, -4);
}

/** @param array<string, mixed> $payment */
function owner_test_payment_recorded_environment(array $payment): ?string
{
    $raw = trim((string) ($payment['metadata_json'] ?? ''));
    if ($raw === '') {
        return null;
    }
    try {
        $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($meta)) {
            return null;
        }
        $env = strtolower(trim((string) ($meta['payment_environment'] ?? '')));

        return $env !== '' ? $env : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * @return list<array<string, mixed>>
 */
function owner_test_live_payments_for_order(PDO $pdo, int $orderId): array
{
    if (!owner_test_table_exists($pdo, 'payments')) {
        return [];
    }
    $gatewayIn = owner_test_live_gateway_sql_in();
    $stmt = $pdo->prepare(
        "SELECT id, gateway, status, gateway_order_id, gateway_payment_id, captured_at,
                amount_refunded_inr, metadata_json
         FROM payments WHERE order_id = ? AND gateway IN ({$gatewayIn}) ORDER BY id"
    );
    $stmt->execute([$orderId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function owner_test_order_has_gateway_reference(array $payments): bool
{
    foreach ($payments as $p) {
        if (trim((string) ($p['gateway_order_id'] ?? '')) !== ''
            || trim((string) ($p['gateway_payment_id'] ?? '')) !== '') {
            return true;
        }
    }

    return false;
}

/** @param array<string, mixed> $payment */
function owner_test_sanitize_razorpay_payment(array $payment): array
{
    return [
        'id_masked' => owner_test_mask_gateway_id((string) ($payment['id'] ?? '')),
        'status' => (string) ($payment['status'] ?? ''),
        'amount_paise' => isset($payment['amount']) ? (int) $payment['amount'] : null,
        'captured' => $payment['captured'] ?? null,
        'refund_status' => $payment['refund_status'] ?? null,
    ];
}

/** @param array<string, mixed> $payment */
function owner_test_sanitize_cashfree_payment(array $payment): array
{
    return [
        'cf_payment_id_masked' => owner_test_mask_gateway_id((string) ($payment['cf_payment_id'] ?? $payment['payment_id'] ?? '')),
        'payment_status' => (string) ($payment['payment_status'] ?? ''),
        'is_captured' => $payment['is_captured'] ?? null,
        'payment_amount' => $payment['payment_amount'] ?? null,
    ];
}

/**
 * @param list<array<string, mixed>> $razorpayPayments
 * @return array{has_captured: bool, has_authorized: bool, has_refunded: bool, has_failed: bool, has_in_flight: bool}
 */
function owner_test_razorpay_payment_flags(array $razorpayPayments): array
{
    $flags = [
        'has_captured' => false,
        'has_authorized' => false,
        'has_refunded' => false,
        'has_failed' => false,
        'has_in_flight' => false,
    ];
    foreach ($razorpayPayments as $p) {
        if (!is_array($p)) {
            continue;
        }
        $st = strtolower((string) ($p['status'] ?? ''));
        if ($st === 'captured') {
            $flags['has_captured'] = true;
        } elseif ($st === 'authorized') {
            $flags['has_authorized'] = true;
        } elseif ($st === 'refunded') {
            $flags['has_refunded'] = true;
        } elseif ($st === 'failed') {
            $flags['has_failed'] = true;
        } elseif (in_array($st, ['created', 'pending'], true)) {
            $flags['has_in_flight'] = true;
        } else {
            $flags['has_in_flight'] = true;
        }
    }

    return $flags;
}

/**
 * @return array{
 *   gateway_decision: string,
 *   reasons: list<string>,
 *   api_errors: list<string>,
 *   razorpay?: array<string, mixed>,
 *   cashfree?: array<string, mixed>
 * }
 */
function owner_test_classify_sanitized_gateway_evidence(array $evidence): array
{
    $reasons = [];
    $apiErrors = $evidence['api_errors'] ?? [];
    if (!is_array($apiErrors)) {
        $apiErrors = [];
    }

    $rzFlags = $evidence['razorpay']['payment_flags'] ?? null;
    $cfAnalysis = $evidence['cashfree']['analyze'] ?? null;

    if ($rzFlags !== null && is_array($rzFlags)) {
        if (!empty($rzFlags['has_captured']) || !empty($rzFlags['has_refunded'])) {
            $reasons[] = 'razorpay_captured_or_refunded';
        }
        if (!empty($rzFlags['has_authorized'])) {
            $reasons[] = 'razorpay_authorized';
        }
    }
    if (is_array($cfAnalysis)) {
        if (!empty($cfAnalysis['success'])) {
            $reasons[] = 'cashfree_captured_success';
        }
        if (!empty($cfAnalysis['retryable'])) {
            $reasons[] = 'cashfree_retryable_activity';
        }
    }
    $cfOrderStatus = strtoupper((string) ($evidence['cashfree']['order']['order_status'] ?? ''));
    if (in_array($cfOrderStatus, ['ACTIVE', 'PENDING'], true)) {
        $reasons[] = 'cashfree_order_session_active';
    }

    if ($apiErrors !== []) {
        return [
            'gateway_decision' => 'retain_ambiguous',
            'reasons' => array_values(array_unique(array_merge($reasons, ['gateway_api_error']))),
            'api_errors' => $apiErrors,
        ];
    }

  if ($reasons !== [] && (
        in_array('razorpay_captured_or_refunded', $reasons, true)
        || in_array('razorpay_authorized', $reasons, true)
        || in_array('cashfree_captured_success', $reasons, true)
    )) {
        return [
            'gateway_decision' => 'retain_financial',
            'reasons' => array_values(array_unique($reasons)),
            'api_errors' => [],
        ];
    }

    if ($reasons !== []) {
        return [
            'gateway_decision' => 'retain_ambiguous',
            'reasons' => array_values(array_unique($reasons)),
            'api_errors' => [],
        ];
    }

    $hadRefs = !empty($evidence['had_gateway_references']);
    $rzFailedOnly = is_array($rzFlags)
        && !empty($rzFlags['has_failed'])
        && empty($rzFlags['has_captured'])
        && empty($rzFlags['has_authorized'])
        && empty($rzFlags['has_refunded'])
        && empty($rzFlags['has_in_flight']);
    $cfTerminalFail = is_array($cfAnalysis)
        && empty($cfAnalysis['success'])
        && !empty($cfAnalysis['should_mark_order_failed'])
        && empty($cfAnalysis['retryable']);

    if ($rzFailedOnly || $cfTerminalFail || (!$hadRefs && $reasons === [])) {
        return [
            'gateway_decision' => 'deletable_unpaid_test',
            'reasons' => ['gateway_terminal_unpaid'],
            'api_errors' => [],
        ];
    }

    if ($hadRefs) {
        return [
            'gateway_decision' => 'retain_ambiguous',
            'reasons' => ['gateway_evidence_inconclusive'],
            'api_errors' => [],
        ];
    }

    return [
        'gateway_decision' => 'deletable_unpaid_test',
        'reasons' => ['no_gateway_money_signals'],
        'api_errors' => [],
    ];
}

/**
 * @param array<string, mixed> $orderRow
 * @param list<array<string, mixed>> $payments
 * @return array<string, mixed>
 */
function owner_test_fetch_gateway_evidence_for_order(array $orderRow, array $payments): array
{
    $apiErrors = [];
    $hadRefs = owner_test_order_has_gateway_reference($payments);
    $orderNumber = (string) ($orderRow['order_number'] ?? '');
    $razorpayOrderIds = [];
    $cashfreeEnv = null;

    foreach ($payments as $p) {
        $gw = (string) ($p['gateway'] ?? '');
        if ($gw === 'razorpay') {
            $oid = trim((string) ($p['gateway_order_id'] ?? ''));
            if ($oid !== '') {
                $razorpayOrderIds[$oid] = true;
            }
        }
        if ($gw === 'cashfree' && $cashfreeEnv === null) {
            $cashfreeEnv = owner_test_payment_recorded_environment($p);
        }
    }

    $evidence = [
        'had_gateway_references' => $hadRefs,
        'razorpay' => null,
        'cashfree' => null,
    ];

    if ($razorpayOrderIds !== []) {
        $allSanitized = [];
        $mergedFlags = [
            'has_captured' => false,
            'has_authorized' => false,
            'has_refunded' => false,
            'has_failed' => false,
            'has_in_flight' => false,
        ];
        foreach (array_keys($razorpayOrderIds) as $rzOrderId) {
            $fetch = RazorpayGateway::fetchOrderPayments($rzOrderId);
            if (!$fetch['ok']) {
                $apiErrors[] = 'razorpay:' . ($fetch['error'] ?? 'fetch_failed')
                    . ' (order ' . owner_test_mask_gateway_id($rzOrderId) . ')';
                continue;
            }
            $items = $fetch['payments'] ?? [];
            if (!is_array($items)) {
                $items = [];
            }
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $allSanitized[] = owner_test_sanitize_razorpay_payment($item);
            }
            $flags = owner_test_razorpay_payment_flags($items);
            foreach ($mergedFlags as $k => $v) {
                $mergedFlags[$k] = $v || $flags[$k];
            }
        }
        $evidence['razorpay'] = [
            'order_ids_masked' => array_map(
                static fn (string $id) => owner_test_mask_gateway_id($id),
                array_keys($razorpayOrderIds)
            ),
            'payments' => $allSanitized,
            'payment_flags' => $mergedFlags,
        ];
    }

    $needsCashfree = false;
    foreach ($payments as $p) {
        if ((string) ($p['gateway'] ?? '') === 'cashfree') {
            $needsCashfree = true;
            break;
        }
    }
    if ($needsCashfree && $orderNumber !== '') {
        $orderFetch = CashfreeGateway::fetchOrder($orderNumber, $cashfreeEnv);
        $payFetch = CashfreeGateway::fetchPayments($orderNumber, $cashfreeEnv);
        if (!$orderFetch['ok']) {
            $apiErrors[] = 'cashfree_order:' . ($orderFetch['error'] ?? 'fetch_failed');
        }
        if (!$payFetch['ok']) {
            $apiErrors[] = 'cashfree_payments:' . ($payFetch['error'] ?? 'fetch_failed');
        }
        $cfPayments = $payFetch['ok'] && is_array($payFetch['payments'] ?? null)
            ? $payFetch['payments']
            : [];
        $sanitizedCf = [];
        foreach ($cfPayments as $cp) {
            if (is_array($cp)) {
                $sanitizedCf[] = owner_test_sanitize_cashfree_payment($cp);
            }
        }
        $evidence['cashfree'] = [
            'merchant_order_id' => $orderNumber,
            'recorded_environment' => $cashfreeEnv,
            'order' => $orderFetch['ok'] ? [
                'order_status' => (string) ($orderFetch['order_status'] ?? ''),
                'cf_order_id_masked' => owner_test_mask_gateway_id((string) ($orderFetch['cf_order_id'] ?? '')),
                'order_amount' => $orderFetch['order_amount'] ?? null,
                'environment' => $orderFetch['environment'] ?? null,
            ] : null,
            'payments' => $sanitizedCf,
            'analyze' => $payFetch['ok'] ? CashfreeGateway::analyzeGatewayPayments($cfPayments) : null,
        ];
    }

    $class = owner_test_classify_sanitized_gateway_evidence($evidence);
    $evidence['gateway_decision'] = $class['gateway_decision'];
    $evidence['gateway_reasons'] = $class['reasons'];
    unset($evidence['api_errors']);
    $evidence['api_errors'] = $class['api_errors'];

    return $evidence;
}

/**
 * @param array{decision: string} $dbClass
 * @param array{gateway_decision: string} $gateway
 * @return array{final_decision: string, reasons: list<string>}
 */
function owner_test_merge_db_and_gateway_decisions(array $dbClass, array $gateway): array
{
    $db = (string) ($dbClass['decision'] ?? '');
    $gw = (string) ($gateway['gateway_decision'] ?? 'retain_ambiguous');
    $reasons = [];

    if ($db === 'retain_financial') {
        return ['final_decision' => 'retain_financial', 'reasons' => ['db_financial_lock']];
    }
    if ($gw === 'retain_financial') {
        return ['final_decision' => 'retain_financial', 'reasons' => ['gateway_confirmed_money_movement']];
    }
    if ($gw === 'retain_ambiguous') {
        return ['final_decision' => 'retain_ambiguous', 'reasons' => ['gateway_unresolved_or_api_error']];
    }
    if ($gw === 'deletable_unpaid_test') {
        return ['final_decision' => 'deletable_unpaid_test', 'reasons' => ['gateway_terminal_unpaid_confirmed']];
    }

    return ['final_decision' => $db !== '' ? $db : 'retain_ambiguous', 'reasons' => $reasons];
}

/**
 * @param list<array<string, mixed>> $orderVerifications
 * @return array<string, mixed>
 */
function owner_test_build_cleanup_plan_with_gateway_verification(PDO $pdo, array $customerIds, array $orderVerifications): array
{
    $base = owner_test_build_cleanup_plan($pdo, $customerIds);
    $byOrderId = [];
    foreach ($orderVerifications as $v) {
        $byOrderId[(int) $v['order_id']] = $v;
    }

    $financialOrders = [];
    $ambiguousOrders = [];
    $deleteOrders = [];
    $orders = owner_test_orders_for_customers($pdo, $customerIds);
    foreach ($orders as $o) {
        $oid = (int) $o['id'];
        $dbClass = owner_test_classify_order($pdo, $oid);
        $verify = $byOrderId[$oid] ?? null;
        if ($verify !== null) {
            $final = (string) ($verify['final_decision'] ?? $dbClass['decision']);
            $class = $dbClass + [
                'gateway_verification' => $verify['gateway_evidence'] ?? null,
                'final_decision' => $final,
                'final_reasons' => $verify['final_reasons'] ?? [],
            ];
            $class['decision'] = $final;
        } else {
            $final = (string) $dbClass['decision'];
            $class = $dbClass + ['final_decision' => $final];
        }
        $row = $o + ['classification' => $class];
        if ($final === 'retain_financial') {
            $financialOrders[] = $row;
        } elseif ($final === 'retain_ambiguous') {
            $ambiguousOrders[] = $row;
        } else {
            $deleteOrders[] = $row;
        }
    }

    $retainIds = array_map(static fn (array $r) => (int) $r['id'], array_merge($financialOrders, $ambiguousOrders));
    $deleteIds = array_map(static fn (array $r) => (int) $r['id'], $deleteOrders);

    $base['order_classification_summary'] = [
        'financial' => count($financialOrders),
        'ambiguous_retained' => count($ambiguousOrders),
        'unpaid_test_deletable' => count($deleteOrders),
        'gateway_verified' => true,
    ];
    $base['retain']['orders'] = array_merge($financialOrders, $ambiguousOrders);
    $base['retain']['orders_financial'] = $financialOrders;
    $base['retain']['orders_ambiguous'] = $ambiguousOrders;
    $base['retain']['order_ids'] = $retainIds;
    $base['retain']['counts']['orders_financial'] = count($financialOrders);
    $base['retain']['counts']['orders_ambiguous_retained'] = count($ambiguousOrders);
    $base['retain']['counts']['orders_unpaid_test_deletable'] = count($deleteOrders);
    $base['retain']['counts']['orders_retained_total'] = count($retainIds);
    $base['delete']['orders_unpaid_test'] = $deleteOrders;
    $base['delete']['orders_simulated'] = $deleteOrders;
    $base['delete']['order_ids'] = $deleteIds;

    // Recompute cascade counts for revised delete set.
    $orderChildTables = [
        'order_items', 'order_status_history', 'order_cancellation_events', 'order_stock_restock_events',
        'order_label_print_logs', 'order_cart_cleanup_reservations', 'deliveries', 'delivery_email_logs',
        'delivery_sms_logs', 'delivery_slot_reservations', 'payments', 'payment_completion_exceptions',
        'refund_requests',
    ];
    $deleteCascadeCounts = ['orders' => count($deleteIds)];
    foreach ($orderChildTables as $t) {
        $deleteCascadeCounts[$t] = owner_test_count_order_children($pdo, $deleteIds, $t);
    }
    $deleteCascadeCounts['payment_refunds'] = owner_test_count_payment_refunds_for_orders($pdo, $deleteIds);
    $deleteCascadeCounts['delivery_status_history'] = owner_test_count_delivery_status_history_for_orders($pdo, $deleteIds);
    $base['delete']['order_subgraph_counts'] = $deleteCascadeCounts;
    $nonOrder = $base['delete']['non_order_counts'] ?? [];
    $base['delete']['estimated_total_rows'] = (int) array_sum($nonOrder) + (int) array_sum($deleteCascadeCounts);

    return $base;
}

/**
 * @param list<int> $retainOrderIds
 * @return array<string, mixed>
 */
function owner_test_verify_retained_invoice_and_order_snapshots(PDO $pdo, array $customerIds, array $retainOrderIds): array
{
    $issues = [];
    $invoiceRows = [];
    if (owner_test_table_exists($pdo, 'invoices')) {
        $ph = implode(',', array_map('intval', $customerIds));
        $invoiceRows = $pdo->query(
            "SELECT id, order_id, invoice_number, snapshot_json, snapshot_hash
             FROM invoices WHERE customer_id IN ({$ph}) ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    $okInvoices = 0;
    foreach ($invoiceRows as $inv) {
        $raw = (string) ($inv['snapshot_json'] ?? '');
        $hash = (string) ($inv['snapshot_hash'] ?? '');
        if ($raw === '' || $hash === '') {
            $issues[] = 'Invoice ' . $inv['invoice_number'] . ' missing snapshot_json or snapshot_hash.';
            continue;
        }
        try {
            $snap = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $issues[] = 'Invoice ' . $inv['invoice_number'] . ' snapshot_json invalid JSON.';
            continue;
        }
        if (!is_array($snap)) {
            $issues[] = 'Invoice ' . $inv['invoice_number'] . ' snapshot not an object.';
            continue;
        }
        $addr = $snap['delivery_address'] ?? null;
        $hasAddr = is_array($addr)
            && (
                trim((string) ($addr['formatted'] ?? '')) !== ''
                || (isset($addr['lines']) && is_array($addr['lines']) && $addr['lines'] !== [])
                || trim((string) ($addr['line1'] ?? '')) !== ''
            );
        if (!$hasAddr) {
            $issues[] = 'Invoice ' . $inv['invoice_number'] . ' snapshot missing delivery_address content.';
        } else {
            ++$okInvoices;
        }
    }

    $orderSnapOk = 0;
    $orderSnapChecked = 0;
    if ($retainOrderIds !== [] && owner_test_table_exists($pdo, 'orders')) {
        $in = implode(',', array_map('intval', $retainOrderIds));
        $orderRows = $pdo->query("SELECT id, order_number, delivery_snapshot_json FROM orders WHERE id IN ({$in})")
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $invoicedOrderIds = [];
        foreach ($invoiceRows as $inv) {
            $invoicedOrderIds[(int) $inv['order_id']] = true;
        }
        foreach ($orderRows as $ord) {
            $oid = (int) $ord['id'];
            if (!isset($invoicedOrderIds[$oid])) {
                continue;
            }
            ++$orderSnapChecked;
            $ds = trim((string) ($ord['delivery_snapshot_json'] ?? ''));
            if ($ds === '' || $ds === 'null') {
                $issues[] = 'Order ' . $ord['order_number'] . ' (invoiced) missing orders.delivery_snapshot_json.';
                continue;
            }
            try {
                $decoded = json_decode($ds, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($decoded)) {
                    $issues[] = 'Order ' . $ord['order_number'] . ' delivery_snapshot_json not an object.';
                    continue;
                }
            } catch (Throwable $e) {
                $issues[] = 'Order ' . $ord['order_number'] . ' delivery_snapshot_json invalid JSON.';
                continue;
            }
            ++$orderSnapOk;
        }
    }

    return [
        'invoices_checked' => count($invoiceRows),
        'invoices_with_delivery_address_snapshot' => $okInvoices,
        'invoiced_orders_delivery_snapshot_checked' => $orderSnapChecked,
        'invoiced_orders_delivery_snapshot_ok' => $orderSnapOk,
        'address_cleanup_safe' => $issues === [],
        'issues' => $issues,
        'note' => 'Cleanup deletes customer_addresses only; invoices.snapshot_json and orders.delivery_snapshot_json on retained orders must remain intact.',
    ];
}