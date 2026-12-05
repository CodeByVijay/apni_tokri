<?php

declare(strict_types=1);

/**
 * Read-only subscription operations for admin. Financial writes stay in Phase 3 services.
 */
final class SubscriptionOperationsService
{
    public static function todayYmd(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(SubscriptionScheduleGenerator::TZ)))->format('Y-m-d');
    }

    public static function tomorrowYmd(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(SubscriptionScheduleGenerator::TZ)))
            ->modify('+1 day')
            ->format('Y-m-d');
    }

    /**
     * @return array<string, int|float|null>
     */
    public static function dashboard(): array
    {
        $empty = [
            'active' => 0,
            'new_today' => 0,
            'paused' => 0,
            'today_deliveries' => 0,
            'tomorrow_deliveries' => 0,
            'attention' => 0,
            'pending_additional' => 0,
            'pending_cancellations' => 0,
            'pending_refunds' => 0,
            'upcoming_renewals' => 0,
            'captured_cash_inr' => null,
        ];
        if (!Install::isSchemaReady()) {
            return $empty;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $today = self::todayYmd();
        $tomorrow = self::tomorrowYmd();
        $empty['active'] = self::count($pdo, "SELECT COUNT(*) FROM customer_subscriptions WHERE status = 'active'");
        $empty['paused'] = self::count($pdo, "SELECT COUNT(*) FROM customer_subscriptions WHERE status = 'paused'");
        $empty['new_today'] = self::count(
            $pdo,
            "SELECT COUNT(*) FROM customer_subscriptions WHERE activated_at IS NOT NULL AND DATE(activated_at) = ?",
            [$today]
        );
        $empty['today_deliveries'] = self::scheduledOn($pdo, $today);
        $empty['tomorrow_deliveries'] = self::scheduledOn($pdo, $tomorrow);
        $empty['attention'] = self::count(
            $pdo,
            "SELECT COUNT(*) FROM subscription_delivery_days d
             INNER JOIN customer_subscriptions cs ON cs.id = d.customer_subscription_id
             WHERE d.delivery_date = ?
               AND cs.status IN ('active', 'paused')
               AND (
                    d.fulfilment_status IN ('failed', 'slot_unavailable', 'awaiting_substitution')
                    OR (d.status = 'scheduled' AND d.basket_status IS NULL)
               )",
            [$today]
        );
        if (SubscriptionPhase3Schema::allowancePaymentsReady()) {
            $empty['pending_additional'] = self::count(
                $pdo,
                "SELECT COUNT(*) FROM subscription_allowance_payments WHERE status IN ('created', 'pending')"
            );
        }
        if (SubscriptionPhase3Schema::cancellationRequestsReady()) {
            $empty['pending_cancellations'] = self::count(
                $pdo,
                "SELECT COUNT(*) FROM subscription_cancellation_requests WHERE status = 'requested'"
            );
        }
        $empty['pending_refunds'] = self::count(
            $pdo,
            "SELECT COUNT(*) FROM payment_refunds
             WHERE subscription_payment_id IS NOT NULL
               AND gateway_status IN ('pending', 'created', 'processing')"
        );
        $empty['upcoming_renewals'] = self::count(
            $pdo,
            "SELECT COUNT(*) FROM customer_subscriptions
             WHERE status IN ('active', 'paused')
               AND (deliveries_remaining <= 2 OR (calendar_end_date IS NOT NULL AND calendar_end_date <= ?))",
            [(new DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d')]
        );
        $cash = $pdo->query(
            "SELECT COALESCE(SUM(amount), 0) FROM subscription_payments WHERE status = 'captured'"
        );
        $empty['captured_cash_inr'] = $cash ? round((float) $cash->fetchColumn(), 2) : null;

        return $empty;
    }

    /**
     * @return array{date: string, counts: array<string, int>, rows: list<array<string, mixed>>}
     */
    public static function daily(string $ymd): array
    {
        $counts = [
            'scheduled' => 0,
            'awaiting_confirmation' => 0,
            'confirmed_baskets' => 0,
            'customized' => 0,
            'awaiting_substitution' => 0,
            'fulfilment_blocked' => 0,
            'orders_confirmed' => 0,
            'orders_preparing' => 0,
            'orders_ready' => 0,
            'orders_out' => 0,
            'orders_delivered' => 0,
            'orders_exception' => 0,
        ];
        if (!Install::isSchemaReady() || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
            return ['date' => $ymd, 'counts' => $counts, 'rows' => []];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            "SELECT d.id AS day_id, d.delivery_date, d.status AS day_status, d.basket_status, d.fulfilment_status,
                    cs.id AS subscription_id, cs.subscription_number, cs.status AS subscription_status,
                    c.name AS customer_name, c.mobile,
                    b.status AS basket_row_status, b.source_type, b.total_inr, b.allowance_inr,
                    o.id AS order_id, o.order_number, o.status AS order_status, o.payment_status, o.delivery_fee,
                    del.id AS delivery_id, del.status AS delivery_status
             FROM subscription_delivery_days d
             INNER JOIN customer_subscriptions cs ON cs.id = d.customer_subscription_id
             INNER JOIN customers c ON c.id = cs.customer_id
             LEFT JOIN subscription_delivery_baskets b ON b.subscription_delivery_day_id = d.id
             LEFT JOIN orders o ON o.id = d.generated_order_id
             LEFT JOIN deliveries del ON del.order_id = o.id
             WHERE d.delivery_date = ?
               AND d.status NOT IN ('skipped', 'cancelled', 'skipped_carry_forward', 'cancelled_exception')
               AND cs.status NOT IN ('cancelled', 'pending_payment', 'payment_failed')
             ORDER BY c.name, cs.subscription_number"
        );
        $stmt->execute([$ymd]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $row) {
            if ((string) $row['day_status'] === 'scheduled') {
                $counts['scheduled']++;
            }
            $basket = (string) ($row['basket_row_status'] ?? '');
            if (in_array($basket, ['suggested', 'draft'], true)) {
                $counts['awaiting_confirmation']++;
            }
            if ($basket === 'confirmed') {
                $counts['confirmed_baskets']++;
            }
            if ((string) ($row['source_type'] ?? '') === 'custom' || (string) ($row['basket_status'] ?? '') === 'custom') {
                $counts['customized']++;
            }
            $fulfil = (string) ($row['fulfilment_status'] ?? '');
            if ($fulfil === 'awaiting_substitution') {
                $counts['awaiting_substitution']++;
            }
            if (in_array($fulfil, ['failed', 'slot_unavailable'], true)) {
                $counts['fulfilment_blocked']++;
            }
            $orderStatus = (string) ($row['order_status'] ?? '');
            if (in_array($orderStatus, [OrderStatus::CONFIRMED, OrderStatus::ACCEPTED], true)) {
                $counts['orders_confirmed']++;
            } elseif ($orderStatus === OrderStatus::PREPARING) {
                $counts['orders_preparing']++;
            } elseif ($orderStatus === OrderStatus::READY) {
                $counts['orders_ready']++;
            } elseif ($orderStatus === OrderStatus::OUT_FOR_DELIVERY) {
                $counts['orders_out']++;
            } elseif ($orderStatus === OrderStatus::DELIVERED) {
                $counts['orders_delivered']++;
            } elseif (in_array($orderStatus, [OrderStatus::DELIVERY_EXCEPTION, OrderStatus::CANCELLED], true)) {
                $counts['orders_exception']++;
            }
        }

        return ['date' => $ymd, 'counts' => $counts, 'rows' => $rows];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function subscribers(string $status, string $query, int $limit = 100): array
    {
        if (!Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $where = ['1=1'];
        $params = [];
        $allowed = ['active', 'paused', 'pending_payment', 'payment_failed', 'completed', 'cancelled'];
        if (in_array($status, $allowed, true)) {
            $where[] = 'cs.status = ?';
            $params[] = $status;
        }
        $q = trim($query);
        if ($q !== '') {
            $like = '%' . AdminServerList::escapeLike($q) . '%';
            $where[] = '(cs.subscription_number LIKE ? OR c.name LIKE ? OR c.mobile LIKE ? OR c.email LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        $sql = 'SELECT cs.*, c.name AS customer_name, c.mobile, c.email,
                       sp.name AS current_plan_name, sp.is_active AS current_plan_active
                FROM customer_subscriptions cs
                INNER JOIN customers c ON c.id = cs.customer_id
                LEFT JOIN subscription_plans sp ON sp.id = cs.subscription_plan_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY cs.activated_at DESC, cs.id DESC
                LIMIT ' . max(1, min(200, $limit));
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function subscriber(int $id): ?array
    {
        if ($id <= 0 || !Install::isSchemaReady()) {
            return null;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT cs.*, c.name AS customer_name, c.mobile, c.email
             FROM customer_subscriptions cs
             INNER JOIN customers c ON c.id = cs.customer_id
             WHERE cs.id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($row);
        $row['snapshot'] = $snapshot;
        $row['net_allowance'] = SubscriptionDeliveryPolicyService::netProductAllowance($snapshot);
        $policy = is_array($snapshot['payment_rules_json']['delivery_policy'] ?? null)
            ? $snapshot['payment_rules_json']['delivery_policy']
            : [];
        $row['purchased_policy_mode'] = (string) ($policy['mode'] ?? '');
        $days = $pdo->prepare(
            'SELECT d.*, b.status AS basket_row_status, b.source_type, b.total_inr, b.allowance_inr,
                    o.order_number, o.status AS order_status, o.payment_status, o.delivery_fee, o.id AS order_id,
                    del.id AS delivery_id
             FROM subscription_delivery_days d
             LEFT JOIN subscription_delivery_baskets b ON b.subscription_delivery_day_id = d.id
             LEFT JOIN orders o ON o.id = d.generated_order_id
             LEFT JOIN deliveries del ON del.order_id = o.id
             WHERE d.customer_subscription_id = ?
             ORDER BY d.delivery_date'
        );
        $days->execute([$id]);
        $row['days'] = $days->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $audit = $pdo->prepare(
            'SELECT action, actor_type, delivery_date, created_at
             FROM subscription_selection_audit
             WHERE customer_subscription_id = ?
             ORDER BY id DESC LIMIT 40'
        );
        $audit->execute([$id]);
        $row['audit'] = $audit->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $row['allowance_payments'] = [];
        if (SubscriptionPhase3Schema::allowancePaymentsReady()) {
            $pay = $pdo->prepare(
                'SELECT id, amount_inr, status, gateway, created_at
                 FROM subscription_allowance_payments
                 WHERE customer_subscription_id = ?
                 ORDER BY id DESC LIMIT 30'
            );
            $pay->execute([$id]);
            $row['allowance_payments'] = $pay->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $row['cancellations'] = [];
        if (SubscriptionPhase3Schema::cancellationRequestsReady()) {
            $can = $pdo->prepare(
                'SELECT id, status, estimated_refund_inr, approved_refund_inr, requested_at
                 FROM subscription_cancellation_requests
                 WHERE customer_subscription_id = ?
                 ORDER BY id DESC LIMIT 10'
            );
            $can->execute([$id]);
            $row['cancellations'] = $can->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function renewals(int $limit = 80): array
    {
        if (!Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $until = (new DateTimeImmutable(self::todayYmd()))->modify('+14 days')->format('Y-m-d');
        $stmt = Database::pdo()->prepare(
            "SELECT cs.id, cs.subscription_number, cs.status, cs.deliveries_remaining, cs.calendar_end_date,
                    cs.price_paid, c.name AS customer_name, c.mobile,
                    sp.name AS plan_name, sp.is_active AS plan_published,
                    (SELECT MAX(delivery_date) FROM subscription_delivery_days d
                      WHERE d.customer_subscription_id = cs.id AND d.status = 'scheduled') AS next_or_last_open
             FROM customer_subscriptions cs
             INNER JOIN customers c ON c.id = cs.customer_id
             LEFT JOIN subscription_plans sp ON sp.id = cs.subscription_plan_id
             WHERE cs.status IN ('active', 'paused')
               AND (cs.deliveries_remaining <= 3 OR (cs.calendar_end_date IS NOT NULL AND cs.calendar_end_date <= ?))
             ORDER BY cs.deliveries_remaining ASC, cs.calendar_end_date ASC
             LIMIT " . max(1, min(200, $limit))
        );
        $stmt->execute([$until]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function planProfitability(): array
    {
        if (!Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $plans = Database::pdo()->query(
            'SELECT id FROM subscription_plans WHERE is_active = 1 ORDER BY sort_order, id'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($plans as $plan) {
            $full = SubscriptionPlanRepository::find((int) $plan['id']);
            if ($full === null) {
                continue;
            }
            foreach (['frequency_config', 'basket_rules_json', 'payment_rules_json', 'skip_pause_policy_json', 'slot_policy_json'] as $jsonKey) {
                if (isset($full[$jsonKey]) && is_string($full[$jsonKey])) {
                    $decoded = json_decode($full[$jsonKey], true);
                    $full[$jsonKey] = is_array($decoded) ? $decoded : [];
                }
            }
            $summary = SubscriptionSmartPricingService::summarizePlan($full);
            $method = (string) ($summary['inputs']['product_cost_method'] ?? '');
            $missing = $summary['missing_cost_coverage'] ?? [];
            $profitKnown = $method !== 'missing' && !in_array('product_cost', $missing, true);
            $out[] = [
                'id' => (int) $plan['id'],
                'name' => (string) ($full['name'] ?? ''),
                'summary' => $summary,
                'profit_known' => $profitKnown,
            ];
        }

        return $out;
    }

    /**
     * Cash collection vs management allocation. Does not create statutory revenue.
     *
     * @return array<string, mixed>
     */
    public static function finance(ReportDateRange $range): array
    {
        $collection = SubscriptionReportService::collectionSummary($range);
        $captured = (float) ($collection['collected_amount_inr'] ?? 0);
        $additional = 0.0;
        $refunded = 0.0;
        $pendingRefunds = 0;
        if (Install::isSchemaReady()) {
            Install::ensureConnection();
            $pdo = Database::pdo();
            if (SubscriptionPhase3Schema::allowancePaymentsReady()) {
                $st = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount_inr), 0) FROM subscription_allowance_payments
                     WHERE status = 'captured' AND created_at >= ? AND created_at < ?"
                );
                $st->execute([$range->sqlStart(), $range->sqlEnd()]);
                $additional = round((float) $st->fetchColumn(), 2);
            }
            $rf = $pdo->prepare(
                "SELECT COALESCE(SUM(amount_inr), 0) FROM payment_refunds
                 WHERE subscription_payment_id IS NOT NULL
                   AND gateway_status IN ('processed', 'completed', 'success')
                   AND created_at >= ? AND created_at < ?"
            );
            $rf->execute([$range->sqlStart(), $range->sqlEnd()]);
            $refunded = round((float) $rf->fetchColumn(), 2);
            $pendingRefunds = self::count(
                $pdo,
                "SELECT COUNT(*) FROM payment_refunds
                 WHERE subscription_payment_id IS NOT NULL
                   AND gateway_status IN ('pending', 'created', 'processing')"
            );
        }
        $completed = SubscriptionReportService::fulfilmentByDeliveryDate(
            $range->inclusiveStartYmd(),
            $range->inclusiveEndYmd()
        );

        return [
            'captured_subscription_inr' => $captured,
            'captured_additional_inr' => $additional,
            'completed_refunds_inr' => $refunded,
            'net_cash_inr' => round($captured + $additional - $refunded, 2),
            'pending_refund_count' => $pendingRefunds,
            'completed_deliveries' => (int) ($completed['delivered_by_schedule_date'] ?? 0),
            'note' => 'Captured subscription payments already include any upfront delivery charge collected with the plan. Those charges are not added again. Generated prepaid delivery orders are not new cash.',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function cronHealth(): array
    {
        $jobs = [
            'cron_auto_confirm_baskets' => 'Automatic basket confirmation',
            'cron_generate_deliveries' => 'Delivery order generation',
            'cron_recover_reservations' => 'Reservation recovery',
        ];
        $out = [];
        $logs = [];
        if (Install::isSchemaReady()) {
            Install::ensureConnection();
            $stmt = Database::pdo()->query(
                "SELECT operation, status, created_at
                 FROM subscription_recovery_log
                 WHERE operation IN ('cron_auto_confirm_baskets', 'cron_generate_deliveries', 'cron_recover_reservations')
                 ORDER BY id DESC LIMIT 400"
            );
            foreach ($stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $row) {
                $op = (string) $row['operation'];
                if (!isset($logs[$op])) {
                    $logs[$op] = ['last_attempt' => null, 'last_success' => null, 'last_status' => null];
                }
                if ($logs[$op]['last_attempt'] === null) {
                    $logs[$op]['last_attempt'] = (string) $row['created_at'];
                    $logs[$op]['last_status'] = (string) $row['status'];
                }
                if ($logs[$op]['last_success'] === null && (string) $row['status'] === 'completed') {
                    $logs[$op]['last_success'] = (string) $row['created_at'];
                }
            }
        }
        foreach ($jobs as $key => $label) {
            $out[] = [
                'key' => $key,
                'label' => $label,
                'last_attempt' => $logs[$key]['last_attempt'] ?? null,
                'last_success' => $logs[$key]['last_success'] ?? null,
                'last_status' => $logs[$key]['last_status'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * Eligible subscribers for a plan on one delivery date. Does not change baskets.
     *
     * @return array{rows: list<array<string, mixed>>, groups: array<string, int>}
     */
    public static function menuImpact(int $planId, string $ymd): array
    {
        if ($planId <= 0 || !Install::isSchemaReady() || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
            return ['rows' => [], 'groups' => []];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "SELECT cs.id, cs.subscription_number, cs.plan_snapshot_json, cs.created_at,
                    c.name AS customer_name,
                    d.id AS day_id, d.basket_status, d.fulfilment_status, d.status AS day_status,
                    b.status AS basket_row_status, b.source_type, b.total_inr
             FROM subscription_delivery_days d
             INNER JOIN customer_subscriptions cs ON cs.id = d.customer_subscription_id
             INNER JOIN customers c ON c.id = cs.customer_id
             LEFT JOIN subscription_delivery_baskets b ON b.subscription_delivery_day_id = d.id
             WHERE cs.subscription_plan_id = ?
               AND d.delivery_date = ?
               AND cs.status IN ('active', 'paused')
               AND d.status = 'scheduled'"
        );
        $stmt->execute([$planId, $ymd]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $groups = [];
        foreach ($rows as &$row) {
            $snap = CustomerSubscriptionRepository::decodeSnapshot($row);
            $net = SubscriptionDeliveryPolicyService::netProductAllowance($snap);
            $row['net_allowance'] = $net;
            $key = number_format($net, 2, '.', '');
            $groups[$key] = ($groups[$key] ?? 0) + 1;
            unset($row['plan_snapshot_json']);
        }
        unset($row);

        return ['rows' => $rows, 'groups' => $groups];
    }

    /**
     * @param list<mixed> $params
     */
    private static function count(PDO $pdo, string $sql, array $params = []): int
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            return (int) $stmt->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    private static function scheduledOn(PDO $pdo, string $ymd): int
    {
        return self::count(
            $pdo,
            "SELECT COUNT(*) FROM subscription_delivery_days d
             INNER JOIN customer_subscriptions cs ON cs.id = d.customer_subscription_id
             WHERE d.delivery_date = ? AND d.status = 'scheduled' AND cs.status IN ('active', 'paused')",
            [$ymd]
        );
    }
}
