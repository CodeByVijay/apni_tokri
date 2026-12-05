<?php

declare(strict_types=1);

final class SubscriptionAllowancePaymentService
{
    public static function nextIdempotencyKey(int $dayId, int $basketId): string
    {
        return 'allowpay_' . $dayId . '_' . $basketId . '_1';
    }

    /** @return array<string, mixed>|null */
    public static function latestForDay(int $dayId): ?array
    {
        if (!SubscriptionPhase3Schema::allowancePaymentsReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM subscription_allowance_payments
             WHERE subscription_delivery_day_id = ?
             ORDER BY id DESC LIMIT 1'
        );
        $st->execute([$dayId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Server-authoritative additional amount for a day basket.
     *
     * @return array{ok: bool, summary?: array<string, mixed>, message?: string}
     */
    public static function quoteForDay(int $customerId, int $dayId, int $subscriptionId, array $snapshot): array
    {
        $basket = SubscriptionBasketRepository::basketByDayId($dayId);
        if ($basket === null) {
            return ['ok' => false, 'message' => 'Basket not found.'];
        }
        $items = SubscriptionBasketRepository::basketItems((int) $basket['id']);
        $summary = SubscriptionAllowancePolicy::allowanceSummary($snapshot, $items);
        if ($summary['additional_payment_inr'] <= 0.01) {
            return ['ok' => true, 'summary' => $summary];
        }
        $pending = (float) ($basket['additional_pending_inr'] ?? $summary['additional_payment_inr']);
        $summary['additional_payment_inr'] = $pending;

        return ['ok' => true, 'summary' => $summary];
    }

    /**
     * @return array{ok: bool, payment_id?: int, checkout?: array<string, mixed>, error?: string}
     */
    public static function initiateForDay(int $dayId, int $customerId): array
    {
        if (!SubscriptionPhase3Schema::allowancePaymentsReady()) {
            return ['ok' => false, 'error' => 'Additional payments are not enabled on this site yet.'];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT d.*, cs.customer_id, cs.id AS sub_id, cs.subscription_number, cs.plan_snapshot_json, cs.status AS sub_status
             FROM subscription_delivery_days d
             INNER JOIN customer_subscriptions cs ON cs.id = d.customer_subscription_id
             WHERE d.id = ? LIMIT 1'
        );
        $stmt->execute([$dayId]);
        $day = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$day || (int) $day['customer_id'] !== $customerId) {
            return ['ok' => false, 'error' => 'Delivery not found.'];
        }
        if ((string) $day['status'] !== 'scheduled' || SubscriptionCutoff::isLocked($day)) {
            return ['ok' => false, 'error' => 'This delivery can no longer accept additional payment.'];
        }
        if (SubscriptionCancellationService::hasOpenRequest((int) $day['sub_id'])) {
            return ['ok' => false, 'error' => 'Cancellation is pending — additional payment is paused.'];
        }
        $basket = SubscriptionBasketRepository::basketByDayId($dayId);
        if ($basket === null) {
            return ['ok' => false, 'error' => 'Save your basket first.'];
        }
        $amount = round((float) ($basket['additional_pending_inr'] ?? 0), 2);
        if ($amount <= 0.01) {
            return ['ok' => false, 'error' => 'No additional payment is required.'];
        }
        $items = SubscriptionBasketRepository::basketItems((int) $basket['id']);
        $snapshot = CustomerSubscriptionRepository::decodeSnapshot([
            'plan_snapshot_json' => (string) ($day['plan_snapshot_json'] ?? '{}'),
        ]);
        $serverSummary = SubscriptionAllowancePolicy::allowanceSummary($snapshot, $items);
        if (abs($serverSummary['additional_payment_inr'] - $amount) > 0.05) {
            return ['ok' => false, 'error' => 'Basket totals changed — refresh and try again.'];
        }

        $live = PaymentGatewayConfig::assertLivePaymentsReady();
        if (!$live['ok'] && !PaymentGatewayConfig::useSimulatedCheckout()) {
            return ['ok' => false, 'error' => $live['message'] ?? 'Payments unavailable.'];
        }

        $basketId = (int) $basket['id'];
        $idempotency = self::nextIdempotencyKey($dayId, $basketId);
        $existing = $pdo->prepare(
            'SELECT * FROM subscription_allowance_payments WHERE subscription_delivery_day_id = ? AND status = ? LIMIT 1'
        );
        $existing->execute([$dayId, 'captured']);
        if ($existing->fetch(PDO::FETCH_ASSOC) !== false) {
            return ['ok' => false, 'error' => 'Additional payment already completed.'];
        }

        $open = $pdo->prepare(
            'SELECT * FROM subscription_allowance_payments WHERE idempotency_key = ? LIMIT 1'
        );
        $open->execute([$idempotency]);
        $payRow = $open->fetch(PDO::FETCH_ASSOC);
        $gateway = PaymentGatewayConfig::useSimulatedCheckout() ? 'simulate' : PaymentGatewayConfig::activeGateway();
        $snapJson = json_encode([
            'day_id' => $dayId,
            'basket_id' => $basketId,
            'amount_inr' => $amount,
            'summary' => $serverSummary,
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE);

        if ($payRow === false) {
            $pdo->prepare(
                'INSERT INTO subscription_allowance_payments
                 (subscription_delivery_day_id, customer_subscription_id, basket_id, customer_id,
                  gateway, amount_inr, currency, status, idempotency_key, snapshot_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $dayId, (int) $day['sub_id'], $basketId, $customerId,
                $gateway, $amount, 'INR', 'created', $idempotency, $snapJson,
            ]);
            $paymentId = (int) $pdo->lastInsertId();
            $pdo->prepare('UPDATE subscription_delivery_baskets SET additional_payment_id = ? WHERE id = ?')
                ->execute([$paymentId, $basketId]);
        } else {
            $paymentId = (int) $payRow['id'];
            if ((string) $payRow['status'] === 'captured') {
                return ['ok' => false, 'error' => 'Already paid.'];
            }
        }

        if ($gateway === 'simulate') {
            $token = PaymentService::issueSimulateToken('ALLOW-' . $dayId);

            return [
                'ok' => true,
                'payment_id' => $paymentId,
                'checkout' => [
                    'mode' => 'simulate',
                    'token' => $token,
                    'idempotency_key' => $idempotency,
                    'payment_context' => 'allowance',
                    'day_id' => $dayId,
                    'amount_inr' => $amount,
                ],
            ];
        }

        if ($gateway === 'razorpay') {
            $created = RazorpayGateway::createOrder(
                PaymentService::amountToPaise($amount),
                'ALLOW-' . $dayId,
                $idempotency,
                PaymentInitDiagnostics::referenceId(),
                null
            );
            if (!$created['ok']) {
                return ['ok' => false, 'error' => $created['error'] ?? 'Gateway error'];
            }
            $gwOrderId = (string) $created['gateway_order_id'];
            $pdo->prepare('UPDATE subscription_allowance_payments SET gateway_order_id = ?, status = ? WHERE id = ?')
                ->execute([$gwOrderId, 'pending', $paymentId]);

            return [
                'ok' => true,
                'payment_id' => $paymentId,
                'checkout' => [
                    'mode' => 'razorpay',
                    'key_id' => RazorpayGateway::keyId(),
                    'amount_paise' => PaymentService::amountToPaise($amount),
                    'gateway_order_id' => $gwOrderId,
                    'day_id' => $dayId,
                    'idempotency_key' => $idempotency,
                    'payment_context' => 'allowance',
                ],
            ];
        }

        if ($gateway === 'cashfree') {
            $mobile = (string) (CustomerService::profile()['mobile'] ?? '');
            $returnUrl = SeoUrl::storefrontAbsolute(
                '/subscription-details.php?sub=' . rawurlencode((string) $day['subscription_number']) . '&allowance_paid=1'
            );
            $payRef = PaymentInitDiagnostics::referenceId();
            $cf = CashfreeGateway::createOrder($amount, 'ALLOW-' . $dayId, $mobile, $returnUrl, $payRef, null);
            if (!$cf['ok']) {
                return ['ok' => false, 'error' => $cf['error'] ?? 'Cashfree error'];
            }
            $sessionId = (string) ($cf['payment_session_id'] ?? '');
            $pdo->prepare(
                'UPDATE subscription_allowance_payments SET gateway_order_id = ?, status = ? WHERE id = ?'
            )->execute([(string) ($cf['gateway_order_id'] ?? ''), 'pending', $paymentId]);

            return [
                'ok' => true,
                'payment_id' => $paymentId,
                'checkout' => [
                    'mode' => 'cashfree',
                    'app_id' => CashfreeGateway::appId(),
                    'payment_session_id' => $sessionId,
                    'day_id' => $dayId,
                    'idempotency_key' => $idempotency,
                    'payment_context' => 'allowance',
                    'amount_inr' => $amount,
                ],
            ];
        }

        return ['ok' => false, 'error' => 'Gateway not configured for additional payments.'];
    }

    public static function completeCashfreeFromGateway(
        string $gatewayOrderId,
        float $amountInr,
        string $gatewayPaymentId,
        string $idempotencyKey,
        ?string $gatewayEventId = null
    ): array {
        $pay = self::paymentByGatewayOrderId($gatewayOrderId);
        if ($pay === null && $idempotencyKey !== '') {
            $pay = self::paymentByIdempotency($idempotencyKey);
        }
        if ($pay === null) {
            return ['ok' => false, 'message' => 'Allowance payment not found.'];
        }
        $dayId = (int) $pay['subscription_delivery_day_id'];

        return self::completePayment(
            $dayId,
            $amountInr,
            'cashfree',
            $gatewayPaymentId,
            $gatewayOrderId,
            (string) $pay['idempotency_key'],
        );
    }

    /**
     * @return array{ok: bool, idempotent?: bool, message?: string}
     */
    public static function completePayment(
        int $dayId,
        float $amountInr,
        string $gateway,
        string $gatewayPaymentId,
        string $gatewayOrderId,
        string $idempotencyKey
    ): array {
        if (!SubscriptionPhase3Schema::allowancePaymentsReady()) {
            return ['ok' => false, 'message' => 'Not enabled.'];
        }
        $exec = PaymentGatewayConfig::assertPaymentExecutionAllowed($gateway);
        if (!$exec['ok']) {
            return ['ok' => false, 'message' => (string) ($exec['message'] ?? 'Payments unavailable.')];
        }

        try {
            return Database::transaction(static function () use (
                $dayId,
                $amountInr,
                $gateway,
                $gatewayPaymentId,
                $gatewayOrderId,
                $idempotencyKey
            ): array {
                $pdo = Database::pdo();
                $pay = $pdo->prepare(
                    'SELECT * FROM subscription_allowance_payments WHERE idempotency_key = ? FOR UPDATE'
                );
                $pay->execute([$idempotencyKey]);
                $payRow = $pay->fetch(PDO::FETCH_ASSOC);
                if (!$payRow || (int) $payRow['subscription_delivery_day_id'] !== $dayId) {
                    throw new RuntimeException('Payment not found.');
                }
                if ((string) $payRow['status'] === 'captured') {
                    return ['ok' => true, 'idempotent' => true];
                }
                $expected = round((float) $payRow['amount_inr'], 2);
                if (abs($expected - $amountInr) > 0.02) {
                    throw new RuntimeException('Amount mismatch.');
                }
                $day = SubscriptionBasketRepository::dayByIdForSubscription($dayId, (int) $payRow['customer_subscription_id']);
                if ($day === null || (string) $day['status'] !== 'scheduled' || SubscriptionCutoff::isLocked($day)) {
                    throw new RuntimeException('Delivery no longer eligible for this payment.');
                }
                $pdo->prepare(
                    'UPDATE subscription_allowance_payments SET gateway_payment_id = ?, gateway_order_id = COALESCE(NULLIF(gateway_order_id, \'\'), ?),
                     status = ?, captured_at = NOW() WHERE id = ?'
                )->execute([$gatewayPaymentId, $gatewayOrderId, 'captured', (int) $payRow['id']]);
                $basketId = (int) $payRow['basket_id'];
                $pdo->prepare(
                    "UPDATE subscription_delivery_basket_items SET funding_source = 'additional_paid'
                     WHERE basket_id = ? AND funding_source = 'additional_pending'"
                )->execute([$basketId]);
                $pdo->prepare(
                    'UPDATE subscription_delivery_baskets SET additional_pending_inr = 0 WHERE id = ?'
                )->execute([$basketId]);
                SubscriptionAudit::log(
                    (int) $payRow['customer_subscription_id'],
                    (string) $day['delivery_date'],
                    'customer',
                    (int) $payRow['customer_id'],
                    'allowance_additional_paid',
                    ['day_id' => $dayId, 'amount_inr' => $amountInr]
                );

                return ['ok' => true];
            });
        } catch (Throwable $e) {
            error_log('Allowance payment capture failed: ' . $e->getMessage());

            return ['ok' => false, 'message' => 'Could not confirm payment.'];
        }
    }

    /** @return array<string, mixed>|null */
    public static function paymentByGatewayOrderId(string $gatewayOrderId): ?array
    {
        if ($gatewayOrderId === '' || !SubscriptionPhase3Schema::allowancePaymentsReady()) {
            return null;
        }
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM subscription_allowance_payments WHERE gateway_order_id = ? LIMIT 1'
        );
        $stmt->execute([$gatewayOrderId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function verifyRazorpayCapture(
        int $dayId,
        int $customerId,
        string $razorpayOrderId,
        string $razorpayPaymentId,
        string $idempotencyKey
    ): array {
        $pay = self::paymentByIdempotency($idempotencyKey);
        if ($pay === null || (int) ($pay['subscription_delivery_day_id'] ?? 0) !== $dayId) {
            return ['ok' => false, 'message' => 'Payment session invalid.'];
        }
        if ((int) ($pay['customer_id'] ?? 0) !== $customerId) {
            return ['ok' => false, 'message' => 'Payment not found.'];
        }
        if ((string) ($pay['currency'] ?? '') !== PaymentGatewayConfig::currency()) {
            return ['ok' => false, 'message' => 'Invalid currency.'];
        }
        $storedOrder = (string) ($pay['gateway_order_id'] ?? '');
        if ($storedOrder === '' || !Security::hashEquals($storedOrder, $razorpayOrderId)) {
            return ['ok' => false, 'message' => 'Gateway order mismatch.'];
        }
        if ((string) ($pay['status'] ?? '') === 'captured') {
            return ['ok' => true, 'idempotent' => true];
        }
        $amount = round((float) ($pay['amount_inr'] ?? 0), 2);

        return self::completePayment($dayId, $amount, 'razorpay', $razorpayPaymentId, $razorpayOrderId, $idempotencyKey);
    }

    /** @return array<string, mixed>|null */
    public static function paymentByIdempotency(string $key): ?array
    {
        if (!SubscriptionPhase3Schema::allowancePaymentsReady()) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM subscription_allowance_payments WHERE idempotency_key = ? LIMIT 1');
        $stmt->execute([$key]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}