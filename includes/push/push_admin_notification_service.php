<?php

declare(strict_types=1);

/**
 * Enqueue admin push jobs (never blocks checkout — queue processed by cron/CLI).
 */
final class PushAdminNotificationService
{
    public const EVENT_ORDER_CONFIRMED = 'admin.order.confirmed';
    public const EVENT_ORDER_CANCELLED = 'admin.order.cancelled';
    public const EVENT_SUPPORT_TICKET = 'admin.support.ticket_created';
    public const EVENT_SUPPORT_REPLY = 'admin.support.customer_reply';
    public const EVENT_REFUND_REQUIRED = 'admin.refund.approval_required';
    public const EVENT_DELIVERY_UPCOMING = 'admin.delivery.upcoming';
    public const EVENT_PENDING_PROCESSING = 'admin.order.pending_processing';

    /**
     * @param array<string, string|int|float|null> $vars
     * @param array<string, string|int> $meta
     */
    public static function enqueue(
        string $eventType,
        string $templateKey,
        array $vars,
        string $idempotencyKey,
        array $meta = []
    ): void {
        if ($idempotencyKey === '' || !NotificationQueueService::tableReady() || !PushSchema::ready()) {
            return;
        }
        if ($eventType !== 'admin.test' && !PushAdminSettings::eventEnabled($eventType)) {
            return;
        }
        if (!PushAdminSettings::adminPushEnabled() && $eventType !== 'admin.test') {
            return;
        }
        try {
            $payload = [
                'push_kind' => 'admin',
                'event_type' => $eventType,
                'template_key' => $templateKey,
                'vars' => $vars,
                'meta' => $meta,
            ];
            NotificationQueueService::enqueue(
                $eventType,
                'push_admin',
                'admins:broadcast',
                null,
                $templateKey,
                $payload,
                $idempotencyKey,
                null,
                PushAdminSettings::queueMaxAttempts()
            );
        } catch (Throwable $e) {
            error_log('PushAdminNotificationService::enqueue');
        }
    }

    public static function enqueueOrderConfirmed(int $orderId): void
    {
        if ($orderId <= 0 || !OrderEmailContext::isOrderPaidAndCaptured($orderId)) {
            return;
        }
        $ctx = self::orderVars($orderId);
        if ($ctx === null) {
            return;
        }
        self::enqueue(
            self::EVENT_ORDER_CONFIRMED,
            'admin.order.new.push',
            $ctx,
            'push_admin:order.confirmed:order:' . $orderId,
            ['order_id' => $orderId]
        );
        self::schedulePendingProcessingReminder($orderId);
    }

    public static function enqueueOrderCancelled(int $orderId): void
    {
        if ($orderId <= 0) {
            return;
        }
        $ctx = self::orderVars($orderId);
        if ($ctx === null) {
            return;
        }
        self::enqueue(
            self::EVENT_ORDER_CANCELLED,
            'admin.order.cancelled.push',
            $ctx,
            'push_admin:order.cancelled:order:' . $orderId,
            ['order_id' => $orderId]
        );
        self::clearPendingProcessingReminder($orderId);
    }

    public static function enqueueSupportTicket(int $ticketId): void
    {
        if ($ticketId <= 0) {
            return;
        }
        $ctx = self::supportTicketVars($ticketId);
        if ($ctx === null) {
            return;
        }
        self::enqueue(
            self::EVENT_SUPPORT_TICKET,
            'admin.support.ticket_new.push',
            $ctx,
            'push_admin:support.ticket:' . $ticketId,
            ['ticket_id' => $ticketId]
        );
    }

    public static function enqueueSupportReply(int $ticketId, int $messageId): void
    {
        if ($ticketId <= 0 || $messageId <= 0) {
            return;
        }
        $ctx = self::supportTicketVars($ticketId);
        if ($ctx === null) {
            return;
        }
        self::enqueue(
            self::EVENT_SUPPORT_REPLY,
            'admin.support.reply.push',
            $ctx,
            'push_admin:support.reply:' . $ticketId . ':msg:' . $messageId,
            ['ticket_id' => $ticketId, 'message_id' => $messageId]
        );
    }

