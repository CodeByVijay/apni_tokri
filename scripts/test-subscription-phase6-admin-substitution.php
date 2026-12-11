<?php

declare(strict_types=1);

/**
 * Phase 6 — admin within-budget substitution apply.
 *
 * php scripts/run-in-disposable-db.php scripts/test-subscription-phase6-admin-substitution.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/subscription_test_fulfilment_fixture.php';
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';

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
SubscriptionTestFulfilmentFixture::purgeTestSubscriptionsByNumberPrefix($pdo, 'SUB-P6-');

try {
    $variants = $pdo->query(
        "SELECT v.id, v.price, v.sale_price, v.stock_qty, p.name AS product_name, v.name AS variant_name
         FROM product_variants v
         INNER JOIN products p ON p.id = v.product_id
         WHERE v.is_active = 1 AND p.status = 'published' AND v.stock_qty >= 5
         ORDER BY v.id ASC LIMIT 2"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (count($variants) < 2) {
        throw new RuntimeException('Need two in-stock variants.');
    }
    $orig = $variants[0];
    $alt = $variants[1];
    $origPrice = (float) ($orig['sale_price'] ?? 0) > 0 ? (float) $orig['sale_price'] : (float) $orig['price'];
    $altPrice = (float) ($alt['sale_price'] ?? 0) > 0 ? (float) $alt['sale_price'] : (float) $alt['price'];
  if ($altPrice > $origPrice) {
        [$orig, $alt] = [$alt, $orig];
        $origPrice = (float) ($orig['sale_price'] ?? 0) > 0 ? (float) $orig['sale_price'] : (float) $orig['price'];
        $altPrice = (float) ($alt['sale_price'] ?? 0) > 0 ? (float) $alt['sale_price'] : (float) $alt['price'];
    }

    $pdo->prepare(
        'INSERT INTO subscription_plans (name, calendar_duration_days, delivery_count, duration_model, frequency_type,
         frequency_config, basket_rules_json, price, payment_rules_json, skip_pause_policy_json, slot_policy_json,
         selection_cutoff_hours, is_active, sort_order)
         VALUES (?, 7, 3, ?, ?, ?, ?, 999, ?, ?, ?, 18, 1, 0)'
    )->execute([
        'P6 Subst ' . $token,
        'hybrid',
        'daily',
        json_encode(['interval_days' => 1]),
        json_encode(['daily_allowance_inr' => 200, 'max_line_items' => 10, 'unused_allowance_policy' => 'expire', 'never_silent_charge' => true]),
        json_encode(['prepaid_percent' => 100, 'delivery_policy' => ['mode' => 'included_in_plan', 'charge_method' => 'fixed_per_delivery', 'fixed_charge_inr' => 0]]),
        json_encode(['max_skips' => 0, 'pause_allowed' => 0]),
        json_encode(['use_delivery_slots' => 0]),
    ]);
    $planId = (int) $pdo->lastInsertId();
    $plan = SubscriptionPlanRepository::find($planId);
    $pdo->prepare('INSERT INTO customers (mobile, name) VALUES (?, ?)')->execute(['98666' . substr($token, 0, 5), 'P6 Admin']);
    $customerId = (int) $pdo->lastInsertId();

    $snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, 999.0);
    $subNumber = 'SUB-P6-' . $token;
    $pdo->prepare(
        'INSERT INTO customer_subscriptions (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
         VALUES (?, ?, ?, ?, 999, ?, 3)'
    )->execute([$subNumber, $customerId, $planId, json_encode($snapshot), 'active']);
    $subId = (int) $pdo->lastInsertId();

    $tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone(SubscriptionScheduleGenerator::TZ)))->format('Y-m-d');
    $pdo->prepare(
        'INSERT INTO subscription_delivery_days (customer_subscription_id, delivery_date, day_index, status, basket_status, fulfilment_status)
         VALUES (?, ?, 1, ?, ?, ?)'
    )->execute([$subId, $tomorrow, 'scheduled', 'draft', 'awaiting_substitution']);
    $dayId = (int) $pdo->lastInsertId();

    $qty = 1;
    $lineTotal = round($origPrice * $qty, 2);
    $pdo->prepare(
        'INSERT INTO subscription_delivery_baskets (subscription_delivery_day_id, source_type, status, allowance_inr, total_inr)
         VALUES (?, ?, ?, 200, ?)'
    )->execute([$dayId, 'menu', 'confirmed', $lineTotal]);
    $basketId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO subscription_delivery_basket_items (basket_id, variant_id, product_name, variant_name, unit_label, qty, unit_price_inr, line_total_inr, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)'
    )->execute([
        $basketId,
        (int) $orig['id'],
        (string) $orig['product_name'],
        (string) $orig['variant_name'],
        'unit',
        $qty,
        $origPrice,
        $lineTotal,
    ]);

    $pdo->prepare(
        'INSERT INTO subscription_basket_substitutions
         (subscription_delivery_day_id, original_variant_id, original_qty, original_unit_price_inr,
          proposed_variant_id, proposed_qty, proposed_unit_price_inr, price_difference_inr, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $dayId,
        (int) $orig['id'],
        $qty,
        $origPrice,
        (int) $alt['id'],
        $qty,
        $altPrice,
        round($altPrice - $origPrice, 2),
        'pending_customer',
    ]);
    $substitutionId = (int) $pdo->lastInsertId();

    $superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
    if ($superId <= 0) {
        throw new RuntimeException('No active admin user for substitution test.');
    }
    stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');
    $ok(AdminAuth::check(), 'admin session for substitution apply');

    $apply = SubscriptionSubstitutionService::adminApplyWithinAllowance(
        $substitutionId,
        (int) $alt['id'],
        $qty,
        $altPrice,
        'P6 fixture replacement'
    );
    $ok(!empty($apply['ok']), 'admin apply within allowance');

    $status = (string) $pdo->query('SELECT status FROM subscription_basket_substitutions WHERE id = ' . $substitutionId)->fetchColumn();
    $ok($status === 'approved', 'substitution status approved');

    $items = SubscriptionBasketRepository::basketItems($basketId);
    $ok(count($items) === 1 && (int) $items[0]['variant_id'] === (int) $alt['id'], 'basket line swapped to replacement');

    $fulfil = (string) $pdo->query('SELECT fulfilment_status FROM subscription_delivery_days WHERE id = ' . $dayId)->fetchColumn();
    $ok($fulfil === 'none', 'fulfilment unblocked after apply');

    $again = SubscriptionSubstitutionService::adminApplyWithinAllowance(
        $substitutionId,
        (int) $alt['id'],
        $qty,
        $altPrice,
        'idempotent'
    );
    $ok(!empty($again['ok']), 'idempotent on already approved substitution');

    SubscriptionTestFulfilmentFixture::purgeTestSubscriptionsByNumberPrefix($pdo, 'SUB-P6-');
    $pdo->exec('DELETE FROM subscription_plans WHERE id = ' . $planId);
} catch (Throwable $e) {
    echo 'FAIL exception: ' . $e->getMessage() . PHP_EOL;
    ++$failed;
}

echo ($failed === 0 ? 'Phase 6 admin substitution passed (' . $passed . ').' : $failed . ' failed, ' . $passed . ' passed.') . PHP_EOL;
exit($failed === 0 ? 0 : 1);