<?php

declare(strict_types=1);

/**
 * Partner Hub — Performance Reporting & Attribution Read Service.
 *
 * Compatible with PHP 7.3 and PHP 8.x.
 * Read-only reporting using existing tables and stored commission snapshots.
 */
final class PartnerReportRange
{
    public const TIMEZONE = 'Asia/Kolkata';

    /** @var array<string, string> */
    public const PRESET_LABELS = [
        'today'          => 'Today',
        'this_week'      => 'This Week',
        'this_month'     => 'This Month',
        'last_month'     => 'Last Month',
        'financial_year' => 'Financial Year',
        'lifetime'       => 'Lifetime',
        'custom'         => 'Custom Range',
    ];

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, message?: string, range?: array<string, mixed>}
     */
    public static function fromRequest(array $input, string $defaultPreset = 'this_month'): array
    {
        $preset = trim((string) ($input['preset'] ?? $defaultPreset));
        if (!array_key_exists($preset, self::PRESET_LABELS)) {
            return ['ok' => false, 'message' => 'Invalid date preset.'];
        }

        $tzIst = new DateTimeZone(self::TIMEZONE);
        $tzUtc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $tzIst);

        if ($preset === 'lifetime') {
            return [
                'ok' => true,
                'range' => [
                    'preset' => 'lifetime',
                    'label' => 'Lifetime',
                    'is_lifetime' => true,
                    'start_ist' => null,
                    'end_ist' => null,
                    'start_utc' => null,
                    'end_utc' => null,
                    'from' => '',
                    'to' => '',
                ],
            ];
        }

        if ($preset === 'custom') {
            $fromStr = trim((string) ($input['from'] ?? ''));
            $toStr = trim((string) ($input['to'] ?? ''));
            if ($fromStr === '' || $toStr === '') {
                return ['ok' => false, 'message' => 'Custom range requires From and To dates.'];
            }
            $from = DateTimeImmutable::createFromFormat('Y-m-d', $fromStr, $tzIst);
            $to = DateTimeImmutable::createFromFormat('Y-m-d', $toStr, $tzIst);
            if (!$from || !$to || $from->format('Y-m-d') !== $fromStr || $to->format('Y-m-d') !== $toStr) {
                return ['ok' => false, 'message' => 'Dates must be YYYY-MM-DD.'];
            }
            if ($from > $to) {
                return ['ok' => false, 'message' => 'Start date must be on or before end date.'];
            }
            $days = (int) $from->diff($to)->days + 1;
            $maxDays = class_exists('ReportDateRange') ? ReportDateRange::MAX_CUSTOM_DAYS : 366;
            if ($days > $maxDays) {
                return ['ok' => false, 'message' => "Custom range cannot exceed {$maxDays} days."];
            }
            $start = $from->setTime(0, 0, 0);
            $end = $to->modify('+1 day')->setTime(0, 0, 0);
            $label = $fromStr . ' to ' . $toStr;
        } elseif ($preset === 'today') {
            $start = $now->setTime(0, 0, 0);
            $end = $start->modify('+1 day');
            $label = 'Today';
        } elseif ($preset === 'this_week') {
            $dow = (int) $now->format('N'); // 1 (Mon) .. 7 (Sun)
            $start = $now->modify('-' . ($dow - 1) . ' days')->setTime(0, 0, 0);
            $end = $now->modify('+1 day')->setTime(0, 0, 0);
            $label = 'This Week';
        } elseif ($preset === 'this_month') {
            $start = $now->modify('first day of this month')->setTime(0, 0, 0);
            $end = $now->modify('+1 day')->setTime(0, 0, 0);
            $label = 'This Month';
        } elseif ($preset === 'last_month') {
            $start = $now->modify('first day of last month')->setTime(0, 0, 0);
            $end = $now->modify('first day of this month')->setTime(0, 0, 0);
            $label = 'Last Month';
        } else {
            // Financial Year (India: Apr 1 - Mar 31)
            $year = (int) $now->format('Y');
            $month = (int) $now->format('n');
            $fyStartYear = $month >= 4 ? $year : ($year - 1);
            $start = new DateTimeImmutable(sprintf('%04d-04-01 00:00:00', $fyStartYear), $tzIst);
            $end = $now->modify('+1 day')->setTime(0, 0, 0);
            $label = 'FY ' . $fyStartYear . '-' . substr((string) ($fyStartYear + 1), -2);
        }

        return [
            'ok' => true,
            'range' => [
                'preset' => $preset,
                'label' => $label,
                'is_lifetime' => false,
                'start_ist' => $start->format('Y-m-d H:i:s'),
                'end_ist' => $end->format('Y-m-d H:i:s'),
                'start_utc' => $start->setTimezone($tzUtc)->format('Y-m-d H:i:s'),
                'end_utc' => $end->setTimezone($tzUtc)->format('Y-m-d H:i:s'),
                'from' => $preset === 'custom' ? ($input['from'] ?? '') : $start->format('Y-m-d'),
                'to' => $preset === 'custom' ? ($input['to'] ?? '') : $end->modify('-1 day')->format('Y-m-d'),
            ],
        ];
    }
}

