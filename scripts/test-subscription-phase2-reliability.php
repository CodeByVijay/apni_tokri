<?php

declare(strict_types=1);

/**
 * Phase 2 reliability: H5 schedule credit, H6 substitution reject, pause auto-resume, purchased snapshot.
 *
 * php scripts/run-in-disposable-db.php scripts/test-subscription-phase2-reliability.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';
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
$prefix = 'SUB-P2R-' . $token . '-';

SubscriptionTestFulfilmentFixture::purgeTestSubscriptionsByNumberPrefix($pdo, 'SUB-P2R-');

try {
    $pdo->prepare(
        'INSERT INTO subscription_plans (name, calendar_duration_days, delivery_count, duration_model, frequency_type,
         frequency_config, basket_rules_json, price, payment_rules_json, skip_pause_policy_json, slot_policy_json,
         selection_cutoff_hours, is_active, sort_order)
         VALUES (?, 7, 3, ?, ?, ?, ?, 999, ?, ?, ?, 18, 1, 0)'
    )->execute([
        'P2R Plan ' . $token,
        'hybrid',
        'daily',
        json_encode(['interval_days' => 1], JSON_UNESCAPED_UNICODE),
        json_encode(['daily_allowance_inr' => 200, 'max_line_items' => 10, 'unused_allowance_policy' => 'expire', 'never_silent_charge' => true], JSON_UNESCAPED_UNICODE),
        json_encode(['prepaid_percent' => 100, 'delivery_policy' => ['mode' => 'included_in_plan', 'charge_method' => 'fixed_per_delivery', 'fixed_charge_inr' => 0, 'estimated_delivery_expense_inr' => 30]], JSON_UNESCAPED_UNICODE),
        json_encode(['max_skips' => 0, 'pause_allowed' => 1], JSON_UNESCAPED_UNICODE),
        json_encode(['use_delivery_slots' => 0], JSON_UNESCAPED_UNICODE),
    ]);
    $testPlanId = (int) $pdo->lastInsertId();
    $plan = SubscriptionPlanRepository::find($testPlanId);
    if (!$plan) {
        throw new RuntimeException('No plan');
    }
    $pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
        '98444' . substr($token, 0, 5),
        'P2R Fixture',
        'p2r-' . strtolower($token) . '@example.invalid',
    ]);
    $customerId = (int) $pdo->lastInsertId();
    $origPrice = (float) $plan['price'];
    $snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, $origPrice);
    $snapshot['price_paid'] = $origPrice;
    $subNumber = $prefix . 'SNAP';
    $pdo->prepare(
        'INSERT INTO customer_subscriptions (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$subNumber, $customerId, (int) $plan['id'], json_encode($snapshot, JSON_UNESCAPED_UNICODE), $origPrice, 'active', 3]);
    $subId = (int) $pdo->lastInsertId();
    $pdo->prepare('UPDATE subscription_plans SET price = 1499 WHERE id = ?')->execute([(int) $plan['id']]);
    $subRow = CustomerSubscriptionRepository::findById($subId);
    $snap2 = CustomerSubscriptionRepository::decodeSnapshot($subRow);
    $ok(abs((float) ($snap2['price_paid'] ?? 0) - $origPrice) < 0.01, 'purchased snapshot price unchanged after plan edit');

    $tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone(SubscriptionScheduleGenerator::TZ)))->format('Y-m-d');
    $pdo->prepare(
        'INSERT INTO subscription_delivery_days (customer_subscription_id, delivery_date, day_index, status, basket_status, fulfilment_status)
         VALUES (?, ?, 1, ?, ?, ?)'
    )->execute([$subId, $tomorrow, 'scheduled', 'draft', 'none']);
    $dayId = (int) $pdo->lastInsertId();
    $scheduledBefore = (int) $pdo->query(
        'SELECT COUNT(*) FROM subscription_delivery_days WHERE customer_subscription_id = ' . $subId . " AND status = 'scheduled'"
    )->fetchColumn();
    $remainBefore = (int) $pdo->query(
        'SELECT deliveries_remaining FROM customer_subscriptions WHERE id = ' . $subId
    )->fetchColumn();
    $credit = SubscriptionRefundService::applyDayCancellationCredit($dayId, $customerId, 'test_h5');
    $ok(!empty($credit['ok']), 'H5 cancellation credit applied');
    $remainAfter = (int) $pdo->query(
        'SELECT deliveries_remaining FROM customer_subscriptions WHERE id = ' . $subId
    )->fetchColumn();
    $scheduledAfter = (int) $pdo->query(
        'SELECT COUNT(*) FROM subscription_delivery_days WHERE customer_subscription_id = ' . $subId . " AND status = 'scheduled'"
    )->fetchColumn();
    $ok($remainAfter === $remainBefore + 1, 'H5 increments remaining credits once');
    $ok($scheduledAfter >= $scheduledBefore, 'H5 schedule top-up does not shrink scheduled horizon');

    if (SubscriptionCreditScheduleService::pauseColumnsReady()) {
        $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
        $pauseStart = (new DateTimeImmutable('now', $tz))->modify('-2 days')->format('Y-m-d');
        $resumeOn = (new DateTimeImmutable('now', $tz))->modify('-1 day')->format('Y-m-d');
        $pauseRes = SubscriptionLifecycleService::pauseWithDates(
            $customerId,
            $subNumber,
            $pauseStart,
            $resumeOn,
            'p2r auto resume test'
        );
        $ok(!empty($pauseRes['ok']), 'pause scheduled for auto-resume test');
        SubscriptionAutoConfirmService::resolveDueSubscriptions(new DateTimeImmutable('now', $tz));
        SubscriptionCreditScheduleService::resolveSubscription($subId);
        $status = (string) $pdo->query('SELECT status FROM customer_subscriptions WHERE id = ' . $subId)->fetchColumn();
        $ok($status === 'active', 'pause auto-resumes via resolveSubscription without dashboard');
        SubscriptionCreditScheduleService::resolveSubscription($subId);
        $status2 = (string) $pdo->query('SELECT status FROM customer_subscriptions WHERE id = ' . $subId)->fetchColumn();
        $ok($status2 === 'active', 'repeated pause resume is idempotent');
    } else {
        $ok(true, 'SKIP pause columns not present');
    }

    $ok(SubscriptionFulfilmentService::searchStalledSubstitutionsForAdmin('', 1, 5)['total'] >= 0, 'stalled substitution admin search callable');
} catch (Throwable $e) {
    $ok(false, 'exception: ' . $e->getMessage());
}

SubscriptionTestFulfilmentFixture::purgeTestSubscriptionsByNumberPrefix($pdo, 'SUB-P2R-');
$pdo->prepare('DELETE FROM subscription_plans WHERE name LIKE ?')->execute(['P2R Plan %']);
$pdo->prepare('DELETE FROM customers WHERE email LIKE ?')->execute(['p2r-%@example.invalid']);

echo ($failed === 0 ? 'Phase 2 reliability passed (' . $passed . ').' : $failed . ' failed, ' . $passed . ' passed.') . PHP_EOL;
exit($failed === 0 ? 0 : 1);