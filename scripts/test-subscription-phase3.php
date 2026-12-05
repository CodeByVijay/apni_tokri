<?php

declare(strict_types=1);

/**
 * Phase 3 — allowance policy, refund math, plan rules (disposable DB optional for integration).
 *
 * php scripts/run-in-disposable-db.php scripts/test-subscription-phase3.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$passed = 0;
$failed = 0;
$fail = static function (string $m) use (&$failed): void {
    fwrite(STDERR, "FAIL: {$m}\n");
    ++$failed;
};
$ok = static function (bool $c, string $m) use (&$passed, $fail): void {
    if ($c) {
        fwrite(STDOUT, "OK {$m}\n");
        ++$passed;
    } else {
        $fail($m);
    }
};

$sub = [
    'price_paid' => 999.0,
    'deliveries_remaining' => 4,
    'plan_snapshot_json' => json_encode(['delivery_count' => 7]),
];
$snap = [
    'delivery_count' => 7,
    'checkout_pricing' => ['customer_payment_inr' => 999.0, 'delivery_charges_total_inr' => 0],
];
$est = SubscriptionTerminationRefundCalculator::estimate($sub, $snap, 3, 0.0);
$ok(abs((float) $est['estimated_refund_inr'] - 570.86) < 0.02, '₹999 × 4÷7 ≈ ₹570.86');
$snap2 = ['delivery_count' => 7, 'checkout_pricing' => ['customer_payment_inr' => 1209.0, 'delivery_charges_total_inr' => 210.0]];
$est2 = SubscriptionTerminationRefundCalculator::estimate($sub, $snap2, 3, 0.0);
$ok(abs((float) $est2['estimated_refund_inr'] - 690.86) < 0.02, '₹1209 × 4÷7 ≈ ₹690.86');

$lines = [
    ['variant_id' => 1, 'line_total_inr' => 170, 'qty' => 1, 'product_name' => 'A', 'variant_name' => '', 'unit_label' => 'kg', 'unit_price_inr' => 170],
    ['variant_id' => 2, 'line_total_inr' => 80, 'qty' => 1, 'product_name' => 'B', 'variant_name' => '', 'unit_label' => 'kg', 'unit_price_inr' => 80],
];
$split = SubscriptionAllowancePolicy::splitLinesByAllowance(200.0, $lines);
$ok(abs($split['additional_inr'] - 50.0) < 0.02, 'allowance split additional ₹50 on ₹250 basket');
$ok(count($split['covered']) >= 1, 'covered lines present');

$lines170 = [$lines[0]];
$summary = SubscriptionAllowancePolicy::allowanceSummary(
    ['basket_rules_json' => ['daily_allowance_inr' => 200]],
    $lines170
);
$ok($summary['unused_expires'] === true, 'unused allowance expires');
$ok(abs($summary['remaining_allowance_inr'] - 30.0) < 0.02, 'remaining ₹30 on ₹170 selection');

if (!Install::isSchemaReady()) {
    fwrite(STDOUT, "SKIP DB plan save (schema not ready)\n");
} else {
$save = SubscriptionPlanRepository::save(null, [
    'name' => 'P3 Test ' . bin2hex(random_bytes(2)),
    'calendar_duration_days' => 7,
    'delivery_count' => 7,
    'frequency_type' => 'daily',
    'price' => 500,
    'daily_allowance_inr' => 200,
    'max_line_items' => 10,
    'unused_allowance_policy' => 'carry_forward',
]);
$ok(empty($save['ok']), 'new plan save rejects carry_forward policy');
}

$schemaPath = dirname(__DIR__) . '/database/migrations/1.57.0_subscription_phase3.sql';
$ok(is_file($schemaPath), 'official Phase 3 migration 1.57.0 exists');
$rollbackPath = dirname(__DIR__) . '/database/migrations/rollback/1.57.0_subscription_phase3_rollback.sql';
$ok(is_file($rollbackPath), '1.57.0 rollback migration exists');

fwrite(STDOUT, "\n{$passed} passed, {$failed} failed\n");
exit($failed > 0 ? 1 : 0);