    public static function enqueueRefundRequired(int $refundRequestId): void
    {
        if ($refundRequestId <= 0) {
            return;
        }
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                'SELECT rr.id, rr.request_number, rr.approved_amount_inr, o.id AS order_id, o.order_number
                 FROM refund_requests rr
                 INNER JOIN orders o ON o.id = rr.order_id
                 WHERE rr.id = ? LIMIT 1'
            );
            $stmt->execute([$refundRequestId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return;
            }
            $vars = [
                'refund_request_id' => (string) $refundRequestId,
                'request_number' => (string) $row['request_number'],
                'order_number' => (string) $row['order_number'],
                'order_id' => (string) (int) $row['order_id'],
                'refund_amount' => number_format(RefundRequestService::displayAmountInr($row), 2, '.', ''),
            ];
            self::enqueue(
                self::EVENT_REFUND_REQUIRED,
                'admin.refund.required.push',
                $vars,
                'push_admin:refund.required:' . $refundRequestId,
                ['refund_request_id' => $refundRequestId]
            );
        } catch (Throwable $e) {
            error_log('PushAdminNotificationService::enqueueRefundRequired');
        }
    }

    public static function processUpcomingDeliveries(): int
    {
        if (!PushAdminSettings::eventEnabled(self::EVENT_DELIVERY_UPCOMING)) {
            return 0;
        }
        if (!PushSchema::tableReady('subscription_delivery_days')) {
            return 0;
        }
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $count = 0;
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                "SELECT id, delivery_date FROM subscription_delivery_days
                 WHERE status = 'scheduled' AND delivery_date = ?
                 LIMIT 100"
            );
            $stmt->execute([$tomorrow]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $dayId = (int) $row['id'];
                if ($dayId <= 0) {
                    continue;
                }
                self::enqueue(
                    self::EVENT_DELIVERY_UPCOMING,
                    'admin.delivery.upcoming.push',
                    [
                        'delivery_date' => (string) $row['delivery_date'],
                        'delivery_day_id' => (string) $dayId,
                    ],
                    'push_admin:delivery.upcoming:day:' . $dayId . ':' . $tomorrow,
                    ['delivery_day_id' => $dayId]
                );
                ++$count;
            }
        } catch (Throwable $e) {
            error_log('PushAdminNotificationService::processUpcomingDeliveries');
        }

        return $count;
    }

    public static function processDueProcessingReminders(): int
    {
        if (!PushSchema::tableReady('push_admin_reminder_state') || !PushAdminSettings::eventEnabled(self::EVENT_PENDING_PROCESSING)) {
            return 0;
        }
        $max = PushAdminSettings::pendingReminderMaxCount();
        if ($max <= 0) {
            return 0;
        }
        $count = 0;
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->query(
                "SELECT subject_id, reminders_sent FROM push_admin_reminder_state
                 WHERE reminder_kind = 'order_processing'
                   AND next_reminder_at IS NOT NULL AND next_reminder_at <= NOW()
                 LIMIT 50"
            );
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $orderId = (int) $row['subject_id'];
                $sent = (int) ($row['reminders_sent'] ?? 0);
                if ($orderId <= 0 || $sent >= $max) {
                    self::clearPendingProcessingReminder($orderId);
                    continue;
                }
                if (!self::orderStillNeedsProcessingReminder($orderId)) {
                    self::clearPendingProcessingReminder($orderId);
                    continue;
                }
                $ctx = self::orderVars($orderId);
                if ($ctx === null) {
                    continue;
                }
                self::enqueue(
                    self::EVENT_PENDING_PROCESSING,
                    'admin.order.pending_reminder.push',
                    $ctx,
                    'push_admin:order.pending_processing:order:' . $orderId . ':n' . ($sent + 1),
                    ['order_id' => $orderId]
                );
                ++$count;
            }
        } catch (Throwable $e) {
            error_log('PushAdminNotificationService::processDueProcessingReminders');
        }

        return $count;
    }

    public static function schedulePendingProcessingReminder(int $orderId): void
    {
        if ($orderId <= 0 || PushAdminSettings::pendingReminderMaxCount() <= 0) {
            return;
        }
        $interval = PushAdminSettings::pendingReminderIntervalMinutes();
        $nextAt = date('Y-m-d H:i:s', time() + $interval * 60);
        self::upsertReminderSchedule('order_processing', $orderId, $nextAt);
    }

    public static function clearPendingProcessingReminder(int $orderId): void
    {
        if ($orderId <= 0 || !PushSchema::tableReady('push_admin_reminder_state')) {
            return;
        }
        try {
            Install::ensureConnection();
            Database::pdo()->prepare(
                'DELETE FROM push_admin_reminder_state WHERE reminder_kind = ? AND subject_id = ?'
            )->execute(['order_processing', $orderId]);
        } catch (Throwable $e) {
        }
    }

    /**
     * @return array<string, string>|null
     */
    private static function orderVars(int $orderId): ?array
    {
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                'SELECT o.id, o.order_number, o.grand_total, o.payment_status,
                        (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count
                 FROM orders o WHERE o.id = ? LIMIT 1'
            );
            $stmt->execute([$orderId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $paymentStatus = (string) ($row['payment_status'] ?? '');
            $paymentLabel = $paymentStatus === 'paid' ? 'Paid' : ucwords(str_replace('_', ' ', $paymentStatus));

            return [
                'order_id' => (string) $orderId,
                'order_number' => (string) $row['order_number'],
                'order_total' => number_format((float) $row['grand_total'], 2, '.', ''),
                'item_count' => (string) (int) ($row['item_count'] ?? 0),
                'payment_label' => $paymentLabel,
            ];
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @return array<string, string>|null
     */
    private static function supportTicketVars(int $ticketId): ?array
    {
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                'SELECT id, ticket_number, category FROM support_tickets WHERE id = ? LIMIT 1'
            );
            $stmt->execute([$ticketId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }

            return [
                'ticket_id' => (string) $ticketId,
                'ticket_number' => (string) $row['ticket_number'],
                'category_label' => SupportTicketService::categoryLabel((string) ($row['category'] ?? '')),
            ];
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function orderStillNeedsProcessingReminder(int $orderId): bool
    {
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare('SELECT status FROM orders WHERE id = ? LIMIT 1');
            $stmt->execute([$orderId]);
            $status = (string) ($stmt->fetchColumn() ?: '');
            if ($status === '') {
                return false;
            }
            $normalized = OrderEmailContext::normalizeOrderStatus($status);

            return in_array($normalized, [OrderStatus::CONFIRMED, 'accepted', 'processing'], true);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function reminderState(string $kind, int $subjectId): ?array
    {
        if (!PushSchema::tableReady('push_admin_reminder_state')) {
            return null;
        }
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                'SELECT reminders_sent, next_reminder_at FROM push_admin_reminder_state
                 WHERE reminder_kind = ? AND subject_id = ? LIMIT 1'
            );
            $stmt->execute([$kind, $subjectId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function upsertReminderSchedule(string $kind, int $subjectId, string $nextAt): void
    {
        if (!PushSchema::tableReady('push_admin_reminder_state')) {
            return;
        }
        try {
            Install::ensureConnection();
            Database::pdo()->prepare(
                'INSERT INTO push_admin_reminder_state (reminder_kind, subject_id, next_reminder_at)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE next_reminder_at = VALUES(next_reminder_at), updated_at = NOW()'
            )->execute([$kind, $subjectId, $nextAt]);
        } catch (Throwable $e) {
        }
    }
}