<?php

declare(strict_types=1);

/**
 * Subscription cancellation refund estimate (immutable purchase snapshot only).
 */
final class SubscriptionTerminationRefundCalculator
{
    /**
     * @param array<string, mixed> $subscriptionRow customer_subscriptions row
     * @param array<string, mixed> $snapshot decoded plan_snapshot_json
     * @param int $completedDeliveries successful deliveries (not refundable via unused formula)
     * @param float $priorRefundsInr already refunded on subscription payment
     */
    public static function estimate(
        array $subscriptionRow,
        array $snapshot,
        int $completedDeliveries,
        float $priorRefundsInr = 0.0
    ): array {
        $purchased = max(1, SubscriptionCreditScheduleService::purchasedCredits($subscriptionRow));
        $completed = max(0, min($completedDeliveries, $purchased));
        $unused = max(0, $purchased - $completed);

        $checkout = is_array($snapshot['checkout_pricing'] ?? null) ? $snapshot['checkout_pricing'] : [];
        $planComponent = round((float) ($subscriptionRow['price_paid'] ?? $snapshot['price'] ?? 0), 2);
        $totalCaptured = round((float) ($checkout['customer_payment_inr'] ?? $planComponent), 2);
        if ($totalCaptured <= 0) {
            $totalCaptured = $planComponent;
        }

        $deliveryFeesCollected = round((float) ($checkout['delivery_charges_total_inr'] ?? 0), 2);
        $subscriptionComponent = round($totalCaptured - $deliveryFeesCollected, 2);
        if ($subscriptionComponent < 0) {
            $subscriptionComponent = $planComponent;
        }

        $rawEstimate = round(($totalCaptured / $purchased) * $unused, 2);
        $remainingRefundable = round(max(0.0, $totalCaptured - $priorRefundsInr), 2);
        $estimate = min($rawEstimate, $remainingRefundable);
        $estimate = max(0.0, round($estimate, 2));

        $beforeFirstDelivery = $completed === 0;
        $fullRefundEligible = $beforeFirstDelivery && $unused === $purchased;

        return [
            'purchased_deliveries' => $purchased,
            'completed_deliveries' => $completed,
            'unused_refundable_deliveries' => $unused,
            'original_total_captured_inr' => $totalCaptured,
            'subscription_component_inr' => $subscriptionComponent,
            'prepaid_delivery_component_inr' => $deliveryFeesCollected,
            'estimated_refund_inr' => $estimate,
            'prior_refunds_inr' => round($priorRefundsInr, 2),
            'remaining_refundable_cap_inr' => $remainingRefundable,
            'full_refund_before_first_delivery' => $fullRefundEligible,
            'formula' => $purchased > 0
                ? sprintf('%s × %d ÷ %d', catalogue_format_price($totalCaptured), $unused, $purchased)
                : '',
        ];
    }

    public static function priorRefundsOnSubscriptionPayment(int $subscriptionPaymentId): float
    {
        if ($subscriptionPaymentId <= 0 || !Install::isSchemaReady()) {
            return 0.0;
        }
        $st = Database::pdo()->prepare(
            "SELECT COALESCE(SUM(amount_inr), 0) FROM payment_refunds
             WHERE subscription_payment_id = ? AND gateway_status NOT IN ('failed', 'FAILED', 'cancelled')"
        );
        $st->execute([$subscriptionPaymentId]);

        return round((float) $st->fetchColumn(), 2);
    }
}