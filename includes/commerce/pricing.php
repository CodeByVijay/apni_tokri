<?php

declare(strict_types=1);

final class PricingService
{
    /**
     * @param list<array<string, mixed>> $lines qty, unit_price, regular_price, on_sale, grants_free_delivery?, product_id?, category_id?, variant_id?
     * @param int|null $forCustomerId When set (e.g. admin-assisted orders), promotions/coupons use this customer instead of the session.
     * @return array<string, float|int|string|null|bool>
     */
    public static function totalsFromLines(
        array $lines,
        ?string $couponCode,
        ?string $deliveryPin = null,
        ?int $forCustomerId = null
    ): array
    {
        $subtotal = 0.0;
        $savings = 0.0;
        foreach ($lines as $line) {
            $qty = (int) ($line['qty'] ?? 0);
            $unit = (float) ($line['unit_price'] ?? 0);
            $regular = (float) ($line['regular_price'] ?? $unit);
            $subtotal += $unit * $qty;
            if (!empty($line['on_sale']) && $regular > $unit) {
                $savings += ($regular - $unit) * $qty;
            }
        }

        $customerId = $forCustomerId ?? CustomerAuth::id();
        $offer = PromotionService::bestAutomaticOffer($lines, $customerId);
        $offerDiscount = (float) ($offer['discount'] ?? 0);
        $offerStacks = !empty($offer['stack_with_coupons']);

        $couponResult = CouponService::validate(
            $couponCode,
            $subtotal,
            $customerId,
            $lines,
            $offerDiscount,
            $offerStacks
        );
        $discount = $couponResult['ok'] ? (float) ($couponResult['discount'] ?? 0) : 0.0;
        $appliedCode = $couponResult['ok'] ? ($couponResult['code'] ?? null) : null;

        $afterDiscount = max(0, $subtotal - $offerDiscount - $discount);
        $pin = $deliveryPin ?? DeliveryContext::sessionPin() ?? '';
        $delivery = DeliveryService::computeDeliveryFee($lines, $afterDiscount, $pin !== '' ? $pin : '000000');

        $deliveryFee = (float) $delivery['fee'];
        $threshold = (float) $delivery['threshold'];
        $eligible = (bool) $delivery['free_delivery_eligible'];
        $toFree = $eligible && $deliveryFee > 0
            ? max(0, $threshold - (float) $delivery['eligible_subtotal'])
            : 0.0;

        $total = $afterDiscount + $deliveryFee;

        $totals = [
            'subtotal' => round($subtotal, 2),
            'product_savings' => round($savings, 2),
            'offer_discount' => round($offerDiscount, 2),
            'offer_label' => $offer['label'] ?? null,
            'offer_id' => $offer['offer_id'] ?? null,
            'offer_stack_with_coupons' => $offerStacks,
            'offer_countdown_end_unix' => OfferStorefront::endsAtToUnix($offer['ends_at'] ?? null),
            'coupon_code' => $appliedCode,
            'coupon_discount' => round($discount, 2),
            'coupon_error' => !$couponResult['ok'] && $couponCode ? ($couponResult['message'] ?? '') : null,
            'delivery_fee' => round($deliveryFee, 2),
            'free_delivery_threshold' => $threshold,
            'amount_to_free_delivery' => round($toFree, 2),
            'free_delivery_eligible' => $eligible,
            'total_savings' => round($savings + $offerDiscount + $discount, 2),
            'delivery_eligible_subtotal' => round((float) ($delivery['eligible_subtotal'] ?? 0), 2),
            // Read-only preview used by the progress bar before an address is chosen.
            'delivery_preview_threshold' => round(DeliveryService::freeDeliveryThreshold(), 2),
            'delivery_preview_eligible_subtotal' => round(self::eligibleLinesSubtotal($lines), 2),
            'delivery_serviceable' => (bool) ($delivery['serviceable'] ?? false),
            'delivery_zone' => $delivery['zone']['name'] ?? null,
            'total' => round($total, 2),
        ];

        return MarketingSettings::withZoneMinimumOrder(
            $totals,
            is_array($delivery['zone'] ?? null) ? $delivery['zone'] : null
        );
    }

