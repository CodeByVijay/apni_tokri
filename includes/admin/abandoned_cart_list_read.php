<?php

declare(strict_types=1);

/** Batched abandoned-cart dashboard read (no per-row full snapshot). */
final class AbandonedCartListReadService
{
    private static int $lastQueryCount = 0;

    public static function lastQueryCount(): int
    {
        return self::$lastQueryCount;
    }

    /**
     * @return array{kpis: array<string, mixed>, rows: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int, query_count: int}
     */
    public static function listPage(
        int $page,
        int $perPage,
        string $search,
        string $filterKind,
        string $sort,
        string $dir
    ): array {
        self::$lastQueryCount = 0;
        $empty = [
            'kpis' => self::emptyKpis(),
            'rows' => [],
            'total' => 0,
            'page' => 1,
            'per_page' => $perPage,
            'total_pages' => 1,
            'query_count' => 0,
        ];
        if (!CartRecoverySchema::ready() || !CommerceGateway::useDatabase()) {
            return $empty;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $perPage = max(1, min(50, $perPage));
        $page = max(1, $page);

        $candidates = self::loadCandidateCustomers($pdo, $search);
        self::$lastQueryCount++;

        $enriched = [];
        foreach ($candidates as $c) {
            $customerId = (int) ($c['customer_id'] ?? 0);
            if ($customerId <= 0) {
                continue;
            }
            $row = self::buildLightRow($pdo, $c);
            $class = AbandonedCartEligibilityService::classifyRow($row);
            $row['eligibility_kind'] = $class['kind'];
            $row['eligible_for_send'] = $class['eligible'];
            $row['ineligibility_reasons'] = $class['reasons'];
            if ($filterKind !== '' && $filterKind !== 'all' && $row['eligibility_kind'] !== $filterKind) {
                continue;
            }
            $enriched[] = $row;
        }

        $sortMap = [
            'activity' => 'last_activity_at',
            'merchandise' => 'purchasable_merchandise_inr',
            'customer' => 'customer_name',
        ];
        $sortKey = AdminServerList::resolveSort($sort, $sortMap, 'activity');
        usort($enriched, static function (array $a, array $b) use ($sortKey, $dir): int {
            $av = $a[$sortKey] ?? '';
            $bv = $b[$sortKey] ?? '';
            $cmp = is_numeric($av) && is_numeric($bv) ? $av <=> $bv : strcmp((string) $av, (string) $bv);

            return strtolower($dir) === 'asc' ? $cmp : -$cmp;
        });

        $total = count($enriched);
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;
        $pageSlice = array_slice($enriched, $offset, $perPage);
        $pageRows = [];
        foreach ($pageSlice as $light) {
            $pageRows[] = self::hydrateRowWithSnapshot($pdo, $light);
        }

        return [
            'kpis' => self::computeKpis($enriched),
            'rows' => $pageRows,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
            'query_count' => self::$lastQueryCount,
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public static function enrichmentFromSnapshot(int $customerId, array $snapshot): array
    {
        $pdo = Database::pdo();
        $cartId = (int) ($snapshot['primary_cart_id'] ?? 0);
        $lastAt = $cartId > 0
            ? AbandonedCartEligibilityService::lastMeaningfulActivityAt($customerId, $cartId, $pdo)
            : null;

        return [
            'customer_id' => $customerId,
            'cart_id' => $cartId,
            'line_count' => count($snapshot['lines'] ?? []) ?: (int) ($snapshot['summary']['distinct_variants'] ?? 0),
            'purchasable_merchandise_inr' => (float) ($snapshot['summary']['merchandise_subtotal_inr']
                ?? $snapshot['summary']['merchandise_subtotal'] ?? 0),
            'inactivity_met' => AbandonedCartEligibilityService::inactivityThresholdMet($lastAt),
            'last_activity_at' => $lastAt,
            'pending_paid_cleanup' => !empty($snapshot['pending_paid_cleanup']),
            'recently_contacted' => self::recentlyContacted($pdo, $customerId),
            'has_attribution' => false,
            'open_order_id' => 0,
            'open_order_payment_eligible' => false,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function loadCandidateCustomers(PDO $pdo, string $search): array
    {
        $params = [];
        $where = 'cu.is_active = 1 AND c.customer_id IS NOT NULL';
        if ($search !== '') {
            $like = '%' . AdminServerList::escapeLike($search) . '%';
            $where .= ' AND (cu.name LIKE ? OR cu.email LIKE ? OR cu.mobile LIKE ?)';
            $params = [$like, $like, $like];
        }
        $sql = "SELECT cu.id AS customer_id, cu.name AS customer_name, cu.email, cu.mobile,
                pc.id AS primary_cart_id,
                (SELECT COUNT(*) FROM cart_items ci WHERE ci.cart_id = pc.id) AS line_count
            FROM customers cu
            INNER JOIN carts pc ON pc.customer_id = cu.id
              AND pc.id = (SELECT c2.id FROM carts c2 WHERE c2.customer_id = cu.id ORDER BY c2.id ASC LIMIT 1)
            INNER JOIN carts c ON c.customer_id = cu.id
            WHERE {$where}
            GROUP BY cu.id, pc.id
            HAVING line_count > 0 OR EXISTS (
                SELECT 1 FROM orders o
                WHERE o.customer_id = cu.id
                  AND o.payment_status = 'pending'
                  AND o.status IN ('pending_payment', 'payment_failed')
                  AND o.placed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            )";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @param array<string, mixed> $c */
    private static function buildLightRow(PDO $pdo, array $c): array
    {
        $customerId = (int) ($c['customer_id'] ?? 0);
        $cartId = (int) ($c['primary_cart_id'] ?? 0);
        $merch = self::estimateMerchandiseInr($pdo, $cartId);
        $lastAt = $cartId > 0
            ? AbandonedCartEligibilityService::lastMeaningfulActivityAt($customerId, $cartId, $pdo)
            : null;
        $row = [
            'customer_id' => $customerId,
            'customer_name' => (string) ($c['customer_name'] ?? ''),
            'email' => (string) ($c['email'] ?? ''),
            'mobile' => (string) ($c['mobile'] ?? ''),
            'cart_id' => $cartId,
            'line_count' => (int) ($c['line_count'] ?? 0),
            'purchasable_merchandise_inr' => $merch,
            'inactivity_met' => AbandonedCartEligibilityService::inactivityThresholdMet($lastAt),
            'last_activity_at' => $lastAt,
            'pending_paid_cleanup' => self::pendingPaidCleanup($pdo, $customerId),
            'recently_contacted' => self::recentlyContacted($pdo, $customerId),
            'has_attribution' => self::hasRecentAttribution($pdo, $customerId),
            'last_reminder_at' => self::lastReminderAt($pdo, $customerId),
            'reminder_count' => self::reminderCount($pdo, $customerId),
        ];
        $row['order_payment_label'] = self::orderPaymentLabel($pdo, $customerId, $row);
        $row['recovery_kind'] = !empty($row['open_order_payment_eligible']) ? 'checkout_payment' : 'merchandise_cart';

        return $row;
    }

    /** @param array<string, mixed> $light */
    private static function hydrateRowWithSnapshot(PDO $pdo, array $light): array
    {
        $customerId = (int) ($light['customer_id'] ?? 0);
        $snapshot = AdminCustomerCartReadService::snapshotForCustomer($customerId);
        self::$lastQueryCount += AdminCustomerCartReadService::lastQueryCount();
        $light['duplicate_carts'] = !empty($snapshot['duplicate_carts']);
        $light['summary'] = $snapshot['summary'] ?? [];
        $light['lines_preview'] = array_slice($snapshot['lines'] ?? [], 0, 4);
        $light['savings_inr'] = (float) ($snapshot['summary']['total_customer_savings'] ?? 0);
        $light['purchasable_merchandise_inr'] = (float) ($snapshot['summary']['merchandise_subtotal_inr']
            ?? $snapshot['summary']['merchandise_subtotal'] ?? $light['purchasable_merchandise_inr'] ?? 0);

        return $light;
    }

    private static function estimateMerchandiseInr(PDO $pdo, int $cartId): float
    {
        if ($cartId <= 0) {
            return 0.0;
        }
        self::$lastQueryCount++;
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(ci.quantity * COALESCE(NULLIF(v.sale_price, 0), v.price)), 0)
             FROM cart_items ci
             INNER JOIN product_variants v ON v.id = ci.variant_id
             INNER JOIN products p ON p.id = v.product_id AND p.status = ? AND v.is_active = 1
             WHERE ci.cart_id = ?'
        );
        $stmt->execute(['published', $cartId]);

        return (float) $stmt->fetchColumn();
    }

    private static function pendingPaidCleanup(PDO $pdo, int $customerId): bool
    {
        if (!CartActivityService::cleanupPendingColumnReady($pdo)) {
            return false;
        }
        self::$lastQueryCount++;
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM orders
             WHERE customer_id = ? AND payment_status = ? AND cart_lines_cleanup_pending = 1 LIMIT 1'
        );
        $stmt->execute([$customerId, 'paid']);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private static function computeKpis(array $rows): array
    {
        $abandoned = 0;
        $merch = 0.0;
        $contacted = 0;
        foreach ($rows as $r) {
            if (($r['eligibility_kind'] ?? '') === AbandonedCartEligibilityService::KIND_MERCHANDISE_ABANDONED) {
                $abandoned++;
                $merch += (float) ($r['purchasable_merchandise_inr'] ?? 0);
            }
            if ((int) ($r['reminder_count'] ?? 0) > 0) {
                $contacted++;
            }
        }
        $attr = self::attributionKpis();

        return [
            'abandoned_count' => $abandoned,
            'potential_merchandise_inr' => round($merch, 2),
            'contacted_customers' => $contacted,
            'attributed_carts' => (int) ($attr['count'] ?? 0),
            'attributed_revenue_inr' => (float) ($attr['merchandise_inr'] ?? 0),
        ];
    }

    /** @return array<string, mixed> */
    private static function attributionKpis(): array
    {
        if (!CartRecoverySchema::ready()) {
            return ['count' => 0, 'merchandise_inr' => 0.0];
        }
        Install::ensureConnection();
        self::$lastQueryCount++;
        $stmt = Database::pdo()->query(
            'SELECT COUNT(*) AS c, COALESCE(SUM(attributed_merchandise_inr), 0) AS m FROM cart_recovery_attributions'
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return ['count' => (int) ($row['c'] ?? 0), 'merchandise_inr' => (float) ($row['m'] ?? 0)];
    }

    private static function orderPaymentLabel(PDO $pdo, int $customerId, array &$row): string
    {
        self::$lastQueryCount++;
        $stmt = $pdo->prepare(
            "SELECT id, status, payment_status, order_number FROM orders
             WHERE customer_id = ? AND payment_status = 'pending'
               AND status IN ('pending_payment', 'payment_failed')
             ORDER BY placed_at DESC LIMIT 1"
        );
        $stmt->execute([$customerId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            return '—';
        }
        $row['open_order_id'] = (int) ($order['id'] ?? 0);
        $row['open_order_status'] = (string) ($order['status'] ?? '');
        Install::ensureConnection();
        $full = Database::pdo()->prepare('SELECT * FROM orders WHERE id = ? LIMIT 1');
        $full->execute([(int) $order['id']]);
        $orderRow = $full->fetch(PDO::FETCH_ASSOC);
        $row['open_order_payment_eligible'] = is_array($orderRow)
            && !empty(PaymentService::storefrontPaymentEligibility($orderRow)['eligible']);
        if ($row['open_order_status'] === 'payment_failed') {
            return 'Failed payment (retry may be available)';
        }

        return 'Unpaid order ' . (string) ($order['order_number'] ?? '');
    }

    private static function recentlyContacted(PDO $pdo, int $customerId): bool
    {
        if (!CartRecoverySchema::ready()) {
            return false;
        }
        $combinedH = CartRecoverySettings::combinedFrequencyHours();
        if ($combinedH > 0) {
            self::$lastQueryCount++;
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM cart_recovery_reminders
                 WHERE customer_id = ? AND status NOT IN ('cancelled', 'failed')
                   AND created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)"
            );
            $stmt->execute([$customerId, $combinedH]);
            if ((int) $stmt->fetchColumn() > 0) {
                return true;
            }
        }
        $needsEmail = CartRecoverySettings::channelEmailEnabled();
        $needsWa = CartRecoverySettings::channelWhatsappEnabled();
        if (!$needsEmail && !$needsWa) {
            return true;
        }
        if ($needsEmail && !self::channelInCooldown($pdo, $customerId, 'email')) {
            return false;
        }
        if ($needsWa && !self::channelInCooldown($pdo, $customerId, 'whatsapp_compose')) {
            return false;
        }

        return $needsEmail || $needsWa;
    }

    private static function channelInCooldown(PDO $pdo, int $customerId, string $channel): bool
    {
        $hours = $channel === 'whatsapp_compose'
            ? CartRecoverySettings::cooldownWhatsappHours()
            : CartRecoverySettings::cooldownEmailHours();
        if ($hours <= 0) {
            return false;
        }
        self::$lastQueryCount++;
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM cart_recovery_reminders
             WHERE customer_id = ? AND channel = ? AND status NOT IN ('cancelled', 'failed')
               AND created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)"
        );
        $stmt->execute([$customerId, $channel, $hours]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private static function lastReminderAt(PDO $pdo, int $customerId): ?string
    {
        if (!CartRecoverySchema::ready()) {
            return null;
        }
        self::$lastQueryCount++;
        $stmt = $pdo->prepare(
            'SELECT MAX(COALESCE(sent_at, created_at)) FROM cart_recovery_reminders WHERE customer_id = ?'
        );
        $stmt->execute([$customerId]);
        $v = $stmt->fetchColumn();

        return is_string($v) && $v !== '' ? $v : null;
    }

    private static function reminderCount(PDO $pdo, int $customerId): int
    {
        if (!CartRecoverySchema::ready()) {
            return 0;
        }
        self::$lastQueryCount++;
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM cart_recovery_reminders
             WHERE customer_id = ? AND status IN ('sent','smtp_accepted','compose_opened','manually_confirmed','queued')"
        );
        $stmt->execute([$customerId]);

        return (int) $stmt->fetchColumn();
    }

    private static function hasRecentAttribution(PDO $pdo, int $customerId): bool
    {
        if (!CartRecoverySchema::ready()) {
            return false;
        }
        self::$lastQueryCount++;
        $days = CartRecoverySettings::attributionWindowDays();
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM cart_recovery_attributions
             WHERE customer_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'
        );
        $stmt->execute([$customerId, $days]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** @return array<string, mixed> */
    private static function emptyKpis(): array
    {
        return [
            'abandoned_count' => 0,
            'potential_merchandise_inr' => 0.0,
            'contacted_customers' => 0,
            'attributed_carts' => 0,
            'attributed_revenue_inr' => 0.0,
        ];
    }
}