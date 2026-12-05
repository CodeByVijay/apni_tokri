<?php

declare(strict_types=1);

/**
 * Unused daily allowance: purchased terms and runtime enforcement (no monetary rollover).
 */
final class SubscriptionAllowancePolicy
{
    public const POLICY_EXPIRE = 'expire';
    public const POLICY_CARRY_FORWARD_LABEL = 'carry_forward';

    /** Whether snapshot advertises carry-forward wording (may not have been implemented historically). */
    public static function advertisesCarryForward(array $snapshot): bool
    {
        $basket = is_array($snapshot['basket_rules_json'] ?? null) ? $snapshot['basket_rules_json'] : [];
        $policy = (string) ($basket['unused_allowance_policy'] ?? self::POLICY_EXPIRE);

        return $policy === self::POLICY_CARRY_FORWARD_LABEL;
    }

    /**
     * Runtime: unused rupees never roll to the next delivery day.
     *
     * @param list<array<string, mixed>> $items basket items for one day
     */
    public static function allowanceSummary(array $snapshot, array $items): array
    {
        $allowance = SubscriptionBasketService::dailyAllowance($snapshot);
        $selected = SubscriptionBasketService::sumLines($items);
        $used = min($selected, $allowance);
        $remaining = max(0.0, round($allowance - $used, 2));
        $additional = max(0.0, round($selected - $allowance, 2));

        return [
            'daily_allowance_inr' => $allowance,
            'selected_products_inr' => round($selected, 2),
            'covered_by_subscription_inr' => round($used, 2),
            'remaining_allowance_inr' => $remaining,
            'additional_payment_inr' => $additional,
            'unused_expires' => true,
            'carry_forward_advertised' => self::advertisesCarryForward($snapshot),
        ];
    }

    /**
     * Split lines into subscription-covered vs additional (greedy by sort order).
     *
     * @param list<array<string, mixed>> $lines normalized lines with line_total_inr
     * @return array{covered: list<array<string, mixed>>, additional: list<array<string, mixed>>, additional_inr: float}
     */
    public static function splitLinesByAllowance(float $allowance, array $lines): array
    {
        $budget = max(0.0, $allowance);
        $covered = [];
        $additional = [];
        foreach ($lines as $line) {
            $lineTotal = round((float) ($line['line_total_inr'] ?? 0), 2);
            if ($lineTotal <= 0) {
                continue;
            }
            if ($budget >= $lineTotal - 0.009) {
                $line['funding_source'] = 'subscription';
                $covered[] = $line;
                $budget = round($budget - $lineTotal, 2);
                continue;
            }
            if ($budget > 0.009) {
                $ratio = $budget / $lineTotal;
                $covPart = $line;
                $covPart['line_total_inr'] = round($lineTotal * $ratio, 2);
                $covPart['qty'] = round((float) ($line['qty'] ?? 0) * $ratio, 3);
                $covPart['funding_source'] = 'subscription';
                $covered[] = $covPart;
                $addPart = $line;
                $addPart['line_total_inr'] = round($lineTotal - (float) $covPart['line_total_inr'], 2);
                $addPart['qty'] = round((float) ($line['qty'] ?? 0) - (float) $covPart['qty'], 3);
                $addPart['funding_source'] = 'additional_pending';
                $additional[] = $addPart;
                $budget = 0.0;
                continue;
            }
            $line['funding_source'] = 'additional_pending';
            $additional[] = $line;
        }
        $additionalInr = 0.0;
        foreach ($additional as $a) {
            $additionalInr += (float) ($a['line_total_inr'] ?? 0);
        }

        return [
            'covered' => $covered,
            'additional' => $additional,
            'additional_inr' => round($additionalInr, 2),
        ];
    }

    /** New plans must not promise monetary rollover. */
    public static function allowedUnusedPoliciesForNewPlan(): array
    {
        return [self::POLICY_EXPIRE => 'Expires each delivery day'];
    }
}