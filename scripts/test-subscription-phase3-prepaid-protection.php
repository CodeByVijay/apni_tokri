<?php

declare(strict_types=1);

/**
 * Phase 3 — prepaid basket preserved when additional payment unpaid.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-subscription-phase3-prepaid-protection.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/install/sql_importer.php';
require_once dirname(__DIR__) . '/scripts/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$failed = 0;
$ok = static function (bool $c, string $m) use (&$failed): void {
    echo ($c ? 'OK  ' : 'FAIL') . ' ' . $m . PHP_EOL;
    if (!$c) {
        ++$failed;
    }
};

$pdo = Database::pdo();
$root = dirname(__DIR__);
if (!SubscriptionPhase3Schema::phase3Ready()) {
    InstallSqlImporter::importFile($pdo, $root . '/database/migrations/1.57.0_subscription_phase3.sql');
}

$token = strtoupper(bin2hex(random_bytes(3)));
$mobile = '98111' . str_pad((string) (hexdec(substr($token, 0, 4)) % 100000), 5, '0', STR_PAD_LEFT);
$subNumber = 'SUB-P3PRE-' . $token;
$plan = SubscriptionPlanRepository::findByTemplateKey('veg_7')
    ?? $pdo->query('SELECT * FROM subscription_plans WHERE is_active = 1 ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
if (!$plan) {
    fwrite(STDERR, "No plan\n");
    exit(1);
}
$snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, (float) $plan['price']);
$allowance = SubscriptionBasketService::dailyAllowance($snapshot);

$pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
    $mobile, 'P3 Prepaid', 'p3pre-' . strtolower($token) . '@example.invalid',
]);
$customerId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO customer_subscriptions
     (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
)->execute([
    $subNumber, $customerId, (int) $plan['id'],
    json_encode($snapshot, JSON_UNESCAPED_UNICODE),
    (float) $plan['price'], 'pending_payment', (int) $snapshot['delivery_count'],
]);
$subId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO subscription_payments (customer_subscription_id, gateway, amount, currency, status, idempotency_key)
     VALUES (?, ?, ?, ?, ?, ?)'
)->execute([$subId, 'simulate', round((float) $plan['price'], 2), 'INR', 'created', 'idem_pre_' . $token]);
$act = SubscriptionActivationService::activateFromPayment(
    $subNumber,
    (float) $plan['price'],
    'simulate',
    'sim_pre_' . $token,
    'sim_ord_' . $token,
    'idem_pre_' . $token
);
$ok(!empty($act['ok']), 'subscription activated');
SubscriptionCreditScheduleService::resolveSubscription($subId);
$open = $pdo->prepare(
    "SELECT id FROM subscription_delivery_days
     WHERE customer_subscription_id = ? AND status = 'scheduled'
       AND (selection_cutoff_at IS NULL OR selection_cutoff_at > NOW())
     ORDER BY day_index ASC"
);
$open->execute([$subId]);
$dayIds = $open->fetchAll(PDO::FETCH_COLUMN) ?: [];
$ok(count($dayIds) >= 1, 'open delivery days exist');
$dayId = (int) $dayIds[0];
$catalogue = SubscriptionCustomerPresentation::pickerCatalogue();
$baseItem = null;
$pricey = null;
foreach ($catalogue as $item) {
    if ((float) $item['price'] <= 0 || (int) $item['stock'] < 1) {
        continue;
    }
    if ($baseItem === null) {
        $baseItem = $item;
    }
    $qty = (int) floor($allowance / max(0.01, (float) $item['price'])) + 2;
    if ($qty <= (int) $item['stock']) {
        $pricey = ['id' => (int) $item['id'], 'qty' => $qty];
        break;
    }
}
$ok($baseItem !== null && $pricey !== null, 'catalogue lines for prepaid and over-allowance');
$prepaidQty = min((int) $baseItem['stock'], max(1, (int) floor($allowance / max(0.01, (float) $baseItem['price'])) - 1));
$pre = SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
    $dayId => ['lines' => [['variant_id' => (int) $baseItem['id'], 'qty' => $prepaidQty]]],
], false);
$ok(!empty($pre['ok']), 'prepaid draft saved');
$bPre = SubscriptionBasketRepository::basketByDayId($dayId);
$suggestedTotal = (float) ($bPre['total_inr'] ?? 0);
$ok($suggestedTotal <= $allowance + 0.01 && $suggestedTotal > 0.01, 'prepaid basket within allowance');
$over = SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
    $dayId => ['lines' => [['variant_id' => $pricey['id'], 'qty' => $pricey['qty']]]],
], false);
$ok(!empty($over['ok']), 'over-allowance draft saves');
$fallback = SubscriptionPrepaidBasketFallback::loadForDay($subId, $dayId);
$ok($fallback !== null && abs($fallback['total_inr'] - $suggestedTotal) < 0.5, 'prepaid fallback captured suggested total');

$confirmFull = SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
    $dayId => ['lines' => [['variant_id' => $pricey['id'], 'qty' => $pricey['qty']]]],
], true);
$ok(!empty($confirmFull['ok']), 'confirm applies prepaid fallback when additional unpaid');
$basket = SubscriptionBasketRepository::basketByDayId($dayId);
$ok($basket !== null && (string) $basket['status'] === 'confirmed', 'basket confirmed');
$ok(abs((float) $basket['total_inr'] - $suggestedTotal) < 0.5, 'confirmed total matches prepaid fallback');

$pdo->prepare('UPDATE subscription_delivery_baskets SET status = ?, confirmed_at = NULL WHERE subscription_delivery_day_id = ?')
    ->execute(['draft', $dayId]);
$pdo->prepare('UPDATE subscription_delivery_days SET basket_status = ? WHERE id = ?')->execute(['custom', $dayId]);
SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
    $dayId => ['lines' => [['variant_id' => $pricey['id'], 'qty' => $pricey['qty']]]],
], false);
$runId = 'test_pre_' . $token;
$pdo->prepare('DELETE FROM subscription_auto_confirm_events WHERE subscription_delivery_day_id = ?')->execute([$dayId]);
$pdo->prepare('UPDATE subscription_delivery_days SET selection_cutoff_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id = ?')->execute([$dayId]);
$auto = SubscriptionAutoConfirmService::confirmDay($dayId, $runId);
$ok(!empty($auto['ok']), 'auto-confirm with unpaid additional: ' . ($auto['message'] ?? ''));
$basket2 = SubscriptionBasketRepository::basketByDayId($dayId);
$ok($basket2 !== null && (string) $basket2['status'] === 'confirmed', 'auto-confirmed status');
$ok(abs((float) $basket2['total_inr'] - $suggestedTotal) < 0.5, 'auto-confirm restored prepaid total');

$pdo->prepare('DELETE FROM subscription_cancellation_requests WHERE customer_subscription_id = ?')->execute([$subId]);
$pdo->prepare('DELETE FROM subscription_allowance_payments WHERE customer_subscription_id = ?')->execute([$subId]);
$pdo->prepare('DELETE FROM customer_subscriptions WHERE id = ?')->execute([$subId]);
$pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);

echo $failed === 0 ? "Prepaid protection tests passed.\n" : "{$failed} failed.\n";
exit($failed > 0 ? 1 : 0);