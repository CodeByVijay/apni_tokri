<?php

declare(strict_types=1);

/**
 * Subscription delivery charge policies (included / upfront / allowance deduction).
 */
final class SubscriptionDeliveryPolicyService
{
    public const MODE_INCLUDED = 'included_in_plan';
    public const MODE_UPFRONT = 'collected_upfront';
    public const MODE_DEDUCT = 'deduct_from_allowance';

    public const CHARGE_FIXED = 'fixed_per_delivery';
    public const CHARGE_ZONE = 'zone_deterministic';

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function normalizeFromInput(array $input): array
    {
        $mode = (string) ($input['delivery_policy_mode'] ?? self::MODE_INCLUDED);
        if (!in_array($mode, [self::MODE_INCLUDED, self::MODE_UPFRONT, self::MODE_DEDUCT], true)) {
            $mode = self::MODE_INCLUDED;
        }
        $chargeMethod = (string) ($input['delivery_charge_method'] ?? self::CHARGE_FIXED);
        if (!in_array($chargeMethod, [self::CHARGE_FIXED, self::CHARGE_ZONE], true)) {
            $chargeMethod = self::CHARGE_FIXED;
        }
        $fixed = max(0.0, (float) ($input['delivery_fixed_charge_inr'] ?? 0));
        $expense = max(0.0, (float) ($input['delivery_expense_per_delivery_inr'] ?? $fixed));

        return self::effectivePolicyFromInput([
            'delivery_policy_mode' => $mode,
            'delivery_charge_method' => $chargeMethod,
            'delivery_fixed_charge_inr' => $fixed,
            'delivery_expense_per_delivery_inr' => $expense,
        ]);
    }

    /**
     * Effective policy for storage and server-side calculations (ignores hidden/inactive admin fields).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function effectivePolicyFromInput(array $input): array
    {
        $mode = (string) ($input['delivery_policy_mode'] ?? self::MODE_INCLUDED);
        if (!in_array($mode, [self::MODE_INCLUDED, self::MODE_UPFRONT, self::MODE_DEDUCT], true)) {
            $mode = self::MODE_INCLUDED;
        }
        $chargeMethod = (string) ($input['delivery_charge_method'] ?? self::CHARGE_FIXED);
        if (!in_array($chargeMethod, [self::CHARGE_FIXED, self::CHARGE_ZONE], true)) {
            $chargeMethod = self::CHARGE_FIXED;
        }
        $fixed = max(0.0, (float) ($input['delivery_fixed_charge_inr'] ?? 0));
        $expense = max(0.0, (float) ($input['delivery_expense_per_delivery_inr'] ?? $fixed));

        if ($mode === self::MODE_INCLUDED) {
            $chargeMethod = self::CHARGE_FIXED;
            $fixed = 0.0;
        } elseif ($chargeMethod === self::CHARGE_ZONE) {
            $fixed = 0.0;
        }

        return [
            'mode' => $mode,
            'charge_method' => $chargeMethod,
            'fixed_charge_inr' => round($fixed, 2),
            'estimated_delivery_expense_inr' => round($expense, 2),
        ];
    }

    /**
     * Customer per-delivery charge for admin previews (no address — zone is indeterminate).
     */
    public static function previewPerDeliveryCustomerCharge(array $policy): ?float
    {
        if (($policy['mode'] ?? '') === self::MODE_INCLUDED) {
            return 0.0;
        }
        if (($policy['charge_method'] ?? '') === self::CHARGE_ZONE) {
            return null;
        }

        return round((float) ($policy['fixed_charge_inr'] ?? 0), 2);
    }

    /**
     * @return array<string, mixed>
     */
    public static function policyFromPlanRow(array $planRow): array
    {
        $payment = json_decode((string) ($planRow['payment_rules_json'] ?? '{}'), true) ?: [];
        $policy = is_array($payment['delivery_policy'] ?? null) ? $payment['delivery_policy'] : [];

        return self::normalizeFromInput([
            'delivery_policy_mode' => $policy['mode'] ?? self::MODE_INCLUDED,
            'delivery_charge_method' => $policy['charge_method'] ?? self::CHARGE_FIXED,
            'delivery_fixed_charge_inr' => $policy['fixed_charge_inr'] ?? 0,
            'delivery_expense_per_delivery_inr' => $policy['estimated_delivery_expense_inr'] ?? ($policy['fixed_charge_inr'] ?? 0),
        ]);
    }

