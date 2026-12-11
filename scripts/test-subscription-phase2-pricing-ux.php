<?php

declare(strict_types=1);

/**
 * Phase 2 pricing UX: compare-at validation, recommendation margin proof, delivery expense precedence.
 *
 * php scripts/run-in-disposable-db.php scripts/test-subscription-phase2-pricing-ux.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$passed = 0;
$failed = 0;
$fail = static function (string $msg) use (&$failed): void {
    fwrite(STDERR, "FAIL: {$msg}\n");
    ++$failed;
};
$ok = static function (bool $cond, string $msg) use (&$passed, $fail): void {
    if ($cond) {
        fwrite(STDOUT, "OK {$msg}\n");
        ++$passed;
    } else {
        $fail($msg);
    }
};

$errs = SubscriptionPlanCompareAt::validateForSave(999.0, 998.0);
$ok($errs !== [], 'compare-at rejects original equal/below selling price');
$ok(SubscriptionPlanCompareAt::validateForSave(999.0, 1200.0) === [], 'compare-at allows valid original');
$ok(SubscriptionPlanCompareAt::displayCompareAt(999.0, 998.0) === null, 'storefront hides invalid legacy compare-at');
$display = SubscriptionPlanCompareAt::displayCompareAt(999.0, 1120.0);
$ok($display === 1120.0, 'storefront shows valid compare-at');
$ok(SubscriptionPlanCompareAt::savingsInr(999.0, $display) === 121.0, 'savings inr');

$invalidNorm = SubscriptionPlanValidator::normalizeInput([
    'name' => 'ZT invalid compare',
    'calendar_duration_days' => 7,
    'delivery_count' => 7,
    'frequency_type' => 'daily',
    'price' => 1000,
    'compare_at_price' => 900,
    'daily_allowance_inr' => 200,
    'max_line_items' => 10,
]);
$invalidVal = SubscriptionPlanValidator::validate($invalidNorm);
$ok(empty($invalidVal['ok']), 'server validate rejects invalid compare-at on save');

/** @return float|null Mirrors SubscriptionSmartPricingService::recommendedMaxNetDailyAllowance */
$recommendedMaxNet = static function (
    float $customerPayment,
    int $deliveries,
    float $packagingPerDelivery,
    float $deliveryExpensePer,
    float $wastagePct,
    float $gatewayPct,
    float $targetMarginPct,
    float $manualRatio
): ?float {
    if ($customerPayment <= 0 || $deliveries <= 0 || $manualRatio <= 0) {
        return null;
    }
    $ratioFrac = $manualRatio / 100;
    $fixedTotal = ($packagingPerDelivery + $deliveryExpensePer) * $deliveries;
    $targetProfit = $customerPayment * ($targetMarginPct / 100);
    $allowedProductCost = $customerPayment - $targetProfit - ($customerPayment * $gatewayPct / 100) - $fixedTotal;
    if ($allowedProductCost <= 0) {
        return null;
    }
    $wasteMult = 1.0 + max(0.0, $wastagePct) / 100;
    $maxNet = $allowedProductCost / ($deliveries * $ratioFrac * $wasteMult);

    return $maxNet > 0 ? round(floor($maxNet * 100) / 100, 2) : null;
};

/** Margin after applying net daily allowance (manual ratio costing). */
$marginAfterNet = static function (
    float $customerPayment,
    int $deliveries,
    float $netDaily,
    float $packagingPerDelivery,
    float $deliveryExpensePer,
    float $wastagePct,
    float $gatewayPct,
    float $manualRatio
): ?float {
    if ($customerPayment <= 0 || $netDaily <= 0) {
        return null;
    }
    $productCostTotal = round($netDaily * ($manualRatio / 100) * $deliveries, 2);
    $packagingTotal = round($packagingPerDelivery * $deliveries, 2);
    $deliveryExpenseTotal = round($deliveryExpensePer * $deliveries, 2);
    $wastageTotal = round($productCostTotal * max(0.0, $wastagePct) / 100, 2);
    $gatewayCharges = round($customerPayment * max(0.0, $gatewayPct) / 100, 2);
    $totalExpenses = round($productCostTotal + $packagingTotal + $deliveryExpenseTotal + $wastageTotal + $gatewayCharges, 2);
    $profit = round($customerPayment - $totalExpenses, 2);

    return round(($profit / $customerPayment) * 100, 4);
};

$customerPayment = 2000.0;
$deliveries = 7;
$target = 20.0;
$gateway = 2.0;
$pack = 10.0;
$delExp = 25.0;
$wastage = 0.0;
$ratio = 50.0;
$recNet = $recommendedMaxNet($customerPayment, $deliveries, $pack, $delExp, $wastage, $gateway, $target, $ratio);
$ok($recNet !== null && $recNet > 0, 'recommended allowance formula yields positive net');
$margin = $marginAfterNet($customerPayment, $deliveries, (float) $recNet, $pack, $delExp, $wastage, $gateway, $ratio);
$ok($margin !== null && abs($margin - $target) <= 0.25, 'applied allowance reaches target margin (' . round((float) $margin, 2) . '%)');

$policy = SubscriptionDeliveryPolicyService::normalizeFromInput([
    'delivery_policy_mode' => SubscriptionDeliveryPolicyService::MODE_INCLUDED,
    'delivery_expense_per_delivery_inr' => 40,
]);
$smart = SubscriptionSmartPricingService::normalizeSmartPricingInput([
    'smart_delivery_expense_inr' => 15,
    'smart_target_margin_pct' => 20,
]);
$overridePer = (float) ($smart['delivery_expense_per_delivery_inr'] ?? 0);
$expensePer = $overridePer > 0 ? $overridePer : (float) ($policy['estimated_delivery_expense_inr'] ?? 0);
$ok(abs($expensePer - 15.0) < 0.01, 'override wins when smart delivery expense set');
$smartEmpty = SubscriptionSmartPricingService::normalizeSmartPricingInput(['smart_delivery_expense_inr' => '']);
$fallbackPer = (float) ($smartEmpty['delivery_expense_per_delivery_inr'] ?? 0) <= 0
    ? (float) ($policy['estimated_delivery_expense_inr'] ?? 0)
    : (float) $smartEmpty['delivery_expense_per_delivery_inr'];
$ok(abs($fallbackPer - 40.0) < 0.01, 'policy delivery cost used when override empty');

fwrite(STDOUT, "\n{$passed} passed, {$failed} failed\n");
exit($failed > 0 ? 1 : 0);