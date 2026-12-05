<?php

declare(strict_types=1);

final class SubscriptionCancellationService
{
    public const STATUS_REQUESTED = 'requested';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_WITHDRAWN = 'withdrawn';

    /**
     * @return array{ok: bool, message?: string, request_id?: int, estimate?: array<string, mixed>}
     */
    public static function requestByCustomer(int $customerId, string $subscriptionNumber, string $reason): array
    {
        if (!SubscriptionPhase3Schema::cancellationRequestsReady()) {
            return ['ok' => false, 'message' => 'Cancellation requests are not available yet. Please contact support.'];
        }
        $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subscriptionNumber, $customerId);
        if ($sub === null) {
            return ['ok' => false, 'message' => 'Subscription not found.'];
        }
        if (!in_array((string) $sub['status'], ['active', 'paused'], true)) {
            return ['ok' => false, 'message' => 'This subscription cannot be cancelled in its current state.'];
        }
        if (self::hasOpenRequest((int) $sub['id'])) {
            return ['ok' => false, 'message' => 'You already have a pending cancellation request.'];
        }
        if (self::blockingFulfilment((int) $sub['id'])) {
            return ['ok' => false, 'message' => 'A delivery is being prepared. Please try again after fulfilment completes or contact support.'];
        }

        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
        $delivered = SubscriptionCreditScheduleService::deliveredCount($sub);
        $payId = self::primarySubscriptionPaymentId((int) $sub['id']);
        $prior = SubscriptionTerminationRefundCalculator::priorRefundsOnSubscriptionPayment($payId);
        $estimate = SubscriptionTerminationRefundCalculator::estimate($sub, $snapshot, $delivered, $prior);

        $idem = 'cancel_req_' . (int) $sub['id'] . '_' . bin2hex(random_bytes(4));