final class PartnerPerformanceService
{
    /** @var bool|null */
    private static $tablesReady = null;

    public static function tablesReady(?PDO $pdo = null): bool
    {
        if (self::$tablesReady !== null) {
            return self::$tablesReady;
        }
        if (!Install::isSchemaReady()) {
            self::$tablesReady = false;

            return false;
        }
        try {
            Install::ensureConnection();
            $db = $pdo ?? Database::pdo();
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME IN ('partner_creators', 'partner_order_attributions', 'partner_commissions', 'partner_payout_requests')"
            );
            $stmt->execute();
            self::$tablesReady = ((int) $stmt->fetchColumn()) === 4;
        } catch (Throwable $e) {
            self::$tablesReady = false;
        }

        return self::$tablesReady;
    }

    /**
     * Authoritative delivery completion timestamp in IST (+05:30).
     * Never falls back to mutable orders.updated_at.
     */
    public static function completedAtIstSql(string $orderAlias = 'o', string $commAlias = 'pc'): string
    {
        return "COALESCE(
            CONVERT_TZ({$commAlias}.delivered_at, '+00:00', '+05:30'),
            (SELECT MIN(osh.created_at) FROM order_status_history osh WHERE osh.order_id = {$orderAlias}.id AND LOWER(osh.status) = 'delivered'),
            (SELECT MIN(d.delivered_at) FROM deliveries d WHERE d.order_id = {$orderAlias}.id AND d.delivered_at IS NOT NULL)
        )";
    }

    /**
     * Batch-loads partner attribution & commission summaries for Admin Orders list (zero N+1).
     *
     * @param list<int> $orderIds
     * @return array<int, array<string, mixed>>
     */
    public static function batchOrderPartnerSummaries(array $orderIds): array
    {
        if ($orderIds === [] || !self::tablesReady()) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $orderIds), static function ($v): bool {
            return $v > 0;
        })));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::pdo()->prepare(
            "SELECT poa.order_id, poa.creator_id, poa.attribution_source,
                    poa.coupon_code_snapshot, poa.referral_code_snapshot,
                    p.full_name AS partner_name,
                    pc.commission_paise, pc.reversed_paise, pc.status AS commission_status, pc.review_required
             FROM partner_order_attributions poa
             INNER JOIN partner_creator_profiles p ON p.creator_id = poa.creator_id
             LEFT JOIN partner_commissions pc ON pc.order_id = poa.order_id
             WHERE poa.order_id IN ($ph)"
        );
        $stmt->execute($ids);
        $out = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $out[(int) $row['order_id']] = $row;
        }

        return $out;
    }

    /**
     * Detailed partner attribution & commission breakdown for Admin Order Details.
     *
     * @return array<string, mixed>|null
     */
    public static function orderPartnerDetail(int $orderId): ?array
    {
        if ($orderId <= 0 || !self::tablesReady()) {
            return null;
        }
        $hasAppRef = PartnerAdminService::hasApplicationRefColumn();
        $appCol = $hasAppRef ? 'c.application_ref, ' : '';
        $stmt = Database::pdo()->prepare(
            "SELECT poa.*, {$appCol}p.full_name AS partner_name, c.status AS partner_status,
                    pc.id AS commission_id, pc.rate_percent, pc.gross_product_paise, pc.discount_paise,
                    pc.delivery_fee_paise, pc.eligible_amount_paise, pc.commission_paise, pc.reversed_paise,
                    pc.status AS commission_status, pc.holding_days, pc.delivered_at, pc.holding_ends_at,
                    pc.available_at, pc.review_required, pc.review_note
             FROM partner_order_attributions poa
             INNER JOIN partner_creators c ON c.id = poa.creator_id
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             LEFT JOIN partner_commissions pc ON pc.order_id = poa.order_id
             WHERE poa.order_id = ?
             LIMIT 1"
        );
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Active partners dropdown list for Admin Orders filter.
     *
     * @return list<array{id: int, full_name: string}>
     */
    public static function partnerFilterOptions(): array
    {
        if (!self::tablesReady()) {
            return [];
        }
        $rows = Database::pdo()->query(
            'SELECT c.id, p.full_name
             FROM partner_creators c
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             ORDER BY p.full_name ASC, c.id ASC
             LIMIT 500'
        )->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Overall Partner Performance Dashboard metrics, trends, and top performers.
     *
     * @param array<string, mixed> $range
     * @return array<string, mixed>
     */
    public static function overallDashboard(array $range): array
    {
        $kpis = [
            'total_partners' => 0,
            'active_partners' => 0,
            'partners_with_orders' => 0,
            'attributed_orders' => 0,
            'paid_orders' => 0,
            'completed_orders' => 0,
            'cancelled_orders' => 0,
            'gross_product_paise' => 0,
            'net_eligible_paise' => 0,
            'net_commission_paise' => 0,
            'paid_commission_paise' => 0,
            'outstanding_liability_paise' => 0,
            'pending_withdrawals_count' => 0,
            'pending_withdrawals_paise' => 0,
            'refund_reviews_count' => 0,
            'missing_completion_ts_count' => 0,
        ];
        if (!self::tablesReady()) {
            return ['kpis' => $kpis, 'monthly_trends' => [], 'top_by_orders' => [], 'top_by_sales' => [], 'source_split' => []];
        }

        $pdo = Database::pdo();
        $isLife = !empty($range['is_lifetime']);
        $sIst = (string) ($range['start_ist'] ?? '');
        $eIst = (string) ($range['end_ist'] ?? '');
        $sUtc = (string) ($range['start_utc'] ?? '');
        $eUtc = (string) ($range['end_utc'] ?? '');

        // Partner counts (current)
        $pCounts = $pdo->query("SELECT status, COUNT(*) AS cnt FROM partner_creators GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($pCounts as $st => $cnt) {
            $kpis['total_partners'] += (int) $cnt;
            if ($st === 'active') {
                $kpis['active_partners'] = (int) $cnt;
            }
        }

        // Placed / Paid / Cancelled / Partners with orders (by placed_at IST)
        $placedWhere = $isLife ? '1=1' : 'COALESCE(o.placed_at, o.created_at) >= ? AND COALESCE(o.placed_at, o.created_at) < ?';
        $placedParams = $isLife ? [] : [$sIst, $eIst];
        $ordStmt = $pdo->prepare(
            "SELECT COUNT(*) AS total_orders,
                    COUNT(DISTINCT poa.creator_id) AS active_creators,
                    SUM(CASE WHEN LOWER(o.payment_status) = 'paid' AND LOWER(o.status) <> 'cancelled' THEN 1 ELSE 0 END) AS paid_orders,
                    SUM(CASE WHEN LOWER(o.status) = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_orders
             FROM partner_order_attributions poa
             INNER JOIN orders o ON o.id = poa.order_id
             WHERE $placedWhere"
        );
        $ordStmt->execute($placedParams);
        $ordRow = $ordStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $kpis['attributed_orders'] = (int) ($ordRow['total_orders'] ?? 0);
        $kpis['partners_with_orders'] = (int) ($ordRow['active_creators'] ?? 0);
        $kpis['paid_orders'] = (int) ($ordRow['paid_orders'] ?? 0);
        $kpis['cancelled_orders'] = (int) ($ordRow['cancelled_orders'] ?? 0);

        // Completed orders & net eligible sales (by reliable delivery completion timestamp IST, excluding cancelled/refunded)
        $compExpr = self::completedAtIstSql('o', 'pc');
        $compDateClause = $isLife ? '1=1' : "($compExpr >= ? AND $compExpr < ?)";
        $compParams = $isLife ? [] : [$sIst, $eIst];
        $compStmt = $pdo->prepare(
            "SELECT COUNT(*) AS completed_orders,
                    SUM(CASE WHEN $compExpr IS NULL THEN 1 ELSE 0 END) AS missing_ts,
                    COALESCE(SUM(ROUND(o.subtotal * 100)), 0) AS gross_paise,
                    COALESCE(SUM(GREATEST(0, ROUND((o.subtotal - o.discount_total) * 100)
                        - COALESCE((SELECT SUM(ROUND(rri.amount_inr * 100))
                                    FROM refund_request_items rri
                                    INNER JOIN refund_requests rr ON rr.id = rri.refund_request_id
                                    WHERE rr.order_id = o.id AND LOWER(rr.status) = 'refunded'), 0))), 0) AS net_eligible_paise
             FROM partner_order_attributions poa
             INNER JOIN orders o ON o.id = poa.order_id
             LEFT JOIN partner_commissions pc ON pc.order_id = o.id
             WHERE LOWER(o.status) IN ('delivered', 'partially_refunded')
               AND LOWER(o.payment_status) IN ('paid', 'partially_refunded')
               AND $compDateClause"
        );
        $compStmt->execute($compParams);
        $compRow = $compStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $kpis['completed_orders'] = (int) ($compRow['completed_orders'] ?? 0);
        $kpis['missing_completion_ts_count'] = (int) ($compRow['missing_ts'] ?? 0);
        $kpis['gross_product_paise'] = (int) ($compRow['gross_paise'] ?? 0);
        $kpis['net_eligible_paise'] = (int) ($compRow['net_eligible_paise'] ?? 0);

        // Commission earned in period (by pc.created_at UTC)
        $commWhere = $isLife ? '1=1' : 'pc.created_at >= ? AND pc.created_at < ?';
        $commParams = $isLife ? [] : [$sUtc, $eUtc];
        $cStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(GREATEST(0, pc.commission_paise - pc.reversed_paise)), 0) AS net_comm
             FROM partner_commissions pc
             WHERE pc.status <> 'cancelled' AND $commWhere"
        );
        $cStmt->execute($commParams);
        $kpis['net_commission_paise'] = (int) $cStmt->fetchColumn();

        // Paid payouts in period (by paid_at UTC)
        $payWhere = $isLife ? "status = 'paid'" : "status = 'paid' AND paid_at >= ? AND paid_at < ?";
        $payStmt = $pdo->prepare("SELECT COALESCE(SUM(amount_paise), 0) FROM partner_payout_requests WHERE $payWhere");
        $payStmt->execute($commParams);
        $kpis['paid_commission_paise'] = (int) $payStmt->fetchColumn();

        // Current system-wide outstanding liabilities, pending withdrawals, and refund reviews
        $availEarned = (int) $pdo->query(
            "SELECT COALESCE(SUM(GREATEST(0, commission_paise - reversed_paise)), 0)
             FROM partner_commissions WHERE status IN ('available', 'reserved', 'paid')"
        )->fetchColumn();
        $totalPaidAll = (int) $pdo->query("SELECT COALESCE(SUM(amount_paise), 0) FROM partner_payout_requests WHERE status = 'paid'")->fetchColumn();
        $kpis['outstanding_liability_paise'] = max(0, $availEarned - $totalPaidAll);

        $pw = $pdo->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount_paise), 0) AS amt FROM partner_payout_requests WHERE status IN ('pending', 'approved')")->fetch(PDO::FETCH_ASSOC);
        $kpis['pending_withdrawals_count'] = (int) ($pw['cnt'] ?? 0);
        $kpis['pending_withdrawals_paise'] = (int) ($pw['amt'] ?? 0);

        $hasRevCol = (int) ($pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partner_commissions' AND COLUMN_NAME = 'review_required'")->fetchColumn() ?: 0) > 0;
        if ($hasRevCol) {
            $kpis['refund_reviews_count'] = (int) $pdo->query('SELECT COUNT(*) FROM partner_commissions WHERE review_required = 1')->fetchColumn();
        }

        // Source split (Coupon vs Referral) in selected placed range
        $srcStmt = $pdo->prepare(
            "SELECT poa.attribution_source,
                    COUNT(*) AS orders_count,
                    SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN 1 ELSE 0 END) AS completed_count,
                    COALESCE(SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN GREATEST(0, ROUND((o.subtotal - o.discount_total) * 100) - COALESCE((SELECT SUM(ROUND(rri.amount_inr * 100)) FROM refund_request_items rri INNER JOIN refund_requests rr ON rr.id = rri.refund_request_id WHERE rr.order_id = o.id AND LOWER(rr.status) = 'refunded'), 0)) ELSE 0 END), 0) AS net_sales_paise
             FROM partner_order_attributions poa
             INNER JOIN orders o ON o.id = poa.order_id
             WHERE $placedWhere
             GROUP BY poa.attribution_source"
        );
        $srcStmt->execute($placedParams);
        $sourceSplit = $srcStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // Monthly trends (last 12 months or selected range by placed_at)
        $trendStmt = $pdo->prepare(
            "SELECT DATE_FORMAT(COALESCE(o.placed_at, o.created_at), '%Y-%m') AS ym,
                    COUNT(*) AS placed_orders,
                    SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN 1 ELSE 0 END) AS completed_orders,
                    COALESCE(SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN GREATEST(0, ROUND((o.subtotal - o.discount_total) * 100) - COALESCE((SELECT SUM(ROUND(rri.amount_inr * 100)) FROM refund_request_items rri INNER JOIN refund_requests rr ON rr.id = rri.refund_request_id WHERE rr.order_id = o.id AND LOWER(rr.status) = 'refunded'), 0)) ELSE 0 END), 0) AS net_sales_paise,
                    COALESCE(SUM(CASE WHEN pc.status <> 'cancelled' THEN GREATEST(0, pc.commission_paise - pc.reversed_paise) ELSE 0 END), 0) AS net_commission_paise
             FROM partner_order_attributions poa
             INNER JOIN orders o ON o.id = poa.order_id
             LEFT JOIN partner_commissions pc ON pc.order_id = o.id
             WHERE $placedWhere
             GROUP BY ym
             ORDER BY ym DESC
             LIMIT 12"
        );
        $trendStmt->execute($placedParams);
        $monthlyTrends = array_reverse($trendStmt->fetchAll(PDO::FETCH_ASSOC) ?: []);

        // Top 5 by completed orders and by net sales
        $topBaseSql = "SELECT c.id, p.full_name,
                              SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN 1 ELSE 0 END) AS completed_orders,
                              COALESCE(SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN GREATEST(0, ROUND((o.subtotal - o.discount_total) * 100) - COALESCE((SELECT SUM(ROUND(rri.amount_inr * 100)) FROM refund_request_items rri INNER JOIN refund_requests rr ON rr.id = rri.refund_request_id WHERE rr.order_id = o.id AND LOWER(rr.status) = 'refunded'), 0)) ELSE 0 END), 0) AS net_sales_paise,
                              COALESCE(SUM(CASE WHEN pc.status <> 'cancelled' THEN GREATEST(0, pc.commission_paise - pc.reversed_paise) ELSE 0 END), 0) AS net_commission_paise
                       FROM partner_order_attributions poa
                       INNER JOIN orders o ON o.id = poa.order_id
                       INNER JOIN partner_creators c ON c.id = poa.creator_id
                       INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
                       LEFT JOIN partner_commissions pc ON pc.order_id = o.id
                       WHERE $placedWhere
                       GROUP BY c.id, p.full_name
                       HAVING completed_orders > 0";

        $topOrdersStmt = $pdo->prepare($topBaseSql . ' ORDER BY completed_orders DESC, net_sales_paise DESC LIMIT 5');
        $topOrdersStmt->execute($placedParams);
        $topByOrders = $topOrdersStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $topSalesStmt = $pdo->prepare($topBaseSql . ' ORDER BY net_sales_paise DESC, completed_orders DESC LIMIT 5');
        $topSalesStmt->execute($placedParams);
        $topBySales = $topSalesStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return [
            'kpis' => $kpis,
            'monthly_trends' => $monthlyTrends,
            'top_by_orders' => $topByOrders,
            'top_by_sales' => $topBySales,
            'source_split' => $sourceSplit,
        ];
    }

    /**
     * Partner Performance Comparison table (paginated or full export when $perPage === 0).
     *
     * @param array<string, mixed> $range
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function partnerComparison(
        array $range,
        string $q,
        string $status,
        string $sort,
        string $dir,
        int $page,
        int $perPage
    ): array {
        if (!self::tablesReady()) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => max(1, $perPage), 'total_pages' => 1];
        }
        $pdo = Database::pdo();
        $isLife = !empty($range['is_lifetime']);
        $sIst = (string) ($range['start_ist'] ?? '');
        $eIst = (string) ($range['end_ist'] ?? '');

        $where = [];
        $params = [];
        if ($q !== '') {
            $like = '%' . $q . '%';
            $hasAppRef = PartnerAdminService::hasApplicationRefColumn($pdo);
            $where[] = $hasAppRef ? '(p.full_name LIKE ? OR c.email LIKE ? OR c.application_ref LIKE ?)' : '(p.full_name LIKE ? OR c.email LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            if ($hasAppRef) {
                $params[] = $like;
            }
        }
        if ($status !== '' && array_key_exists($status, PartnerAdminService::STATUS_LABELS)) {
            $where[] = 'c.status = ?';
            $params[] = $status;
        }
        $whereSql = $where !== [] ? ('WHERE ' . implode(' AND ', $where)) : '';

        $cStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM partner_creators c INNER JOIN partner_creator_profiles p ON p.creator_id = c.id $whereSql"
        );
        $cStmt->execute($params);
        $total = (int) $cStmt->fetchColumn();

        $ordDateSql = $isLife ? '' : ' AND COALESCE(o.placed_at, o.created_at) >= ? AND COALESCE(o.placed_at, o.created_at) < ?';
        $ordDateParams = $isLife ? [] : [$sIst, $eIst];
        $compExpr = self::completedAtIstSql('o', 'pc');
        $hasAppRef = PartnerAdminService::hasApplicationRefColumn($pdo);
        $appCol = $hasAppRef ? 'c.application_ref, ' : '';

        $sortMap = [
            'completed_orders' => 'completed_orders',
            'net_sales' => 'net_sales_paise',
            'net_commission' => 'net_commission_paise',
            'last_completed_at' => 'last_completed_at',
            'total_orders' => 'total_orders',
        ];
        $orderCol = $sortMap[$sort] ?? 'completed_orders';
        $orderDir = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';

        $limitSql = '';
        if ($perPage > 0) {
            $totalPages = max(1, (int) ceil($total / $perPage));
            $page = max(1, min($page, $totalPages));
            $offset = ($page - 1) * $perPage;
            $limitSql = " LIMIT $perPage OFFSET $offset";
        } else {
            $totalPages = 1;
            $page = 1;
        }

        $defRateRow = $pdo->query("SELECT setting_value FROM partner_settings WHERE setting_key = 'default_commission_percent' LIMIT 1")->fetchColumn();
        $defaultRate = ($defRateRow !== false && trim((string) $defRateRow) !== '') ? number_format((float) $defRateRow, 2) . '%' : 'Not set';

        $sql = "SELECT c.id, {$appCol}c.status, c.created_at, c.approved_at,
                       p.full_name, plan.name AS plan_name,
                       pco.commission_percent AS override_percent,
                       COALESCE(ord_agg.total_orders, 0) AS total_orders,
                       COALESCE(ord_agg.completed_orders, 0) AS completed_orders,
                       COALESCE(ord_agg.cancelled_orders, 0) AS cancelled_orders,
                       COALESCE(ord_agg.net_sales_paise, 0) AS net_sales_paise,
                       COALESCE(ord_agg.net_commission_paise, 0) AS net_commission_paise,
                       ord_agg.last_completed_at,
                       COALESCE(pay_agg.paid_paise, 0) AS paid_paise
                FROM partner_creators c
                INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
                LEFT JOIN partner_creator_memberships m ON m.creator_id = c.id
                LEFT JOIN partner_membership_plans plan ON plan.id = m.plan_id
                LEFT JOIN partner_commission_overrides pco ON pco.creator_id = c.id
                LEFT JOIN (
                    SELECT poa.creator_id,
                           COUNT(*) AS total_orders,
                           SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN 1 ELSE 0 END) AS completed_orders,
                           SUM(CASE WHEN LOWER(o.status) = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_orders,
                           COALESCE(SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN GREATEST(0, ROUND((o.subtotal - o.discount_total) * 100) - COALESCE((SELECT SUM(ROUND(rri.amount_inr * 100)) FROM refund_request_items rri INNER JOIN refund_requests rr ON rr.id = rri.refund_request_id WHERE rr.order_id = o.id AND LOWER(rr.status) = 'refunded'), 0)) ELSE 0 END), 0) AS net_sales_paise,
                           COALESCE(SUM(CASE WHEN pc.status <> 'cancelled' THEN GREATEST(0, pc.commission_paise - pc.reversed_paise) ELSE 0 END), 0) AS net_commission_paise,
                           MAX(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN $compExpr ELSE NULL END) AS last_completed_at
                    FROM partner_order_attributions poa
                    INNER JOIN orders o ON o.id = poa.order_id
                    LEFT JOIN partner_commissions pc ON pc.order_id = o.id
                    WHERE 1=1 {$ordDateSql}
                    GROUP BY poa.creator_id
                ) ord_agg ON ord_agg.creator_id = c.id
                LEFT JOIN (
                    SELECT creator_id, COALESCE(SUM(amount_paise), 0) AS paid_paise
                    FROM partner_payout_requests
                    WHERE status = 'paid'
                    GROUP BY creator_id
                ) pay_agg ON pay_agg.creator_id = c.id
                {$whereSql}
                ORDER BY {$orderCol} {$orderDir}, c.id DESC{$limitSql}";

        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge($ordDateParams, $params));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $r['default_rate_label'] = $defaultRate;
        }
        unset($r);

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * Individual Partner Performance, Commission & Growth metrics.
     *
     * @param array<string, mixed> $range
     * @return array<string, mixed>
     */
    public static function individualPartnerPerformance(int $creatorId, array $range): array
    {
        $pdo = Database::pdo();
        $isLife = !empty($range['is_lifetime']);
        $sIst = (string) ($range['start_ist'] ?? '');
        $eIst = (string) ($range['end_ist'] ?? '');
        $placedWhere = $isLife ? '1=1' : 'COALESCE(o.placed_at, o.created_at) >= ? AND COALESCE(o.placed_at, o.created_at) < ?';
        $params = array_merge([$creatorId], $isLife ? [] : [$sIst, $eIst]);

        $compExpr = self::completedAtIstSql('o', 'pc');
        $ordStmt = $pdo->prepare(
            "SELECT COUNT(*) AS total_orders,
                    SUM(CASE WHEN LOWER(o.payment_status) = 'paid' AND LOWER(o.status) <> 'cancelled' THEN 1 ELSE 0 END) AS paid_orders,
                    SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN 1 ELSE 0 END) AS completed_orders,
                    SUM(CASE WHEN LOWER(o.status) IN ('pending_payment', 'confirmed', 'processing', 'preparing', 'out_for_delivery', 'dispatched') THEN 1 ELSE 0 END) AS in_progress_orders,
                    SUM(CASE WHEN LOWER(o.status) = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_orders,
                    SUM(CASE WHEN LOWER(o.status) = 'refunded' THEN 1 ELSE 0 END) AS full_refund_orders,
                    SUM(CASE WHEN LOWER(o.status) = 'partially_refunded' THEN 1 ELSE 0 END) AS partial_refund_orders,
                    SUM(CASE WHEN poa.attribution_source = 'coupon' THEN 1 ELSE 0 END) AS coupon_orders,
                    SUM(CASE WHEN poa.attribution_source = 'referral' THEN 1 ELSE 0 END) AS referral_orders,
                    COALESCE(SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN ROUND(o.subtotal * 100) ELSE 0 END), 0) AS gross_sales_paise,
                    COALESCE(SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN ROUND(o.discount_total * 100) ELSE 0 END), 0) AS discounts_paise,
                    COALESCE(SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN COALESCE((SELECT SUM(ROUND(rri.amount_inr * 100)) FROM refund_request_items rri INNER JOIN refund_requests rr ON rr.id = rri.refund_request_id WHERE rr.order_id = o.id AND LOWER(rr.status) = 'refunded'), 0) ELSE 0 END), 0) AS refunded_eligible_paise,
                    MIN(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN $compExpr ELSE NULL END) AS first_completed_at,
                    MAX(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN $compExpr ELSE NULL END) AS last_completed_at,
                    COALESCE(SUM(CASE WHEN pc.status <> 'cancelled' THEN pc.commission_paise ELSE 0 END), 0) AS orig_commission_paise,
                    COALESCE(SUM(COALESCE(pc.reversed_paise, 0)), 0) AS reversed_commission_paise
             FROM partner_order_attributions poa
             INNER JOIN orders o ON o.id = poa.order_id
             LEFT JOIN partner_commissions pc ON pc.order_id = o.id
             WHERE poa.creator_id = ? AND $placedWhere"
        );
        $ordStmt->execute($params);
        $o = $ordStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $netSalesPaise = max(0, (int) ($o['gross_sales_paise'] ?? 0) - (int) ($o['discounts_paise'] ?? 0) - (int) ($o['refunded_eligible_paise'] ?? 0));
        $completed = (int) ($o['completed_orders'] ?? 0);
        $total = (int) ($o['total_orders'] ?? 0);

        // Monthly trend for this partner
        $mStmt = $pdo->prepare(
            "SELECT DATE_FORMAT(COALESCE(o.placed_at, o.created_at), '%Y-%m') AS ym,
                    COUNT(*) AS orders_cnt,
                    SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN 1 ELSE 0 END) AS completed_cnt,
                    COALESCE(SUM(CASE WHEN LOWER(o.status) IN ('delivered', 'partially_refunded') THEN GREATEST(0, ROUND((o.subtotal - o.discount_total) * 100) - COALESCE((SELECT SUM(ROUND(rri.amount_inr * 100)) FROM refund_request_items rri INNER JOIN refund_requests rr ON rr.id = rri.refund_request_id WHERE rr.order_id = o.id AND LOWER(rr.status) = 'refunded'), 0)) ELSE 0 END), 0) AS net_sales_paise
             FROM partner_order_attributions poa
             INNER JOIN orders o ON o.id = poa.order_id
             WHERE poa.creator_id = ? AND $placedWhere
             GROUP BY ym ORDER BY ym DESC LIMIT 6"
        );
        $mStmt->execute($params);
        $monthly = array_reverse($mStmt->fetchAll(PDO::FETCH_ASSOC) ?: []);

        // Growth windows (lifetime 30/60/90 days + overall last completed order)
        $gStmt = $pdo->prepare(
            "SELECT MAX($compExpr) AS lifetime_last_completed,
                    SUM(CASE WHEN $compExpr >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS comp_30,
                    SUM(CASE WHEN $compExpr >= DATE_SUB(NOW(), INTERVAL 60 DAY) THEN 1 ELSE 0 END) AS comp_60,
                    SUM(CASE WHEN $compExpr >= DATE_SUB(NOW(), INTERVAL 90 DAY) THEN 1 ELSE 0 END) AS comp_90
             FROM partner_order_attributions poa
             INNER JOIN orders o ON o.id = poa.order_id
             LEFT JOIN partner_commissions pc ON pc.order_id = o.id
             WHERE poa.creator_id = ? AND LOWER(o.status) IN ('delivered', 'partially_refunded')"
        );
        $gStmt->execute([$creatorId]);
        $g = $gStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $balances = PartnerPayoutService::creatorBalances($pdo, $creatorId);
        $reqCount = (int) $pdo->query("SELECT COUNT(*) FROM partner_payout_requests WHERE creator_id = " . (int) $creatorId)->fetchColumn();

        $ovRate = $pdo->prepare('SELECT commission_percent FROM partner_commission_overrides WHERE creator_id = ? LIMIT 1');
        $ovRate->execute([$creatorId]);
        $ovVal = $ovRate->fetchColumn();
        $defVal = $pdo->query("SELECT setting_value FROM partner_settings WHERE setting_key = 'default_commission_percent' LIMIT 1")->fetchColumn();
        $rateInfo = ($ovVal !== false && $ovVal !== null && trim((string) $ovVal) !== '')
            ? (number_format((float) $ovVal, 2) . '% (Partner override)')
            : (($defVal !== false && trim((string) $defVal) !== '') ? (number_format((float) $defVal, 2) . '% (Default)') : 'Not configured');

        return [
            'orders' => $o,
            'net_sales_paise' => $netSalesPaise,
            'aov_paise' => $completed > 0 ? intdiv($netSalesPaise, $completed) : 0,
            'completion_rate' => $total > 0 ? round(($completed / $total) * 100, 1) : 0.0,
            'monthly' => $monthly,
            'growth' => $g,
            'balances' => $balances,
            'withdrawal_requests_count' => $reqCount,
            'rate_info' => $rateInfo,
        ];
    }
}
