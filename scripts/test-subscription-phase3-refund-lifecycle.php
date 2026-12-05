<?php

declare(strict_types=1);

/**
 * Phase 3 refund estimates and queue safety (simulate gateway).
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-subscription-phase3-refund-lifecycle.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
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
$token = strtoupper(bin2hex(random_bytes(3)));
$plan = $pdo->query('SELECT * FROM subscription_plans WHERE is_active = 1 AND id <> 6 LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, (float) $plan['price']);
$snapshot['delivery_count'] = 7;
$pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
    '98888' . substr($token, 0, 5), 'P3 Ref', 'p3ref-' . strtolower($token) . '@example.invalid',
]);
$customerId = (int) $pdo->lastInsertId();
$subNumber = 'SUB-P3RF-' . $token;
$pdo->prepare(
    'INSERT INTO customer_subscriptions (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
)->execute([
    $subNumber, $customerId, (int) $plan['id'], json_encode($snapshot, JSON_UNESCAPED_UNICODE),
    999.0, 'active', 7,
]);
$subId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO subscription_payments (customer_subscription_id, gateway, amount, currency, status, idempotency_key, captured_at)
     VALUES (?, ?, ?, ?, ?, ?, NOW())'
)->execute([$subId, 'simulate', 999.0, 'INR', 'captured', 'pay_rf_' . $token]);
$payId = (int) $pdo->lastInsertId();

$sub = CustomerSubscriptionRepository::findById($subId);
$est = SubscriptionTerminationRefundCalculator::estimate($sub, $snapshot, 0, 0.0);
$ok(abs((float) $est['estimated_refund_inr'] - 999.0) < 0.05, 'full estimate before first delivery');

$pdo->prepare(
    'INSERT INTO payment_refunds (subscription_payment_id, gateway, amount_inr, gateway_status, idempotency_key)
     VALUES (?, ?, ?, ?, ?)'
)->execute([$payId, 'simulate', 100.0, 'SUCCESS', 'prior_rf_' . $token]);
$prior = SubscriptionTerminationRefundCalculator::priorRefundsOnSubscriptionPayment($payId);
$ok(abs($prior - 100.0) < 0.02, 'prior refunds counted');
$est2 = SubscriptionTerminationRefundCalculator::estimate($sub, $snapshot, 0, $prior);
$ok(abs((float) $est2['estimated_refund_inr'] - 899.0) < 0.05, 'estimate reduced after prior refund');

$req = SubscriptionCancellationService::requestByCustomer($customerId, $subNumber, 'lifecycle test');
$ok(!empty($req['ok']), 'cancellation request');
$approve = SubscriptionCancellationService::adminApprove((int) $req['request_id'], 1, '');
$ok(!empty($approve['ok']), 'admin approve');
$refund = $pdo->query("SELECT * FROM payment_refunds WHERE subscription_payment_id = {$payId} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$ok(is_array($refund) && (float) $refund['amount_inr'] <= 899.0 + 0.1, 'queued refund does not exceed remaining entitlement');
$ok((string) ($refund['gateway_status'] ?? '') !== 'SUCCESS' || ($refund['completed_at'] ?? null) === null,
    'refund row awaits gateway reconciliation for cancellation queue');

$pdo->prepare('DELETE FROM payment_refunds WHERE subscription_payment_id = ?')->execute([$payId]);
$pdo->prepare('DELETE FROM subscription_cancellation_requests WHERE customer_subscription_id = ?')->execute([$subId]);
$pdo->prepare('DELETE FROM customer_subscriptions WHERE id = ?')->execute([$subId]);
$pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);

echo $failed === 0 ? "Refund lifecycle tests passed.\n" : "{$failed} failed.\n";
exit($failed > 0 ? 1 : 0);