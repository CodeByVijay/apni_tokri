<?php

declare(strict_types=1);

/**
 * Phase 2 — delivery policies, address checkout, smart pricing math, H3/H5/H6 fixes.
 *
 * php scripts/run-in-disposable-db.php scripts/test-subscription-phase2.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$passed = 0;
$failed = 0;
$fail = static function (string $label, string $detail = '') use (&$failed): void {
    echo 'FAIL ' . $label . ($detail !== '' ? ': ' . $detail : '') . PHP_EOL;
    ++$failed;
};
$ok = static function (bool $pass, string $label) use (&$passed, &$failed): void {
    echo ($pass ? 'OK  ' : 'FAIL') . ' ' . $label . PHP_EOL;
    if ($pass) {
        ++$passed;
    } else {
        ++$failed;
    }
};

$pdo = Database::pdo();
$token = strtoupper(bin2hex(random_bytes(3)));

function p2UpsertPlan(PDO $pdo, string $suffix, string $mode, float $allowance = 200.0): int
{
    $name = 'P2 ' . $suffix . ' ' . $suffix;
    $payment = [
        'prepaid_percent' => 100,
        'delivery_policy' => [
            'mode' => $mode,
            'charge_method' => SubscriptionDeliveryPolicyService::CHARGE_FIXED,
            'fixed_charge_inr' => 30.0,
            'estimated_delivery_expense_inr' => 30.0,
        ],
        'smart_pricing' => [
            'target_margin_pct' => 20.0,
            'gateway_fee_pct' => 2.0,
            'packaging_per_delivery_inr' => 10.0,
            'manual_product_cost_ratio_pct' => 50.0,
        ],
    ];
    $pdo->prepare(
        'INSERT INTO subscription_plans (name, calendar_duration_days, delivery_count, duration_model, frequency_type,
         frequency_config, basket_rules_json, price, payment_rules_json, skip_pause_policy_json, slot_policy_json,
         selection_cutoff_hours, is_active, sort_order)
         VALUES (?, 7, 7, ?, ?, ?, ?, 999, ?, ?, ?, 18, 1, 0)'
    )->execute([
        $name,
        'hybrid',
        'daily',
        json_encode(['interval_days' => 1], JSON_UNESCAPED_UNICODE),
        json_encode(['daily_allowance_inr' => $allowance, 'max_line_items' => 10, 'unused_allowance_policy' => 'expire', 'never_silent_charge' => true], JSON_UNESCAPED_UNICODE),
        json_encode($payment, JSON_UNESCAPED_UNICODE),
        json_encode(['max_skips' => 0, 'skip_cutoff_hours' => 18, 'pause_allowed' => 0], JSON_UNESCAPED_UNICODE),
        json_encode(['use_delivery_slots' => 0], JSON_UNESCAPED_UNICODE),
    ]);

    return (int) $pdo->lastInsertId();
}

function p2Address(PDO $pdo, int $customerId): int
{
    $pdo->prepare(
        'INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default)
         VALUES (?, ?, ?, ?, ?, ?, 1)'
    )->execute([$customerId, 'Home', 'Fixture line', 'Pune', 'MH', '411001']);
    return (int) $pdo->lastInsertId();
}

try {
    $pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
        '98111' . substr($token, 0, 5),
        'P2 Fixture',
        'p2-' . strtolower($token) . '@example.invalid',
    ]);
    $customerId = (int) $pdo->lastInsertId();
    $addressId = p2Address($pdo, $customerId);

    foreach (
        [
            [SubscriptionDeliveryPolicyService::MODE_INCLUDED, 999.0, 200.0],
            [SubscriptionDeliveryPolicyService::MODE_UPFRONT, 1209.0, 200.0],
            [SubscriptionDeliveryPolicyService::MODE_DEDUCT, 999.0, 170.0],
        ] as [$mode, $expectPayable, $expectAllowance]
    ) {
        $planId = p2UpsertPlan($pdo, $mode . $token, $mode);
        $plan = SubscriptionPlanRepository::find($planId);
        $addr = CustomerService::address($addressId, $customerId);
        $build = SubscriptionDeliveryPolicyService::buildCheckoutPricing($plan, (array) $addr);
        if (empty($build['ok'])) {
            $fail('pricing ' . $mode, (string) ($build['message'] ?? ''));
            continue;
        }
        $p = (array) $build['pricing'];
        $ok(abs((float) $p['total_payable_inr'] - $expectPayable) < 0.02, $mode . ' payable ₹' . $expectPayable);
        $ok(abs((float) $p['net_daily_product_allowance_inr'] - $expectAllowance) < 0.02, $mode . ' net allowance ₹' . $expectAllowance);
    }

    $deductBad = p2UpsertPlan($pdo, 'bad' . $token, SubscriptionDeliveryPolicyService::MODE_DEDUCT, 25.0);
    $planBad = SubscriptionPlanRepository::find($deductBad);
    $badBuild = SubscriptionDeliveryPolicyService::buildCheckoutPricing($planBad, (array) CustomerService::address($addressId, $customerId));
    $ok(empty($badBuild['ok']), 'invalid allowance deduction rejected at checkout quote');

    $normalized = SubscriptionPlanValidator::normalizeInput([
        'name' => 'Smart sample',
        'calendar_duration_days' => 7,
        'delivery_count' => 7,
        'price' => 1099,
        'daily_allowance_inr' => 160,
        'delivery_policy_mode' => SubscriptionDeliveryPolicyService::MODE_INCLUDED,
        'delivery_fixed_charge_inr' => 30,
        'delivery_expense_per_delivery_inr' => 30,
        'smart_target_margin_pct' => 20,
        'smart_gateway_fee_pct' => 2,
        'smart_packaging_per_delivery_inr' => 10,
        'smart_manual_cost_ratio_pct' => 50,
    ]);
    $summary = SubscriptionSmartPricingService::summarizePlan($normalized);
    $profit = (float) ($summary['totals']['estimated_profit_inr'] ?? 0);
    $margin = (float) ($summary['totals']['estimated_margin_pct'] ?? 0);
    $tot = (array) ($summary['totals'] ?? []);
    $ok(abs((float) ($tot['total_estimated_product_cost_inr'] ?? 0) - 560.0) < 0.02, 'product cost ₹560');
    $ok(abs((float) ($tot['total_packaging_inr'] ?? 0) - 70.0) < 0.02, 'packaging ₹70');
    $ok(abs((float) ($tot['total_delivery_expense_inr'] ?? 0) - 210.0) < 0.02, 'delivery expense ₹210');
    $ok(abs((float) ($tot['gateway_charges_inr'] ?? 0) - 21.98) < 0.05, 'gateway ₹21.98');
    $ok(abs((float) ($tot['total_estimated_expenses_inr'] ?? 0) - 861.98) < 0.1, 'total expense ₹861.98');
    $ok(abs((float) ($tot['estimated_profit_inr'] ?? 0) - 237.02) < 0.1, 'profit ₹237.02');
    $ok(abs((float) ($tot['estimated_margin_pct'] ?? 0) - 21.57) < 0.2, 'margin ~21.57%');
    $ok((int) ($tot['recommended_plan_price_whole_inr'] ?? 0) === 1077, 'recommended whole plan price ₹1077 at 20% margin');

    $normalized200 = SubscriptionPlanValidator::normalizeInput([
        'name' => 'Smart sample 200',
        'calendar_duration_days' => 7,
        'delivery_count' => 7,
        'price' => 1099,
        'daily_allowance_inr' => 200,
        'delivery_policy_mode' => SubscriptionDeliveryPolicyService::MODE_INCLUDED,
        'delivery_fixed_charge_inr' => 30,
        'delivery_expense_per_delivery_inr' => 30,
        'smart_target_margin_pct' => 20,
        'smart_gateway_fee_pct' => 2,
        'smart_packaging_per_delivery_inr' => 10,
        'smart_manual_cost_ratio_pct' => 50,
    ]);
    $sum200 = SubscriptionSmartPricingService::summarizePlan($normalized200);
    $ok(abs((float) ($sum200['totals']['total_estimated_product_cost_inr'] ?? 0) - 700.0) < 0.02, 'allowance ₹200 raises product cost to ₹700');

    $includedNorm = SubscriptionPlanValidator::normalizeInput([
        'name' => 'Effective policy',
        'calendar_duration_days' => 7,
        'delivery_count' => 7,
        'price' => 999,
        'daily_allowance_inr' => 200,
        'delivery_policy_mode' => SubscriptionDeliveryPolicyService::MODE_INCLUDED,
        'delivery_charge_method' => SubscriptionDeliveryPolicyService::CHARGE_FIXED,
        'delivery_fixed_charge_inr' => 30,
        'delivery_expense_per_delivery_inr' => 30,
    ]);
    $pol = (array) (($includedNorm['payment_rules_json']['delivery_policy'] ?? []));
    $ok((float) ($pol['fixed_charge_inr'] ?? -1) === 0.0, 'included policy clears customer delivery fee server-side');

    $preview = SubscriptionSmartPricingService::adminPreviewFromForm([
        'name' => 'Ajax preview',
        'calendar_duration_days' => 7,
        'delivery_count' => 7,
        'price' => 1099,
        'daily_allowance_inr' => 160,
        'delivery_policy_mode' => SubscriptionDeliveryPolicyService::MODE_INCLUDED,
        'smart_manual_cost_ratio_pct' => 50,
        'smart_packaging_per_delivery_inr' => 10,
        'smart_gateway_fee_pct' => 2,
        'smart_target_margin_pct' => 20,
        'delivery_expense_per_delivery_inr' => 30,
    ], null);
    $ok(!empty($preview['ok']) && !empty($preview['summary']['totals']['estimated_profit_inr']), 'admin preview AJAX payload calculates profit');

    $pdo->prepare('DELETE FROM subscription_plans WHERE name LIKE ?')->execute(['P2 %']);
} catch (Throwable $e) {
    $fail('exception', $e->getMessage());
}

echo ($failed === 0 ? 'Phase 2 checks passed (' . $passed . ').' : $failed . ' failed, ' . $passed . ' passed.') . PHP_EOL;
exit($failed === 0 ? 0 : 1);