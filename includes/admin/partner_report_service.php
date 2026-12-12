<?php

declare(strict_types=1);

/**
 * Partner Hub — Automatic & Manual Partner Performance Reports.
 *
 * Compatible with PHP 7.3 and PHP 8.x.
 * Uses integer paise arithmetic, IST period boundaries, ReportCsvExport
 * formula-injection protection, and NotificationQueueService for delivery.
 */
final class PartnerReportService
{
    public const FREQUENCIES = [
        'weekly' => 'Weekly',
        'biweekly' => 'Every 15 Days',
        'monthly' => 'Monthly',
        'custom' => 'Custom Interval (Days)',
    ];

    public static function tablesReady(?PDO $pdo = null): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $db = $pdo ?? Database::pdo();
            $cached = (bool) $db->query("SHOW TABLES LIKE 'partner_report_deliveries'")->fetchColumn()
                && (bool) $db->query("SHOW TABLES LIKE 'partner_creators'")->fetchColumn();
        } catch (Throwable $e) {
            $cached = false;
        }

        return $cached;
    }

    /** @return array<string, string> */
    public static function getConfig(?PDO $pdo = null): array
    {
        $defaults = [
            'auto_report_enabled' => '0',
            'auto_report_frequency' => 'weekly',
            'auto_report_weekly_day' => '1',
            'auto_report_monthly_day' => '1',
            'auto_report_custom_days' => '14',
            'auto_report_interval_start_ist' => '',
            'auto_report_send_time_ist' => '09:00',
            'auto_report_format' => 'csv',
            'auto_report_include_commission' => '1',
            'auto_report_include_attribution' => '1',
            'auto_report_skip_empty' => '1',
            'auto_report_last_period_end_ist' => '',
        ];
        try {
            $db = $pdo ?? Database::pdo();
            $keys = "'" . implode("','", array_keys($defaults)) . "'";
            $rows = $db->query(
                "SELECT setting_key, setting_value FROM partner_settings WHERE setting_key IN ({$keys})"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
            if (is_array($rows)) {
                foreach (array_keys($defaults) as $k) {
                    if (isset($rows[$k])) {
                        $defaults[$k] = (string) $rows[$k];
                    }
                }
            }
        } catch (Throwable $e) {
            // Return safe defaults if table unavailable
        }

        return $defaults;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, message: string}
     */
    public static function saveConfig(array $input, ?int $actingAdminUserId = null): array
    {
        if (!Install::isSchemaReady()) {
            return ['ok' => false, 'message' => 'Database schema is not ready.'];
        }
        $enabled = !empty($input['auto_report_enabled']) ? '1' : '0';
        $freq = trim((string) ($input['auto_report_frequency'] ?? 'weekly'));
        if (!array_key_exists($freq, self::FREQUENCIES)) {
            return ['ok' => false, 'message' => 'Invalid report frequency.'];
        }
        $before = self::getConfig();

        $weeklyDay = (int) ($before['auto_report_weekly_day'] ?? 1);
        if ($freq === 'weekly') {
            $weeklyDay = (int) ($input['auto_report_weekly_day'] ?? 1);
            if ($weeklyDay < 1 || $weeklyDay > 7) {
                return ['ok' => false, 'message' => 'Weekly sending day must be Monday (1) through Sunday (7).'];
            }
        }

        $monthlyDay = (int) ($before['auto_report_monthly_day'] ?? 1);
        if ($freq === 'monthly') {
            $monthlyDay = (int) ($input['auto_report_monthly_day'] ?? 1);
            if ($monthlyDay < 1 || $monthlyDay > 28) {
                return ['ok' => false, 'message' => 'Monthly sending date must be between 1 and 28.'];
            }
        }

        $customDays = (int) ($before['auto_report_custom_days'] ?? 14);
        if ($freq === 'custom') {
            $customDays = (int) ($input['auto_report_custom_days'] ?? 14);
            if ($customDays < 1 || $customDays > 90) {
                return ['ok' => false, 'message' => 'Custom interval must be between 1 and 90 days.'];
            }
        }

        $intervalStart = (string) ($before['auto_report_interval_start_ist'] ?? '');
        if (in_array($freq, ['biweekly', 'custom'], true)) {
            $intervalStart = trim((string) ($input['auto_report_interval_start_ist'] ?? ''));
            if ($intervalStart !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $intervalStart) !== 1) {
                return ['ok' => false, 'message' => 'Interval start date must be YYYY-MM-DD.'];
            }
        }

        $sendTime = trim((string) ($input['auto_report_send_time_ist'] ?? '09:00'));
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $sendTime) !== 1) {
            return ['ok' => false, 'message' => 'Sending time (IST) must be in HH:MM 24-hour format.'];
        }
        $format = strtolower(trim((string) ($input['auto_report_format'] ?? 'csv')));
        if ($format !== 'csv') {
            return ['ok' => false, 'message' => 'Only CSV attachment format is supported natively (Excel-compatible UTF-8 BOM).'];
        }

        $newValues = [
            'auto_report_enabled' => $enabled,
            'auto_report_frequency' => $freq,
            'auto_report_weekly_day' => (string) $weeklyDay,
            'auto_report_monthly_day' => (string) $monthlyDay,
            'auto_report_custom_days' => (string) $customDays,
            'auto_report_interval_start_ist' => $intervalStart,
            'auto_report_send_time_ist' => $sendTime,
            'auto_report_format' => 'csv',
            'auto_report_include_commission' => !empty($input['auto_report_include_commission']) ? '1' : '0',
            'auto_report_include_attribution' => !empty($input['auto_report_include_attribution']) ? '1' : '0',
            'auto_report_skip_empty' => !empty($input['auto_report_skip_empty']) ? '1' : '0',
        ];

        try {
            Database::transaction(static function (PDO $pdo) use ($newValues, $before, $actingAdminUserId): void {
                $stmt = $pdo->prepare(
                    'INSERT INTO partner_settings (setting_key, setting_value)
                     VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
                );
                foreach ($newValues as $k => $v) {
                    $stmt->execute([$k, $v]);
                }
                AuditLog::write(
                    'partner.auto_report_settings_update',
                    'partner_settings',
                    'auto_reports',
                    ['before' => $before, 'after' => $newValues],
                    $actingAdminUserId
                );
            });

            return ['ok' => true, 'message' => 'Automatic Partner Report settings saved.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Failed to save report settings: ' . $e->getMessage()];
        }
    }

    /**
     * Compute period summary and order-wise rows strictly for a single partner in IST bounds.
     *
     * @return array{
     *   summary: array<string, mixed>,
     *   orders: list<array<string, mixed>>
     * }
     */
    public static function computePeriodData(PDO $pdo, int $creatorId, string $startIst, string $endIst, bool $includeCommission = true): array
    {
        $tzIst = new DateTimeZone('Asia/Kolkata');
        $tzUtc = new DateTimeZone('UTC');
        $startUtc = (new DateTimeImmutable($startIst . ' 00:00:00', $tzIst))->setTimezone($tzUtc)->format('Y-m-d H:i:s');
        $endUtc = (new DateTimeImmutable($endIst . ' 23:59:59', $tzIst))->setTimezone($tzUtc)->format('Y-m-d H:i:s');

        $hasRefundItems = (bool) $pdo->query("SHOW TABLES LIKE 'refund_request_items'")->fetchColumn();
        $refundSub = $hasRefundItems
            ? ", COALESCE((SELECT SUM(ROUND(rri.amount_inr * 100)) FROM refund_request_items rri INNER JOIN refund_requests rr ON rr.id = rri.refund_request_id WHERE rr.order_id = o.id AND LOWER(rr.status) = 'refunded'), 0) AS confirmed_refund_paise"
            : ', 0 AS confirmed_refund_paise';

        $commEnabled = $includeCommission && class_exists('PartnerCommissionService') && PartnerCommissionService::isCommissionEnabled($pdo);
        $hasCommTable = class_exists('PartnerCommissionService') && PartnerCommissionService::tablesReady($pdo);
        $hasReviewCol = $hasCommTable && (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partner_commissions' AND COLUMN_NAME = 'refund_review_required'"
        )->fetchColumn() > 0;
        $revSel = $hasReviewCol ? ', pc.refund_review_required' : ', 0 AS refund_review_required';
        $commCols = $hasCommTable
            ? ", pc.rate_percent, pc.commission_paise, pc.reversed_paise, pc.status AS commission_status, pc.holding_ends_at{$revSel}"
            : ', NULL AS rate_percent, NULL AS commission_paise, NULL AS reversed_paise, NULL AS commission_status, NULL AS holding_ends_at, 0 AS refund_review_required';
        $commJoin = $hasCommTable ? ' LEFT JOIN partner_commissions pc ON pc.order_id = o.id AND pc.creator_id = poa.creator_id' : '';

        $stmt = $pdo->prepare(
            "SELECT o.id AS order_id, o.order_number, COALESCE(o.placed_at, o.created_at) AS placed_utc,
                    o.status AS order_status, o.payment_status,
                    o.subtotal, o.discount_total,
                    poa.attribution_source{$refundSub}{$commCols}
             FROM partner_order_attributions poa
             INNER JOIN orders o ON o.id = poa.order_id{$commJoin}
             WHERE poa.creator_id = ?
               AND COALESCE(o.placed_at, o.created_at) >= ?
               AND COALESCE(o.placed_at, o.created_at) <= ?
             ORDER BY COALESCE(o.placed_at, o.created_at) ASC, o.id ASC"
        );
        $stmt->execute([$creatorId, $startUtc, $endUtc]);
        $rawOrders = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $summary = [
            'period_start_ist' => $startIst,
            'period_end_ist' => $endIst,
            'period_label' => date('d M Y', strtotime($startIst)) . ' to ' . date('d M Y', strtotime($endIst)) . ' (IST)',
            'total_orders' => 0,
            'delivered_orders' => 0,
            'pending_orders' => 0,
            'cancelled_orders' => 0,
            'refunded_orders' => 0,
            'coupon_orders' => 0,
            'referral_orders' => 0,
            'net_product_sales_paise' => 0,
            'commission_enabled' => $commEnabled,
            'period_commission_earned_paise' => 0,
            'period_commission_pending_paise' => 0,
            'period_commission_on_hold_paise' => 0,
            'period_commission_available_paise' => 0,
            'period_commission_reversed_paise' => 0,
            'period_commission_paid_paise' => 0,
            'current_balances' => [
                'pending_paise' => 0,
                'on_hold_paise' => 0,
                'available_paise' => 0,
                'reserved_paise' => 0,
                'paid_paise' => 0,
                'adjustments_paise' => 0,
            ],
            'next_release' => null,
        ];

        $ordersOut = [];
        foreach ($rawOrders as $r) {
            $summary['total_orders']++;
            $ost = strtolower(trim((string) ($r['order_status'] ?? '')));
            $pst = strtolower(trim((string) ($r['payment_status'] ?? '')));
            $src = strtolower(trim((string) ($r['attribution_source'] ?? '')));
            if ($src === 'coupon') {
                $summary['coupon_orders']++;
            } else {
                $summary['referral_orders']++;
            }

            if ($ost === 'cancelled') {
                $summary['cancelled_orders']++;
            } elseif ($ost === 'refunded' || $pst === 'refunded') {
                $summary['refunded_orders']++;
            } elseif (in_array($ost, ['delivered', 'partially_refunded'], true)) {
                $summary['delivered_orders']++;
            } else {
                $summary['pending_orders']++;
            }

            $subtotalPaise = max(0, (int) round(((float) ($r['subtotal'] ?? 0)) * 100));
            $discountPaise = max(0, (int) round(((float) ($r['discount_total'] ?? 0)) * 100));
            $refundPaise = max(0, (int) ($r['confirmed_refund_paise'] ?? 0));
            if ($ost === 'cancelled' || $ost === 'refunded' || $pst === 'refunded') {
                $netSalesPaise = 0;
            } else {
                $netSalesPaise = max(0, ($subtotalPaise - $discountPaise) - $refundPaise);
            }
            $summary['net_product_sales_paise'] += $netSalesPaise;

            $commPaise = $r['commission_paise'] !== null ? (int) $r['commission_paise'] : null;
            $revPaise = $r['reversed_paise'] !== null ? (int) $r['reversed_paise'] : 0;
            $cStatus = (string) ($r['commission_status'] ?? '');
            if ($commEnabled && $commPaise !== null) {
                $netComm = max(0, $commPaise - $revPaise);
                $summary['period_commission_earned_paise'] += $netComm;
                $summary['period_commission_reversed_paise'] += $revPaise;
                if ($cStatus === 'pending') {
                    $summary['period_commission_pending_paise'] += $netComm;
                } elseif ($cStatus === 'on_hold') {
                    $summary['period_commission_on_hold_paise'] += $netComm;
                } elseif ($cStatus === 'available') {
                    $summary['period_commission_available_paise'] += $netComm;
                } elseif ($cStatus === 'paid') {
                    $summary['period_commission_paid_paise'] += $netComm;
                }
            }

            $placedIst = (new DateTimeImmutable((string) $r['placed_utc'], $tzUtc))
                ->setTimezone($tzIst)
                ->format('d M Y, h:i A');

            $holdIst = '—';
            if ($commEnabled && $cStatus !== '') {
                if (!empty($r['refund_review_required'])) {
                    $holdIst = 'Held (Refund / Manual Review)';
                } elseif ($cStatus === 'pending') {
                    $holdIst = 'After delivery';
                } elseif (!empty($r['holding_ends_at'])) {
                    $holdIst = (new DateTimeImmutable((string) $r['holding_ends_at'], $tzUtc))
                        ->setTimezone($tzIst)
                        ->format('d M Y, h:i A IST');
                }
            }

            $ordersOut[] = [
                'order_number' => (string) $r['order_number'],
                'placed_ist' => $placedIst,
                'attribution_source' => ucfirst($src),
                'order_status' => ucwords(str_replace('_', ' ', $ost)),
                'subtotal_paise' => $subtotalPaise,
                'discount_paise' => $discountPaise,
                'refund_paise' => $refundPaise,
                'net_product_sales_paise' => $netSalesPaise,
                'rate_percent' => $commEnabled && $r['rate_percent'] !== null ? number_format((float) $r['rate_percent'], 2) . '%' : '—',
                'commission_paise' => $commEnabled && $commPaise !== null ? max(0, $commPaise - $revPaise) : null,
                'commission_status' => $commEnabled && $cStatus !== '' ? ucwords(str_replace('_', ' ', $cStatus)) : '—',
                'release_date_ist' => $holdIst,
            ];
        }

        if ($commEnabled && class_exists('PartnerPayoutService')) {
            $summary['current_balances'] = PartnerPayoutService::creatorBalances($pdo, $creatorId);
            $nrReviewWhere = $hasReviewCol ? ' AND refund_review_required = 0' : '';
            $nrStmt = $pdo->prepare(
                "SELECT holding_ends_at, GREATEST(0, commission_paise - reversed_paise) AS net_paise
                 FROM partner_commissions
                 WHERE creator_id = ? AND status = 'on_hold' AND holding_ends_at IS NOT NULL{$nrReviewWhere}
                 ORDER BY holding_ends_at ASC
                 LIMIT 20"
            );
            $nrStmt->execute([$creatorId]);
            $nrRows = $nrStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if ($nrRows !== []) {
                $firstHold = (string) $nrRows[0]['holding_ends_at'];
                $nrAmt = 0;
                $nrCnt = 0;
                foreach ($nrRows as $nrr) {
                    if ((string) $nrr['holding_ends_at'] === $firstHold) {
                        $nrAmt += (int) $nrr['net_paise'];
                        $nrCnt++;
                    }
                }
                $nrIst = (new DateTimeImmutable($firstHold, $tzUtc))->setTimezone($tzIst)->format('d M Y, h:i A \I\S\T');
                $summary['next_release'] = [
                    'amount_paise' => $nrAmt,
                    'orders_count' => $nrCnt,
                    'release_ist' => strtotime($firstHold . ' UTC') <= time() ? 'Awaiting Release Processing' : $nrIst,
                ];
            }
        }

        return ['summary' => $summary, 'orders' => $ordersOut];
    }

    /**
     * Build formula-safe, Excel-compatible CSV attachment in memory (zero temp files).
     *
     * @return array{filename: string, mime: string, content: string, summary: array<string, mixed>}
     */
    public static function buildCsvAttachment(PDO $pdo, int $creatorId, string $startIst, string $endIst, bool $includeCommission = true): array
    {
        $data = self::computePeriodData($pdo, $creatorId, $startIst, $endIst, $includeCommission);
        $header = [
            'Order #',
            'Order Date (IST)',
            'Attribution Source',
            'Order Status',
            'Product Subtotal (INR)',
            'Discounts (INR)',
            'Confirmed Product Refunds (INR)',
            'Net Product Sales (INR)',
            'Commission Rate',
            'Net Commission (INR)',
            'Commission Status',
            'Release Date (IST)',
        ];
        $rows = [];
        foreach ($data['orders'] as $o) {
            $rows[] = [
                $o['order_number'],
                $o['placed_ist'],
                $o['attribution_source'],
                $o['order_status'],
                self::paiseToInr($o['subtotal_paise']),
                self::paiseToInr($o['discount_paise']),
                self::paiseToInr($o['refund_paise']),
                self::paiseToInr($o['net_product_sales_paise']),
                $o['rate_percent'],
                $o['commission_paise'] !== null ? self::paiseToInr($o['commission_paise']) : '—',
                $o['commission_status'],
                $o['release_date_ist'] ?? '—',
            ];
        }

        $filename = ReportCsvExport::safeFilename("partner-report-{$creatorId}-{$startIst}-to-{$endIst}") . '.csv';
        $content = ReportCsvExport::buildString($header, $rows);

        return [
            'filename' => $filename,
            'mime' => 'text/csv; charset=UTF-8',
            'content' => $content,
            'summary' => $data['summary'],
        ];
    }

    /**
     * Resolve the next due completed IST reporting period, or null if not due yet.
     *
     * @param array<string, string> $cfg
     * @return array{period_start_ist: string, period_end_ist: string, scheduled_for_utc: string, frequency: string}|null
     */
    public static function resolveDueSchedulePeriod(array $cfg, ?DateTimeImmutable $nowIst = null): ?array
    {
        if (($cfg['auto_report_enabled'] ?? '0') !== '1') {
            return null;
        }
        $tzIst = new DateTimeZone('Asia/Kolkata');
        $tzUtc = new DateTimeZone('UTC');
        $now = $nowIst ? $nowIst->setTimezone($tzIst) : new DateTimeImmutable('now', $tzIst);
        $sendTime = $cfg['auto_report_send_time_ist'] ?? '09:00';
        $freq = $cfg['auto_report_frequency'] ?? 'weekly';
        $lastEnd = trim((string) ($cfg['auto_report_last_period_end_ist'] ?? ''));

        $todayStr = $now->format('Y-m-d');
        $sendToday = DateTimeImmutable::createFromFormat('Y-m-d H:i', $todayStr . ' ' . $sendTime, $tzIst);
        if (!$sendToday) {
            return null;
        }

        $periodStart = null;
        $periodEnd = null;
        $scheduledIst = $sendToday;

        if ($freq === 'weekly') {
            $targetDow = max(1, min(7, (int) ($cfg['auto_report_weekly_day'] ?? 1)));
            $curDow = (int) $now->format('N');
            $daysSinceTarget = ($curDow - $targetDow + 7) % 7;
            $latestSendDate = $now->modify('-' . $daysSinceTarget . ' days')->format('Y-m-d');
            $latestSendAt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $latestSendDate . ' ' . $sendTime, $tzIst);
            if ($latestSendAt && $now < $latestSendAt) {
                $latestSendAt = $latestSendAt->modify('-7 days');
            }
            if ($latestSendAt) {
                $periodEndDt = $latestSendAt->modify('-1 day');
                $periodStartDt = $latestSendAt->modify('-7 days');
                $periodStart = $periodStartDt->format('Y-m-d');
                $periodEnd = $periodEndDt->format('Y-m-d');
                $scheduledIst = $latestSendAt;
            }
        } elseif ($freq === 'monthly') {
            $targetDom = max(1, min(28, (int) ($cfg['auto_report_monthly_day'] ?? 1)));
            $curDom = (int) $now->format('j');
            $sendMonth = $now;
            if ($curDom < $targetDom || ($curDom === $targetDom && $now < $sendToday)) {
                $sendMonth = $now->modify('first day of last month');
            }
            $sendDateStr = $sendMonth->format('Y-m-') . str_pad((string) $targetDom, 2, '0', STR_PAD_LEFT);
            $scheduledIst = DateTimeImmutable::createFromFormat('Y-m-d H:i', $sendDateStr . ' ' . $sendTime, $tzIst) ?: $sendToday;
            $prevMonth = $sendMonth->modify('first day of last month');
            $periodStart = $prevMonth->format('Y-m-01');
            $periodEnd = $prevMonth->format('Y-m-t');
        } else {
            // biweekly (15 days) or custom (N days)
            $intervalDays = $freq === 'biweekly' ? 15 : max(1, min(90, (int) ($cfg['auto_report_custom_days'] ?? 14)));
            $anchorStr = trim((string) ($cfg['auto_report_interval_start_ist'] ?? ''));
            if ($anchorStr === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $anchorStr) !== 1) {
                $anchorStr = $now->modify('-' . $intervalDays . ' days')->format('Y-m-d');
            }
            $anchor = DateTimeImmutable::createFromFormat('Y-m-d H:i', $anchorStr . ' ' . $sendTime, $tzIst);
            if (!$anchor) {
                return null;
            }
            if ($lastEnd !== '') {
                $nextStart = DateTimeImmutable::createFromFormat('Y-m-d', $lastEnd, $tzIst)->modify('+1 day');
                $nextEnd = $nextStart->modify('+' . ($intervalDays - 1) . ' days');
                $dueAt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $nextEnd->modify('+1 day')->format('Y-m-d') . ' ' . $sendTime, $tzIst);
                if ($dueAt && $now >= $dueAt) {
                    $periodStart = $nextStart->format('Y-m-d');
                    $periodEnd = $nextEnd->format('Y-m-d');
                    $scheduledIst = $dueAt;
                }
            } else {
                $dueAt = $anchor->modify('+' . $intervalDays . ' days');
                if ($now >= $dueAt) {
                    $periodStart = $anchor->format('Y-m-d');
                    $periodEnd = $dueAt->modify('-1 day')->format('Y-m-d');
                    $scheduledIst = $dueAt;
                }
            }
        }

        if ($periodStart === null || $periodEnd === null) {
            return null;
        }
        if ($lastEnd !== '' && $periodEnd <= $lastEnd) {
            return null;
        }
        if ($lastEnd !== '' && $periodStart <= $lastEnd) {
            $adjStart = DateTimeImmutable::createFromFormat('Y-m-d', $lastEnd, $tzIst)->modify('+1 day')->format('Y-m-d');
            if ($adjStart > $periodEnd) {
                return null;
            }
            $periodStart = $adjStart;
        }

        return [
            'period_start_ist' => $periodStart,
            'period_end_ist' => $periodEnd,
            'scheduled_for_utc' => $scheduledIst->setTimezone($tzUtc)->format('Y-m-d H:i:s'),
            'frequency' => $freq,
        ];
    }

    /**
     * Process a small batch of scheduled automatic partner reports safely.
     *
     * @return array{processed: int, queued: int, skipped: int, period?: string}
     */
    public static function runScheduledBatch(PDO $pdo, int $batchSize = 25, ?DateTimeImmutable $nowIst = null): array
    {
        if (!self::tablesReady($pdo)) {
            return ['processed' => 0, 'queued' => 0, 'skipped' => 0];
        }
        $cfg = self::getConfig($pdo);
        $due = self::resolveDueSchedulePeriod($cfg, $nowIst);
        if ($due === null) {
            return ['processed' => 0, 'queued' => 0, 'skipped' => 0];
        }

        $startIst = $due['period_start_ist'];
        $endIst = $due['period_end_ist'];
        $freq = $due['frequency'];
        $schedUtc = $due['scheduled_for_utc'];
        $includeComm = ($cfg['auto_report_include_commission'] ?? '1') === '1';
        $includeAttr = ($cfg['auto_report_include_attribution'] ?? '1') === '1';
        $skipEmpty = ($cfg['auto_report_skip_empty'] ?? '1') === '1';

        $hasAutoPref = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partner_creators' AND COLUMN_NAME = 'auto_report_enabled'"
        )->fetchColumn() > 0;
        $autoPrefWhere = $hasAutoPref ? ' AND c.auto_report_enabled = 1' : '';

        $stmt = $pdo->prepare(
            "SELECT c.id, c.email, p.full_name
             FROM partner_creators c
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             LEFT JOIN partner_report_deliveries d
               ON d.creator_id = c.id
              AND d.idempotency_key = CONCAT('sched:', c.id, ':', ?, ':', ?)
             WHERE c.status = 'active'
               AND p.email_notifications = 1{$autoPrefWhere}
               AND d.id IS NULL
             ORDER BY c.id ASC
             LIMIT ?"
        );
        $stmt->bindValue(1, $startIst);
        $stmt->bindValue(2, $endIst);
        $stmt->bindValue(3, max(1, min(100, $batchSize)), PDO::PARAM_INT);
        $stmt->execute();
        $partners = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $processed = 0;
        $queued = 0;
        $skipped = 0;

        foreach ($partners as $p) {
            $cid = (int) $p['id'];
            $email = trim((string) ($p['email'] ?? ''));
            $idem = "sched:{$cid}:{$startIst}:{$endIst}";
            $data = self::computePeriodData($pdo, $cid, $startIst, $endIst, $includeComm);
            $sum = $data['summary'];
            $processed++;

            if ($skipEmpty && (int) $sum['total_orders'] === 0) {
                $pdo->prepare(
                    'INSERT IGNORE INTO partner_report_deliveries
                     (creator_id, trigger_type, frequency, period_start_ist, period_end_ist, scheduled_for_utc, attachment_format, include_commission, include_attribution, orders_count, net_sales_paise, queue_id, idempotency_key)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, NULL, ?)'
                )->execute([$cid, 'scheduled', $freq, $startIst, $endIst, $schedUtc, 'csv', $includeComm ? 1 : 0, $includeAttr ? 1 : 0, $idem]);
                $skipped++;
                continue;
            }

            $qId = self::enqueueReportDelivery($pdo, $cid, $email, 'scheduled', $freq, $startIst, $endIst, $schedUtc, $includeComm, $includeAttr, (int) $sum['total_orders'], (int) $sum['net_product_sales_paise'], $idem, null);
            if ($qId !== null) {
                $queued++;
            }
        }

        // Check if any eligible partners remain for this due period; if 0, advance last_period_end_ist
        $remStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM partner_creators c
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             LEFT JOIN partner_report_deliveries d
               ON d.creator_id = c.id
              AND d.idempotency_key = CONCAT('sched:', c.id, ':', ?, ':', ?)
             WHERE c.status = 'active'
               AND p.email_notifications = 1{$autoPrefWhere}
               AND d.id IS NULL"
        );
        $remStmt->execute([$startIst, $endIst]);
        if ((int) $remStmt->fetchColumn() === 0) {
            $pdo->prepare(
                "INSERT INTO partner_settings (setting_key, setting_value)
                 VALUES ('auto_report_last_period_end_ist', ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
            )->execute([$endIst]);
        }

        return ['processed' => $processed, 'queued' => $queued, 'skipped' => $skipped, 'period' => $startIst . '..' . $endIst];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function enqueueManualReport(int $creatorId, string $startIst, string $endIst, ?int $actingAdminUserId = null): array
    {
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Report delivery tables are not installed yet. Apply migration 1.72.0 first.'];
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startIst) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $endIst) !== 1 || $startIst > $endIst) {
            return ['ok' => false, 'message' => 'Enter a valid IST date range (Start <= End).'];
        }
        $pdo = Database::pdo();
        $cStmt = $pdo->prepare(
            'SELECT c.id, c.email, c.status, p.full_name
             FROM partner_creators c
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             WHERE c.id = ? LIMIT 1'
        );
        $cStmt->execute([$creatorId]);
        $c = $cStmt->fetch(PDO::FETCH_ASSOC);
        if (!$c) {
            return ['ok' => false, 'message' => 'Partner account not found.'];
        }
        if ((string) $c['status'] !== 'active') {
            return ['ok' => false, 'message' => 'Reports can only be sent to active partner accounts.'];
        }

        $cfg = self::getConfig($pdo);
        $includeComm = ($cfg['auto_report_include_commission'] ?? '1') === '1';
        $includeAttr = ($cfg['auto_report_include_attribution'] ?? '1') === '1';
        $data = self::computePeriodData($pdo, $creatorId, $startIst, $endIst, $includeComm);
        $sum = $data['summary'];
        $idem = 'manual:' . $creatorId . ':' . $startIst . ':' . $endIst . ':' . bin2hex(random_bytes(6));

        $qId = self::enqueueReportDelivery(
            $pdo,
            $creatorId,
            (string) $c['email'],
            'manual',
            'manual',
            $startIst,
            $endIst,
            gmdate('Y-m-d H:i:s'),
            $includeComm,
            $includeAttr,
            (int) $sum['total_orders'],
            (int) $sum['net_product_sales_paise'],
            $idem,
            $actingAdminUserId
        );

        if ($qId === null) {
            return ['ok' => false, 'message' => 'Failed to queue partner report email.'];
        }
        AuditLog::write('partner.manual_report_queued', 'partner_creator', (string) $creatorId, ['period' => "{$startIst}..{$endIst}", 'queue_id' => $qId], $actingAdminUserId);

        return ['ok' => true, 'message' => 'Partner performance report queued for delivery.'];
    }

    private static function enqueueReportDelivery(
        PDO $pdo,
        int $creatorId,
        string $email,
        string $triggerType,
        string $frequency,
        string $startIst,
        string $endIst,
        string $scheduledUtc,
        bool $includeComm,
        bool $includeAttr,
        int $ordersCount,
        int $netSalesPaise,
        string $idempotencyKey,
        ?int $adminId
    ): ?int {
        if ($email === '' || !class_exists('NotificationQueueService') || !NotificationQueueService::tableReady()) {
            return null;
        }
        $payload = [
            'creator_id' => $creatorId,
            'period_start_ist' => $startIst,
            'period_end_ist' => $endIst,
            'include_commission' => $includeComm,
            'include_attribution' => $includeAttr,
        ];
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($payloadJson === false) {
            return null;
        }

        $pdo->beginTransaction();
        try {
            $qStmt = $pdo->prepare(
                "INSERT IGNORE INTO notification_queue
                 (event_type, channel, recipient, recipient_ref, template_key, payload_json, status, idempotency_key, max_attempts)
                 VALUES ('partner.performance.report', 'email', ?, ?, 'partner.performance.report.email', ?, 'pending', ?, 5)"
            );
            $qStmt->execute([$email, 'partner_creator:' . $creatorId, $payloadJson, $idempotencyKey]);
            $qId = (int) $pdo->lastInsertId();
            if ($qId <= 0) {
                $sel = $pdo->prepare('SELECT id FROM notification_queue WHERE idempotency_key = ? LIMIT 1');
                $sel->execute([$idempotencyKey]);
                $qId = (int) ($sel->fetchColumn() ?: 0);
            }

            $dStmt = $pdo->prepare(
                'INSERT IGNORE INTO partner_report_deliveries
                 (creator_id, trigger_type, frequency, period_start_ist, period_end_ist, scheduled_for_utc, attachment_format, include_commission, include_attribution, orders_count, net_sales_paise, queue_id, idempotency_key, requested_by_admin_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $dStmt->execute([
                $creatorId,
                $triggerType,
                $frequency,
                $startIst,
                $endIst,
                $scheduledUtc,
                'csv',
                $includeComm ? 1 : 0,
                $includeAttr ? 1 : 0,
                $ordersCount,
                $netSalesPaise,
                $qId > 0 ? $qId : null,
                $idempotencyKey,
                $adminId,
            ]);
            $pdo->commit();

            return $qId > 0 ? $qId : null;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return null;
        }
    }

    /**
     * Compute the next scheduled report date & time in IST using existing schedule rules.
     *
     * @param array<string, string> $cfg
     */
    public static function nextScheduledRunDisplay(array $cfg, ?DateTimeImmutable $nowIst = null): ?string
    {
        if (($cfg['auto_report_enabled'] ?? '0') !== '1') {
            return null;
        }
        $tzIst = new DateTimeZone('Asia/Kolkata');
        $now = $nowIst ? $nowIst->setTimezone($tzIst) : new DateTimeImmutable('now', $tzIst);
        $sendTime = trim((string) ($cfg['auto_report_send_time_ist'] ?? '09:00'));
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $sendTime) !== 1) {
            $sendTime = '09:00';
        }
        $freq = (string) ($cfg['auto_report_frequency'] ?? 'weekly');
        $lastEnd = trim((string) ($cfg['auto_report_last_period_end_ist'] ?? ''));

        $nextAt = null;
        if ($freq === 'weekly') {
            $targetDow = max(1, min(7, (int) ($cfg['auto_report_weekly_day'] ?? 1)));
            $curDow = (int) $now->format('N');
            $daysUntil = ($targetDow - $curDow + 7) % 7;
            $candDate = $now->modify('+' . $daysUntil . ' days')->format('Y-m-d');
            $nextAt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $candDate . ' ' . $sendTime, $tzIst);
            if ($nextAt && $nextAt <= $now) {
                $nextAt = $nextAt->modify('+7 days');
            }
        } elseif ($freq === 'monthly') {
            $targetDom = max(1, min(28, (int) ($cfg['auto_report_monthly_day'] ?? 1)));
            $candDate = $now->format('Y-m-') . str_pad((string) $targetDom, 2, '0', STR_PAD_LEFT);
            $nextAt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $candDate . ' ' . $sendTime, $tzIst);
            if ($nextAt && $nextAt <= $now) {
                $nextAt = $nextAt->modify('first day of next month')->setDate(
                    (int) $nextAt->modify('first day of next month')->format('Y'),
                    (int) $nextAt->modify('first day of next month')->format('m'),
                    $targetDom
                );
            }
        } else {
            $intervalDays = $freq === 'biweekly' ? 15 : max(1, min(90, (int) ($cfg['auto_report_custom_days'] ?? 14)));
            if ($lastEnd !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $lastEnd) === 1) {
                $nextStart = DateTimeImmutable::createFromFormat('Y-m-d', $lastEnd, $tzIst)->modify('+1 day');
                $dueDate = $nextStart->modify('+' . $intervalDays . ' days')->format('Y-m-d');
                $nextAt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $dueDate . ' ' . $sendTime, $tzIst);
            } else {
                $anchorStr = trim((string) ($cfg['auto_report_interval_start_ist'] ?? ''));
                if ($anchorStr === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $anchorStr) !== 1) {
                    $anchorStr = $now->format('Y-m-d');
                }
                $anchor = DateTimeImmutable::createFromFormat('Y-m-d H:i', $anchorStr . ' ' . $sendTime, $tzIst);
                if ($anchor) {
                    $nextAt = $anchor->modify('+' . $intervalDays . ' days');
                    while ($nextAt <= $now) {
                        $nextAt = $nextAt->modify('+' . $intervalDays . ' days');
                    }
                }
            }
        }

        return $nextAt ? $nextAt->format('d M Y, H:i') . ' IST' : null;
    }

    private static ?string $lastDeliveryQueryError = null;

    public static function lastDeliveryQueryError(): ?string
    {
        return self::$lastDeliveryQueryError;
    }

    /** @return list<array<string, mixed>> */
    public static function listDeliveries(int $limit = 50, ?int $creatorId = null): array
    {
        self::$lastDeliveryQueryError = null;
        if (!self::tablesReady()) {
            return [];
        }
        try {
            $pdo = Database::pdo();
            $where = $creatorId !== null && $creatorId > 0 ? 'WHERE d.creator_id = ?' : '';
            $sql = "SELECT d.*, c.application_ref, c.email AS partner_email, p.full_name AS partner_name,
                           nq.status AS queue_status, nq.sent_at, nq.error_message AS last_error
                    FROM partner_report_deliveries d
                    INNER JOIN partner_creators c ON c.id = d.creator_id
                    INNER JOIN partner_creator_profiles p ON p.creator_id = d.creator_id
                    LEFT JOIN notification_queue nq ON nq.id = d.queue_id
                    {$where}
                    ORDER BY d.id DESC
                    LIMIT ?";
            $stmt = $pdo->prepare($sql);
            $idx = 1;
            if ($creatorId !== null && $creatorId > 0) {
                $stmt->bindValue($idx++, $creatorId, PDO::PARAM_INT);
            }
            $stmt->bindValue($idx, max(1, min(200, $limit)), PDO::PARAM_INT);
            $stmt->execute();

            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            error_log('PartnerReportService::listDeliveries failed: ' . $e->getMessage());
            self::$lastDeliveryQueryError = 'Unable to load report delivery history right now. Please check server logs.';
            return [];
        }
    }

    public static function paiseToInr(int $paise): string
    {
        $neg = $paise < 0;
        $abs = abs($paise);

        return ($neg ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
