<?php

declare(strict_types=1);

final class SubscriptionCheckoutService
{
    /**
     * Validate the complete purchase server-side (address, start date, generated schedule, recurring time
     * window, capacity, payable amount). Client-submitted dates are never trusted: the schedule is regenerated here.
     *
     * @return array{ok: bool, message?: string, plan?: array<string, mixed>, address?: array<string, mixed>, start?: string, dates?: list<string>, slot?: ?array<string, mixed>, slug?: string, pricing?: array<string, mixed>}
     */
    public static function validatePurchase(int $planId, int $customerId, int $customerAddressId, string $startDate, string $slotSlug): array
    {
        $plan = SubscriptionPlanRepository::find($planId);
        if ($plan === null || empty($plan['is_active'])) {
            return ['ok' => false, 'message' => 'This plan is not available.'];
        }
        $addrCheck = SubscriptionDeliveryPolicyService::validateCustomerAddress($customerId, $customerAddressId);
        if (!$addrCheck['ok']) {
            return ['ok' => false, 'message' => (string) ($addrCheck['message'] ?? 'Invalid delivery address.')];
        }
        $address = (array) ($addrCheck['address'] ?? []);
        $startDate = trim($startDate);
        if ($startDate === '') {
            $startDate = (string) SubscriptionStartDateService::earliest(SubscriptionStartDateService::candidates($plan, $address));
        }
        $start = SubscriptionStartDateService::resolve($plan, $address, $startDate);
        if (!$start['ok']) {
            return ['ok' => false, 'message' => (string) ($start['message'] ?? 'Choose a valid start date.')];
        }
        $dates = (array) $start['dates'];
        $slotSlug = trim($slotSlug);
        $slotCheck = SubscriptionSlotService::validateSelection($plan, $address, $slotSlug, $dates);
        if (!$slotCheck['ok']) {
            return ['ok' => false, 'message' => (string) ($slotCheck['message'] ?? 'Choose your preferred delivery time.')];
        }
        $slug = DeliveryConfig::slotsEnabled() ? (string) ($slotCheck['option']['slug'] ?? $slotSlug) : '';
        $plan['_start_date'] = $start['start'];
        $pricingBuild = SubscriptionDeliveryPolicyService::buildCheckoutPricing($plan, $address, $slug);
        if (!$pricingBuild['ok']) {
            return ['ok' => false, 'message' => (string) ($pricingBuild['message'] ?? 'Could not price subscription delivery.')];
        }

        return [
            'ok' => true,
            'plan' => $plan,
            'address' => $address,
            'start' => (string) $start['start'],
            'dates' => $dates,
            'slot' => $slotCheck['option'] ?? null,
            'slug' => $slug,
            'pricing' => (array) ($pricingBuild['pricing'] ?? []),
        ];
    }

