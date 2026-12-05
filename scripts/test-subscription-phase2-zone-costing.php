<?php

declare(strict_types=1);

/**
 * Zone prepaid quotes + missing costing must not imply false margins.
 *
 * php scripts/run-in-disposable-db.php scripts/test-subscription-phase2-zone-costing.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';
require_once __DIR__ . '/lib/plan_id_6_guard.php';
require_once __DIR__ . '/includes/subscription_test_fulfilment_fixture.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$passed = 0;
$failed = 0;
$ok = static function (bool $pass, string $label) use (&$passed, &$failed): void {
    echo ($pass ? 'OK  ' : 'FAIL') . ' ' . $label . PHP_EOL;
    $pass ? ++$passed : ++$failed;
};

$pdo = Database::pdo();
$token = strtoupper(bin2hex(random_bytes(3)));

$pdo->prepare(
    'INSERT INTO subscription_plans (name, calendar_duration_days, delivery_count, duration_model, frequency_type,
     frequency_config, basket_rules_json, price, payment_rules_json, skip_pause_policy_json, slot_policy_json,
     selection_cutoff_hours, is_active, sort_order)
     VALUES (?, 7, 7, ?, ?, ?, ?, 999, ?, ?, ?, 18, 1, 0)'
)->execute([
    'Zone Cost ' . $token,
    'hybrid',
    'daily',
    json_encode(['interval_days' => 1], JSON_UNESCAPED_UNICODE),
    json_encode(['daily_allowance_inr' => 160, 'max_line_items' => 10], JSON_UNESCAPED_UNICODE),
    json_encode([
        'prepaid_percent' => 100,
        'delivery_policy' => [
            'mode' => SubscriptionDeliveryPolicyService::MODE_UPFRONT,
            'charge_method' => SubscriptionDeliveryPolicyService::CHARGE_ZONE,
            'fixed_charge_inr' => 0,
            'estimated_delivery_expense_inr' => 35,
        ],
    ], JSON_UNESCAPED_UNICODE),
    json_encode(['max_skips' => 0], JSON_UNESCAPED_UNICODE),
    json_encode(['use_delivery_slots' => 0], JSON_UNESCAPED_UNICODE),
]);
$planId = (int) $pdo->lastInsertId();
$plan = SubscriptionPlanRepository::find($planId);
if ($plan === null) {
    fwrite(STDERR, "Plan missing.\n");
    exit(2);
}

$pdo->prepare(
    'INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)'
)->execute(['98888' . substr($token, 0, 5), 'Zone Quote', 'zone-' . strtolower($token) . '@example.invalid']);
$customerId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default)
     VALUES (?, ?, ?, ?, ?, ?, 1)'
)->execute([$customerId, 'Home', 'Zone fixture', 'Pune', 'MH', '411001']);
$addressId = (int) $pdo->lastInsertId();
SubscriptionTestFulfilmentFixture::ensureServiceableAddress($pdo, $customerId);
$slot = SubscriptionTestFulfilmentFixture::ensureBookableSlot($pdo);
$slotSlug = (string) ($slot['slug'] ?? '');

$addr = CustomerService::address($addressId, $customerId);
$quote1 = SubscriptionDeliveryPolicyService::buildCheckoutPricing($plan, (array) $addr, $slotSlug);
$quote2 = SubscriptionDeliveryPolicyService::buildCheckoutPricing($plan, (array) $addr, $slotSlug);
$ok(!empty($quote1['ok']) && !empty($quote2['ok']), 'zone checkout pricing quotes succeed');
$fee1 = (float) ($quote1['pricing']['per_delivery_customer_inr'] ?? -1);
$fee2 = (float) ($quote2['pricing']['per_delivery_customer_inr'] ?? -2);
$ok(abs($fee1 - $fee2) < 0.01 && $fee1 >= 0, 'zone per-delivery fee is deterministic across repeats (₹' . $fee1 . ')');
$previewNull = SubscriptionDeliveryPolicyService::previewPerDeliveryCustomerCharge(
    SubscriptionDeliveryPolicyService::policyFromPlanRow($plan)
);
$ok($previewNull === null, 'admin preview customer zone charge is indeterminate (null)');

$smartZone = SubscriptionPlanValidator::normalizeInput([
    'name' => 'Zone smart',
    'calendar_duration_days' => 7,
    'delivery_count' => 7,
    'price' => 1099,
    'daily_allowance_inr' => 160,
    'delivery_policy_mode' => SubscriptionDeliveryPolicyService::MODE_UPFRONT,
    'delivery_charge_method' => SubscriptionDeliveryPolicyService::CHARGE_ZONE,
    'delivery_expense_per_delivery_inr' => 35,
]);
$zoneSummary = SubscriptionSmartPricingService::summarizePlan($smartZone);
$zoneWarnings = (array) ($zoneSummary['warnings'] ?? []);
$ok(
    in_array('Zone-based customer delivery fees are quoted at checkout from the customer address.', $zoneWarnings, true),
    'smart pricing warns on zone-based customer fees in admin'
);

$missingCost = SubscriptionPlanValidator::normalizeInput([
    'name' => 'Missing cost',
    'calendar_duration_days' => 7,
    'delivery_count' => 7,
    'price' => 1099,
    'daily_allowance_inr' => 160,
    'delivery_policy_mode' => SubscriptionDeliveryPolicyService::MODE_INCLUDED,
    'smart_manual_cost_ratio_pct' => '',
    'smart_packaging_per_delivery_inr' => 10,
    'smart_gateway_fee_pct' => 2,
    'smart_target_margin_pct' => 20,
    'delivery_expense_per_delivery_inr' => 30,
    'id' => 999999,
]);
$missSummary = SubscriptionSmartPricingService::summarizePlan($missingCost);
$missing = (array) ($missSummary['missing_cost_coverage'] ?? []);
$warnings = (array) ($missSummary['warnings'] ?? []);
$productCost = (float) ($missSummary['totals']['total_estimated_product_cost_inr'] ?? -1);
$ok(in_array('product_cost', $missing, true), 'missing product cost flagged');
$ok(
    in_array('Some products have incomplete cost details. Enter a product cost ratio to estimate margin.', $warnings, true),
    'missing costing shows explicit warning'
);
$ok(abs($productCost) < 0.01, 'missing costing does not invent product cost total');

$pdo->prepare('DELETE FROM subscription_plans WHERE id = ?')->execute([$planId]);
$pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);

test_subscription_plan_id_6_untouched($pdo, $ok);

echo ($failed === 0 ? 'Zone/costing safeguards passed (' . $passed . ').' : $failed . ' failed, ' . $passed . ' passed.') . PHP_EOL;
exit($failed === 0 ? 0 : 1);