        return Database::transaction(static function () use ($customerId, $sub, $reason, $estimate, $idem): array {
            $pdo = Database::pdo();
            $pdo->prepare(
                'INSERT INTO subscription_cancellation_requests
                 (customer_subscription_id, customer_id, status, reason_text, estimated_refund_inr, idempotency_key)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                (int) $sub['id'],
                $customerId,
                self::STATUS_REQUESTED,
                $reason !== '' ? $reason : null,
                $estimate['estimated_refund_inr'],
                $idem,
            ]);
            $reqId = (int) $pdo->lastInsertId();
            SubscriptionAudit::log((int) $sub['id'], null, 'customer', $customerId, 'cancellation_requested', [
                'request_id' => $reqId,
                'estimated_refund_inr' => $estimate['estimated_refund_inr'],
            ]);
            CustomerNotificationService::notify(
                $customerId,
                'Cancellation requested',
                'We received your cancellation request. An admin will review it before any refund.',
                ['subscription_id' => (int) $sub['id']]
            );

            return ['ok' => true, 'request_id' => $reqId, 'estimate' => $estimate];
        });
    }

    /** @return array<string, mixed>|null */
    public static function latestForSubscription(int $subscriptionId, int $customerId): ?array
    {
        if (!SubscriptionPhase3Schema::cancellationRequestsReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM subscription_cancellation_requests
             WHERE customer_subscription_id = ? AND customer_id = ?
             ORDER BY id DESC LIMIT 1'
        );
        $st->execute([$subscriptionId, $customerId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public static function hasOpenRequest(int $subscriptionId): bool
    {
        if (!SubscriptionPhase3Schema::cancellationRequestsReady()) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'SELECT id FROM subscription_cancellation_requests
             WHERE customer_subscription_id = ? AND status = ? LIMIT 1'
        );
        $st->execute([$subscriptionId, self::STATUS_REQUESTED]);

        return $st->fetch(PDO::FETCH_ASSOC) !== false;
    }

    /** @return list<array<string, mixed>> */
    public static function adminQueue(int $limit = 50): array
    {
        if (!SubscriptionPhase3Schema::cancellationRequestsReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT r.*, cs.subscription_number, cs.status AS sub_status, cs.price_paid, cs.deliveries_remaining,
                    c.email AS customer_email
             FROM subscription_cancellation_requests r
             INNER JOIN customer_subscriptions cs ON cs.id = r.customer_subscription_id
             INNER JOIN customers c ON c.id = r.customer_id
             WHERE r.status = ?
             ORDER BY r.requested_at ASC
             LIMIT ?'
        );
        $st->bindValue(1, self::STATUS_REQUESTED);
        $st->bindValue(2, $limit, PDO::PARAM_INT);
        $st->execute();

        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function adminListByStatus(string $status, int $limit = 100): array
    {
        if (!SubscriptionPhase3Schema::cancellationRequestsReady()) {
            return [];
        }
        if (!in_array($status, [self::STATUS_REQUESTED, self::STATUS_APPROVED, self::STATUS_REJECTED, self::STATUS_COMPLETED], true)) {
            $status = self::STATUS_REQUESTED;
        }
        $st = Database::pdo()->prepare(
            'SELECT r.*, cs.subscription_number, cs.status AS sub_status, cs.price_paid, cs.deliveries_remaining,
                    c.email AS customer_email
             FROM subscription_cancellation_requests r
             INNER JOIN customer_subscriptions cs ON cs.id = r.customer_subscription_id
             INNER JOIN customers c ON c.id = r.customer_id
             WHERE r.status = ?
             ORDER BY r.requested_at DESC
             LIMIT ?'
        );
        $st->bindValue(1, $status);
        $st->bindValue(2, max(1, min(200, $limit)), PDO::PARAM_INT);
        $st->execute();

        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return array{ok: bool, message?: string}
     */
    public static function adminApprove(int $requestId, int $adminUserId, string $note = ''): array
    {
        if (!SubscriptionPhase3Schema::cancellationRequestsReady()) {
            return ['ok' => false, 'message' => 'Schema not ready.'];
        }
        return Database::transaction(static function () use ($requestId, $adminUserId, $note): array {
            $pdo = Database::pdo();
            $st = $pdo->prepare('SELECT * FROM subscription_cancellation_requests WHERE id = ? FOR UPDATE');
            $st->execute([$requestId]);
            $req = $st->fetch(PDO::FETCH_ASSOC);
            if (!$req || (string) $req['status'] !== self::STATUS_REQUESTED) {
                return ['ok' => false, 'message' => 'Request not found or already resolved.'];
            }
            $subId = (int) $req['customer_subscription_id'];
            if (self::blockingFulfilment($subId)) {
                return ['ok' => false, 'message' => 'Fulfilment in progress — resolve deliveries first.'];
            }
            $sub = CustomerSubscriptionRepository::findById($subId);
            if ($sub === null) {
                return ['ok' => false, 'message' => 'Subscription missing.'];
            }
            $snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
            $delivered = SubscriptionCreditScheduleService::deliveredCount($sub);
            $payId = self::primarySubscriptionPaymentId($subId);
            $prior = SubscriptionTerminationRefundCalculator::priorRefundsOnSubscriptionPayment($payId);
            $estimate = SubscriptionTerminationRefundCalculator::estimate($sub, $snapshot, $delivered, $prior);
            $approved = $estimate['estimated_refund_inr'];

            $pdo->prepare(
                'UPDATE subscription_cancellation_requests SET status = ?, approved_refund_inr = ?,
                 admin_user_id = ?, admin_note = ?, resolved_at = NOW() WHERE id = ?'
            )->execute([self::STATUS_APPROVED, $approved, $adminUserId, $note !== '' ? $note : null, $requestId]);

            $pdo->prepare(
                "UPDATE customer_subscriptions SET status = 'cancelled', updated_at = NOW() WHERE id = ?"
            )->execute([$subId]);

            if ($approved > 0.01 && $payId > 0) {
                self::queueSubscriptionRefund($pdo, $subId, $payId, $approved, 'cancel_req_' . $requestId);
            } else {
                $pdo->prepare(
                    'UPDATE subscription_cancellation_requests SET status = ? WHERE id = ?'
                )->execute([self::STATUS_COMPLETED, $requestId]);
            }

            SubscriptionAudit::log($subId, null, 'admin', $adminUserId, 'cancellation_approved', [
                'request_id' => $requestId,
                'approved_refund_inr' => $approved,
            ]);

            return ['ok' => true];
        });
    }

    public static function adminReject(int $requestId, int $adminUserId, string $note): array
    {
        if (!SubscriptionPhase3Schema::cancellationRequestsReady()) {
            return ['ok' => false, 'message' => 'Schema not ready.'];
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'UPDATE subscription_cancellation_requests SET status = ?, admin_user_id = ?, admin_note = ?,
             resolved_at = NOW() WHERE id = ? AND status = ?'
        );
        $st->execute([self::STATUS_REJECTED, $adminUserId, $note, $requestId, self::STATUS_REQUESTED]);
        if ($st->rowCount() === 0) {
            return ['ok' => false, 'message' => 'Request not found.'];
        }

        return ['ok' => true];
    }

    private static function blockingFulfilment(int $subscriptionId): bool
    {
        $st = Database::pdo()->prepare(
            "SELECT fe.id FROM subscription_fulfilment_events fe
             INNER JOIN subscription_delivery_days d ON d.id = fe.subscription_delivery_day_id
             WHERE d.customer_subscription_id = ? AND fe.status IN ('pending','processing')
             LIMIT 1"
        );
        $st->execute([$subscriptionId]);

        return $st->fetch(PDO::FETCH_ASSOC) !== false;
    }

    private static function primarySubscriptionPaymentId(int $subscriptionId): int
    {
        $st = Database::pdo()->prepare(
            "SELECT id FROM subscription_payments WHERE customer_subscription_id = ? AND status = 'captured' ORDER BY id DESC LIMIT 1"
        );
        $st->execute([$subscriptionId]);

        return (int) ($st->fetchColumn() ?: 0);
    }

    private static function queueSubscriptionRefund(PDO $pdo, int $subId, int $paymentId, float $amount, string $idem): void
    {
        if (!GatewayRefundService::liveGatewayRefundsEnabled()) {
            $pdo->prepare(
                'INSERT IGNORE INTO payment_refunds
                 (subscription_payment_id, gateway, amount_inr, gateway_status, idempotency_key, response_json)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                $paymentId,
                'manual',
                $amount,
                'pending_manual',
                $idem,
                json_encode([
                    'subscription_id' => $subId,
                    'reason' => 'subscription_cancellation',
                    'mode' => 'manual_reconcile',
                ], JSON_UNESCAPED_UNICODE),
            ]);

            return;
        }
        SubscriptionRefundService::queueFullSubscriptionRefund($pdo, $subId, $paymentId, $amount, $idem);
    }
}