    /**
     * Align cart/checkout preview totals with DeliveryQuoteService when address (and slot) are known.
     *
     * @param array<string, mixed> $totals base totals from totalsFromLines
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed>|null $address customer_addresses row or null
     */
    public static function applyDeliveryQuotePreview(
        array $totals,
        array $lines,
        ?array $address = null,
        ?string $deliverySlotSlug = null,
        ?string $deliverySlotDate = null
    ): array {
        $mode = DeliveryZoneResolver::zoneResolutionMode();
        $totals['delivery_quote_accurate'] = true;
        $totals['delivery_quote_message'] = null;

        if ($lines === []) {
            return $totals;
        }

        if ($mode === 'pincode_legacy') {
            if ($address !== null) {
                $quote = DeliveryQuoteService::quoteForCheckout(
                    $address,
                    $lines,
                    $deliverySlotSlug ?? 'auto',
                    $totals,
                    null,
                    null,
                    $deliverySlotDate
                );
                if (!empty($quote['ok'])) {
                    return self::mergeQuoteIntoTotals($totals, $quote);
                }
                $totals['delivery_quote_accurate'] = false;
                $totals['delivery_quote_failure_code'] = $quote['failure_code'] ?? null;
                $totals['delivery_quote_message'] = DeliveryCustomerMessages::quoteFailureMessage(
                    isset($quote['failure_code']) ? (string) $quote['failure_code'] : null,
                    (string) ($quote['message'] ?? 'Delivery unavailable for this address.'),
                    'cart'
                );
                $totals['delivery_serviceable'] = false;
                $totals['delivery_fee'] = 0.0;
                $totals['total'] = round((float) ($totals['subtotal'] ?? 0)
                    - (float) ($totals['offer_discount'] ?? 0)
                    - (float) ($totals['coupon_discount'] ?? 0), 2);

                return MarketingSettings::withZoneMinimumOrder($totals, null);
            }

            $totals['delivery_quote_accurate'] = false;
            $totals['delivery_quote_message'] = CartDeliveryBanner::MSG_SELECT_ADDRESS;
            $totals['delivery_fee'] = 0.0;
            $after = max(0, (float) ($totals['subtotal'] ?? 0) - (float) ($totals['offer_discount'] ?? 0)
                - (float) ($totals['coupon_discount'] ?? 0));
            $totals['total'] = round($after, 2);
            $totals['amount_to_free_delivery'] = 0.0;
            $totals['delivery_serviceable'] = false;

            return MarketingSettings::withZoneMinimumOrder($totals, null);
        }

        if ($address === null) {
            $totals['delivery_quote_accurate'] = false;
            $totals['delivery_quote_message'] = CartDeliveryBanner::MSG_SELECT_ADDRESS;
            $totals['delivery_fee'] = 0.0;
            $after = max(0, (float) ($totals['subtotal'] ?? 0) - (float) ($totals['offer_discount'] ?? 0)
                - (float) ($totals['coupon_discount'] ?? 0));
            $totals['total'] = round($after, 2);
            $totals['delivery_serviceable'] = false;

            return MarketingSettings::withZoneMinimumOrder($totals, null);
        }

        $store = DeliveryConfig::store();
        $requireCoords = !empty($store['require_coordinates_for_checkout']);
        $hasCoords = isset($address['latitude'], $address['longitude'])
            && $address['latitude'] !== null && $address['longitude'] !== null
            && $address['latitude'] !== '' && $address['longitude'] !== '';

        if (($requireCoords || DeliveryZoneResolver::zoneResolutionMode() !== 'pincode_legacy') && !$hasCoords) {
            $totals['delivery_quote_accurate'] = false;
            $totals['delivery_quote_message'] = CartDeliveryBanner::MSG_UPDATE_ADDRESS;
            $totals['delivery_fee'] = 0.0;
            $after = max(0, (float) ($totals['subtotal'] ?? 0) - (float) ($totals['offer_discount'] ?? 0)
                - (float) ($totals['coupon_discount'] ?? 0));
            $totals['total'] = round($after, 2);
            $totals['delivery_serviceable'] = false;

            return MarketingSettings::withZoneMinimumOrder($totals, null);
        }

        // A delivery slot is not required to quote the fee: 'auto' = "no slot chosen yet"
        // and quoteForCheckout returns fee/zone without slot fields. Slot existence and
        // capacity are still validated separately at checkout/order placement.
        $quote = DeliveryQuoteService::quoteForCheckout(
            $address,
            $lines,
            $deliverySlotSlug ?? 'auto',
            $totals,
            null,
            null,
            $deliverySlotDate
        );
        if (empty($quote['ok'])) {
            $totals['delivery_quote_accurate'] = false;
            $totals['delivery_quote_failure_code'] = $quote['failure_code'] ?? null;
            $totals['delivery_quote_message'] = DeliveryCustomerMessages::quoteFailureMessage(
                isset($quote['failure_code']) ? (string) $quote['failure_code'] : null,
                (string) ($quote['message'] ?? 'Delivery unavailable.'),
                'cart'
            );
            $totals['delivery_serviceable'] = false;
            $totals['delivery_fee'] = 0.0;
            $after = max(0, (float) ($totals['subtotal'] ?? 0) - (float) ($totals['offer_discount'] ?? 0)
                - (float) ($totals['coupon_discount'] ?? 0));
            $totals['total'] = round($after, 2);

            return MarketingSettings::withZoneMinimumOrder($totals, null);
        }

        return self::mergeQuoteIntoTotals($totals, $quote);
    }

