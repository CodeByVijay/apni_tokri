<?php

declare(strict_types=1);

/**
 * Minimum-order progress + copy for cart / checkout (order-placement requirement).
 * All amounts come from MarketingSettings keys already on server totals.
 */
final class CartMinOrderBanner
{
    private const ALMOST_RATIO = 0.25;

    /**
     * Minimum UI only when an accurate, serviceable delivery quote defines the applicable minimum.
     */
    public static function hasConfirmedApplicableMinimum(array $totals): bool
    {
        if (empty($totals['min_order_enabled'])) {
            return false;
        }
        if (empty($totals['delivery_quote_accurate'])) {
            return false;
        }
        if (($totals['delivery_serviceable'] ?? false) === false) {
            return false;
        }

        return trim((string) ($totals['delivery_quote_message'] ?? '')) === '';
    }

    public static function shouldShow(array $totals): bool
    {
        return self::hasConfirmedApplicableMinimum($totals);
    }

    /**
     * Yellow order-summary duplicate — only after hasConfirmedApplicableMinimum();
     * cart/checkout use the main-column progress bar instead.
     */
    public static function showLegacyOrderSummaryWarning(array $totals): bool
    {
        if (!self::hasConfirmedApplicableMinimum($totals) || !empty($totals['min_order_met'])) {
            return false;
        }

        return false;
    }

    /** Payment-step yellow duplicate — same gating as order summary. */
    public static function showLegacyCheckoutPayBlocked(array $totals): bool
    {
        return self::showLegacyOrderSummaryWarning($totals);
    }

    /** Block cart checkout CTAs for a confirmed minimum shortfall only. */
    public static function checkoutBlockedByMinimum(array $totals): bool
    {
        if (empty($totals['min_order_enabled']) || !empty($totals['min_order_met'])) {
            return false;
        }

        return self::hasConfirmedApplicableMinimum($totals);
    }

    /**
     * @param array<string, mixed> $totals
     * @return array<string, mixed>
     */
    public static function fromTotals(array $totals): array
    {
        if (!self::shouldShow($totals)) {
            return ['visible' => false];
        }

        $min = (float) ($totals['min_order_amount_inr'] ?? 0);
        $merch = (float) ($totals['min_order_merchandise_inr'] ?? 0);
        $shortfall = (float) ($totals['min_order_shortfall'] ?? 0);
        $met = !empty($totals['min_order_met']);
        $source = (string) ($totals['min_order_source'] ?? 'none');

        if ($met) {
            return [
                'visible' => true,
                'message' => 'Minimum order completed.',
                'caption' => (string) ($totals['min_order_message'] ?? ''),
                'tone' => 'success',
                'state' => 'min_met',
                'show_progress' => true,
                'progress' => 100,
                'threshold' => $min,
                'current' => $merch,
                'remaining' => 0.0,
                'note' => 'Delivery charge does not count towards the minimum order.',
            ];
        }

        $message = $shortfall > 0
            ? 'Add ' . catalogue_format_price($shortfall) . ' more to place your order.'
            : (string) ($totals['min_order_message'] ?? 'Add more products to meet the minimum order.');

        if ($source === 'zone' && $shortfall > 0 && $shortfall <= $min * self::ALMOST_RATIO) {
            $message = 'You\'re almost there! Add ' . catalogue_format_price($shortfall) . ' more to place your order.';
        }

        $percent = $min > 0 ? (int) max(0, min(100, round($merch / $min * 100))) : 0;

        return [
            'visible' => true,
            'message' => $message,
            'caption' => $source === 'zone' ? (string) ($totals['min_order_message'] ?? '') : '',
            'tone' => 'progress',
            'state' => $shortfall > 0 && $shortfall <= $min * self::ALMOST_RATIO ? 'almost' : 'progress',
            'show_progress' => $min > 0,
            'progress' => $percent,
            'threshold' => $min,
            'current' => $merch,
            'remaining' => $shortfall,
            'note' => 'Delivery charge does not count towards the minimum order.',
        ];
    }
}