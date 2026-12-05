<?php

declare(strict_types=1);

/**
 * Subscription plan schedule preview (admin AJAX source + activation dates). Safe on disposable DB.
 *
 * php scripts/test-subscription-plan-schedule-preview.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$ok = static function (bool $pass, string $label): void {
    fwrite(STDOUT, ($pass ? 'OK  ' : 'FAIL') . ' ' . $label . PHP_EOL);
    if (!$pass) {
        exit(1);
    }
};

$sampleStart = '2026-12-06';

/** @param list<string> $expected */
$expectDates = static function (array $plan, string $start, array $expected) use ($ok): void {
    $gen = SubscriptionScheduleGenerator::generateDeliveryDates($plan, $start);
    $ok(!empty($gen['ok']), 'generate ok for ' . ($plan['frequency_type'] ?? '?'));
    $ok(($gen['dates'] ?? []) === $expected, 'dates ' . ($plan['frequency_type'] ?? '?') . ' → ' . implode(', ', $expected));
};

$base = [
    'calendar_duration_days' => 30,
    'delivery_count' => 7,
    'frequency_type' => 'daily',
    'frequency_config' => ['interval_days' => 1],
];

$expectDates(array_merge($base, ['frequency_type' => 'daily']), $sampleStart, [
    '2026-12-06', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12',
]);
$expectDates(array_merge($base, ['frequency_type' => 'alternate', 'frequency_config' => ['interval_days' => 2]]), $sampleStart, [
    '2026-12-06', '2026-12-08', '2026-12-10', '2026-12-12', '2026-12-14', '2026-12-16', '2026-12-18',
]);
$expectDates(array_merge($base, ['frequency_type' => 'custom_interval', 'frequency_config' => ['interval_days' => 3]]), $sampleStart, [
    '2026-12-06', '2026-12-09', '2026-12-12', '2026-12-15', '2026-12-18', '2026-12-21', '2026-12-24',
]);
$expectDates(array_merge($base, ['frequency_type' => 'custom_interval', 'frequency_config' => ['interval_days' => 1]]), $sampleStart, [
    '2026-12-06', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12',
]);

$preview = SubscriptionScheduleGenerator::buildAdminPreview(
    SubscriptionPlanValidator::normalizeInput([
        'calendar_duration_days' => 30,
        'delivery_count' => 7,
        'frequency_type' => 'custom_interval',
        'interval_days' => 3,
    ]),
    $sampleStart
);
$ok($preview['frequency_label'] === 'Every 3 days', 'admin frequency label');
$ok($preview['schedule_duration_days'] === 19, 'admin schedule duration 19 days');
$ok(count($preview['dates'] ?? []) === 7, 'admin preview has 7 chips');
$ok(($preview['dates'][0]['label'] ?? '') === '6 Dec 2026', 'sample first label');
$ok(($preview['dates'][6]['label'] ?? '') === '24 Dec 2026', 'sample last label');

$conflict = SubscriptionScheduleGenerator::buildAdminPreview(
    SubscriptionPlanValidator::normalizeInput([
        'calendar_duration_days' => 7,
        'delivery_count' => 7,
        'frequency_type' => 'custom_interval',
        'interval_days' => 3,
    ]),
    $sampleStart
);
$ok(empty($conflict['schedule_ok']), 'validity conflict detected');
$ok($conflict['recommended_calendar_days'] === 19, 'recommended validity 19 days');
$ok(is_string($conflict['warning']) && str_contains((string) $conflict['warning'], '19'), 'warning mentions required validity');

$formPreview = SubscriptionScheduleGenerator::adminPreviewFromForm([
    'calendar_duration_days' => 35,
    'delivery_count' => 7,
    'frequency_type' => 'custom_interval',
    'interval_days' => 5,
    'sample_start' => $sampleStart,
    'price' => 999,
    'daily_allowance_inr' => 160,
]);
$dates5 = array_column($formPreview['preview']['dates'] ?? [], 'ymd');
$ok($dates5 === [
    '2026-12-06', '2026-12-11', '2026-12-16', '2026-12-21', '2026-12-26', '2026-12-31', '2027-01-05',
], 'custom interval 5 days');

$cardPlan = [
    'id' => 99,
    'is_active' => 1,
    'name' => 'Test',
    'description' => '',
    'calendar_duration_days' => 30,
    'delivery_count' => 7,
    'frequency_type' => 'custom_interval',
    'frequency_config' => json_encode(['interval_days' => 3], JSON_UNESCAPED_UNICODE),
    'basket_rules_json' => json_encode(['daily_allowance_inr' => 100], JSON_UNESCAPED_UNICODE),
    'skip_pause_policy_json' => '{}',
    'price' => 999,
];
$card = SubscriptionCheckoutService::publicPlanCard($cardPlan);
$ok(($card['frequency_label'] ?? '') === 'Every 3 days', 'storefront card frequency label');

if (!Install::isSchemaReady()) {
    fwrite(STDOUT, "SKIP DB activation fixture (schema not ready)\n");
    exit(0);
}

Install::ensureConnection();
$pdo = Database::pdo();
$token = strtoupper(bin2hex(random_bytes(3)));
$pdo->prepare(
    'INSERT INTO subscription_plans (name, calendar_duration_days, delivery_count, duration_model, frequency_type,
     frequency_config, basket_rules_json, price, payment_rules_json, skip_pause_policy_json, slot_policy_json,
     selection_cutoff_hours, is_active, sort_order)
     VALUES (?, 30, 7, ?, ?, ?, ?, 999, ?, ?, ?, 18, 1, 0)'
)->execute([
    'ZT-SCHED-PV ' . $token,
    'hybrid',
    'custom_interval',
    json_encode(['interval_days' => 3], JSON_UNESCAPED_UNICODE),
    json_encode(['daily_allowance_inr' => 160, 'max_line_items' => 10, 'unused_allowance_policy' => 'expire', 'never_silent_charge' => true], JSON_UNESCAPED_UNICODE),
    json_encode(['prepaid_percent' => 100, 'delivery_policy' => ['mode' => 'included_in_plan', 'charge_method' => 'fixed_per_delivery', 'fixed_charge_inr' => 0, 'estimated_delivery_expense_inr' => 30]], JSON_UNESCAPED_UNICODE),
    json_encode(['max_skips' => 0], JSON_UNESCAPED_UNICODE),
    json_encode(['use_delivery_slots' => 0], JSON_UNESCAPED_UNICODE),
]);
$planId = (int) $pdo->lastInsertId();
$ok($planId !== 6, 'fixture plan is not id 6');
$plan = SubscriptionPlanRepository::find($planId);
$config = json_decode((string) ($plan['frequency_config'] ?? '{}'), true) ?: [];
$ok((int) ($config['interval_days'] ?? 0) === 3, 'custom interval persisted on save path');

$snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, 999.0);
$genAct = SubscriptionScheduleGenerator::generateDeliveryDates($snapshot, $sampleStart);
$ok(($genAct['dates'] ?? []) === [
    '2026-12-06', '2026-12-09', '2026-12-12', '2026-12-15', '2026-12-18', '2026-12-21', '2026-12-24',
], 'activation snapshot uses 3-day interval');

$pdo->prepare('DELETE FROM subscription_plans WHERE id = ?')->execute([$planId]);
fwrite(STDOUT, "Done.\n");