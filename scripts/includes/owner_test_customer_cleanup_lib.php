<?php

declare(strict_types=1);

/**
 * Owner test customers (mobile 9999955555, 9407005023) — shared audit/cleanup planning.
 * CLI tooling only; not loaded by web bootstrap.
 */

/** @var list<string> */
const OWNER_TEST_MOBILES = ['9999955555', '9407005023'];

/** Production-known IDs (verified 2026-12-06); must match mobile resolution or abort. */
const OWNER_TEST_EXPECTED_IDS = [1, 7];

/** Gateways that can move real money — align with storefront checkout. */
const OWNER_TEST_LIVE_GATEWAYS = ['razorpay', 'cashfree'];

/**
 * Payment row statuses that indicate collected funds or required fiscal retention.
 *
 * @var list<string>
 */
const OWNER_TEST_FINANCIAL_PAYMENT_STATUSES = ['captured', 'reconciliation_required', 'refunded'];

/**
 * In-flight gateway attempts that must not be deleted without gateway verification.
 *
 * @var list<string>
 */
const OWNER_TEST_UNRESOLVED_PAYMENT_STATUSES = ['created', 'pending', 'authorized'];

function owner_test_assert_cli_only(): void
{
    if (PHP_SAPI !== 'cli') {
        if (!headers_sent()) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
        }
        echo "Forbidden: CLI only.\n";
        exit(2);
    }
}

function owner_test_normalize_mobile_digits(string $mobile): string
{
    $digits = preg_replace('/\D+/', '', $mobile) ?? '';

    return strlen($digits) > 10 ? substr($digits, -10) : $digits;
}

function owner_test_table_exists(PDO $pdo, string $table): bool
{
    static $cache = [];
    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
    );
    $stmt->execute([$table]);
    $cache[$table] = (bool) $stmt->fetchColumn();

    return $cache[$table];
}

/**
 * @return array{
 *   ok: bool,
 *   customers: list<array<string, mixed>>,
 *   errors: list<string>,
 *   customer_ids: list<int>
 * }
 */
function owner_test_resolve_customers(PDO $pdo): array
{
    $errors = [];
    $customers = [];
    foreach (OWNER_TEST_MOBILES as $target) {
        $stmt = $pdo->query(
            'SELECT id, mobile, name, email, is_active, created_at, updated_at, last_selected_address_id FROM customers'
        );
        $matches = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (owner_test_normalize_mobile_digits((string) ($row['mobile'] ?? '')) !== $target) {
                continue;
            }
            $matches[] = $row;
        }
        if ($matches === []) {
            $errors[] = "Missing customer for mobile {$target}.";
            continue;
        }
        if (count($matches) > 1) {
            $errors[] = "Duplicate customers for mobile {$target} (" . count($matches) . ' rows).';
            continue;
        }
        $customers[] = $matches[0];
    }
    if ($errors !== []) {
        return ['ok' => false, 'customers' => $customers, 'errors' => $errors, 'customer_ids' => []];
    }
    $ids = array_map(static fn (array $r) => (int) $r['id'], $customers);
    sort($ids);
    $expected = OWNER_TEST_EXPECTED_IDS;
    sort($expected);
    if ($ids !== $expected) {
        $errors[] = 'Resolved customer IDs ' . json_encode($ids) . ' do not match expected ' . json_encode($expected) . '.';
    }

    return ['ok' => $errors === [], 'customers' => $customers, 'errors' => $errors, 'customer_ids' => $ids];
}