    /**
     * @return array{ok: bool, message?: string, subscription_number?: string, redirect?: string}
     */
    public static function beginPurchase(
        int $planId,
        int $customerId,
        string $preferredSlotSlug = '',
        int $customerAddressId = 0,
        string $startDate = ''
    ): array {
        if (!Install::isSchemaReady() || !CommerceGateway::useDatabase()) {
            return ['ok' => false, 'message' => 'Subscriptions are not available yet.'];
        }
        Install::ensureConnection();
        $v = self::validatePurchase($planId, $customerId, $customerAddressId, $startDate, $preferredSlotSlug);
        if (!$v['ok']) {
            return ['ok' => false, 'message' => (string) $v['message']];
        }
        $payReady = SubscriptionPaymentService::assertCheckoutPaymentsAllowed();
        if (!$payReady['ok']) {
            return ['ok' => false, 'message' => (string) ($payReady['message'] ?? 'Payments are not available.')];
        }

        $mobile = (string) (CustomerService::profile()['mobile'] ?? '');
        $pdo = Database::pdo();
        try {
            $pdo->beginTransaction();
            // Serialise per customer (duplicate clicks) and per time window (capacity), then validate again under the locks.
            $pdo->prepare('SELECT id FROM customers WHERE id = ? FOR UPDATE')->execute([$customerId]);
            if ($v['slug'] !== '') {
                // Locking read first: a plain read before the lock would pin an older snapshot and hide a rival purchase.
                $pdo->prepare('SELECT id FROM delivery_slots WHERE slug = ? AND is_active = 1 FOR UPDATE')->execute([(string) $v['slug']]);
            }
            $existing = $pdo->prepare(
                "SELECT subscription_number, plan_snapshot_json FROM customer_subscriptions
                 WHERE customer_id = ? AND subscription_plan_id = ? AND status = 'pending_payment'
                 AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE) ORDER BY id DESC LIMIT 5"
            );
            $existing->execute([$customerId, $planId]);
            foreach ($existing->fetchAll(PDO::FETCH_ASSOC) as $ex) {
                $ctx = (array) (json_decode((string) $ex['plan_snapshot_json'], true)['checkout_context'] ?? []);
                if ((int) ($ctx['customer_address_id'] ?? 0) === $customerAddressId
                    && (string) ($ctx['start_date'] ?? '') === (string) $v['start']
                    && (string) ($ctx['preferred_delivery_slot_slug'] ?? '') === (string) $v['slug']) {
                    $pdo->commit();

                    return [
                        'ok' => true,
                        'subscription_number' => (string) $ex['subscription_number'],
                        'redirect' => url_base() . '/subscription-payment?sub=' . rawurlencode((string) $ex['subscription_number']),
                    ];
                }
            }
            $v = self::validatePurchase($planId, $customerId, $customerAddressId, (string) $v['start'], (string) $v['slug']);
            if (!$v['ok']) {
                $pdo->rollBack();

                return ['ok' => false, 'message' => (string) $v['message']];
            }
            $plan = (array) $v['plan'];
            unset($plan['_start_date']);
            $address = (array) $v['address'];
            $slug = (string) $v['slug'];
            $dates = (array) $v['dates'];
            $checkoutPricing = (array) $v['pricing'];
            $price = round((float) ($checkoutPricing['total_payable_inr'] ?? $plan['price']), 2);

            $policy = SubscriptionDeliveryPolicyService::policyFromPlanRow($plan);
            $snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, $price);
            $snapshot = SubscriptionDeliveryPolicyService::enrichSnapshotAtPurchase($snapshot, $policy, $address, $checkoutPricing, $slug);
            $snapshot['checkout_context']['start_date'] = (string) $v['start'];
            $snapshot['checkout_context']['schedule_dates'] = $dates;
            $snapshot['checkout_context']['final_delivery_date'] = $dates !== [] ? $dates[count($dates) - 1] : null;
            $valid = SubscriptionPlanValidator::validate(array_merge($plan, [
                'frequency_config' => json_decode((string) ($plan['frequency_config'] ?? '{}'), true),
                'basket_rules_json' => $snapshot['basket_rules_json'],
            ]));
            if (!$valid['ok']) {
                $pdo->rollBack();

                return ['ok' => false, 'message' => 'Plan configuration is invalid. Please contact support.'];
            }