    /**
     * Same eligible-lines rule as DeliveryService::computeDeliveryFee (lines that grant free delivery are excluded).
     *
     * @param list<array<string, mixed>> $lines
     */
    private static function eligibleLinesSubtotal(array $lines): float
    {
        $sum = 0.0;
        foreach ($lines as $line) {
            if (empty($line['grants_free_delivery'])) {
                $sum += (float) ($line['unit_price'] ?? 0) * (int) ($line['qty'] ?? 0);
            }
        }

        return $sum;
    }

    /** @param array<string, mixed> $totals @param array<string, mixed> $quote */
    private static function mergeQuoteIntoTotals(array $totals, array $quote): array
    {
        $totals['delivery_eligible_subtotal'] = round((float) ($quote['eligible_subtotal'] ?? 0), 2);
        // The address-based quote is the source of truth. The base totals are computed from the
        // session pincode, which is not matched when the zone is resolved by coordinates
        // (production), leaving this flag false and hiding the free-delivery progress.
        if (array_key_exists('free_delivery_eligible', $quote)) {
            $totals['free_delivery_eligible'] = (bool) $quote['free_delivery_eligible'];
        }
        $totals['delivery_fee'] = round((float) ($quote['delivery_fee'] ?? 0), 2);
        $totals['total'] = round((float) ($quote['grand_total'] ?? 0), 2);
        $totals['delivery_serviceable'] = true;
        $totals['website_zone_id'] = $quote['zone_id'] ?? null;
        if (isset($quote['distance_km'])) {
            foreach (['min', 'max'] as $bound) {
                $value = $quote['zone'][$bound . '_distance_km'] ?? null;
                $totals['website_band_' . $bound . '_m'] = is_numeric($value) ? (float) $value * 1000 : null;
            }
        }
        $totals['delivery_zone'] = $quote['zone_name'] ?? ($totals['delivery_zone'] ?? null);
        $totals['free_delivery_threshold'] = (float) ($quote['free_delivery_threshold'] ?? $totals['free_delivery_threshold'] ?? 0);
        $totals['amount_to_free_delivery'] = max(
            0,
            (float) ($quote['free_delivery_threshold'] ?? 0) - (float) ($quote['eligible_subtotal'] ?? 0)
        );
        $totals['delivery_quote_accurate'] = true;

        return MarketingSettings::withZoneMinimumOrder(
            $totals,
            is_array($quote['zone'] ?? null) ? $quote['zone'] : null
        );
    }
}
