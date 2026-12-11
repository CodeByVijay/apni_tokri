<?php

declare(strict_types=1);

/**
 * Phase 3 concurrent: allowance capture, cancellation approve, duplicate callbacks.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-subscription-phase3-concurrent.php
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
$plan = $pdo->query('SELECT * FROM subscription_plans WHERE is_active = 1 AND id <> 6 LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, (float) $plan['price']);
$allowance = SubscriptionBasketService::dailyAllowance($snapshot);

$pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
    '98777' . substr($token, 0, 5), 'P3 CC', 'p3cc-' . strtolower($token) . '@example.invalid',
]);
$customerId = (int) $pdo->lastInsertId();
$subNumber = 'SUB-P3CC-' . $token;
$pdo->prepare(
    'INSERT INTO customer_subscriptions (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
)->execute([
    $subNumber, $customerId, (int) $plan['id'], json_encode($snapshot, JSON_UNESCAPED_UNICODE),
    (float) $plan['price'], 'pending_payment', (int) $plan['delivery_count'],
]);
$subId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO subscription_payments (customer_subscription_id, gateway, amount, currency, status, idempotency_key)
     VALUES (?, ?, ?, ?, ?, ?)'
)->execute([$subId, 'simulate', round((float) $plan['price'], 2), 'INR', 'created', 'idem_cc_' . $token]);
SubscriptionActivationService::activateFromPayment($subNumber, (float) $plan['price'], 'simulate', 'gp_' . $token, 'go_' . $token, 'idem_cc_' . $token);
SubscriptionCreditScheduleService::resolveSubscription($subId);
SubscriptionCreditScheduleService::resolveSubscription($subId);
$open = $pdo->prepare(
    "SELECT id FROM subscription_delivery_days
     WHERE customer_subscription_id = ? AND status = 'scheduled'
       AND (selection_cutoff_at IS NULL OR selection_cutoff_at > NOW())
     ORDER BY day_index LIMIT 1"
);
$open->execute([$subId]);
$dayId = (int) ($open->fetchColumn() ?: 0);
$ok($dayId > 0, 'open delivery day');
$subRow = CustomerSubscriptionRepository::findByNumberForCustomer($subNumber, $customerId);
$dayRow = SubscriptionBasketRepository::dayByIdForSubscription($dayId, $subId);
$catalogue = SubscriptionCustomerPresentation::pickerCatalogue();
$pricey = null;
foreach ($catalogue as $item) {
    $qty = (int) floor($allowance / max(0.01, (float) $item['price'])) + 2;
    if ($qty <= (int) $item['stock']) {
        $pricey = ['id' => (int) $item['id'], 'qty' => $qty];
        break;
    }
}
SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
    $dayId => ['lines' => [['variant_id' => $pricey['id'], 'qty' => $pricey['qty']]]],
], false);
$init = SubscriptionAllowancePaymentService::initiateForDay($dayId, $customerId);
$ok(!empty($init['ok']), 'allowance payment initiated' . (empty($init['error']) ? '' : ': ' . $init['error']));
$idem = (string) ($init['checkout']['idempotency_key'] ?? '');
$amount = (float) ($init['checkout']['amount_inr'] ?? 0);
$worker = $root . '/scripts/lib/concurrent_allowance_capture_worker.php';
if (!is_file($worker)) {
    file_put_contents($worker, <<<'PHP'
<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
$dayId = (int) ($argv[1] ?? 0);
$amount = (float) ($argv[2] ?? 0);
$idem = (string) ($argv[3] ?? '');
$r = SubscriptionAllowancePaymentService::completePayment($dayId, $amount, 'simulate', 'sim_' . $idem, 'ord_' . $idem, $idem);
echo json_encode($r, JSON_UNESCAPED_UNICODE);
PHP);
}
$env = [
    'APNI_TOKRI_DISPOSABLE_DB' => getenv('APNI_TOKRI_DISPOSABLE_DB') ?: '1',
    'APNI_TOKRI_TEST_DB_NAME' => (string) getenv('APNI_TOKRI_TEST_DB_NAME'),
    'APNI_TOKRI_TEST_DB_HOST' => (string) getenv('APNI_TOKRI_TEST_DB_HOST'),
    'APNI_TOKRI_TEST_DB_PORT' => (string) getenv('APNI_TOKRI_TEST_DB_PORT'),
    'APNI_TOKRI_TEST_DB_USER' => (string) getenv('APNI_TOKRI_TEST_DB_USER'),
    'APNI_TOKRI_TEST_DB_PASS' => (string) getenv('APNI_TOKRI_TEST_DB_PASS'),
];
$cmd = 'php8.3 ' . escapeshellarg($worker) . ' ' . $dayId . ' ' . $amount . ' ' . escapeshellarg($idem);
$procs = [];
$pipes = [];
for ($i = 0; $i < 2; $i++) {
    $procs[$i] = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], $root, $env);
    fclose($pipes[$i][0]);
}
$outs = [];
foreach ($procs as $i => $p) {
    $outs[$i] = json_decode(stream_get_contents($pipes[$i][1]) ?: '{}', true) ?: [];
    fclose($pipes[$i][1]);
    fclose($pipes[$i][2]);
    proc_close($p);
}
$ok(!empty($outs[0]['ok']) && !empty($outs[1]['ok']), 'concurrent allowance capture both ok');
$captured = (int) $pdo->query(
    "SELECT COUNT(*) FROM subscription_allowance_payments WHERE subscription_delivery_day_id = {$dayId} AND status = 'captured'"
)->fetchColumn();
$ok($captured === 1, 'single captured allowance payment row');

// Cancellation duplicate approve
$req = SubscriptionCancellationService::requestByCustomer($customerId, $subNumber, 'test');
$ok(!empty($req['ok']), 'cancellation requested');
$reqId = (int) ($req['request_id'] ?? 0);
$adminId = 1;
$a1 = SubscriptionCancellationService::adminApprove($reqId, $adminId, 'a');
$a2 = SubscriptionCancellationService::adminApprove($reqId, $adminId, 'b');
$ok(!empty($a1['ok']), 'first cancellation approve ok');
$ok(empty($a2['ok']), 'duplicate cancellation approve rejected');
$refundRows = (int) $pdo->query(
    "SELECT COUNT(*) FROM payment_refunds pr
     INNER JOIN subscription_payments sp ON sp.id = pr.subscription_payment_id
     WHERE sp.customer_subscription_id = {$subId}"
)->fetchColumn();
$ok($refundRows <= 1, 'at most one subscription refund row queued');

$pdo->prepare('DELETE FROM payment_refunds WHERE subscription_payment_id IN (SELECT id FROM subscription_payments WHERE customer_subscription_id = ?)')->execute([$subId]);
$pdo->prepare('DELETE FROM subscription_cancellation_requests WHERE customer_subscription_id = ?')->execute([$subId]);
$pdo->prepare('DELETE FROM subscription_allowance_payments WHERE customer_subscription_id = ?')->execute([$subId]);
$pdo->prepare('DELETE FROM customer_subscriptions WHERE id = ?')->execute([$subId]);
$pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);

echo $failed === 0 ? "Phase 3 concurrent tests passed.\n" : "{$failed} failed.\n";
exit($failed > 0 ? 1 : 0);