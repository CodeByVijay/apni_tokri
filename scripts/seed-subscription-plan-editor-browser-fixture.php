<?php

declare(strict_types=1);

/**
 * Disposable subscription plan for admin plan-editor browser verification (never plan id 6).
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (getenv('APNI_TOKRI_DISPOSABLE_DB') === '1') {
    TestScriptSafety::assertDisposableDatabaseOrAbort();
}

$token = strtoupper(bin2hex(random_bytes(3)));
$pdo = Database::pdo();
$pdo->prepare('DELETE FROM subscription_plans WHERE name LIKE ?')->execute(['P2-BROWSER-%']);

$pdo->prepare(
    'INSERT INTO subscription_plans (name, calendar_duration_days, delivery_count, duration_model, frequency_type,
     frequency_config, basket_rules_json, price, payment_rules_json, skip_pause_policy_json, slot_policy_json,
     selection_cutoff_hours, is_active, sort_order)
     VALUES (?, 7, 7, ?, ?, ?, ?, 999, ?, ?, ?, 18, 0, 0)'
)->execute([
    'P2-BROWSER-' . $token,
    'hybrid',
    'daily',
    json_encode(['interval_days' => 1], JSON_UNESCAPED_UNICODE),
    json_encode(['daily_allowance_inr' => 160, 'max_line_items' => 10, 'unused_allowance_policy' => 'expire'], JSON_UNESCAPED_UNICODE),
    json_encode([
        'prepaid_percent' => 100,
        'delivery_policy' => [
            'mode' => SubscriptionDeliveryPolicyService::MODE_INCLUDED,
            'charge_method' => SubscriptionDeliveryPolicyService::CHARGE_FIXED,
            'fixed_charge_inr' => 0,
            'estimated_delivery_expense_inr' => 30,
        ],
        'smart_pricing' => [
            'target_margin_pct' => 20,
            'gateway_fee_pct' => 2,
            'packaging_per_delivery_inr' => 10,
            'manual_product_cost_ratio_pct' => 50,
        ],
    ], JSON_UNESCAPED_UNICODE),
    json_encode(['max_skips' => 0, 'pause_allowed' => 0], JSON_UNESCAPED_UNICODE),
    json_encode(['use_delivery_slots' => 0], JSON_UNESCAPED_UNICODE),
]);
$planId = (int) $pdo->lastInsertId();

$out = [
    'plan_id' => $planId,
    'token' => $token,
    'base' => rtrim((string) (getenv('VT_HTTP_BASE') ?: 'http://localhost/veggie_tokri'), '/'),
    'save_price' => 1155,
    'save_allowance' => 175,
];
$path = sys_get_temp_dir() . '/at-subscription-plan-editor-browser-fixture.json';
file_put_contents($path, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo json_encode($out, JSON_UNESCAPED_UNICODE) . PHP_EOL;