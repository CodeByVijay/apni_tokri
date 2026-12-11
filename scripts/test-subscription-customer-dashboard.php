<?php

declare(strict_types=1);

/**
 * Isolated customer subscription dashboard checks.
 * Simulated payment activation only. Removes SUB-CUIDASH- fixtures on exit unless --keep.
 *
 * php8.3 scripts/test-subscription-customer-dashboard.php
 * php8.3 scripts/test-subscription-customer-dashboard.php --restore <customerId> <subNumber> <dayId>
 * php8.3 scripts/test-subscription-customer-dashboard.php --cleanup
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/restore-sms-settings.php';
require_once dirname(__DIR__) . '/scripts/lib/guest-location-http.php';

if (!CommerceGateway::useDatabase()) {
    fwrite(STDERR, "Database required.\n");
    exit(1);
}

$argv = $_SERVER['argv'] ?? [];
$pdo = Database::pdo();

if (($argv[1] ?? '') === '--restore') {
    $result = SubscriptionLifecycleService::restoreDeliveryDay((int) $argv[2], (string) $argv[3], (int) $argv[4]);
    echo json_encode($result, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(0);
}

if (($argv[1] ?? '') === '--cleanup') {
    cuidashCleanup($pdo);
    echo "Cleaned SUB-CUIDASH fixtures.\n";
    exit(0);
}

$failures = 0;
$ok = static function (bool $pass, string $label) use (&$failures): void {
    echo ($pass ? 'OK  ' : 'FAIL') . ' ' . $label . PHP_EOL;
    if (!$pass) {
        $failures++;
    }
};

$keep = in_array('--keep', $argv, true);
$base = rtrim((string) (getenv('VT_HTTP_BASE') ?: 'http://localhost/veggie_tokri'), '/');
$token = strtoupper(bin2hex(random_bytes(3)));
$mobile = '98222' . str_pad((string) (hexdec(substr($token, 0, 4)) % 100000), 5, '0', STR_PAD_LEFT);
$subNumber = 'SUB-CUIDASH-' . $token;
$customerId = 0;
$subId = 0;

try {
    AppSettings::set('sms.operation_mode', OtpSmsService::MODE_TEST);
    AppSettings::set('sms.test.fixed_otp', '112233');
    cuidashCleanup($pdo);

    $plan = SubscriptionPlanRepository::findByTemplateKey('veg_7');
    if ($plan === null) {
        $plan = $pdo->query('SELECT * FROM subscription_plans WHERE is_active = 1 ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    }
    if (!$plan) {
        throw new RuntimeException('No subscription plan available.');
    }
    $snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, (float) $plan['price']);
    $snapshot['name'] = 'Customer dashboard fixture ' . $token;
    $snapshot['price_paid'] = (float) $plan['price'];
    $snapshot['delivery_count'] = (int) ($snapshot['delivery_count'] ?? $plan['delivery_count'] ?? 7);

    $pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
        $mobile,
        'Dashboard Fixture',
        'cuidash-' . strtolower($token) . '@example.invalid',
    ]);
    $customerId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO customer_subscriptions
         (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $subNumber,
        $customerId,
        (int) $plan['id'],
        json_encode($snapshot, JSON_UNESCAPED_UNICODE),
        (float) $plan['price'],
        'pending_payment',
        (int) $snapshot['delivery_count'],
    ]);
    $subId = (int) $pdo->lastInsertId();
    $idem = 'cuidash_' . strtolower($token);
    $pdo->prepare(
        'INSERT INTO subscription_payments (customer_subscription_id, gateway, amount, currency, status, idempotency_key)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$subId, 'simulate', round((float) $plan['price'], 2), 'INR', 'created', $idem]);

    $activated = SubscriptionActivationService::activateFromPayment(
        $subNumber,
        (float) $plan['price'],
        'simulate',
        'sim_' . $token,
        'order_' . $token,
        $idem,
        'evt_' . $token
    );
    $ok(!empty($activated['ok']), 'simulated payment activates subscription: ' . (string) ($activated['message'] ?? ''));
    if (empty($activated['ok'])) {
        throw new RuntimeException('Activation failed.');
    }

    $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subNumber, $customerId);
    $ok($sub !== null && (string) $sub['status'] === 'active', 'subscription is active');
    $purchased = SubscriptionCreditScheduleService::purchasedCredits($sub);
    $remaining = (int) $sub['deliveries_remaining'];
    $price = (float) $sub['price_paid'];
    $ok($remaining === $purchased && $purchased > 1, 'purchased credits match remaining after activation');
    $beforeDays = dayCount($pdo, $subId);
    $beforePay = payCount($pdo, $subId);
    $beforeOrders = orderCount($pdo, $subId);

    $days = openDays($pdo, $subId);
    $ok(count($days) >= 6, 'at least 6 deliveries are still before the selection deadline');
    $catalogue = SubscriptionCustomerPresentation::pickerCatalogue();
    $variant = null;
    $allowance = SubscriptionBasketService::dailyAllowance(CustomerSubscriptionRepository::decodeSnapshot($sub));
    foreach ($catalogue as $item) {
        if ((float) $item['price'] > 0 && (int) $item['stock'] >= 1) {
            $variant = $item;
            break;
        }
    }
    $ok($variant !== null, 'in-stock catalogue variant available for basket tests');
    if ($variant === null) {
        throw new RuntimeException('No variant.');
    }

    $draft = SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
        (int) $days[0]['id'] => ['lines' => [['variant_id' => (int) $variant['id'], 'qty' => 1]]],
    ], false);
    $ok(!empty($draft['ok']) && str_contains((string) $draft['message'], 'draft has been saved'), 'single-day draft: ' . (string) ($draft['message'] ?? ''));
    $draftRow = basketStatus($pdo, (int) $days[0]['id']);
    $ok($draftRow === 'draft', 'draft status stored');

    $confirmed = SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
        (int) $days[0]['id'] => ['lines' => [['variant_id' => (int) $variant['id'], 'qty' => 1]]],
    ], true);
    $ok(!empty($confirmed['ok']) && str_contains((string) $confirmed['message'], 'has been confirmed'), 'single-day confirm: ' . (string) ($confirmed['message'] ?? ''));
    $ok(basketStatus($pdo, (int) $days[0]['id']) === 'confirmed', 'confirmed status stored');

    $multi = SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
        (int) $days[1]['id'] => ['lines' => [['variant_id' => (int) $variant['id'], 'qty' => 1]]],
        (int) $days[2]['id'] => ['lines' => [['variant_id' => (int) $variant['id'], 'qty' => 1]]],
    ], false);
    $ok(!empty($multi['ok']) && str_contains((string) $multi['message'], '2 deliveries'), 'multi-day draft names both deliveries');

    $pricey = null;
    foreach ($catalogue as $item) {
        $qty = (int) floor($allowance / max(0.01, (float) $item['price'])) + 1;
        if ($qty >= 1 && $qty <= (int) $item['stock']) {
            $pricey = ['id' => (int) $item['id'], 'qty' => $qty];
            break;
        }
    }
    if ($pricey === null) {
        $ok(false, 'allowance exceeded case could not be built from current stock and prices');
    } else {
        $over = SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
            (int) $days[2]['id'] => ['lines' => [['variant_id' => $pricey['id'], 'qty' => $pricey['qty']]]],
        ], false);
        if (SubscriptionPhase3Schema::basketFundingReady()) {
            $ok(!empty($over['ok']), 'over allowance saves draft with additional pending (phase 3)');
            $ok(basketStatus($pdo, (int) $days[2]['id']) === 'draft', 'over allowance draft persisted');
        } else {
            $ok(empty($over['ok']) && str_contains((string) ($over['message'] ?? ''), 'exceeds your available allowance'), 'allowance exceeded message');
            $ok(basketStatus($pdo, (int) $days[2]['id']) === 'draft', 'failed allowance save leaves the previous draft');
        }
    }

    $stock = SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
        (int) $days[2]['id'] => ['lines' => [['variant_id' => 99999999, 'qty' => 1]]],
    ], false);
    $ok(empty($stock['ok']) && str_contains((string) ($stock['message'] ?? ''), 'no longer available'), 'stock unavailable message');

    $cutoffDay = (int) $days[3]['id'];
    $cutoffOriginal = (string) $pdo->query('SELECT selection_cutoff_at FROM subscription_delivery_days WHERE id = ' . $cutoffDay)->fetchColumn();
    $pdo->prepare('UPDATE subscription_delivery_days SET selection_cutoff_at = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE id = ?')->execute([$cutoffDay]);
    $closed = SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
        $cutoffDay => ['lines' => [['variant_id' => (int) $variant['id'], 'qty' => 1]]],
    ], false);
    $ok(empty($closed['ok']) && str_contains((string) ($closed['message'] ?? ''), 'selection deadline'), 'selection cutoff blocks save');
    $partial = SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
        $cutoffDay => ['lines' => [['variant_id' => (int) $variant['id'], 'qty' => 1]]],
        (int) $days[4]['id'] => ['lines' => [['variant_id' => (int) $variant['id'], 'qty' => 1]]],
    ], true);
    $ok(!empty($partial['ok']) && !empty($partial['failed']) && !empty($partial['succeeded']), 'partial confirm reports success and failure');
    $ok(str_contains((string) $partial['message'], 'selection deadline'), 'partial message names the deadline failure');
    $ok(basketStatus($pdo, (int) $days[4]['id']) === 'confirmed', 'valid date in a mixed confirm is saved');
    $ok(basketStatus($pdo, $cutoffDay) !== 'confirmed', 'closed date in a mixed confirm is not saved');
    $pdo->prepare('UPDATE subscription_delivery_days SET selection_cutoff_at = ? WHERE id = ?')->execute([$cutoffOriginal, $cutoffDay]);

    $acceptDay = (int) $days[5]['id'];
    $pdo->prepare(
        'INSERT INTO subscription_delivery_baskets (subscription_delivery_day_id, source_type, status, allowance_inr, total_inr)
         VALUES (?, \'suggested\', \'cancelled\', ?, 0)'
    )->execute([$acceptDay, $allowance]);
    $emptyAccept = SubscriptionBasketService::acceptSuggested($customerId, $subNumber, $acceptDay);
    $ok(empty($emptyAccept['ok']) && str_contains((string) ($emptyAccept['message'] ?? ''), 'isn\'t a suggested basket'), 'empty or cancelled suggestion is not accepted');
    $pdo->prepare('DELETE FROM subscription_delivery_baskets WHERE subscription_delivery_day_id = ? AND status = \'cancelled\'')->execute([$acceptDay]);
    $realAccept = SubscriptionBasketService::acceptSuggested($customerId, $subNumber, $acceptDay);
    if (!empty($realAccept['ok'])) {
        $ok(basketStatus($pdo, $acceptDay) === 'confirmed', 'accept suggested confirms when a suggestion exists');
    } else {
        $ok(str_contains((string) ($realAccept['message'] ?? ''), 'isn\'t a suggested basket'), 'accept without a real suggestion stays non-actionable');
    }

    $skipDay = (int) $days[1]['id'];
    $remainBeforeSkip = remaining($pdo, $subId);
    $scheduledBeforeSkip = SubscriptionCreditScheduleService::countScheduledDays($subId, $pdo);
    $skip = SubscriptionLifecycleService::skipDeliveryDay($customerId, $subNumber, $skipDay);
    $ok(!empty($skip['ok']), 'skip succeeds: ' . (string) ($skip['message'] ?? ''));
    $ok(remaining($pdo, $subId) === $remainBeforeSkip, 'skip does not deduct a delivery credit');
    $ok((float) pricePaid($pdo, $subId) === $price, 'skip does not charge');
    $ok(payCount($pdo, $subId) === $beforePay && orderCount($pdo, $subId) === $beforeOrders, 'skip creates no payment or order');
    $ok(dayStatus($pdo, $skipDay) === 'skipped', 'skipped delivery remains on the schedule');
    $skipAgain = SubscriptionLifecycleService::skipDeliveryDay($customerId, $subNumber, $skipDay);
    $ok(!empty($skipAgain['ok']) && dayStatus($pdo, $skipDay) === 'skipped', 'repeated skip is idempotent');
    $ok((int) $pdo->query('SELECT COUNT(*) FROM subscription_skips WHERE subscription_delivery_day_id = ' . $skipDay)->fetchColumn() === 1, 'repeated skip does not duplicate the skip record');
    $scheduledAfterSkip = SubscriptionCreditScheduleService::countScheduledDays($subId, $pdo);
    $ok($scheduledAfterSkip === $scheduledBeforeSkip, 'skip keeps scheduled delivery count aligned with credits');

    $restore = SubscriptionLifecycleService::restoreDeliveryDay($customerId, $subNumber, $skipDay);
    $ok(!empty($restore['ok']) && str_contains((string) ($restore['message'] ?? ''), 'restored successfully'), 'restore before cutoff: ' . (string) ($restore['message'] ?? ''));
    $ok(dayStatus($pdo, $skipDay) === 'scheduled', 'restored day is scheduled again');
    $ok((int) $pdo->query('SELECT COUNT(*) FROM subscription_skips WHERE subscription_delivery_day_id = ' . $skipDay)->fetchColumn() === 0, 'restore removes the skip record');
    $ok(SubscriptionCreditScheduleService::countScheduledDays($subId, $pdo) === $scheduledBeforeSkip, 'restore does not leave an extra delivery');
    $ok(remaining($pdo, $subId) === $remainBeforeSkip && (float) pricePaid($pdo, $subId) === $price, 'restore does not change credits or price');
    $ok(dayCount($pdo, $subId) === $beforeDays, 'restore removes the replacement day');
    $restoreAgain = SubscriptionLifecycleService::restoreDeliveryDay($customerId, $subNumber, $skipDay);
    $ok(!empty($restoreAgain['ok']) && !empty($restoreAgain['already_restored']), 'repeated restore is idempotent');
    $ok(dayCount($pdo, $subId) === $beforeDays && remaining($pdo, $subId) === $remainBeforeSkip, 'repeated restore does not duplicate deliveries or credits');

    $skip2 = SubscriptionLifecycleService::skipDeliveryDay($customerId, $subNumber, $skipDay);
    $ok(!empty($skip2['ok']), 'skip again before replacement-lock test');
    $carryId = (int) $pdo->query('SELECT carry_forward_day_id FROM subscription_skips WHERE subscription_delivery_day_id = ' . $skipDay)->fetchColumn();
    $ok($carryId > 0, 'skip recorded a replacement delivery');
    $lockedBasket = SubscriptionBasketService::saveCustomerDays($customerId, $subNumber, [
        $carryId => ['lines' => [['variant_id' => (int) $variant['id'], 'qty' => 1]]],
    ], true);
    $ok(!empty($lockedBasket['ok']), 'replacement basket can be confirmed');
    $blocked = SubscriptionLifecycleService::restoreDeliveryDay($customerId, $subNumber, $skipDay);
    $ok(empty($blocked['ok']) && str_contains((string) ($blocked['message'] ?? ''), 'cannot safely be reversed'), 'restore rejected when replacement is confirmed: ' . (string) ($blocked['message'] ?? ''));
    $ok(dayStatus($pdo, $skipDay) === 'skipped' && dayStatus($pdo, $carryId) === 'scheduled', 'rejected restore leaves both days unchanged');
    $ok(remaining($pdo, $subId) === $remainBeforeSkip, 'rejected restore does not change credits');

    $pdo->prepare("UPDATE subscription_delivery_baskets SET status = 'suggested', source_type = 'suggested' WHERE subscription_delivery_day_id = ?")->execute([$carryId]);
    $pdo->prepare('UPDATE subscription_delivery_days SET basket_status = \'suggested\' WHERE id = ?')->execute([$carryId]);
    $pdo->prepare('UPDATE subscription_delivery_days SET selection_cutoff_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = ?')->execute([$skipDay]);
    $late = SubscriptionLifecycleService::restoreDeliveryDay($customerId, $subNumber, $skipDay);
    $ok(empty($late['ok']) && str_contains((string) ($late['message'] ?? ''), 'selection deadline has passed'), 'restore rejected after cutoff');
    $ok(dayStatus($pdo, $skipDay) === 'skipped', 'late restore does not unskip');
    $futureCutoff = (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i:s');
    $pdo->prepare('UPDATE subscription_delivery_days SET selection_cutoff_at = ? WHERE id = ?')->execute([$futureCutoff, $skipDay]);
    $restoredLate = SubscriptionLifecycleService::restoreDeliveryDay($customerId, $subNumber, $skipDay);
    $ok(!empty($restoredLate['ok']), 'restore succeeds again once the deadline is still open and the replacement is only a suggestion');
    $ok(remaining($pdo, $subId) === $remainBeforeSkip && dayCount($pdo, $subId) === $beforeDays, 'credit and delivery counts match the purchased entitlement');

    $skip3Day = (int) $days[2]['id'];
    if (dayStatus($pdo, $skip3Day) !== 'scheduled') {
        $skip3Day = $cutoffDay;
    }
    $skip3 = SubscriptionLifecycleService::skipDeliveryDay($customerId, $subNumber, $skip3Day);
    $ok(!empty($skip3['ok']), 'skip for concurrent restore');
    $cmd = 'php8.3 ' . escapeshellarg(__FILE__) . ' --restore ' . $customerId . ' ' . escapeshellarg($subNumber) . ' ' . $skip3Day;
    $procs = [];
    foreach ([0, 1] as $i) {
        $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }
    $concurrent = [];
    foreach ($procs as $i => $proc) {
        $concurrent[$i] = stream_get_contents($pipes[$i][1]);
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        proc_close($proc);
    }
    $decoded = array_map(static fn (string $raw): array => json_decode($raw, true) ?: [], $concurrent);
    $ok(!empty($decoded[0]['ok']) && !empty($decoded[1]['ok']), 'concurrent restores both return success');
    $ok(dayStatus($pdo, $skip3Day) === 'scheduled', 'concurrent restore leaves one scheduled delivery');
    $ok((int) $pdo->query('SELECT COUNT(*) FROM subscription_skips WHERE subscription_delivery_day_id = ' . $skip3Day)->fetchColumn() === 0, 'concurrent restore leaves a single skip outcome');

    $otherMobile = '98333' . substr($mobile, -5);
    $pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$otherMobile]);
    $pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
        $otherMobile,
        'Other Fixture',
        'cuidash-other-' . strtolower($token) . '@example.invalid',
    ]);
    $otherId = (int) $pdo->lastInsertId();
    $foreignSkip = SubscriptionLifecycleService::skipDeliveryDay($otherId, $subNumber, (int) $days[0]['id']);
    $foreignRestore = SubscriptionLifecycleService::restoreDeliveryDay($otherId, $subNumber, $skipDay);
    $ok(empty($foreignSkip['ok']) && empty($foreignRestore['ok']), 'another customer cannot skip or restore this subscription');
    $ok(remaining($pdo, $subId) === $remainBeforeSkip, 'unauthorized calls do not change credits');

    if (getenv('APNI_TOKRI_DISPOSABLE_DB') === '1') {
        $expectedDb = (string) getenv('APNI_TOKRI_TEST_DB_NAME');
        $cliDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $ok($cliDb === $expectedDb, 'CLI uses disposable database ' . $expectedDb);
        require_once dirname(__DIR__) . '/scripts/lib/guest-location-http.php';
        $probe = glHttp($base . '/ajax/health/test-db-identity.php', 'GET', [], '', '', false);
        $probeJson = json_decode($probe['body'], true);
        $httpDb = is_array($probeJson) ? (string) ($probeJson['database'] ?? '') : '';
        $ok($probe['code'] === 200 && $httpDb === $expectedDb, 'HTTP uses same disposable database as CLI');
    }

    $jar = sys_get_temp_dir() . '/at-cuidash-' . getmypid() . '.jar';
    @unlink($jar);
    $pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile = ?')->execute([$mobile]);
    $login = glHttp($base . '/login', 'GET', [], '', $jar, false);
    $csrf = glCsrf($login['body']);
    glHttp($base . '/login', 'POST', ['mobile' => $mobile], $csrf, $jar, false);
    $verify = glHttp($base . '/verify-otp', 'GET', [], '', $jar, false);
    $csrfV = glCsrf($verify['body']);
    $otp = glHttp($base . '/verify-otp', 'POST', ['otp' => '112233', 'remember' => '0'], $csrfV, $jar, false);
    $ok($otp['code'] === 302 || $otp['code'] === 200, 'fixture customer OTP login');
    $page = glHttp($base . '/subscription-details?sub=' . rawurlencode($subNumber), 'GET', [], '', $jar, false);
    $body = $page['body'];
    $ok($page['code'] === 200 && str_contains($body, 'at-subdash'), 'dashboard page loads');
    $ok(str_contains($body, 'Remaining credits') && str_contains($body, (string) remaining($pdo, $subId)), 'dashboard shows remaining credits');
    $ok(str_contains($body, 'Schedule horizon') && str_contains($body, 'not an expiry'), 'horizon is not described as an expiry');
    $ok(str_contains($body, 'Save basket draft') && str_contains($body, 'Confirm basket') && str_contains($body, 'Skip delivery'), 'customer action labels are present');
    $ok(str_contains($body, 'Skip this delivery?') && str_contains($body, 'Keep delivery') && str_contains($body, 'Yes, skip delivery'), 'skip confirmation dialog is in the page');
    $ok(str_contains($body, 'Restore this delivery?'), 'restore confirmation dialog is in the page');
    $ok(!str_contains($body, 'configure admin menu') && !str_contains($body, 'alert(') && !str_contains($body, 'confirm('), 'admin copy and native dialogs are absent');
    $ok(str_contains($body, 'Select all eligible dates') && str_contains($body, 'Clear selection'), 'multi-day selection controls are present');
    $pageCsrf = glCsrf($body);
    $guestJar = sys_get_temp_dir() . '/at-cuidash-guest-' . getmypid() . '.jar';
    @unlink($guestJar);
    $guestPage = glHttp($base . '/login', 'GET', [], '', $guestJar, false);
    $guest = glHttp($base . '/ajax/subscription/lifecycle.php', 'POST', [
        'action' => 'restore',
        'subscription_number' => $subNumber,
        'day_id' => (string) $skipDay,
    ], glCsrf($guestPage['body']), $guestJar, true);
    $guestJson = json_decode($guest['body'], true);
    $ok($guest['code'] === 401 && empty($guestJson['success']), 'logged-out restore is rejected');
    $network = glHttp('http://127.0.0.1:9/ajax/subscription/lifecycle.php', 'POST', ['action' => 'skip'], '', $jar, true);
    $ok($network['code'] === 0, 'unreachable request fails so the client can retry');
    $js = (string) file_get_contents(dirname(__DIR__) . '/assets/js/subscription-detail.js');
    $ok(str_contains($js, 'complete your request') && str_contains($js, 'is-loading') && str_contains($js, 'if (busy)'), 'client shows network failure, loading state, and duplicate-submit guard');

    $reload = glHttp($base . '/subscription-details?sub=' . rawurlencode($subNumber), 'GET', [], '', $jar, false);
    $ok(str_contains($reload['body'], (string) remaining($pdo, $subId)), 'summary still matches credits after reload');
    $ok($pageCsrf !== '', 'page exposes a CSRF token for actions');

    $summary = [
        'base' => $base,
        'mobile' => $mobile,
        'otp' => '112233',
        'subscription_number' => $subNumber,
        'url' => $base . '/subscription-details?sub=' . rawurlencode($subNumber),
        'remaining' => remaining($pdo, $subId),
        'purchased' => $purchased,
    ];
    file_put_contents(sys_get_temp_dir() . '/at-cuidash-fixture.json', json_encode($summary, JSON_PRETTY_PRINT));
    echo 'Fixture ' . $subNumber . ' remaining ' . remaining($pdo, $subId) . PHP_EOL;
} catch (Throwable $e) {
    $ok(false, 'exception: ' . $e->getMessage());
} finally {
    if (!$keep) {
        cuidashCleanup($pdo);
        @unlink(sys_get_temp_dir() . '/at-cuidash-fixture.json');
    }
}

echo $failures === 0 ? "All customer subscription dashboard checks passed.\n" : ($failures . " checks failed.\n");
exit($failures === 0 ? 0 : 1);

function cuidashCleanup(PDO $pdo): void
{
    $pdo->prepare('DELETE FROM customer_subscriptions WHERE subscription_number LIKE ?')->execute(['SUB-CUIDASH-%']);
    $pdo->prepare('DELETE FROM customers WHERE email LIKE ?')->execute(['cuidash-%@example.invalid']);
}

function dayCount(PDO $pdo, int $subId): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM subscription_delivery_days WHERE customer_subscription_id = ?');
    $stmt->execute([$subId]);

    return (int) $stmt->fetchColumn();
}

function payCount(PDO $pdo, int $subId): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM subscription_payments WHERE customer_subscription_id = ?');
    $stmt->execute([$subId]);

    return (int) $stmt->fetchColumn();
}

function orderCount(PDO $pdo, int $subId): int
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM orders o
         INNER JOIN subscription_delivery_days d ON d.id = o.subscription_delivery_day_id
         WHERE d.customer_subscription_id = ?'
    );
    $stmt->execute([$subId]);

    return (int) $stmt->fetchColumn();
}

/** @return list<array<string, mixed>> */
function openDays(PDO $pdo, int $subId): array
{
    $stmt = $pdo->prepare(
        "SELECT * FROM subscription_delivery_days
         WHERE customer_subscription_id = ? AND status = 'scheduled'
           AND (selection_cutoff_at IS NULL OR selection_cutoff_at > NOW())
         ORDER BY day_index ASC"
    );
    $stmt->execute([$subId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function basketStatus(PDO $pdo, int $dayId): string
{
    $stmt = $pdo->prepare('SELECT status FROM subscription_delivery_baskets WHERE subscription_delivery_day_id = ? LIMIT 1');
    $stmt->execute([$dayId]);

    return (string) ($stmt->fetchColumn() ?: '');
}

function dayStatus(PDO $pdo, int $dayId): string
{
    $stmt = $pdo->prepare('SELECT status FROM subscription_delivery_days WHERE id = ?');
    $stmt->execute([$dayId]);

    return (string) ($stmt->fetchColumn() ?: '');
}

function remaining(PDO $pdo, int $subId): int
{
    $stmt = $pdo->prepare('SELECT deliveries_remaining FROM customer_subscriptions WHERE id = ?');
    $stmt->execute([$subId]);

    return (int) $stmt->fetchColumn();
}

function pricePaid(PDO $pdo, int $subId): float
{
    $stmt = $pdo->prepare('SELECT price_paid FROM customer_subscriptions WHERE id = ?');
    $stmt->execute([$subId]);

    return (float) $stmt->fetchColumn();
}
