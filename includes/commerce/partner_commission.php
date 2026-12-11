<?php

declare(strict_types=1);

/**
 * Partner Hub Step C — Exact-Arithmetic Commission Calculation & Ledger Service.
 *
 * Compatible with PHP 7.3 and PHP 8.x.
 * All monetary amounts are handled in integer paise (1 INR = 100 paise).
 */
final class PartnerCommissionService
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
                   AND TABLE_NAME IN ('partner_commissions', 'partner_commission_ledger', 'partner_commission_overrides', 'partner_order_attributions')"
            );
            $stmt->execute();
            self::$tablesReady = ((int) $stmt->fetchColumn()) === 4;
        } catch (Throwable $e) {
            self::$tablesReady = false;
        }

        return self::$tablesReady;
    }

    public static function clearCache(): void
    {
        self::$tablesReady = null;
    }

    /** @param int|float|string $amountInr */
    public static function inrToPaise($amountInr): int
    {
        $formatted = number_format((float) $amountInr, 2, '.', '');
        $neg = false;
        if (substr($formatted, 0, 1) === '-') {
            $neg = true;
            $formatted = substr($formatted, 1);
        }
        $parts = explode('.', $formatted, 2);
        $rupees = (int) ($parts[0] ?? 0);
        $paise = (int) str_pad((string) ($parts[1] ?? '0'), 2, '0', STR_PAD_RIGHT);
        $total = ($rupees * 100) + $paise;

        return $neg ? -$total : $total;
    }

    public static function paiseToInr(int $paise): string
    {
        $neg = $paise < 0;
        $abs = abs($paise);
        $rupees = intdiv($abs, 100);
        $rem = $abs % 100;

        return ($neg ? '-' : '') . $rupees . '.' . str_pad((string) $rem, 2, '0', STR_PAD_LEFT);
    }

    public static function calculateCommissionPaise(int $eligiblePaise, string $ratePercent): int
    {
        if ($eligiblePaise <= 0) {
            return 0;
        }
        $rateBps = (int) round((float) $ratePercent * 100);
        if ($rateBps <= 0) {
            return 0;
        }
        if ($rateBps > 10000) {
            $rateBps = 10000;
        }

        return intdiv(($eligiblePaise * $rateBps) + 5000, 10000);
    }

    public static function isCommissionEnabled(PDO $pdo): bool
    {
        $stmt = $pdo->prepare("SELECT setting_value FROM partner_settings WHERE setting_key = 'commission_enabled' LIMIT 1");
        $stmt->execute();

        return trim((string) ($stmt->fetchColumn() ?: '0')) === '1';
    }

    public static function resolveRatePercent(PDO $pdo, int $creatorId): ?string
    {
        $ov = $pdo->prepare('SELECT commission_percent FROM partner_commission_overrides WHERE creator_id = ? LIMIT 1');
        $ov->execute([$creatorId]);
        $ovVal = $ov->fetchColumn();
        if ($ovVal !== false && $ovVal !== null && trim((string) $ovVal) !== '') {
            return number_format((float) $ovVal, 2, '.', '');
        }

        $def = $pdo->prepare("SELECT setting_value FROM partner_settings WHERE setting_key = 'default_commission_percent' LIMIT 1");
        $def->execute();
        $defVal = trim((string) ($def->fetchColumn() ?: ''));
        if ($defVal === '' || !is_numeric($defVal) || (float) $defVal < 0) {
            return null;
        }

        return number_format((float) $defVal, 2, '.', '');
    }

    public static function holdingDays(PDO $pdo): int
    {
        $stmt = $pdo->prepare("SELECT setting_value FROM partner_settings WHERE setting_key = 'commission_holding_days' LIMIT 1");
        $stmt->execute();
        $days = (int) trim((string) ($stmt->fetchColumn() ?: '7'));

        return max(0, min($days, 90));
    }

    /**
     * Triggered when an order's payment is verified/paid. Idempotent.
     */
    public static function onOrderPaid(PDO $pdo, int $orderId): void
    {
        if ($orderId <= 0 || !self::tablesReady($pdo) || !self::isCommissionEnabled($pdo)) {
            return;
        }

        $attrStmt = $pdo->prepare(
            'SELECT creator_id, attribution_source FROM partner_order_attributions WHERE order_id = ? LIMIT 1'
        );
        $attrStmt->execute([$orderId]);
        $attr = $attrStmt->fetch(PDO::FETCH_ASSOC);
        if (!$attr) {
            return;
        }

        $dup = $pdo->prepare('SELECT id FROM partner_commissions WHERE order_id = ? LIMIT 1 FOR UPDATE');
        $dup->execute([$orderId]);
        if ($dup->fetchColumn()) {
            return;
        }

        $ordStmt = $pdo->prepare(
            'SELECT id, subtotal, discount_total, delivery_fee, payment_status, status FROM orders WHERE id = ? LIMIT 1'
        );
        $ordStmt->execute([$orderId]);
        $order = $ordStmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            return;
        }
        if (strtolower((string) ($order['payment_status'] ?? '')) !== 'paid'
            || strtolower((string) ($order['status'] ?? '')) === 'cancelled') {
            return;
        }
        $capStmt = $pdo->prepare("SELECT 1 FROM payments WHERE order_id = ? AND status = 'captured' LIMIT 1");
        $capStmt->execute([$orderId]);
        if (!$capStmt->fetchColumn()) {
            return;
        }

        $creatorId = (int) $attr['creator_id'];
        $ratePercent = self::resolveRatePercent($pdo, $creatorId);
        if ($ratePercent === null) {
            return;
        }

        $grossPaise = self::inrToPaise($order['subtotal'] ?? 0);
        $discountPaise = self::inrToPaise($order['discount_total'] ?? 0);
        $deliveryPaise = self::inrToPaise($order['delivery_fee'] ?? 0);
        $eligiblePaise = max(0, $grossPaise - $discountPaise);
        $commissionPaise = self::calculateCommissionPaise($eligiblePaise, $ratePercent);
        $holdDays = self::holdingDays($pdo);

        try {
            $ins = $pdo->prepare(
                "INSERT INTO partner_commissions
                 (order_id, creator_id, attribution_source, rate_percent, gross_product_paise, discount_paise,
                  delivery_fee_paise, eligible_amount_paise, commission_paise, status, holding_days, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, UTC_TIMESTAMP())"
            );
            $ins->execute([
                $orderId,
                $creatorId,
                (string) $attr['attribution_source'],
                $ratePercent,
                $grossPaise,
                $discountPaise,
                $deliveryPaise,
                $eligiblePaise,
                $commissionPaise,
                $holdDays,
            ]);
            $commissionId = (int) $pdo->lastInsertId();
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return;
            }
            throw $e;
        }

        self::appendLedger(
            $pdo,
            $creatorId,
            $commissionId,
            null,
            'commission_pending',
            $commissionPaise,
            'comm_pending:' . $orderId,
            sprintf('Pending commission (%s%% on INR %s)', $ratePercent, self::paiseToInr($eligiblePaise))
        );
    }

    /**
     * Triggered when an order is marked delivered. Starts holding period. Idempotent.
     */
    public static function onOrderDelivered(PDO $pdo, int $orderId): void
    {
        if ($orderId <= 0 || !self::tablesReady($pdo)) {
            return;
        }

        $stmt = $pdo->prepare('SELECT * FROM partner_commissions WHERE order_id = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$orderId]);
        $comm = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$comm) {
            self::onOrderPaid($pdo, $orderId);
            $stmt->execute([$orderId]);
            $comm = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        if (!$comm || (string) $comm['status'] !== 'pending') {
            return;
        }

        $commissionId = (int) $comm['id'];
        $creatorId = (int) $comm['creator_id'];
        $holdDays = max(0, (int) ($comm['holding_days'] ?? 7));

        if ($holdDays === 0) {
            $pdo->prepare(
                "UPDATE partner_commissions
                 SET status = 'available', delivered_at = UTC_TIMESTAMP(), holding_ends_at = UTC_TIMESTAMP(), available_at = UTC_TIMESTAMP()
                 WHERE id = ? AND status = 'pending'"
            )->execute([$commissionId]);
            self::appendLedger($pdo, $creatorId, $commissionId, null, 'commission_available', 0, 'comm_avail:' . $orderId, 'Delivered with 0-day holding period');
        } else {
            $pdo->prepare(
                "UPDATE partner_commissions
                 SET status = 'on_hold',
                     delivered_at = UTC_TIMESTAMP(),
                     holding_ends_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY)
                 WHERE id = ? AND status = 'pending'"
            )->execute([$holdDays, $commissionId]);
            self::appendLedger($pdo, $creatorId, $commissionId, null, 'commission_on_hold', 0, 'comm_hold:' . $orderId, "Holding period started ({$holdDays} days)");
        }
    }

    /**
     * Releases mature on_hold commissions to available. Intended for cron execution.
     */
    public static function releaseMatureHolds(?PDO $pdo = null): int
    {
        if (!self::tablesReady($pdo)) {
            return 0;
        }
        $db = $pdo ?? Database::pdo();
        $hasReviewCol = (int) $db->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partner_commissions' AND COLUMN_NAME = 'refund_review_required'"
        )->fetchColumn() > 0;
        $reviewWhere = $hasReviewCol ? ' AND refund_review_required = 0' : '';
        $reviewSel = $hasReviewCol ? ', refund_review_required' : ', 0 AS refund_review_required';

        $ids = $db->query(
            "SELECT id FROM partner_commissions
             WHERE status = 'on_hold' AND holding_ends_at IS NOT NULL AND holding_ends_at <= UTC_TIMESTAMP(){$reviewWhere}
             ORDER BY holding_ends_at ASC
             LIMIT 200"
        )->fetchAll(PDO::FETCH_COLUMN);

        $released = 0;
        $notifyList = [];
        foreach ($ids as $cid) {
            $cid = (int) $cid;
            Database::transaction(static function (PDO $tx) use ($cid, $reviewSel, &$released, &$notifyList): void {
                $stmt = $tx->prepare("SELECT id, order_id, creator_id, status{$reviewSel}, GREATEST(0, commission_paise - reversed_paise) AS net_paise FROM partner_commissions WHERE id = ? FOR UPDATE");
                $stmt->execute([$cid]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row || (string) $row['status'] !== 'on_hold' || !empty($row['refund_review_required'])) {
                    return;
                }
                $tx->prepare(
                    "UPDATE partner_commissions SET status = 'available', available_at = UTC_TIMESTAMP() WHERE id = ?"
                )->execute([$cid]);
                self::appendLedger(
                    $tx,
                    (int) $row['creator_id'],
                    $cid,
                    null,
                    'commission_available',
                    0,
                    'comm_avail:' . (int) $row['order_id'],
                    'Holding period completed'
                );
                $released++;
                $notifyList[] = [(int) $row['creator_id'], $cid, (int) ($row['net_paise'] ?? 0)];
            });
        }
        if ($notifyList !== [] && class_exists('PartnerEmailRenderer')) {
            foreach ($notifyList as $n) {
                PartnerEmailRenderer::enqueueCommissionAvailable($n[0], $n[1], $n[2]);
            }
        }

        return $released;
    }

    /**
     * Triggered when an order is cancelled. Idempotent.
     */
    public static function onOrderCancelled(PDO $pdo, int $orderId): void
    {
        if ($orderId <= 0 || !self::tablesReady($pdo)) {
            return;
        }
        $stmt = $pdo->prepare('SELECT * FROM partner_commissions WHERE order_id = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$orderId]);
        $comm = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$comm) {
            return;
        }
        $status = (string) $comm['status'];
        if (in_array($status, ['cancelled', 'reversed'], true)) {
            return;
        }

        $commissionId = (int) $comm['id'];
        $creatorId = (int) $comm['creator_id'];
        $remPaise = max(0, (int) $comm['commission_paise'] - (int) $comm['reversed_paise']);

        if (in_array($status, ['pending', 'on_hold', 'available'], true)) {
            $pdo->prepare(
                "UPDATE partner_commissions SET status = 'cancelled', reversed_paise = commission_paise WHERE id = ?"
            )->execute([$commissionId]);
            if ($remPaise > 0) {
                self::appendLedger($pdo, $creatorId, $commissionId, null, 'commission_cancelled', -$remPaise, 'comm_cancel:' . $orderId, 'Order cancelled');
            }
        }
    }

    /**
     * Triggered when a full or partial refund is applied to an order. Idempotent.
     */
    public static function onOrderRefunded(
        PDO $pdo,
        int $orderId,
        float $refundAmountInr,
        ?int $refundRequestId = null,
        ?int $paymentRefundId = null
    ): void {
        if ($orderId <= 0 || !self::tablesReady($pdo)) {
            return;
        }
        $stmt = $pdo->prepare('SELECT * FROM partner_commissions WHERE order_id = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$orderId]);
        $comm = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$comm) {
            return;
        }

        $commissionId = (int) $comm['id'];
        $creatorId = (int) $comm['creator_id'];
        $totalComm = (int) $comm['commission_paise'];
        $alreadyRev = (int) $comm['reversed_paise'];
        $remaining = max(0, $totalComm - $alreadyRev);
        if ($remaining <= 0) {
            return;
        }

        $ordStmt = $pdo->prepare('SELECT status, payment_status FROM orders WHERE id = ? LIMIT 1');
        $ordStmt->execute([$orderId]);
        $order = $ordStmt->fetch(PDO::FETCH_ASSOC);
        $isFullRefund = $order && (
            strtolower((string) ($order['payment_status'] ?? '')) === 'refunded'
            || strtolower((string) ($order['status'] ?? '')) === 'refunded'
        );

        if ($isFullRefund) {
            $reversePaise = $remaining;
        } else {
            $refundedEligiblePaise = 0;
            if ($refundRequestId !== null && $refundRequestId > 0) {
                $itemStmt = $pdo->prepare('SELECT COALESCE(SUM(amount_inr), 0) FROM refund_request_items WHERE refund_request_id = ?');
                $itemStmt->execute([$refundRequestId]);
                $refundedEligiblePaise = self::inrToPaise($itemStmt->fetchColumn() ?: 0);
            }
            if ($refundedEligiblePaise <= 0) {
                // Do not estimate partial refund reversals without reliable item-level allocation
                $hasRevCol = (int) ($pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partner_commissions' AND COLUMN_NAME = 'review_required'")->fetchColumn() ?: 0) > 0;
                $note = 'Partial refund (INR ' . self::paiseToInr(self::inrToPaise($refundAmountInr)) . ') lacks item-level allocation; manual review required.';
                if ($hasRevCol) {
                    $pdo->prepare('UPDATE partner_commissions SET review_required = 1, review_note = ? WHERE id = ?')
                        ->execute([$note, $commissionId]);
                }
                self::appendLedger(
                    $pdo,
                    $creatorId,
                    $commissionId,
                    null,
                    'refund_reversal',
                    0,
                    'refund_review:' . $orderId . ':' . ($paymentRefundId ?? $refundRequestId ?? md5((string) $refundAmountInr)),
                    $note
                );

                return;
            }
            $eligiblePaise = max(1, (int) $comm['eligible_amount_paise']);
            $prorated = intdiv(($totalComm * $refundedEligiblePaise) + intdiv($eligiblePaise, 2), $eligiblePaise);
            $reversePaise = min($remaining, max(0, $prorated));
        }

        if ($reversePaise <= 0) {
            return;
        }

        $idemSuffix = $paymentRefundId !== null && $paymentRefundId > 0
            ? ('pr_' . $paymentRefundId)
            : ($refundRequestId !== null && $refundRequestId > 0 ? ('rr_' . $refundRequestId) : md5($refundAmountInr . ':' . $alreadyRev));
        $idemKey = 'refund_rev:' . $orderId . ':' . $idemSuffix;

        $dupLedger = $pdo->prepare('SELECT 1 FROM partner_commission_ledger WHERE idempotency_key = ? LIMIT 1');
        $dupLedger->execute([$idemKey]);
        if ($dupLedger->fetchColumn()) {
            return;
        }

        $newReversed = $alreadyRev + $reversePaise;
        $status = (string) $comm['status'];
        $entryType = in_array($status, ['reserved', 'paid'], true) ? 'negative_adjustment' : 'refund_reversal';

        if ($newReversed >= $totalComm && !in_array($status, ['reserved', 'paid'], true)) {
            $pdo->prepare("UPDATE partner_commissions SET reversed_paise = ?, status = 'reversed' WHERE id = ?")
                ->execute([$newReversed, $commissionId]);
        } else {
            $pdo->prepare('UPDATE partner_commissions SET reversed_paise = ? WHERE id = ?')
                ->execute([$newReversed, $commissionId]);
        }

        self::appendLedger(
            $pdo,
            $creatorId,
            $commissionId,
            null,
            $entryType,
            -$reversePaise,
            $idemKey,
            'Refund reversal (INR ' . self::paiseToInr($reversePaise) . ')'
        );
    }

    public static function appendLedger(
        PDO $pdo,
        int $creatorId,
        ?int $commissionId,
        ?int $payoutRequestId,
        string $entryType,
        int $amountPaise,
        string $idempotencyKey,
        string $notes,
        ?int $adminUserId = null
    ): void {
        try {
            $pdo->prepare(
                'INSERT INTO partner_commission_ledger
                 (creator_id, commission_id, payout_request_id, entry_type, amount_paise, idempotency_key, notes, created_by_admin_id, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
            )->execute([
                $creatorId,
                $commissionId,
                $payoutRequestId,
                $entryType,
                $amountPaise,
                $idempotencyKey,
                substr($notes, 0, 500),
                $adminUserId,
            ]);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return;
            }
            throw $e;
        }
    }
}