    /**
     * @param array<string, mixed> $planNormalized validator-normalized plan
     * @return list<string>
     */
    public static function validatePolicy(array $planNormalized): array
    {
        $errors = [];
        $payment = is_array($planNormalized['payment_rules_json'] ?? null)
            ? $planNormalized['payment_rules_json']
            : [];
        $policy = is_array($payment['delivery_policy'] ?? null) ? $payment['delivery_policy'] : self::normalizeFromInput([]);
        $gross = (float) ($planNormalized['basket_rules_json']['daily_allowance_inr'] ?? 0);
        if (($policy['mode'] ?? '') === self::MODE_DEDUCT
            && ($policy['charge_method'] ?? '') === self::CHARGE_FIXED) {
            $per = (float) ($policy['fixed_charge_inr'] ?? 0);
            $net = round($gross - $per, 2);
            if ($net <= 0) {
                $errors[] = 'Delivery charge deduction must leave a positive daily product allowance.';
            }
        }
        if (($policy['charge_method'] ?? '') === self::CHARGE_ZONE
            && ($policy['mode'] ?? '') !== self::MODE_INCLUDED
            && ($policy['mode'] ?? '') !== self::MODE_DEDUCT
            && ($policy['mode'] ?? '') !== self::MODE_UPFRONT) {
            $errors[] = 'Invalid delivery policy mode.';
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $planRow
     * @param array<string, mixed> $address customer_addresses row
     * @return array{ok: bool, message?: string, per_delivery_customer_inr?: float, per_delivery_expense_inr?: float, zone_quote?: array<string, mixed>}
     */
    public static function quotePerDelivery(
        array $planRow,
        array $address,
        string $slotSlug = '',
        ?PDO $pdo = null
    ): array {
        $policy = self::policyFromPlanRow($planRow);
        $expense = (float) ($policy['estimated_delivery_expense_inr'] ?? 0);
        if (($policy['mode'] ?? self::MODE_INCLUDED) === self::MODE_INCLUDED) {
            return [
                'ok' => true,
                'per_delivery_customer_inr' => 0.0,
                'per_delivery_expense_inr' => $expense,
            ];
        }

        if (($policy['charge_method'] ?? self::CHARGE_FIXED) === self::CHARGE_FIXED) {
            $fee = (float) ($policy['fixed_charge_inr'] ?? 0);

            return [
                'ok' => true,
                'per_delivery_customer_inr' => round($fee, 2),
                'per_delivery_expense_inr' => $expense > 0 ? $expense : $fee,
            ];
        }

        $slotSlug = trim($slotSlug);
        if ($slotSlug === '' || $slotSlug === 'auto') {
            $quote = DeliveryQuoteService::quoteForCheckout($address, [], 'auto', null, $pdo);
        } else {
            $firstDate = SubscriptionSlotService::scheduleDates($planRow, isset($planRow['_start_date']) ? (string) $planRow['_start_date'] : null)[0] ?? (new DateTimeImmutable('tomorrow', new DateTimeZone(SubscriptionScheduleGenerator::TZ)))->format('Y-m-d');
            $quote = DeliveryQuoteService::quoteForCheckout($address, [], $slotSlug, null, $pdo, null, $firstDate);
        }
        if (empty($quote['ok'])) {
            $code = (string) ($quote['failure_code'] ?? 'quote_failed');
            if ($code === 'weight_exceeded') {
                return [
                    'ok' => false,
                    'message' => 'Zone delivery rates that depend on basket weight cannot be quoted upfront for subscriptions. Use a fixed per-delivery charge instead.',
                ];
            }

            return ['ok' => false, 'message' => (string) ($quote['message'] ?? 'Could not quote delivery for this address.')];
        }
        $fee = (float) ($quote['delivery_fee'] ?? 0);

        return [
            'ok' => true,
            'per_delivery_customer_inr' => round($fee, 2),
            'per_delivery_expense_inr' => $expense > 0 ? $expense : $fee,
            'zone_quote' => $quote,
        ];
    }

    /**
     * @param array<string, mixed> $planRow
     * @return array{ok: bool, message?: string, pricing?: array<string, mixed>}
     */
    public static function buildCheckoutPricing(
        array $planRow,
        array $address,
        string $slotSlug = ''
    ): array {
        $policy = self::policyFromPlanRow($planRow);
        $planPrice = round((float) ($planRow['price'] ?? 0), 2);
        $deliveryCount = max(1, (int) ($planRow['delivery_count'] ?? 1));
        $grossAllowance = round((float) (json_decode((string) ($planRow['basket_rules_json'] ?? '{}'), true)['daily_allowance_inr'] ?? 0), 2);

        $quote = self::quotePerDelivery($planRow, $address, $slotSlug);
        if (!$quote['ok']) {
            return $quote;
        }
        $perDelivery = (float) ($quote['per_delivery_customer_inr'] ?? 0);
        $deliveryTotal = round($perDelivery * $deliveryCount, 2);

        $netAllowance = $grossAllowance;
        if (($policy['mode'] ?? '') === self::MODE_DEDUCT) {
            $netAllowance = round($grossAllowance - $perDelivery, 2);
            if ($netAllowance <= 0) {
                return ['ok' => false, 'message' => 'Delivery deduction leaves no product allowance.'];
            }
        }

        $payable = $planPrice;
        if (($policy['mode'] ?? '') === self::MODE_UPFRONT) {
            $payable = round($planPrice + $deliveryTotal, 2);
        }

        return [
            'ok' => true,
            'pricing' => [
                'plan_price_inr' => $planPrice,
                'delivery_count' => $deliveryCount,
                'delivery_policy_mode' => $policy['mode'],
                'delivery_charge_method' => $policy['charge_method'],
                'per_delivery_customer_inr' => $perDelivery,
                'delivery_charges_total_inr' => $deliveryTotal,
                'gross_daily_allowance_inr' => $grossAllowance,
                'net_daily_product_allowance_inr' => $netAllowance,
                'total_payable_inr' => $payable,
                'estimated_delivery_expense_per_delivery_inr' => (float) ($quote['per_delivery_expense_inr'] ?? 0),
                'customer_policy_label' => self::customerPolicyLabel($policy['mode'], $deliveryCount, $grossAllowance, $perDelivery, $netAllowance),
            ],
        ];
    }

    public static function customerPolicyLabel(
        string $mode,
        int $deliveryCount,
        float $grossAllowance,
        float $perDelivery,
        float $netAllowance
    ): string {
        if ($mode === self::MODE_UPFRONT) {
            return 'Delivery charges for all ' . $deliveryCount . ' deliveries are included in today\'s payment.';
        }
        if ($mode === self::MODE_DEDUCT) {
            return '₹' . number_format($perDelivery, 2)
                . ' delivery charge is deducted from your ₹' . number_format($grossAllowance, 2)
                . ' daily allowance. Your available vegetable allowance is ₹' . number_format($netAllowance, 2) . '.';
        }

        return 'All ' . $deliveryCount . ' deliveries are included in your subscription price.';
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public static function netProductAllowance(array $snapshot): float
    {
        $checkout = is_array($snapshot['checkout_pricing'] ?? null) ? $snapshot['checkout_pricing'] : [];
        if (isset($checkout['net_daily_product_allowance_inr'])) {
            return round((float) $checkout['net_daily_product_allowance_inr'], 2);
        }

        return round((float) ($snapshot['basket_rules_json']['daily_allowance_inr'] ?? 0), 2);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public static function grossDailyAllowance(array $snapshot): float
    {
        $checkout = is_array($snapshot['checkout_pricing'] ?? null) ? $snapshot['checkout_pricing'] : [];

        return round((float) ($checkout['gross_daily_allowance_inr'] ?? $snapshot['basket_rules_json']['daily_allowance_inr'] ?? 0), 2);
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $addressRow
     * @param array<string, mixed> $checkoutPricing from buildCheckoutPricing
     * @return array<string, mixed>
     */
    public static function enrichSnapshotAtPurchase(
        array $snapshot,
        array $policy,
        array $addressRow,
        array $checkoutPricing,
        string $slotSlug
    ): array {
        $addrId = (int) ($addressRow['id'] ?? 0);
        $cust = null;
        if ($addrId > 0) {
            try {
                $stmt = Database::pdo()->prepare('SELECT name, mobile FROM customers WHERE id = ? LIMIT 1');
                $stmt->execute([(int) ($addressRow['customer_id'] ?? 0)]);
                $cust = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Throwable $e) {
                $cust = null;
            }
        }
        $addrSnap = DeliveryAddressSnapshot::fromAddressRow($addressRow, $cust);
        $snapshot['delivery_policy'] = $policy;
        $snapshot['checkout_pricing'] = $checkoutPricing;
        $snapshot['checkout_context'] = [
            'customer_address_id' => $addrId,
            'delivery_address_snapshot' => $addrSnap,
            'preferred_delivery_slot_slug' => $slotSlug !== '' ? $slotSlug : null,
            'preferred_delivery_slot' => self::slotSnapshot($slotSlug),
            'quoted_at' => (new DateTimeImmutable('now', new DateTimeZone(SubscriptionScheduleGenerator::TZ)))->format('c'),
        ];
        if (isset($checkoutPricing['net_daily_product_allowance_inr'])) {
            $snapshot['basket_rules_json']['daily_allowance_inr'] = (float) $checkoutPricing['gross_daily_allowance_inr'];
            $snapshot['basket_rules_json']['net_daily_product_allowance_inr'] = (float) $checkoutPricing['net_daily_product_allowance_inr'];
        }

        return $snapshot;
    }

    /** @return array<string, mixed>|null */
    private static function slotSnapshot(string $slotSlug): ?array
    {
        $row = SubscriptionSlotService::activeRow($slotSlug);
        if ($row === null) {
            return null;
        }

        return [
            'slug' => (string) $row['slug'],
            'slot_id' => (int) $row['id'],
            'name' => SubscriptionSlotService::displayName($row),
            'start_time' => (string) $row['start_time'],
            'end_time' => (string) $row['end_time'],
            'time_range' => DeliverySlotDisplay::formatWindowRange((string) $row['start_time'], (string) $row['end_time']),
        ];
    }

    /**
     * @param array<string, mixed> $subRow customer_subscriptions row
     * @return array<string, mixed>|null
     */
    public static function fulfilmentAddressForSubscription(array $subRow, ?PDO $pdo = null): ?array
    {
        $pdo = $pdo ?? Database::pdo();
        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($subRow);
        $ctx = is_array($snapshot['checkout_context'] ?? null) ? $snapshot['checkout_context'] : [];
        $addrId = (int) ($ctx['customer_address_id'] ?? 0);
        $customerId = (int) ($subRow['customer_id'] ?? 0);
        if ($addrId > 0 && $customerId > 0) {
            $addr = CustomerService::address($addrId, $customerId);
            if ($addr !== null) {
                return $addr;
            }
        }

        return SubscriptionFulfilmentService::legacyDefaultAddress($pdo, $customerId);
    }

    /**
     * @return array{ok: bool, message?: string, address?: array<string, mixed>}
     */
    public static function validateCustomerAddress(int $customerId, int $addressId): array
    {
        if ($customerId <= 0 || $addressId <= 0) {
            return ['ok' => false, 'message' => 'Select a complete delivery address before payment.'];
        }
        $addr = CustomerService::address($addressId, $customerId);
        if ($addr === null) {
            return ['ok' => false, 'message' => 'This address does not belong to your account.'];
        }
        $pin = preg_replace('/\D+/', '', (string) ($addr['pincode'] ?? '')) ?? '';
        if ($pin === '' || trim((string) ($addr['line1'] ?? '')) === '' || trim((string) ($addr['city'] ?? '')) === '') {
            return ['ok' => false, 'message' => 'Your delivery address is incomplete. Please update it before subscribing.'];
        }
        $quote = DeliveryQuoteService::quoteForCheckout($addr, [], 'auto');
        if (empty($quote['ok'])) {
            return ['ok' => false, 'message' => (string) ($quote['message'] ?? 'This address is not serviceable for delivery.')];
        }

        return ['ok' => true, 'address' => $addr];
    }
}