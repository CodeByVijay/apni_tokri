<?php

declare(strict_types=1);

/**
 * Compare-at (original) price rules for subscription plans — display and validation.
 */
final class SubscriptionPlanCompareAt
{
    /** Customer-visible compare-at only when strictly above selling price. */
    public static function displayCompareAt(float $price, mixed $compareAt): ?float
    {
        if ($compareAt === null || $compareAt === '') {
            return null;
        }
        $cmp = round((float) $compareAt, 2);
        $sell = round($price, 2);
        if ($cmp <= $sell) {
            return null;
        }

        return $cmp;
    }

    public static function savingsInr(float $price, ?float $displayCompareAt): ?float
    {
        if ($displayCompareAt === null) {
            return null;
        }
        $save = round($displayCompareAt - $price, 2);

        return $save > 0.009 ? $save : null;
    }

    public static function savingsPct(float $price, ?float $displayCompareAt): ?float
    {
        if ($displayCompareAt === null || $displayCompareAt <= 0) {
            return null;
        }
        $save = self::savingsInr($price, $displayCompareAt);
        if ($save === null) {
            return null;
        }

        return round(($save / $displayCompareAt) * 100, 2);
    }

    /** @return list<string> */
    public static function validateForSave(float $price, mixed $compareAt): array
    {
        $errors = [];
        if ($compareAt === null || $compareAt === '') {
            return $errors;
        }
        $cmp = round((float) $compareAt, 2);
        if ($cmp < 0) {
            $errors[] = 'Original price cannot be negative.';
        } elseif ($cmp > 0 && $cmp <= round($price, 2)) {
            $errors[] = 'Original price must be higher than the subscription price, or left blank.';
        }

        return $errors;
    }
}