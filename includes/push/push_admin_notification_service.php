<?php

declare(strict_types=1);

/**
 * Build admin event context and enqueue notifications for the CLI worker.
 */
final class PushAdminNotificationService
{
    public const EVENT_ORDER_CONFIRMED = 'admin.order.confirmed';
    public const EVENT_PAYMENT_PENDING = 'admin.order.payment_pending';
    public const PAYMENT_PENDING_TITLE = 'ORDER PENDING – PAYMENT AWAITED';
    public const PAYMENT_PENDING_WARNING = 'Do not start order preparation. Payment has not been confirmed.';

    public const EVENT_ORDER_CANCELLED = 'admin.order.cancelled';
    public const EVENT_SUPPORT_TICKET = 'admin.support.ticket_created';
    public const EVENT_SUPPORT_REPLY = 'admin.support.customer_reply';
    public const EVENT_REFUND_REQUIRED = 'admin.refund.approval_required';
    public const EVENT_DELIVERY_UPCOMING = 'admin.delivery.upcoming';
    public const EVENT_PENDING_PROCESSING = 'admin.order.pending_processing';

    private const PAYMENT_PENDING_ORDERS = "
        FROM orders o
        INNER JOIN payments p ON p.id = (
            SELECT latest.id FROM payments latest WHERE latest.order_id = o.id ORDER BY latest.id DESC LIMIT 1
        )
        WHERE o.status = 'pending_payment' AND o.payment_status = 'pending'
          AND o.order_source IN ('storefront', 'admin_assisted')
          AND o.grand_total > 0 AND o.payment_expires_at > NOW()
          AND p.amount > 0 AND p.gateway IN ('razorpay', 'cashfree', 'simulate') AND p.status = 'pending'
          AND NOT EXISTS (
              SELECT 1 FROM payments settled WHERE settled.order_id = o.id
                AND settled.status IN ('captured', 'reconciliation_required')
          )";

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
    ): bool {
        if ($eventType !== 'admin.test' && !PushAdminSettings::eventEnabled($eventType)) {
            return true;
        }
        try {
            $job = NotificationQueueService::enqueue(
                $eventType,
                'push_admin',
                'admins:broadcast',
                null,
                $templateKey,
                [
                    'push_kind' => 'admin',
                    'event_type' => $eventType,
                    'template_key' => $templateKey,
                    'vars' => $vars,
                    'meta' => $meta,
                ],
                $idempotencyKey,
                null,
                PushAdminSettings::queueMaxAttempts()
            );
            return !empty($job['ok']);
        } catch (Throwable $e) {
            error_log('PushAdminNotificationService::enqueue');
            return false;
        }
    }

    private static function enqueueEvent(
        string $event, string $pushTemplate, array $vars, string $occurrenceKey, array $meta
    ): bool {
        $push = self::enqueue($event, $pushTemplate, $vars, 'push_admin:' . $occurrenceKey, $meta);
        try {
            $external = AdminNotificationChannels::enqueue($event, $vars, $occurrenceKey);
            return $push && $external;
        } catch (Throwable $e) {
            error_log('PushAdminNotificationService::enqueueEvent');
            return false;
        }
    }

    private static function eventEnabled(string $event): bool
    {
        return PushAdminSettings::eventEnabled($event)
            || AdminNotificationChannels::eventEnabled('telegram', $event)
            || AdminNotificationChannels::eventEnabled('email', $event);
    }

    public static function enqueueOrderConfirmed(int $orderId): bool
    {
        if ($orderId <= 0) {
            return false;
        }
        $ctx = self::orderVars($orderId);
        if ($ctx === null || $ctx['was_confirmed'] !== '1') {
            return false;
        }
        self::enqueueEvent(
            self::EVENT_ORDER_CONFIRMED,
            'admin.order.new.push',
            $ctx,
            'order.confirmed:order:' . $orderId,
            ['order_id' => $orderId]
        );
        if (self::needsProcessingReminder($ctx['order_status_code'])) {
            self::schedulePendingProcessingReminder($orderId);
        }
        return true;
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
        self::enqueueEvent(
            self::EVENT_ORDER_CANCELLED,
            'admin.order.cancelled.push',
            $ctx,
            'order.cancelled:order:' . $orderId,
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
        self::enqueueEvent(
            self::EVENT_SUPPORT_TICKET,
            'admin.support.ticket_new.push',
            $ctx,
            'support.ticket:' . $ticketId,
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
        self::enqueueEvent(
            self::EVENT_SUPPORT_REPLY,
            'admin.support.reply.push',
            $ctx,
            'support.reply:' . $ticketId . ':msg:' . $messageId,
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
            self::enqueueEvent(
                self::EVENT_REFUND_REQUIRED,
                'admin.refund.required.push',
                $vars,
                'refund.required:' . $refundRequestId,
                ['refund_request_id' => $refundRequestId]
            );
        } catch (Throwable $e) {
            error_log('PushAdminNotificationService::enqueueRefundRequired');
        }
    }

    public static function processPaymentPendingOrders(): int
    {
        if (!AdminNotificationService::tableReady() || !UnpaidOrderExpiryService::columnReady()) {
            return 0;
        }

        $count = 0;
        try {
            Install::ensureConnection();
            $pdo = Database::pdo();
            $candidates = $pdo->prepare('SELECT o.id ' . self::PAYMENT_PENDING_ORDERS . "
                AND o.created_at <= DATE_SUB(NOW(), INTERVAL ? MINUTE)
                AND o.id > ?
                AND NOT EXISTS (
                    SELECT 1 FROM admin_notifications n
                    WHERE n.idempotency_key = CONCAT('admin:order.payment_pending:', o.id)
                )
                ORDER BY o.id LIMIT 50");
            $lastId = 0;
            $delay = PushAdminSettings::paymentPendingDelayMinutes();
            do {
                $candidates->execute([$delay, $lastId]);
                $orders = $candidates->fetchAll(PDO::FETCH_COLUMN);
                foreach ($orders as $orderId) {
                    $lastId = (int) $orderId;
                    try {
                        $queued = Database::transaction(static function () use ($lastId): bool {
                            $order = self::paymentPendingOrder($lastId);
                            if ($order === null) {
                                return false;
                            }
                            $vars = [
                                'order_id' => (string) $lastId,
                                'order_number' => (string) $order['order_number'],
                                'order_total' => ($order['currency'] === 'INR' ? '₹' : $order['currency'] . ' ')
                                    . number_format((float) $order['grand_total'], 2, '.', ''),
                                'payment_mode' => OrderEmailContext::gatewayDisplayName((string) $order['gateway']),
                                'payment_label' => 'Pending',
                                'order_status' => 'Pending payment',
                                'order_created_at' => customer_format_datetime((string) $order['created_at']),
                                'payment_warning' => self::PAYMENT_PENDING_WARNING,
                            ];
                            // The inbox row claims this occurrence. It commits together with the outbound jobs.
                            if (!AdminNotificationService::notifyOrderPaymentPending($vars)) {
                                return false;
                            }
                            if (!self::enqueueEvent(
                                self::EVENT_PAYMENT_PENDING,
                                'admin.order.payment_pending.push',
                                $vars,
                                'order.payment_pending:order:' . $lastId,
                                ['order_id' => $lastId]
                            )) {
                                throw new RuntimeException('Could not queue payment pending alert.');
                            }

                            return true;
                        });
                        $count += (int) $queued;
                    } catch (Throwable $e) {
                        error_log('PushAdminNotificationService::processPaymentPendingOrders order');
                    }
                    if ($count >= 50) {
                        return $count;
                    }
                }
            } while (count($orders) === 50);
        } catch (Throwable $e) {
            error_log('PushAdminNotificationService::processPaymentPendingOrders');
        }

        return $count;
    }

    public static function orderStillAwaitsPayment(int $orderId): bool
    {
        return self::paymentPendingOrder($orderId) !== null;
    }

    private static function paymentPendingOrder(int $orderId): ?array
    {
        if ($orderId <= 0) {
            return null;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT o.order_number, o.grand_total, o.currency, o.created_at, p.gateway, p.metadata_json '
            . self::PAYMENT_PENDING_ORDERS . ' AND o.id = ?'
        );
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order || PaymentCompletionExceptionService::openForOrderId($orderId) !== null) {
            return null;
        }
        $sessionExpires = PaymentSlotHoldService::sessionExpiryFromPaymentMetadata($order);
        if ($sessionExpires !== null && $sessionExpires <= DeliveryConfig::now()) {
            return null;
        }

        return $order;
    }

    public static function processUpcomingDeliveries(): int
    {
        if (!self::eventEnabled(self::EVENT_DELIVERY_UPCOMING) || !PushSchema::tableReady('subscription_delivery_days')) {
            return 0;
        }

        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $count = 0;
        try {
            Install::ensureConnection();
            $pdo = Database::pdo();
            $days = $pdo->prepare(
                "SELECT id FROM subscription_delivery_days
                 WHERE status = 'scheduled' AND delivery_date = ? AND id > ?
                 ORDER BY id LIMIT 100"
            );
            $lastId = 0;
            do {
                $days->execute([$tomorrow, $lastId]);
                $ids = $days->fetchAll(PDO::FETCH_COLUMN);
                foreach ($ids as $id) {
                    $lastId = (int) $id;
                    Database::transaction(static function () use ($tomorrow, $lastId): void {
                        if (!self::enqueueEvent(
                            self::EVENT_DELIVERY_UPCOMING,
                            'admin.delivery.upcoming.push',
                            ['delivery_date' => $tomorrow, 'delivery_day_id' => (string) $lastId],
                            'delivery.upcoming:day:' . $lastId . ':' . $tomorrow,
                            ['delivery_day_id' => $lastId]
                        )) {
                            throw new RuntimeException('Could not queue upcoming delivery reminder.');
                        }
                    });
                    ++$count;
                }
            } while (count($ids) === 100);
        } catch (Throwable $e) {
            error_log('PushAdminNotificationService::processUpcomingDeliveries');
        }

        return $count;
    }

    public static function processDueProcessingReminders(): int
    {
        if (!PushSchema::tableReady('push_admin_reminder_state') || !self::eventEnabled(self::EVENT_PENDING_PROCESSING)) {
            return 0;
        }
        $max = PushAdminSettings::pendingReminderMaxCount();
        if ($max <= 0) {
            return 0;
        }
        $count = 0;
        try {
            Install::ensureConnection();
            $pdo = Database::pdo();
            $ids = $pdo->query(
                "SELECT subject_id FROM push_admin_reminder_state
                 WHERE reminder_kind = 'order_processing' AND next_reminder_at <= NOW()
                 ORDER BY next_reminder_at, subject_id LIMIT 50"
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                try {
                    $queued = Database::transaction(static function () use ($pdo, $max, $id): bool {
                        $lock = $pdo->prepare(
                            "SELECT reminders_sent FROM push_admin_reminder_state
                             WHERE reminder_kind = 'order_processing' AND subject_id = ? AND next_reminder_at <= NOW()
                             FOR UPDATE"
                        );
                        $lock->execute([$id]);
                        $occurrences = $lock->fetchColumn();
                        if ($occurrences === false) {
                            return false;
                        }

                        $orderId = (int) $id;
                        $eligible = (int) $occurrences < $max && self::orderStillNeedsProcessingReminder($orderId);
                        $next = null;
                        if ($eligible) {
                            $ctx = self::orderVars($orderId);
                            if ($ctx === null || !self::enqueueEvent(
                                self::EVENT_PENDING_PROCESSING,
                                'admin.order.pending_reminder.push',
                                $ctx,
                                'order.pending_processing:order:' . $orderId . ':n' . ((int) $occurrences + 1),
                                ['order_id' => $orderId]
                            )) {
                                throw new RuntimeException('Could not queue processing reminder.');
                            }
                            ++$occurrences;
                            if ((int) $occurrences < $max) {
                                $next = date('Y-m-d H:i:s', time() + PushAdminSettings::pendingReminderIntervalMinutes() * 60);
                            }
                        }

                        // The existing counter tracks queued occurrences, independent of channel delivery.
                        $pdo->prepare(
                            "UPDATE push_admin_reminder_state
                             SET reminders_sent = ?, last_reminder_at = IF(?, NOW(), last_reminder_at), next_reminder_at = ?
                             WHERE reminder_kind = 'order_processing' AND subject_id = ?"
                        )->execute([$occurrences, (int) $eligible, $next, $id]);

                        return $eligible;
                    });
                    $count += (int) $queued;
                } catch (Throwable $e) {
                    error_log('PushAdminNotificationService::processDueProcessingReminders order');
                }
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
                "SELECT o.id, o.order_number, o.grand_total, o.payment_status, o.status, o.order_source,
                        (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count,
                        (SELECT p.gateway FROM payments p WHERE p.order_id = o.id
                         ORDER BY (p.status = 'captured') DESC, p.id DESC LIMIT 1) AS gateway,
                        (o.status = 'confirmed' OR EXISTS (
                            SELECT 1 FROM order_status_history h
                            WHERE h.order_id = o.id AND h.status IN ('confirmed', 'Order placed')
                        )) AS was_confirmed
                 FROM orders o WHERE o.id = ? LIMIT 1"
            );
            $stmt->execute([$orderId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $paymentStatus = (string) ($row['payment_status'] ?? '');
            $paymentLabel = $paymentStatus === 'paid' ? 'Paid' : ucwords(str_replace('_', ' ', $paymentStatus));
            $status = (string) $row['status'];
            $gateway = strtolower((string) ($row['gateway'] ?? ''));
            $paymentMode = match (true) {
                $row['order_source'] === 'subscription' => 'Prepaid subscription',
                in_array($gateway, ['cod', 'cash_on_delivery'], true) => 'Cash on delivery',
                $gateway !== '' => OrderEmailContext::gatewayDisplayName($gateway),
                default => 'Payment method unavailable',
            };

            return [
                'order_id' => (string) $orderId,
                'order_number' => (string) $row['order_number'],
                'order_total' => number_format((float) $row['grand_total'], 2, '.', ''),
                'item_count' => (string) (int) ($row['item_count'] ?? 0),
                'payment_label' => $paymentLabel,
                'payment_mode' => $paymentMode,
                'order_status' => ucwords(str_replace('_', ' ', $status)),
                'order_status_code' => $status,
                'was_confirmed' => (string) $row['was_confirmed'],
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
                'SELECT id, ticket_number, category, status FROM support_tickets WHERE id = ? LIMIT 1'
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
                'ticket_status' => ucwords(str_replace('_', ' ', (string) $row['status'])),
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
            return self::needsProcessingReminder($status);
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function needsProcessingReminder(string $status): bool
    {
        return in_array(OrderEmailContext::normalizeOrderStatus($status), [OrderStatus::CONFIRMED, 'accepted', 'processing'], true);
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
                 ON DUPLICATE KEY UPDATE subject_id = VALUES(subject_id)'
            )->execute([$kind, $subjectId, $nextAt]);
        } catch (Throwable $e) {
        }
    }
}