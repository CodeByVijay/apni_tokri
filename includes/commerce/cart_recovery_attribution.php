<?php

declare(strict_types=1);

/**
 * Attributes paid orders to recovery reminders (idempotent per order).
 * Safe post-commit hook + reconciliation cron.
 */
final class CartRecoveryAttributionService
{
    public static function afterOrderPaid(int $orderId): void
    {
        if ($orderId <= 0 || !CartRecoverySchema::ready()) {
            return;
        }
        try {
            self::attributeOrder($orderId);
        } catch (Throwable $e) {
            error_log('CartRecoveryAttributionService::afterOrderPaid order_id=' . $orderId);
        }
    }

    public static function reconcilePending(int $limit = 50): int
    {
        if (!CartRecoverySchema::ready()) {
            return 0;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "SELECT id FROM orders
             WHERE payment_status = 'paid' AND placed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
               AND id NOT IN (SELECT order_id FROM cart_recovery_attributions)
             ORDER BY id DESC LIMIT ?"
        );
        $stmt->bindValue(1, max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $n = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $oid) {
            if (self::attributeOrder((int) $oid)) {
                $n++;
            }
        }

        return $n;
    }

    private static function attributeOrder(int $orderId): bool
    {
        $pdo = Database::pdo();
        $exists = $pdo->prepare('SELECT 1 FROM cart_recovery_attributions WHERE order_id = ? LIMIT 1');
        $exists->execute([$orderId]);
        if ($exists->fetchColumn()) {
            return false;
        }
        $orderStmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? AND payment_status = ? LIMIT 1');
        $orderStmt->execute([$orderId, 'paid']);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            return false;
        }
        $customerId = (int) ($order['customer_id'] ?? 0);
        if ($customerId <= 0) {
            return false;
        }
        $windowDays = CartRecoverySettings::attributionWindowDays();
        $remStmt = $pdo->prepare(
            "SELECT r.* FROM cart_recovery_reminders r
             WHERE r.customer_id = ? AND r.status IN ('sent','smtp_accepted','manually_confirmed')
               AND r.channel IN ('email','whatsapp_compose')
               AND COALESCE(r.sent_at, r.manually_confirmed_at, r.created_at) <= ?
               AND COALESCE(r.sent_at, r.manually_confirmed_at, r.created_at) >= DATE_SUB(?, INTERVAL ? DAY)
             ORDER BY r.id ASC"
        );
        $paidAt = (string) ($order['paid_at'] ?? $order['updated_at'] ?? date('Y-m-d H:i:s'));
        $remStmt->execute([$customerId, $paidAt, $paidAt, $windowDays]);
        $candidates = $remStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $reminder = null;
        foreach ($candidates as $row) {
            if ((string) ($row['channel'] ?? '') === 'whatsapp_compose'
                && (string) ($row['status'] ?? '') !== 'manually_confirmed') {
                continue;
            }
            if (self::reminderMatchesOrder($row, $order)) {
                $reminder = $row;
                break;
            }
        }
        if ($reminder === null) {
            return false;
        }
        $merch = max(0.0, (float) ($order['subtotal'] ?? 0) - (float) ($order['discount_total'] ?? 0));
        $delivery = (float) ($order['delivery_fee'] ?? 0);
        $pdo->prepare(
            'INSERT INTO cart_recovery_attributions
             (order_id, customer_id, reminder_id, attributed_merchandise_inr, attributed_delivery_inr, attribution_window_ends_at, note)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(?, INTERVAL ? DAY), ?)'
        )->execute([
            $orderId,
            $customerId,
            (int) ($reminder['id'] ?? 0),
            round($merch, 2),
            round($delivery, 2),
            $paidAt,
            $windowDays,
            'Estimate — correlation, not proof of causation.',
        ]);

        return true;
    }

    /** @param array<string, mixed> $reminder @param array<string, mixed> $order */
    private static function reminderMatchesOrder(array $reminder, array $order): bool
    {
        if ((string) ($reminder['recovery_kind'] ?? '') === 'checkout_payment') {
            return (int) ($reminder['order_id'] ?? 0) === (int) ($order['id'] ?? 0);
        }
        $snapJson = (string) ($reminder['cart_snapshot_json'] ?? '');
        if ($snapJson === '') {
            return true;
        }
        try {
            $snap = json_decode($snapJson, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            return false;
        }
        if (!is_array($snap) || empty($snap['lines'])) {
            return true;
        }
        $stmt = Database::pdo()->prepare(
            'SELECT variant_id, quantity FROM order_items WHERE order_id = ?'
        );
        $stmt->execute([(int) ($order['id'] ?? 0)]);
        $orderVariants = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $oi) {
            $orderVariants[(int) $oi['variant_id']] = (int) $oi['quantity'];
        }
        foreach ($snap['lines'] as $line) {
            $vid = (int) ($line['variant_id'] ?? 0);
            if ($vid > 0 && isset($orderVariants[$vid])) {
                return true;
            }
        }

        return false;
    }
}