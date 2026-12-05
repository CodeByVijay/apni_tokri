<?php

declare(strict_types=1);

/**
 * H6 — substitution reject must not mark rejected when partial delivery is disallowed.
 *
 * php scripts/run-in-disposable-db.php scripts/test-subscription-phase2-h6.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/subscription_test_fulfilment_fixture.php';
require_once __DIR__ . '/lib/plan_id_6_guard.php';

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
$prefix = 'SUB-H6-' . $token . '-';

SubscriptionTestFulfilmentFixture::purgeTestSubscriptionsByNumberPrefix($pdo, 'SUB-H6-');

try {
    $variants = $pdo->query(
        "SELECT v.id, v.name, v.price, v.sale_price, p.name AS product_name
         FROM product_variants v
         INNER JOIN products p ON p.id = v.product_id
         WHERE v.is_active = 1 AND p.status = 'published' AND v.stock_qty >= 2
         ORDER BY v.id ASC LIMIT 2"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (count($variants) < 2) {
        throw new RuntimeException('Need two in-stock variants for H6 fixture.');
    }
    $v1 = $variants[0];
    $v2 = $variants[1];

    $pdo->prepare(
        'INSERT INTO subscription_plans (name, calendar_duration_days, delivery_count, duration_model, frequency_type,
         frequency_config, basket_rules_json, price, payment_rules_json, skip_pause_policy_json, slot_policy_json,
         selection_cutoff_hours, is_active, sort_order)
         VALUES (?, 7, 3, ?, ?, ?, ?, 999, ?, ?, ?, 18, 1, 0)'
    )->execute([
        'H6 Plan ' . $token,
        'hybrid',
        'daily',
        json_encode(['interval_days' => 1], JSON_UNESCAPED_UNICODE),
        json_encode(['daily_allowance_inr' => 200, 'max_line_items' => 10, 'unused_allowance_policy' => 'expire'], JSON_UNESCAPED_UNICODE),
        json_encode(['prepaid_percent' => 100, 'delivery_policy' => ['mode' => 'included_in_plan', 'charge_method' => 'fixed_per_delivery', 'fixed_charge_inr' => 0, 'estimated_delivery_expense_inr' => 30]], JSON_UNESCAPED_UNICODE),
        json_encode(['max_skips' => 0, 'pause_allowed' => 0], JSON_UNESCAPED_UNICODE),
        json_encode(['use_delivery_slots' => 0], JSON_UNESCAPED_UNICODE),
    ]);
    $planId = (int) $pdo->lastInsertId();
    $plan = SubscriptionPlanRepository::find($planId);
    if ($plan === null) {
        throw new RuntimeException('Plan missing.');
    }

    $pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
        '98555' . substr($token, 0, 5),
        'H6 Fixture',
        'h6-' . strtolower($token) . '@example.invalid',
    ]);
    $customerId = (int) $pdo->lastInsertId();

    $snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, 999.0);
    $snapshot['refund_policy_json'] = ['allow_partial_on_substitution_reject' => false];
    $subNumber = $prefix . 'MAIN';
    $pdo->prepare(
        'INSERT INTO customer_subscriptions (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$subNumber, $customerId, $planId, json_encode($snapshot, JSON_UNESCAPED_UNICODE), 999.0, 'active', 3]);
    $subId = (int) $pdo->lastInsertId();

    $deliveryDate = SubscriptionTestFulfilmentFixture::reserveDeliveryDate($pdo, $subId);
    $pdo->prepare(
        'INSERT INTO subscription_delivery_days (customer_subscription_id, delivery_date, day_index, status, basket_status, fulfilment_status)
         VALUES (?, ?, 1, ?, ?, ?)'
    )->execute([$subId, $deliveryDate, 'scheduled', 'confirmed', 'none']);
    $dayId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO subscription_delivery_baskets (subscription_delivery_day_id, source_type, status, allowance_inr, total_inr, confirmed_at)
         VALUES (?, ?, ?, ?, ?, NOW())'
    )->execute([$dayId, 'customer', 'confirmed', 200.0, 120.0]);
    $basketId = (int) $pdo->lastInsertId();

    $unit1 = (float) ($v1['sale_price'] ?? 0) > 0 ? (float) $v1['sale_price'] : (float) $v1['price'];
    $unit2 = (float) ($v2['sale_price'] ?? 0) > 0 ? (float) $v2['sale_price'] : (float) $v2['price'];
    $pdo->prepare(
        'INSERT INTO subscription_delivery_basket_items
         (basket_id, variant_id, product_name, variant_name, unit_label, qty, unit_price_inr, line_total_inr, sort_order)
         VALUES (?, ?, ?, ?, ?, 1, ?, ?, 0)'
    )->execute([$basketId, (int) $v1['id'], (string) $v1['product_name'], (string) $v1['name'], 'unit', $unit1, $unit1]);
    $pdo->prepare(
        'INSERT INTO subscription_delivery_basket_items
         (basket_id, variant_id, product_name, variant_name, unit_label, qty, unit_price_inr, line_total_inr, sort_order)
         VALUES (?, ?, ?, ?, ?, 1, ?, ?, 1)'
    )->execute([$basketId, (int) $v2['id'], (string) $v2['product_name'], (string) $v2['name'], 'unit', $unit2, $unit2]);

    $pdo->prepare(
        'INSERT INTO subscription_basket_substitutions
         (subscription_delivery_day_id, original_variant_id, original_qty, original_unit_price_inr,
          proposed_variant_id, proposed_qty, proposed_unit_price_inr, price_difference_inr, status)
         VALUES (?, ?, 1, ?, ?, 1, ?, 0, ?)'
    )->execute([
        $dayId,
        (int) $v1['id'],
        $unit1,
        (int) $v2['id'],
        $unit2,
        'pending_customer',
    ]);
    $substitutionId = (int) $pdo->lastInsertId();

    $reject = SubscriptionSubstitutionService::customerDecision(
        $substitutionId,
        $customerId,
        'reject',
        'partial_delivery'
    );
    $ok(empty($reject['ok']), 'partial reject blocked when plan disallows partial_delivery');
    $status = (string) $pdo->query('SELECT status FROM subscription_basket_substitutions WHERE id = ' . $substitutionId)->fetchColumn();
    $ok($status === 'pending_customer', 'substitution stays pending_customer (not rejected)');

    $cancel = SubscriptionSubstitutionService::customerDecision(
        $substitutionId,
        $customerId,
        'reject',
        'cancel_day'
    );
    $ok(!empty($cancel['ok']), 'cancel_day reject succeeds');
    $statusAfter = (string) $pdo->query('SELECT status FROM subscription_basket_substitutions WHERE id = ' . $substitutionId)->fetchColumn();
    $ok($statusAfter === 'rejected', 'cancel_day marks substitution rejected');

    test_subscription_plan_id_6_untouched($pdo, $ok);
    $ok((int) $planId !== 6, 'H6 fixture plan is disposable id ' . $planId);
} catch (Throwable $e) {
    $ok(false, 'exception: ' . $e->getMessage());
}

SubscriptionTestFulfilmentFixture::purgeTestSubscriptionsByNumberPrefix($pdo, 'SUB-H6-');
$pdo->prepare('DELETE FROM subscription_plans WHERE name LIKE ?')->execute(['H6 Plan %']);
$pdo->prepare('DELETE FROM customers WHERE email LIKE ?')->execute(['h6-%@example.invalid']);

echo ($failed === 0 ? 'H6 substitution reject tests passed (' . $passed . ').' : $failed . ' failed, ' . $passed . ' passed.') . PHP_EOL;
exit($failed === 0 ? 0 : 1);