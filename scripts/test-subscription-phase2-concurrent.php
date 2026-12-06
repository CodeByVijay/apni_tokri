<?php

declare(strict_types=1);

/**
 * Concurrent subscription payment activation + cron resume (no duplicate side effects).
 *
 * php scripts/run-in-disposable-db.php scripts/test-subscription-phase2-concurrent.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/restore-sms-settings.php';
require_once __DIR__ . '/lib/test_script_safety.php';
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

AppSettings::set('sms.operation_mode', OtpSmsService::MODE_TEST);

$plan = $pdo->query('SELECT * FROM subscription_plans WHERE is_active = 1 AND id <> 6 ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
if ($plan === false) {
    fwrite(STDERR, "No plan for concurrent test.\n");
    exit(2);
}

try {
    // --- Concurrent payment completion ---
    $pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
        '98666' . substr($token, 0, 5),
        'Concurrent Pay',
        'conpay-' . strtolower($token) . '@example.invalid',
    ]);
    $customerId = (int) $pdo->lastInsertId();
    $subNumber = 'SUB-CCPAY-' . $token;
    $price = round((float) $plan['price'], 2);
    $snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, $price);
    $pdo->prepare(
        'INSERT INTO customer_subscriptions (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $subNumber,
        $customerId,
        (int) $plan['id'],
        json_encode($snapshot, JSON_UNESCAPED_UNICODE),
        $price,
        'pending_payment',
        (int) $plan['delivery_count'],
    ]);
    $subId = (int) $pdo->lastInsertId();
    $idem = 'ccp_' . strtolower($token);
    $pdo->prepare(
        'INSERT INTO subscription_payments (customer_subscription_id, gateway, amount, currency, status, idempotency_key)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$subId, 'simulate', $price, 'INR', 'created', $idem]);

    $worker = dirname(__DIR__) . '/scripts/lib/concurrent_activate_worker.php';
    $cmd = 'php8.3 ' . escapeshellarg($worker) . ' ' . escapeshellarg($subNumber) . ' ' . escapeshellarg($idem);
    $env = [
        'APNI_TOKRI_DISPOSABLE_DB' => getenv('APNI_TOKRI_DISPOSABLE_DB') ?: '1',
        'APNI_TOKRI_TEST_DB_NAME' => (string) getenv('APNI_TOKRI_TEST_DB_NAME'),
        'APNI_TOKRI_TEST_DB_HOST' => (string) getenv('APNI_TOKRI_TEST_DB_HOST'),
        'APNI_TOKRI_TEST_DB_PORT' => (string) getenv('APNI_TOKRI_TEST_DB_PORT'),
        'APNI_TOKRI_TEST_DB_USER' => (string) getenv('APNI_TOKRI_TEST_DB_USER'),
        'APNI_TOKRI_TEST_DB_PASS' => (string) getenv('APNI_TOKRI_TEST_DB_PASS'),
    ];
    $procs = [];
    $pipes = [];
    for ($i = 0; $i < 2; $i++) {
        $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $procs[$i] = proc_open($cmd, $descriptor, $pipes[$i], dirname(__DIR__), $env);
        fclose($pipes[$i][0]);
    }
    $outputs = [];
    foreach ($procs as $i => $proc) {
        $outputs[$i] = stream_get_contents($pipes[$i][1]);
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        proc_close($proc);
    }
    $decoded = array_map(static fn (string $raw): array => json_decode($raw, true) ?: [], $outputs);
    $ok(!empty($decoded[0]['ok']) && !empty($decoded[1]['ok']), 'concurrent activateFromPayment both succeed');
    $activeCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM customer_subscriptions WHERE id = {$subId} AND status = 'active'"
    )->fetchColumn();
    $ok($activeCount === 1, 'single active subscription row');
    $payCaptured = (int) $pdo->query(
        "SELECT COUNT(*) FROM subscription_payments WHERE customer_subscription_id = {$subId} AND status = 'captured'"
    )->fetchColumn();
    $ok($payCaptured === 1, 'single captured subscription payment');
    $days = (int) $pdo->query(
        'SELECT COUNT(*) FROM subscription_delivery_days WHERE customer_subscription_id = ' . $subId
    )->fetchColumn();
    $expectedDays = (int) ($snapshot['delivery_count'] ?? $plan['delivery_count']);
    $ok($days === $expectedDays, 'delivery days generated once (' . $expectedDays . ')');
    $prepaidOrders = (int) $pdo->query(
        "SELECT COUNT(*) FROM orders o
         INNER JOIN subscription_delivery_days d ON d.id = o.subscription_delivery_day_id
         WHERE d.customer_subscription_id = {$subId}"
    )->fetchColumn();
    $ok($prepaidOrders === 0, 'no prepaid fulfilment orders at activation');

    $credits = (int) $pdo->query('SELECT deliveries_remaining FROM customer_subscriptions WHERE id = ' . $subId)->fetchColumn();
    $ok($credits === $expectedDays, 'deliveries_remaining matches purchased credits once');

    // --- Concurrent cron resume ---
    if (!SubscriptionCreditScheduleService::pauseColumnsReady()) {
        $ok(true, 'SKIP concurrent cron (pause columns absent)');
    } else {
        $pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
            '98777' . substr($token, 0, 5),
            'Concurrent Cron',
            'concron-' . strtolower($token) . '@example.invalid',
        ]);
        $cronCustomer = (int) $pdo->lastInsertId();
        $cronSub = 'SUB-CCRON-' . $token;
        $snap2 = SubscriptionPlanRepository::toSnapshotArray($plan, $price);
        $snap2['skip_pause_policy_json'] = array_merge(
            is_array($snap2['skip_pause_policy_json'] ?? null) ? $snap2['skip_pause_policy_json'] : [],
            ['pause_allowed' => 1, 'max_skips' => 0]
        );
        $pdo->prepare(
            'INSERT INTO customer_subscriptions (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$cronSub, $cronCustomer, (int) $plan['id'], json_encode($snap2, JSON_UNESCAPED_UNICODE), $price, 'active', 3]);
        $cronSubId = (int) $pdo->lastInsertId();
        $tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
        $pauseStart = (new DateTimeImmutable('now', $tz))->modify('-2 days')->format('Y-m-d');
        $resumeOn = (new DateTimeImmutable('now', $tz))->modify('-1 day')->format('Y-m-d');
        $dayIns = $pdo->prepare(
            'INSERT INTO subscription_delivery_days (customer_subscription_id, delivery_date, day_index, status, basket_status, fulfilment_status)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        for ($d = 0; $d < 5; $d++) {
            $ymd = (new DateTimeImmutable('now', $tz))->modify('-' . (4 - $d) . ' days')->format('Y-m-d');
            $dayIns->execute([$cronSubId, $ymd, $d + 1, 'scheduled', 'none', 'none']);
        }
        $pause = SubscriptionLifecycleService::pauseWithDates($cronCustomer, $cronSub, $pauseStart, $resumeOn, 'concurrent cron');
        $ok(!empty($pause['ok']), 'pause fixture for concurrent cron: ' . (string) ($pause['message'] ?? 'ok'));
        $remainBefore = (int) $pdo->query('SELECT deliveries_remaining FROM customer_subscriptions WHERE id = ' . $cronSubId)->fetchColumn();

        $cronWorker = dirname(__DIR__) . '/scripts/lib/concurrent_cron_worker.php';
        $cronCmd = 'php8.3 ' . escapeshellarg($cronWorker) . ' ' . (int) $cronSubId;
        for ($i = 0; $i < 2; $i++) {
            $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $cprocs[$i] = proc_open($cronCmd, $descriptor, $cpipes[$i], dirname(__DIR__), $env);
            fclose($cpipes[$i][0]);
        }
        foreach ($cprocs as $i => $proc) {
            stream_get_contents($cpipes[$i][1]);
            fclose($cpipes[$i][1]);
            fclose($cpipes[$i][2]);
            proc_close($proc);
        }
        $status = (string) $pdo->query('SELECT status FROM customer_subscriptions WHERE id = ' . $cronSubId)->fetchColumn();
        $ok($status === 'active', 'concurrent cron leaves subscription active');
        $remainAfter = (int) $pdo->query('SELECT deliveries_remaining FROM customer_subscriptions WHERE id = ' . $cronSubId)->fetchColumn();
        $ok($remainAfter === $remainBefore, 'concurrent cron does not double credit deduction');

        $pdo->prepare('DELETE FROM customer_subscriptions WHERE id = ?')->execute([$cronSubId]);
        $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$cronCustomer]);
    }

    $pdo->prepare('DELETE FROM subscription_delivery_days WHERE customer_subscription_id = ?')->execute([$subId]);
    $pdo->prepare('DELETE FROM subscription_payments WHERE customer_subscription_id = ?')->execute([$subId]);
    $pdo->prepare('DELETE FROM customer_subscriptions WHERE id = ?')->execute([$subId]);
    $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);

    test_subscription_plan_id_6_untouched($pdo, $ok);
} catch (Throwable $e) {
    $ok(false, 'exception: ' . $e->getMessage());
}

echo ($failed === 0 ? 'Concurrent subscription tests passed (' . $passed . ').' : $failed . ' failed, ' . $passed . ' passed.') . PHP_EOL;
exit($failed === 0 ? 0 : 1);