/** @param list<int> $customerIds */
function owner_test_customer_contact_refs(PDO $pdo, array $customerIds): array
{
    if ($customerIds === []) {
        return ['mobiles' => [], 'emails' => [], 'recipient_refs' => []];
    }
    $in = implode(',', array_map('intval', $customerIds));
    $rows = $pdo->query(
        "SELECT id, mobile, email FROM customers WHERE id IN ({$in})"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $mobiles = [];
    $emails = [];
    $refs = [];
    foreach ($rows as $r) {
        $refs[] = 'customer:' . (int) $r['id'];
        $mobiles[] = (string) $r['mobile'];
        $mobiles[] = owner_test_normalize_mobile_digits((string) $r['mobile']);
        $em = trim((string) ($r['email'] ?? ''));
        if ($em !== '') {
            $emails[] = $em;
            $emails[] = strtolower($em);
        }
    }

    return [
        'mobiles' => array_values(array_unique(array_filter($mobiles))),
        'emails' => array_values(array_unique($emails)),
        'recipient_refs' => $refs,
    ];
}

function owner_test_live_gateway_sql_in(): string
{
    return "'" . implode("','", OWNER_TEST_LIVE_GATEWAYS) . "'";
}

function owner_test_payment_refund_terminal_success(string $gatewayStatus): bool
{
    return in_array(
        strtolower($gatewayStatus),
        ['processed', 'completed', 'success', 'refunded'],
        true
    );
}

function owner_test_payment_refund_failed(string $gatewayStatus): bool
{
    return in_array(strtolower($gatewayStatus), ['failed', 'cancelled'], true);
}

/**
 * Classify one order using payment rows, refunds, exceptions — not orders.payment_status alone.
 *
 * @return array{
 *   decision: string,
 *   reasons: list<string>,
 *   payment_evidence: array<string, mixed>
 * }
 */
function owner_test_classify_order(PDO $pdo, int $orderId): array
{
    $reasons = [];
    $hasFinancial = false;
    $hasAmbiguous = false;
    $evidence = [
        'invoice_count' => 0,
        'refund_request_count' => 0,
        'open_payment_completion_exceptions' => 0,
        'live_gateway_payments' => [],
        'live_gateway_payment_refunds' => [],
    ];

    if (owner_test_table_exists($pdo, 'invoices')) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoices WHERE order_id = ?');
        $stmt->execute([$orderId]);
        $evidence['invoice_count'] = (int) $stmt->fetchColumn();
        if ($evidence['invoice_count'] > 0) {
            $hasFinancial = true;
            $reasons[] = 'invoice';
        }
    }

    if (owner_test_table_exists($pdo, 'refund_requests')) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM refund_requests WHERE order_id = ?');
        $stmt->execute([$orderId]);
        $evidence['refund_request_count'] = (int) $stmt->fetchColumn();
        if ($evidence['refund_request_count'] > 0) {
            $hasFinancial = true;
            $reasons[] = 'refund_request';
        }
    }

    if (owner_test_table_exists($pdo, 'payment_completion_exceptions')) {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM payment_completion_exceptions WHERE order_id = ? AND status = 'open'"
        );
        $stmt->execute([$orderId]);
        $evidence['open_payment_completion_exceptions'] = (int) $stmt->fetchColumn();
        if ($evidence['open_payment_completion_exceptions'] > 0) {
            $hasAmbiguous = true;
            $reasons[] = 'open_payment_completion_exception';
        }
    }

    $gatewayIn = owner_test_live_gateway_sql_in();
    if (owner_test_table_exists($pdo, 'payments')) {
        $stmt = $pdo->prepare(
            "SELECT id, gateway, status, gateway_order_id, gateway_payment_id, captured_at, amount_refunded_inr
             FROM payments
             WHERE order_id = ? AND gateway IN ({$gatewayIn})
             ORDER BY id"
        );
        $stmt->execute([$orderId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $status = strtolower((string) ($row['status'] ?? ''));
            $capturedAt = $row['captured_at'] ?? null;
            $amountRefunded = (float) ($row['amount_refunded_inr'] ?? 0);
            $hasGatewayRefs = trim((string) ($row['gateway_order_id'] ?? '')) !== ''
                || trim((string) ($row['gateway_payment_id'] ?? '')) !== '';
            $paymentSummary = [
                'payment_id' => (int) $row['id'],
                'gateway' => (string) $row['gateway'],
                'status' => (string) $row['status'],
                'gateway_order_id' => $row['gateway_order_id'],
                'gateway_payment_id' => $row['gateway_payment_id'],
                'captured_at' => $capturedAt,
                'amount_refunded_inr' => $amountRefunded,
            ];
            $evidence['live_gateway_payments'][] = $paymentSummary;

            if (in_array($status, OWNER_TEST_FINANCIAL_PAYMENT_STATUSES, true)
                || ($capturedAt !== null && (string) $capturedAt !== '')
                || $amountRefunded > 0.0) {
                $hasFinancial = true;
                $reasons[] = 'settled_or_captured_live_gateway_payment';
                continue;
            }
            if (in_array($status, OWNER_TEST_UNRESOLVED_PAYMENT_STATUSES, true)) {
                if ($hasGatewayRefs) {
                    $hasAmbiguous = true;
                    $reasons[] = 'unresolved_live_gateway_attempt';
                }
                continue;
            }
            if ($status !== 'failed') {
                $hasAmbiguous = true;
                $reasons[] = 'non_terminal_live_gateway_payment_status';
            }
        }
    }

    if (owner_test_table_exists($pdo, 'payments') && owner_test_table_exists($pdo, 'payment_refunds')) {
        $stmt = $pdo->prepare(
            "SELECT pr.id, pr.gateway_status, pr.amount_inr, pr.completed_at, p.id AS payment_id, p.gateway
             FROM payment_refunds pr
             INNER JOIN payments p ON p.id = pr.payment_id
             WHERE p.order_id = ? AND p.gateway IN ({$gatewayIn})
             ORDER BY pr.id"
        );
        $stmt->execute([$orderId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $gwStatus = (string) ($row['gateway_status'] ?? '');
            $refSummary = [
                'payment_refund_id' => (int) $row['id'],
                'payment_id' => (int) $row['payment_id'],
                'gateway' => (string) $row['gateway'],
                'gateway_status' => $gwStatus,
                'amount_inr' => $row['amount_inr'],
                'completed_at' => $row['completed_at'],
            ];
            $evidence['live_gateway_payment_refunds'][] = $refSummary;
            if (owner_test_payment_refund_terminal_success($gwStatus)) {
                $hasFinancial = true;
                $reasons[] = 'completed_live_gateway_refund';
            } elseif (!owner_test_payment_refund_failed($gwStatus)) {
                $hasAmbiguous = true;
                $reasons[] = 'pending_live_gateway_refund';
            }
        }
    }

    $reasons = array_values(array_unique($reasons));

    if ($hasFinancial) {
        return [
            'decision' => 'retain_financial',
            'reasons' => $reasons !== [] ? $reasons : ['financial_evidence'],
            'payment_evidence' => $evidence,
        ];
    }
    if ($hasAmbiguous) {
        return [
            'decision' => 'retain_ambiguous',
            'reasons' => $reasons !== [] ? $reasons : ['unresolved_financial_evidence'],
            'payment_evidence' => $evidence,
        ];
    }

    return [
        'decision' => 'deletable_unpaid_test',
        'reasons' => ['no_captured_payment_invoice_refund_or_unresolved_gateway_activity'],
        'payment_evidence' => $evidence,
    ];
}

/**
 * Explain zero consent/marketing counts — tables vs legacy registration gaps.
 *
 * @param list<int> $customerIds
 * @return array<string, mixed>
 */
function owner_test_customer_privacy_retention_diagnostics(PDO $pdo, array $customerIds, array $customers): array
{
    $consentTable = owner_test_table_exists($pdo, 'customer_registration_consents');
    $marketingTable = owner_test_table_exists($pdo, 'customer_marketing_preferences');
    $perCustomer = [];
    foreach ($customers as $c) {
        $cid = (int) $c['id'];
        $consents = $consentTable
            ? owner_test_count_customer_column($pdo, 'customer_registration_consents', [$cid])
            : null;
        $marketing = $marketingTable
            ? owner_test_count_customer_column($pdo, 'customer_marketing_preferences', [$cid])
            : null;
        $perCustomer[] = [
            'customer_id' => $cid,
            'mobile' => $c['mobile'] ?? null,
            'created_at' => $c['created_at'] ?? null,
            'customer_registration_consents' => $consents,
            'customer_marketing_preferences' => $marketing,
        ];
    }

    $notes = [];
    if (!$consentTable) {
        $notes[] = 'Table customer_registration_consents missing — counts are zero because the table is absent.';
    }
    if (!$marketingTable) {
        $notes[] = 'Table customer_marketing_preferences missing — counts are zero because the table is absent.';
    }
    if ($consentTable && $marketingTable) {
        $notes[] = 'Consent rows are written on OTP registration when customer_registration_consents exists (migration 1.36.0+).';
        $notes[] = 'Marketing preference rows are created on registration via CustomerMarketingPreferences::applyNewCustomerRegistrationDefaults (migration 1.55.0+).';
        $notes[] = 'Accounts created before those flows, or via admin/seed paths without consent write, legitimately have zero rows — cleanup preserves customers and does not delete these tables.';
        $allZero = true;
        foreach ($perCustomer as $row) {
            if (($row['customer_registration_consents'] ?? 0) > 0 || ($row['customer_marketing_preferences'] ?? 0) > 0) {
                $allZero = false;
                break;
            }
        }
        if ($allZero) {
            $notes[] = 'Both target customers currently have zero consent and zero marketing-preference rows; confirm registration path and migration deploy dates on production (not a cleanup-script counting bug).';
        }
    }

    return [
        'tables' => [
            'customer_registration_consents' => $consentTable,
            'customer_marketing_preferences' => $marketingTable,
        ],
        'per_customer' => $perCustomer,
        'investigation_notes' => $notes,
    ];
}

/** @param list<int> $customerIds */
function owner_test_orders_for_customers(PDO $pdo, array $customerIds): array
{
    if ($customerIds === [] || !owner_test_table_exists($pdo, 'orders')) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($customerIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT id, order_number, customer_id, status, payment_status, grand_total, placed_at
         FROM orders WHERE customer_id IN ({$ph}) ORDER BY id"
    );
    $stmt->execute($customerIds);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** @param list<int> $orderIds */
function owner_test_count_order_children(PDO $pdo, array $orderIds, string $table, string $column = 'order_id'): int
{
    if ($orderIds === [] || !owner_test_table_exists($pdo, $table)) {
        return 0;
    }
    $in = implode(',', array_map('intval', $orderIds));
    return (int) $pdo->query("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` IN ({$in})")->fetchColumn();
}

/** @param list<int> $orderIds */
function owner_test_count_delivery_status_history_for_orders(PDO $pdo, array $orderIds): int
{
    if ($orderIds === []
        || !owner_test_table_exists($pdo, 'delivery_status_history')
        || !owner_test_table_exists($pdo, 'deliveries')) {
        return 0;
    }
    $in = implode(',', array_map('intval', $orderIds));

    return (int) $pdo->query(
        "SELECT COUNT(*) FROM delivery_status_history dsh
         INNER JOIN deliveries d ON d.id = dsh.delivery_id
         WHERE d.order_id IN ({$in})"
    )->fetchColumn();
}

/** @param list<int> $orderIds */
function owner_test_count_payment_refunds_for_orders(PDO $pdo, array $orderIds): int
{
    if ($orderIds === []
        || !owner_test_table_exists($pdo, 'payment_refunds')
        || !owner_test_table_exists($pdo, 'payments')) {
        return 0;
    }
    $in = implode(',', array_map('intval', $orderIds));

    return (int) $pdo->query(
        "SELECT COUNT(*) FROM payment_refunds pr
         INNER JOIN payments p ON p.id = pr.payment_id
         WHERE p.order_id IN ({$in})"
    )->fetchColumn();
}

/** @param list<int> $customerIds */
function owner_test_count_customer_column(PDO $pdo, string $table, array $customerIds, string $column = 'customer_id'): int
{
    if ($customerIds === [] || !owner_test_table_exists($pdo, $table)) {
        return 0;
    }
    $ph = implode(',', array_fill(0, count($customerIds), '?'));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` IN ({$ph})");
    $stmt->execute($customerIds);

    return (int) $stmt->fetchColumn();
}

/** @param list<int> $customerIds */
function owner_test_count_otp(PDO $pdo, array $customerIds): int
{
    if (!owner_test_table_exists($pdo, 'customer_otp_attempts')) {
        return 0;
    }
    $contacts = owner_test_customer_contact_refs($pdo, $customerIds);
  if ($contacts['mobiles'] === []) {
        return 0;
    }
    $ph = implode(',', array_fill(0, count($contacts['mobiles']), '?'));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM customer_otp_attempts WHERE mobile IN ({$ph})");
    $stmt->execute($contacts['mobiles']);

    return (int) $stmt->fetchColumn();
}

/** @param list<int> $customerIds */
function owner_test_count_pending_notifications(PDO $pdo, array $customerIds): int
{
    if (!owner_test_table_exists($pdo, 'notification_queue')) {
        return 0;
    }
    $contacts = owner_test_customer_contact_refs($pdo, $customerIds);
    $clauses = [];
    $params = [];
    if ($contacts['recipient_refs'] !== []) {
        $ph = implode(',', array_fill(0, count($contacts['recipient_refs']), '?'));
        $clauses[] = "recipient_ref IN ({$ph})";
        foreach ($contacts['recipient_refs'] as $r) {
            $params[] = $r;
        }
    }
    if ($contacts['emails'] !== []) {
        $ph = implode(',', array_fill(0, count($contacts['emails']), '?'));
        $clauses[] = "recipient IN ({$ph})";
        foreach ($contacts['emails'] as $e) {
            $params[] = $e;
        }
    }
    if ($contacts['mobiles'] !== []) {
        $ph = implode(',', array_fill(0, count($contacts['mobiles']), '?'));
        $clauses[] = "recipient IN ({$ph})";
        foreach ($contacts['mobiles'] as $m) {
            $params[] = $m;
        }
    }
    if ($clauses === []) {
        return 0;
    }
    $sql = 'SELECT COUNT(*) FROM notification_queue WHERE status IN (\'pending\',\'processing\') AND (' . implode(' OR ', $clauses) . ')';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return (int) $stmt->fetchColumn();
}

/** @param list<int> $customerIds */
function owner_test_cart_ids(PDO $pdo, array $customerIds): array
{
    if (!owner_test_table_exists($pdo, 'carts')) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($customerIds), '?'));
    $stmt = $pdo->prepare("SELECT id FROM carts WHERE customer_id IN ({$ph})");
    $stmt->execute($customerIds);

    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
}

/** @param list<int> $cartIds */
function owner_test_count_cart_items(PDO $pdo, array $cartIds): int
{
    if ($cartIds === [] || !owner_test_table_exists($pdo, 'cart_items')) {
        return 0;
    }
    $in = implode(',', array_map('intval', $cartIds));

    return (int) $pdo->query("SELECT COUNT(*) FROM cart_items WHERE cart_id IN ({$in})")->fetchColumn();
}

/**
 * Full retention/deletion plan with row counts (read-only).
 *
 * @param list<int> $customerIds
 * @return array<string, mixed>
 */
function owner_test_build_cleanup_plan(PDO $pdo, array $customerIds): array
{
    $orders = owner_test_orders_for_customers($pdo, $customerIds);
    $financialOrders = [];
    $ambiguousOrders = [];
    $deleteOrders = [];
    foreach ($orders as $o) {
        $oid = (int) $o['id'];
        $class = owner_test_classify_order($pdo, $oid);
        $row = $o + ['classification' => $class];
        if ($class['decision'] === 'retain_financial') {
            $financialOrders[] = $row;
        } elseif ($class['decision'] === 'retain_ambiguous') {
            $ambiguousOrders[] = $row;
        } else {
            $deleteOrders[] = $row;
        }
    }
    $retainOrders = array_merge($financialOrders, $ambiguousOrders);
    $retainIds = array_map(static fn (array $r) => (int) $r['id'], $retainOrders);
    $deleteIds = array_map(static fn (array $r) => (int) $r['id'], $deleteOrders);

    $orderChildTables = [
        'order_items',
        'order_status_history',
        'order_cancellation_events',
        'order_stock_restock_events',
        'order_label_print_logs',
        'order_cart_cleanup_reservations',
        'deliveries',
        'delivery_email_logs',
        'delivery_sms_logs',
        'delivery_slot_reservations',
        'payments',
        'payment_completion_exceptions',
        'refund_requests',
    ];

    $deleteCascadeCounts = ['orders' => count($deleteIds)];
    foreach ($orderChildTables as $t) {
        $deleteCascadeCounts[$t] = owner_test_count_order_children($pdo, $deleteIds, $t);
    }
    $deleteCascadeCounts['payment_refunds'] = owner_test_count_payment_refunds_for_orders($pdo, $deleteIds);
    $deleteCascadeCounts['delivery_status_history'] = owner_test_count_delivery_status_history_for_orders($pdo, $deleteIds);
    if (owner_test_table_exists($pdo, 'coupon_usages')) {
        $delCoupon = 0;
        if ($deleteIds !== []) {
            $in = implode(',', array_map('intval', $deleteIds));
            $delCoupon += (int) $pdo->query("SELECT COUNT(*) FROM coupon_usages WHERE order_id IN ({$in})")->fetchColumn();
        }
        $ph = implode(',', array_fill(0, count($customerIds), '?'));
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM coupon_usages WHERE customer_id IN ({$ph}) AND order_id IS NULL");
        $stmt->execute($customerIds);
        $delCoupon += (int) $stmt->fetchColumn();
        $deleteCascadeCounts['coupon_usages'] = $delCoupon;
    }

    $cartIds = owner_test_cart_ids($pdo, $customerIds);
    $supportTickets = owner_test_count_customer_column($pdo, 'support_tickets', $customerIds);
    $supportMessages = 0;
    if ($supportTickets > 0 && owner_test_table_exists($pdo, 'support_messages')) {
        $ph = implode(',', array_fill(0, count($customerIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM support_messages sm
             INNER JOIN support_tickets st ON st.id = sm.ticket_id
             WHERE st.customer_id IN ({$ph})"
        );
        $stmt->execute($customerIds);
        $supportMessages = (int) $stmt->fetchColumn();
    }

    $alwaysDeleteCounts = [
        'customer_addresses' => owner_test_count_customer_column($pdo, 'customer_addresses', $customerIds),
        'customer_cart_events' => owner_test_count_customer_column($pdo, 'customer_cart_events', $customerIds),
        'cart_recovery_attributions' => owner_test_count_customer_column($pdo, 'cart_recovery_attributions', $customerIds),
        'cart_recovery_reminders' => owner_test_count_customer_column($pdo, 'cart_recovery_reminders', $customerIds),
        'cart_items' => owner_test_count_cart_items($pdo, $cartIds),
        'carts' => count($cartIds),
        'customer_otp_attempts' => owner_test_count_otp($pdo, $customerIds),
        'customer_remember_tokens' => owner_test_count_customer_column($pdo, 'customer_remember_tokens', $customerIds),
        'customer_notifications' => owner_test_count_customer_column($pdo, 'customer_notifications', $customerIds),
        'customer_coupon_assignments' => owner_test_count_customer_column($pdo, 'customer_coupon_assignments', $customerIds),
        'offer_customer_assignments' => owner_test_count_customer_column($pdo, 'offer_customer_assignments', $customerIds),
        'device_push_registrations' => owner_test_count_customer_column($pdo, 'device_push_registrations', $customerIds),
        'push_notification_logs' => owner_test_count_customer_column($pdo, 'push_notification_logs', $customerIds),
        'product_reviews' => owner_test_count_customer_column($pdo, 'product_reviews', $customerIds),
        'meta_capi_events' => owner_test_count_customer_column($pdo, 'meta_capi_events', $customerIds),
        'notification_queue_pending' => owner_test_count_pending_notifications($pdo, $customerIds),
        'support_tickets' => $supportTickets,
        'support_messages' => $supportMessages,
    ];

    $invoiceCount = 0;
    if (owner_test_table_exists($pdo, 'invoices')) {
        $ph = implode(',', array_fill(0, count($customerIds), '?'));
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE customer_id IN ({$ph})");
        $stmt->execute($customerIds);
        $invoiceCount = (int) $stmt->fetchColumn();
    }
    $retainCounts = [
        'customers' => count($customerIds),
        'customer_registration_consents' => owner_test_count_customer_column($pdo, 'customer_registration_consents', $customerIds),
        'customer_marketing_preferences' => owner_test_count_customer_column($pdo, 'customer_marketing_preferences', $customerIds),
        'orders_financial' => count($financialOrders),
        'orders_ambiguous_retained' => count($ambiguousOrders),
        'orders_unpaid_test_deletable' => count($deleteOrders),
        'orders_retained_total' => count($retainIds),
        'invoices' => $invoiceCount,
    ];

    $retainCounts['payments_on_retained_orders'] = owner_test_count_order_children($pdo, $retainIds, 'payments');
    $retainCounts['refund_requests_on_retained_orders'] = owner_test_count_order_children($pdo, $retainIds, 'refund_requests');

    $deleteTotal = array_sum($alwaysDeleteCounts) + array_sum($deleteCascadeCounts);

    return [
        'order_classification_summary' => [
            'financial' => count($financialOrders),
            'ambiguous_retained' => count($ambiguousOrders),
            'unpaid_test_deletable' => count($deleteOrders),
        ],
        'retain' => [
            'orders' => $retainOrders,
            'orders_financial' => $financialOrders,
            'orders_ambiguous' => $ambiguousOrders,
            'order_ids' => $retainIds,
            'counts' => $retainCounts,
        ],
        'delete' => [
            'orders_unpaid_test' => $deleteOrders,
            'orders_simulated' => $deleteOrders,
            'order_ids' => $deleteIds,
            'order_subgraph_counts' => $deleteCascadeCounts,
            'non_order_counts' => $alwaysDeleteCounts,
            'estimated_total_rows' => $deleteTotal,
        ],
        'post_customer_row_updates' => [
            'clear_last_selected_address_id' => count($customerIds),
        ],
    ];
}