            $number = 'SUB-' . date('ymd') . '-' . strtoupper(substr(Security::randomToken(4), 0, 6));
            $pdo->prepare(
                'INSERT INTO customer_subscriptions (subscription_number, customer_id, subscription_plan_id,
                 plan_snapshot_json, price_paid, status, deliveries_remaining, preferred_delivery_slot_slug)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $number,
                $customerId,
                $planId,
                json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                $price,
                'pending_payment',
                (int) $plan['delivery_count'],
                $slug !== '' ? $slug : null,
            ]);
            $subId = (int) $pdo->lastInsertId();

            $init = SubscriptionPaymentService::initiateForSubscription($subId, $number, $price, $mobile);
            if (!$init['ok']) {
                throw new RuntimeException((string) ($init['error'] ?? 'Could not start payment.'));
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return ['ok' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Could not start payment.'];
        }

        $_SESSION['checkout_payment'][$number] = array_merge($init['checkout'] ?? [], [
            'payment_context' => 'subscription',
        ]);

        return [
            'ok' => true,
            'subscription_number' => $number,
            'redirect' => url_base() . '/subscription-payment?sub=' . rawurlencode($number),
        ];
    }

    /**
     * Active subscription plans for public listing (homepage, subscriptions page).
     * Uses DB when schema is ready — independent of catalogue product count.
     *
     * @return list<array<string, mixed>>
     */
    public static function activeStorefrontPlanCards(): array
    {
        if (!Install::isSchemaReady()) {
            return [];
        }
        $cards = [];
        foreach (SubscriptionPlanRepository::activeForStorefront() as $row) {
            $card = self::publicPlanCard($row);
            if ($card !== null) {
                $cards[] = $card;
            }
        }

        return $cards;
    }

    /**
     * Server-side subscription checkout totals for the subscribe page.
     *
     * @return array{ok: bool, message?: string, pricing?: array<string, mixed>, address?: array<string, mixed>}
     */
    public static function subscribeCheckoutSummary(
        int $planId,
        int $customerId,
        int $customerAddressId,
        string $preferredSlotSlug = '',
        string $startDate = ''
    ): array {
        $plan = SubscriptionPlanRepository::find($planId);
        if ($plan === null || empty($plan['is_active'])) {
            return ['ok' => false, 'message' => 'Plan not available.'];
        }
        if ($customerAddressId <= 0) {
            return ['ok' => false, 'message' => 'Select a delivery address.'];
        }
        $addrCheck = SubscriptionDeliveryPolicyService::validateCustomerAddress($customerId, $customerAddressId);
        if (!$addrCheck['ok']) {
            return ['ok' => false, 'message' => (string) ($addrCheck['message'] ?? 'Invalid address.')];
        }
        $address = (array) ($addrCheck['address'] ?? []);
        if (trim($startDate) !== '') {
            $plan['_start_date'] = trim($startDate);
        }
        $build = SubscriptionDeliveryPolicyService::buildCheckoutPricing($plan, $address, trim($preferredSlotSlug));
        if (!$build['ok']) {
            return $build;
        }

        return [
            'ok' => true,
            'pricing' => (array) ($build['pricing'] ?? []),
            'address' => $address,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function publicPlanCard(array $planRow): ?array
    {
        if (empty($planRow['is_active'])) {
            return null;
        }
        $basket = json_decode((string) ($planRow['basket_rules_json'] ?? '{}'), true) ?: [];
        $freq = (string) ($planRow['frequency_type'] ?? 'daily');
        $freqConfig = json_decode((string) ($planRow['frequency_config'] ?? '{}'), true) ?: [];
        $policy = SubscriptionDeliveryPolicyService::policyFromPlanRow($planRow);
        $gross = (float) ($basket['daily_allowance_inr'] ?? 0);
        $per = ($policy['charge_method'] ?? '') === SubscriptionDeliveryPolicyService::CHARGE_FIXED
            ? (float) ($policy['fixed_charge_inr'] ?? 0) : 0.0;
        $net = $gross;
        if (($policy['mode'] ?? '') === SubscriptionDeliveryPolicyService::MODE_DEDUCT) {
            $net = round($gross - $per, 2);
        }

        $price = (float) $planRow['price'];
        $displayCompare = SubscriptionPlanCompareAt::displayCompareAt($price, $planRow['compare_at_price'] ?? null);
        $skip = json_decode((string) ($planRow['skip_pause_policy_json'] ?? '{}'), true) ?: [];
        $count = (int) $planRow['delivery_count'];

        return [
            'id' => (int) $planRow['id'],
            'name' => (string) $planRow['name'],
            'description' => (string) ($planRow['description'] ?? ''),
            'calendar_duration_days' => (int) $planRow['calendar_duration_days'],
            'delivery_count' => $count,
            'frequency_label' => self::frequencyLabel($freq, $freqConfig),
            'daily_allowance_inr' => $net,
            'gross_daily_allowance_inr' => $gross,
            'potential_product_allowance_inr' => round($net * max(0, $count), 2),
            'delivery_policy_mode' => (string) ($policy['mode'] ?? SubscriptionDeliveryPolicyService::MODE_INCLUDED),
            'unused_allowance_policy' => (string) ($basket['unused_allowance_policy'] ?? 'expire'),
            'skip_allowed' => !empty($skip['skip_allowed']) || ((int) ($skip['max_skips'] ?? 0) > 0),
            'pause_allowed' => !empty($skip['pause_allowed']),
            'price' => $price,
            'compare_at_price' => $displayCompare,
            'compare_savings_inr' => SubscriptionPlanCompareAt::savingsInr($price, $displayCompare),
            'compare_savings_pct' => SubscriptionPlanCompareAt::savingsPct($price, $displayCompare),
        ];
    }

    /**
     * Extended storefront data for the plan detail modal.
     *
     * @return array<string, mixed>|null
     */
    public static function storefrontPlanDetail(array $planRow): ?array
    {
        $card = self::publicPlanCard($planRow);
        if ($card === null) {
            return null;
        }

        $freq = (string) ($planRow['frequency_type'] ?? 'daily');
        $freqConfig = json_decode((string) ($planRow['frequency_config'] ?? '{}'), true) ?: [];
        $skip = json_decode((string) ($planRow['skip_pause_policy_json'] ?? '{}'), true) ?: [];
        $basket = json_decode((string) ($planRow['basket_rules_json'] ?? '{}'), true) ?: [];
        $policy = SubscriptionDeliveryPolicyService::policyFromPlanRow($planRow);

        $card['frequency_customer'] = self::customerFrequencyLabel($freq, $freqConfig);
        $card['delivery_charge_per_delivery'] = SubscriptionDeliveryPolicyService::previewPerDeliveryCustomerCharge($policy);
        $card['delivery_charge_is_zone_based'] = (($policy['charge_method'] ?? '') === SubscriptionDeliveryPolicyService::CHARGE_ZONE);

        $card['max_skips'] = (int) ($skip['max_skips'] ?? 0);
        $card['skip_cutoff_hours'] = (int) ($skip['skip_cutoff_hours'] ?? 18);
        $card['carry_forward_skips'] = !empty($skip['carry_forward_skips']);

        $card['max_line_items'] = (int) ($basket['max_line_items'] ?? 10);
        $card['over_allowance_requires_approval'] = !empty($basket['over_allowance_requires_approval']);
        $card['selection_cutoff_hours'] = (int) ($planRow['selection_cutoff_hours'] ?? 18);

        $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
        $start = (new DateTimeImmutable('now', $tz))->modify('+1 day')->format('Y-m-d');
        $sched = SubscriptionScheduleGenerator::generateDeliveryDates($planRow, $start);
        $card['sample_dates'] = [];
        if ($sched['ok'] && !empty($sched['dates'])) {
            foreach ($sched['dates'] as $ymd) {
                $card['sample_dates'][] = [
                    'ymd' => $ymd,
                    'label' => SubscriptionScheduleGenerator::formatSampleDate($ymd),
                ];
            }
        }

        return $card;
    }

    /** @return list<array<string, mixed>> */
    public static function activeStorefrontPlanDetails(): array
    {
        $rows = SubscriptionPlanRepository::activeForStorefront();
        $out = [];
        foreach ($rows as $row) {
            $detail = self::storefrontPlanDetail($row);
            if ($detail !== null) {
                $out[] = $detail;
            }
        }

        return $out;
    }

    /**
     * Customer-friendly frequency label that shows actual days.
     *
     * @param array<string, mixed> $config
     */
    private static function customerFrequencyLabel(string $freq, array $config): string
    {
        if ($freq === 'daily') {
            return 'Every day';
        }
        if ($freq === 'alternate') {
            return 'Every other day';
        }
        if ($freq === 'custom_interval') {
            $n = max(1, (int) ($config['interval_days'] ?? 1));
            if ($n === 1) {
                return 'Every day';
            }
            if ($n === 2) {
                return 'Every other day';
            }

            return 'Every ' . $n . ' days';
        }
        if ($freq === 'weekdays') {
            $allowed = array_map('intval', (array) ($config['weekdays'] ?? []));
            sort($allowed);
            if (count($allowed) >= 7) {
                return 'Every day';
            }
            if ($allowed === [1, 2, 3, 4, 5, 6]) {
                return 'Monday to Saturday';
            }
            if ($allowed === [1, 2, 3, 4, 5]) {
                return 'Monday to Friday';
            }
            $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
            $picked = [];
            foreach ($allowed as $dow) {
                if (isset($names[$dow])) {
                    $picked[] = $names[$dow];
                }
            }

            return $picked !== [] ? implode(', ', $picked) : 'Selected days';
        }

        return 'Daily';
    }

    /** @param array<string, mixed> $config */
    private static function frequencyLabel(string $freq, array $config = []): string
    {
        $label = SubscriptionScheduleGenerator::frequencyDisplayLabel($freq, $config);
        if ($freq === 'weekdays') {
            return 'Selected weekdays';
        }

        return $label;
    }
}

final class SubscriptionPaymentService
{
    /** @return array{ok: bool, message?: string} */
    public static function assertCheckoutPaymentsAllowed(): array
    {
        if (AppEnvironment::isProduction()) {
            return AppEnvironment::assertProductionPaymentsReady();
        }
        if (PaymentGatewayConfig::useSimulatedCheckout()) {
            return ['ok' => true];
        }

        $live = PaymentGatewayConfig::assertLivePaymentsReady();
        if (!$live['ok']) {
            return ['ok' => false, 'message' => (string) ($live['message'] ?? 'Payment gateway is not configured.')];
        }

        return ['ok' => true];
    }

    /** @return array{ok: bool, message?: string, gateway?: string} */
    private static function resolveCheckoutGateway(): array
    {
        $ready = self::assertCheckoutPaymentsAllowed();
        if (!$ready['ok']) {
            return ['ok' => false, 'message' => $ready['message'] ?? 'Payments are not available.'];
        }
        $gateway = PaymentGatewayConfig::activeGateway();
        if (PaymentGatewayConfig::useSimulatedCheckout()) {
            $gateway = 'simulate';
        }
        if (AppEnvironment::isProduction() && $gateway === 'simulate') {
            return ['ok' => false, 'message' => 'Simulated payments are disabled in production.'];
        }

        return ['ok' => true, 'gateway' => $gateway];
    }

    public static function nextIdempotencyKey(string $subscriptionNumber): string
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM subscription_payments sp
             INNER JOIN customer_subscriptions cs ON cs.id = sp.customer_subscription_id
             WHERE cs.subscription_number = ?'
        );
        $stmt->execute([$subscriptionNumber]);

        return 'subpay_' . $subscriptionNumber . '_' . ((int) $stmt->fetchColumn() + 1);
    }

    /** @return array<string, mixed>|null */
    public static function latestOpenPayment(int $subId): ?array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM subscription_payments WHERE customer_subscription_id = ?
             AND status IN (\'created\', \'pending\') ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$subId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Rebuild checkout payload for an existing open payment (no new payment row).
     *
     * @return array{ok: bool, checkout?: array<string, mixed>, error?: string}
     */
    public static function checkoutForOpenPayment(array $payment, string $subNumber, float $amountInr, string $customerMobile): array
    {
        $gateway = (string) ($payment['gateway'] ?? 'simulate');
        $idempotency = (string) ($payment['idempotency_key'] ?? '');
        if ($idempotency === '') {
            return ['ok' => false, 'error' => 'Payment session invalid.'];
        }

        if ($gateway === 'simulate') {
            if (AppEnvironment::isProduction()) {
                return ['ok' => false, 'error' => 'Simulated payments are disabled in production.'];
            }

            return [
                'ok' => true,
                'checkout' => [
                    'mode' => 'simulate',
                    'token' => PaymentService::issueSimulateToken($subNumber),
                    'idempotency_key' => $idempotency,
                    'payment_context' => 'subscription',
                ],
            ];
        }

        if ($gateway === 'razorpay') {
            $gwOrderId = (string) ($payment['gateway_order_id'] ?? '');
            if ($gwOrderId === '') {
                return ['ok' => false, 'error' => 'Gateway order missing. Refresh or contact support.'];
            }

            return [
                'ok' => true,
                'checkout' => [
                    'mode' => 'razorpay',
                    'key_id' => RazorpayGateway::keyId(),
                    'amount_paise' => PaymentService::amountToPaise($amountInr),
                    'gateway_order_id' => $gwOrderId,
                    'subscription_number' => $subNumber,
                    'idempotency_key' => $idempotency,
                    'payment_context' => 'subscription',
                ],
            ];
        }

        $sessionId = '';
        $metaRaw = $payment['metadata_json'] ?? null;
        if (is_string($metaRaw) && $metaRaw !== '') {
            $meta = json_decode($metaRaw, true);
            if (is_array($meta)) {
                $sessionId = (string) ($meta['payment_session_id'] ?? '');
            }
        }
        if ($sessionId === '') {
            return ['ok' => false, 'error' => 'Payment session expired. Contact support.'];
        }

        return [
            'ok' => true,
            'checkout' => [
                'mode' => 'cashfree',
                'app_id' => CashfreeGateway::appId(),
                'payment_session_id' => $sessionId,
                'subscription_number' => $subNumber,
                'idempotency_key' => $idempotency,
                'payment_context' => 'subscription',
            ],
        ];
    }

    /**
     * @return array{ok: bool, payment_id?: int, checkout?: array<string, mixed>, error?: string}
     */
    public static function initiateForSubscription(int $subId, string $subNumber, float $amountInr, string $customerMobile): array
    {
        $existing = self::latestOpenPayment($subId);
        if ($existing !== null) {
            $resume = self::checkoutForOpenPayment($existing, $subNumber, $amountInr, $customerMobile);
            if ($resume['ok']) {
                return [
                    'ok' => true,
                    'payment_id' => (int) $existing['id'],
                    'checkout' => $resume['checkout'],
                ];
            }
        }

        $resolved = self::resolveCheckoutGateway();
        if (!$resolved['ok']) {
            return ['ok' => false, 'error' => $resolved['message'] ?? 'Payments are not available.'];
        }
        $gateway = (string) ($resolved['gateway'] ?? 'simulate');
        $exec = PaymentGatewayConfig::assertPaymentExecutionAllowed($gateway);
        if (!$exec['ok']) {
            return ['ok' => false, 'error' => (string) ($exec['message'] ?? 'Payments are not available.')];
        }
        $idempotency = self::nextIdempotencyKey($subNumber);
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO subscription_payments (customer_subscription_id, gateway, amount, currency, status, idempotency_key)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$subId, $gateway, round($amountInr, 2), 'INR', 'created', $idempotency]);
        $paymentId = (int) $pdo->lastInsertId();

        if ($gateway === 'simulate') {
            $token = PaymentService::issueSimulateToken($subNumber);

            return [
                'ok' => true,
                'payment_id' => $paymentId,
                'checkout' => [
                    'mode' => 'simulate',
                    'token' => $token,
                    'idempotency_key' => $idempotency,
                    'payment_context' => 'subscription',
                ],
            ];
        }

        if ($gateway === 'razorpay') {
            $payRef = PaymentInitDiagnostics::referenceId();
            $created = RazorpayGateway::createOrder(
                PaymentService::amountToPaise($amountInr),
                $subNumber,
                $idempotency,
                $payRef,
                null
            );
            if (!$created['ok']) {
                return ['ok' => false, 'error' => $created['error'] ?? 'Gateway error'];
            }
            $gwOrderId = (string) $created['gateway_order_id'];
            $pdo->prepare('UPDATE subscription_payments SET gateway_order_id = ?, status = ? WHERE id = ?')
                ->execute([$gwOrderId, 'pending', $paymentId]);

            return [
                'ok' => true,
                'payment_id' => $paymentId,
                'checkout' => [
                    'mode' => 'razorpay',
                    'key_id' => RazorpayGateway::keyId(),
                    'amount_paise' => PaymentService::amountToPaise($amountInr),
                    'gateway_order_id' => $gwOrderId,
                    'subscription_number' => $subNumber,
                    'idempotency_key' => $idempotency,
                    'payment_context' => 'subscription',
                ],
            ];
        }

        $returnUrl = SeoUrl::storefrontAbsolute('/subscription-payment.php?sub=' . rawurlencode($subNumber));
        $payRef = PaymentInitDiagnostics::referenceId();
        $created = CashfreeGateway::createOrder($amountInr, $subNumber, $customerMobile, $returnUrl, $payRef, null);
        if (!$created['ok']) {
            return ['ok' => false, 'error' => $created['error'] ?? 'Gateway error'];
        }
        $sessionId = (string) ($created['payment_session_id'] ?? '');
        $pdo->prepare(
            'UPDATE subscription_payments SET gateway_order_id = ?, status = ?, metadata_json = ? WHERE id = ?'
        )->execute([
            (string) $created['gateway_order_id'],
            'pending',
            json_encode(['payment_session_id' => $sessionId], JSON_UNESCAPED_UNICODE),
            $paymentId,
        ]);

        return [
            'ok' => true,
            'payment_id' => $paymentId,
            'checkout' => [
                'mode' => 'cashfree',
                'app_id' => CashfreeGateway::appId(),
                'payment_session_id' => (string) ($created['payment_session_id'] ?? ''),
                'subscription_number' => $subNumber,
                'idempotency_key' => $idempotency,
                'payment_context' => 'subscription',
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function paymentByIdempotency(string $key): ?array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT * FROM subscription_payments WHERE idempotency_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return array<string, mixed>|null */
    public static function paymentByGatewayOrderId(string $gatewayOrderId): ?array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT sp.*, cs.subscription_number FROM subscription_payments sp
             INNER JOIN customer_subscriptions cs ON cs.id = sp.customer_subscription_id
             WHERE sp.gateway_order_id = ? LIMIT 1'
        );
        $stmt->execute([$gatewayOrderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return array<string, mixed>|null */
    public static function findSubscriptionByNumber(string $subscriptionNumber): ?array
    {
        if ($subscriptionNumber === '') {
            return null;
        }

        return CustomerSubscriptionRepository::findByNumber($subscriptionNumber);
    }

    /** @return list<array<string, mixed>> */
    public static function listPaymentsForSubscription(int $subscriptionId): array
    {
        if ($subscriptionId <= 0) {
            return [];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM subscription_payments WHERE customer_subscription_id = ? ORDER BY id ASC'
        );
        $stmt->execute([$subscriptionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string, mixed>|null */
    public static function latestOpenCashfreePayment(int $subscriptionId): ?array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "SELECT * FROM subscription_payments WHERE customer_subscription_id = ?
             AND gateway = 'cashfree' AND status IN ('created', 'pending') ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$subscriptionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Server-side Cashfree verification for subscription checkout (never trust browser alone).
     *
     * @return array{ok: bool, state: string, redirect?: string, message?: string, idempotent?: bool}
     */
    public static function reconcileCashfreeSubscriptionFromGateway(
        string $subscriptionNumber,
        ?int $restrictCustomerId,
        string $source,
        ?string $gatewayEventId = null
    ): array {
        if (!CashfreeGateway::isConfigured()) {
            return ['ok' => false, 'state' => 'error', 'message' => 'Cashfree is not configured.'];
        }

        $sub = $restrictCustomerId !== null
            ? CustomerSubscriptionRepository::findByNumberForCustomer($subscriptionNumber, $restrictCustomerId)
            : CustomerSubscriptionRepository::findByNumber($subscriptionNumber);
        if ($sub === null) {
            return ['ok' => false, 'state' => 'error', 'message' => 'Subscription not found.'];
        }

        $subId = (int) $sub['id'];
        $status = (string) ($sub['status'] ?? '');
        if ($status === 'active') {
            return [
                'ok' => true,
                'state' => 'confirmed',
                'idempotent' => true,
                'redirect' => url_base() . '/subscription-details.php?sub=' . rawurlencode($subscriptionNumber),
            ];
        }
        if ($status !== 'pending_payment') {
            return ['ok' => false, 'state' => 'error', 'message' => 'Subscription is not awaiting payment.'];
        }

        $payments = self::listPaymentsForSubscription($subId);
        $hasCashfree = false;
        foreach ($payments as $p) {
            if ((string) ($p['gateway'] ?? '') === 'cashfree') {
                $hasCashfree = true;
                break;
            }
        }
        if (!$hasCashfree) {
            return ['ok' => true, 'state' => 'noop', 'message' => 'No Cashfree payment attempts on this subscription.'];
        }

        foreach ($payments as $p) {
            if ((string) ($p['status'] ?? '') === 'captured') {
                return [
                    'ok' => true,
                    'state' => 'confirmed',
                    'redirect' => url_base() . '/subscription-details.php?sub=' . rawurlencode($subscriptionNumber),
                ];
            }
        }

        $openCashfree = self::latestOpenCashfreePayment($subId);
        $orderFetch = CashfreeGateway::fetchOrder($subscriptionNumber, null);
        if (!$orderFetch['ok']) {
            $msg = (string) ($orderFetch['error'] ?? 'Could not verify payment status.');

            return ['ok' => false, 'state' => 'error', 'message' => $msg];
        }

        $cfOrderId = trim((string) ($orderFetch['cf_order_id'] ?? ''));
        if ($cfOrderId !== '' && !self::cashfreeSubscriptionGatewayOrderMatches($payments, $cfOrderId)) {
            return ['ok' => false, 'state' => 'error', 'message' => 'Gateway order reference mismatch.'];
        }

        $paymentsFetch = CashfreeGateway::fetchPayments($subscriptionNumber, null);
        if (!$paymentsFetch['ok']) {
            return [
                'ok' => false,
                'state' => 'error',
                'message' => $paymentsFetch['error'] ?? 'Could not verify payment status.',
            ];
        }

        $analysis = CashfreeGateway::analyzeGatewayPayments($paymentsFetch['payments'] ?? []);
        $success = $analysis['success'];
        if ($success !== null) {
            return self::captureCashfreeSubscriptionFromGatewayAnalysis(
                $sub,
                $payments,
                $openCashfree,
                $success,
                $cfOrderId,
                $orderFetch,
                $gatewayEventId ?? ('cashfree:' . $source . ':' . ($success['cf_payment_id'] ?? $success['payment_id'] ?? ''))
            );
        }

        if ($analysis['should_mark_order_failed'] ?? false) {
            $failKey = self::resolveCashfreeSubscriptionIdempotencyKey($payments, $openCashfree);
            if ($failKey !== '') {
                SubscriptionActivationService::markPaymentFailed(
                    $subscriptionNumber,
                    $failKey,
                    'Cashfree reported payment failure (server verification).'
                );
            }

            return [
                'ok' => true,
                'state' => 'failed',
                'redirect' => url_base() . '/subscription-payment.php?sub=' . rawurlencode($subscriptionNumber) . '&failed=1',
            ];
        }

        return [
            'ok' => true,
            'state' => 'pending',
            'message' => 'Complete payment below or wait if you already paid — we will verify with Cashfree.',
        ];
    }

    /**
     * Apply a verified Cashfree PAYMENT_SUCCESS webhook payload for a subscription merchant order id.
     *
     * @param array<string, mixed> $orderData
     * @param array<string, mixed> $paymentData
     * @return array{ok: bool, state: string, message?: string}
     */
    public static function completeCashfreeSubscriptionFromWebhookPayload(
        array $orderData,
        array $paymentData,
        string $eventId
    ): array {
        $merchantOrderId = trim((string) ($orderData['order_id'] ?? ''));
        if ($merchantOrderId === '') {
            return ['ok' => false, 'state' => 'error', 'message' => 'Missing order id.'];
        }
        $sub = CustomerSubscriptionRepository::findByNumber($merchantOrderId);
        if ($sub === null) {
            return ['ok' => false, 'state' => 'error', 'message' => 'Subscription not found.'];
        }

        $cfPaymentId = (string) ($paymentData['cf_payment_id'] ?? $paymentData['payment_id'] ?? '');
        $cfOrderId = trim((string) ($orderData['cf_order_id'] ?? ''));
        $amount = (float) ($orderData['order_amount'] ?? $paymentData['payment_amount'] ?? 0);
        $currency = strtoupper((string) ($paymentData['payment_currency'] ?? 'INR'));
        if ($currency !== 'INR') {
            return ['ok' => false, 'state' => 'error', 'message' => 'Unsupported currency.'];
        }
        if ($cfPaymentId === '') {
            return ['ok' => false, 'state' => 'error', 'message' => 'Invalid Cashfree payment reference.'];
        }

        $payments = self::listPaymentsForSubscription((int) $sub['id']);
        $openCashfree = self::latestOpenCashfreePayment((int) $sub['id']);
        $idempotency = self::resolveCashfreeSubscriptionIdempotencyKey($payments, $openCashfree);
        if ($idempotency === '') {
            return ['ok' => false, 'state' => 'error', 'message' => 'Payment record invalid.'];
        }

        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
        $expected = (float) ($snapshot['price_paid'] ?? $sub['price_paid'] ?? 0);
        if (abs($expected - $amount) > 0.02) {
            return ['ok' => false, 'state' => 'error', 'message' => 'Amount mismatch.'];
        }

        $gwOrderId = $cfOrderId !== '' ? $cfOrderId : trim((string) ($openCashfree['gateway_order_id'] ?? ''));
        if ($gwOrderId !== '' && !self::cashfreeSubscriptionGatewayOrderMatches($payments, $gwOrderId)) {
            return ['ok' => false, 'state' => 'error', 'message' => 'Gateway order reference mismatch.'];
        }

        $result = SubscriptionActivationService::activateFromPayment(
            $merchantOrderId,
            $amount,
            'cashfree',
            $cfPaymentId,
            $gwOrderId,
            $idempotency,
            $eventId
        );
        if (!$result['ok']) {
            return ['ok' => false, 'state' => 'error', 'message' => $result['message'] ?? 'Could not confirm payment.'];
        }

        return ['ok' => true, 'state' => 'confirmed'];
    }

    /**
     * @param list<array<string, mixed>> $payments
     * @param array<string, mixed> $successPayment
     * @param array<string, mixed> $orderFetch
     * @return array{ok: bool, state: string, redirect?: string, message?: string, idempotent?: bool}
     */
    private static function captureCashfreeSubscriptionFromGatewayAnalysis(
        array $sub,
        array $payments,
        ?array $openCashfree,
        array $successPayment,
        string $cfOrderId,
        array $orderFetch,
        string $gatewayEventId
    ): array {
        $subscriptionNumber = (string) ($sub['subscription_number'] ?? '');
        $idempotency = self::resolveCashfreeSubscriptionIdempotencyKey($payments, $openCashfree);
        if ($idempotency === '') {
            return ['ok' => false, 'state' => 'error', 'message' => 'Payment record invalid.'];
        }
        $cfPaymentId = (string) ($successPayment['cf_payment_id'] ?? $successPayment['payment_id'] ?? '');
        if ($cfPaymentId === '') {
            return ['ok' => false, 'state' => 'error', 'message' => 'Invalid Cashfree payment reference.'];
        }
        $amount = (float) ($successPayment['payment_amount'] ?? $orderFetch['order_amount'] ?? 0);
        $currency = strtoupper((string) ($successPayment['payment_currency'] ?? 'INR'));
        if ($currency !== 'INR') {
            return ['ok' => false, 'state' => 'error', 'message' => 'Unsupported currency.'];
        }
        $gwOrderId = $cfOrderId !== '' ? $cfOrderId : trim((string) ($openCashfree['gateway_order_id'] ?? ''));
        $result = SubscriptionActivationService::activateFromPayment(
            $subscriptionNumber,
            $amount,
            'cashfree',
            $cfPaymentId,
            $gwOrderId,
            $idempotency,
            $gatewayEventId
        );
        if (!$result['ok']) {
            return ['ok' => false, 'state' => 'error', 'message' => $result['message'] ?? 'Could not confirm payment.'];
        }

        return [
            'ok' => true,
            'state' => 'confirmed',
            'idempotent' => !empty($result['idempotent']),
            'redirect' => url_base() . '/subscription-details.php?sub=' . rawurlencode($subscriptionNumber),
        ];
    }

    /**
     * @param list<array<string, mixed>> $payments
     * @param array<string, mixed>|null $openCashfree
     */
    private static function resolveCashfreeSubscriptionIdempotencyKey(array $payments, ?array $openCashfree): string
    {
        if ($openCashfree !== null && (string) ($openCashfree['idempotency_key'] ?? '') !== '') {
            return (string) $openCashfree['idempotency_key'];
        }
        for ($i = count($payments) - 1; $i >= 0; $i--) {
            $row = $payments[$i];
            if ((string) ($row['gateway'] ?? '') === 'cashfree'
                && in_array((string) ($row['status'] ?? ''), ['created', 'pending'], true)) {
                return (string) ($row['idempotency_key'] ?? '');
            }
        }
        for ($i = count($payments) - 1; $i >= 0; $i--) {
            if ((string) ($payments[$i]['gateway'] ?? '') === 'cashfree') {
                return (string) ($payments[$i]['idempotency_key'] ?? '');
            }
        }

        return '';
    }

    /** @param list<array<string, mixed>> $payments */
    private static function cashfreeSubscriptionGatewayOrderMatches(array $payments, string $cfOrderId): bool
    {
        if ($cfOrderId === '') {
            return true;
        }
        foreach ($payments as $payment) {
            if ((string) ($payment['gateway'] ?? '') !== 'cashfree') {
                continue;
            }
            $stored = trim((string) ($payment['gateway_order_id'] ?? ''));
            if ($stored !== '' && $stored !== $cfOrderId) {
                return false;
            }
        }

        return true;
    }
}
