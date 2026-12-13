<?php

declare(strict_types=1);

/** Mocked transport and real MySQL. Run using scripts/run-in-disposable-db.php. */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';

TestScriptSafety::assertDisposableDatabaseOrAbort();
$pdo = Database::pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== AppEnvironment::databaseName()) {
    throw new RuntimeException('Test database mismatch.');
}

$checks = 0;
function trackingCheck(bool $passed, string $label): void
{
    if (!$passed) {
        throw new RuntimeException('FAIL ' . $label);
    }
    $GLOBALS['checks']++;
    echo "PASS {$label}\n";
}

function trackingEnvironment(string $env, ?string $databaseRole = null): void
{
    $config = $GLOBALS['config'];
    $config['app']['env'] = $env;
    $config['database']['role'] = $databaseRole ?? ($env === 'production' ? 'production' : 'development');
    App::setConfig($config);
}

function trackingCookie(bool $allowed, ?int $timestamp = null): void
{
    $_COOKIE[MetaConsent::COOKIE_NAME] = rtrim(strtr(base64_encode(json_encode([
        'v' => MetaConsent::POLICY_VERSION, 't' => $timestamp ?? time(), 'a' => false, 'm' => $allowed,
    ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
}

function trackingDecision(int $customer, bool $allowed): void
{
    $_SESSION['meta_marketing_grant'] = MetaConsent::saveMarketingDecision($customer, $allowed);
    trackingCookie($allowed);
}

function trackingRow(array $fixture): ?array
{
    $stmt = Database::pdo()->prepare('SELECT * FROM meta_capi_events WHERE order_id = ?');
    $stmt->execute([$fixture['id']]);
    return $stmt->fetch() ?: null;
}

function trackingFixture(string $gateway, string $mode, bool $failed = false): array
{
    $pdo = Database::pdo();
    $number = 'MT' . bin2hex(random_bytes(7));
    $customer = $GLOBALS['customer'];
    $address = $GLOBALS['address'];
    $variant = $GLOBALS['variant'];
    $meta = json_decode(MetaCapi::checkoutTrackingSnapshot() ?? '{}', true);
    $meta['notes_test'] = 'preserve other metadata';
    $pdo->prepare(
        "INSERT INTO orders (order_number, order_source, customer_id, customer_address_id, status,
         subtotal, discount_total, delivery_fee, grand_total, payment_status, delivery_slot,
         delivery_zone_id, admin_meta_json)
         VALUES (?, 'storefront', ?, ?, 'pending_payment', 100, 0, 0, 100, ?, 'tomorrow', ?, ?)"
    )->execute([$number, $customer, $address, $failed ? 'failed' : 'pending', $GLOBALS['zone'], json_encode($meta)]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare(
        "INSERT INTO order_items (order_id, variant_id, product_name, variant_name, sku, quantity, unit_price, line_total)
         VALUES (?, ?, 'Test product', '500 g', 'NOT-THE-RETAILER-ID', 1, 100, 100)"
    )->execute([$id, $variant]);
    $pdo->prepare(
        "INSERT INTO payments (order_id, gateway, gateway_order_id, idempotency_key, amount, currency, status, metadata_json)
         VALUES (?, ?, ?, ?, 100, 'INR', ?, ?)"
    )->execute([$id, $gateway, 'gw_' . $number, 'idem_' . $number, $failed ? 'failed' : 'pending',
        json_encode(['payment_environment' => $mode])]);

    return ['number' => $number, 'id' => $id, 'gateway' => $gateway, 'payment_id' => (int) $pdo->lastInsertId()];
}

function trackingComplete(array $fixture, ?string $verified = null): array
{
    $number = $fixture['number'];
    $result = PaymentService::completePayment(
        $number, $fixture['gateway'], 'paid_' . $number, 'gw_' . $number, 100, 'INR', 'idem_' . $number, 'evt_' . $number, $verified
    );
    if (empty($result['ok'])) {
        throw new RuntimeException('Fixture payment failed: ' . ($result['message'] ?? 'unknown'));
    }
    return $result;
}

$config = App::config();
$child = $argv[1] ?? '';
if ($child !== '') {
    $path = $argv[2];
    $config['encryption']['master_key_path'] = $path;
    $config['app']['base_url'] = 'https://tracking.example.test';
    $config['meta_tracking'] = ['production_dataset_id' => MetaAdsSettings::WEBSITE_DATASET_ID, 'test_dataset_id' => '987654321'];
    trackingEnvironment('staging');
    if ($child === '--worker') {
        PaymentHttp::$testHandler = static function () use ($path): array {
            file_put_contents($path . '-transport', "attempt\n", FILE_APPEND | LOCK_EX);
            usleep(500_000);
            return ['status' => 200, 'json' => ['events_received' => 1]];
        };
        echo json_encode(MetaCapi::processDue(), JSON_THROW_ON_ERROR);
        exit;
    }
    PaymentHttp::$testHandler = static function (): array {
        throw new RuntimeException('Unexpected outbound call during payment race.');
    };
    $fixture = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
    $number = $fixture['number'];
    if ($child === '--webhook') {
        $result = PaymentService::handleRazorpayWebhook(['event' => 'payment.captured', 'payload' => [
            'payment' => ['entity' => ['id' => 'paid_' . $number, 'order_id' => 'gw_' . $number,
                'status' => 'captured', 'amount' => 10000, 'currency' => 'INR']],
        ]], 'webhook_' . $number);
    } elseif ($child === '--complete') {
        $result = trackingComplete($fixture);
    } else {
        exit(2);
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}

function trackingStartChild(string $action, string $key, array $fixture = []): array
{
    $process = proc_open(
        [PHP_BINARY, __FILE__, $action, $key, json_encode($fixture, JSON_THROW_ON_ERROR)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch tracking fixture process.');
    }
    return [$process, $pipes];
}

function trackingFinishChild(array $child): array
{
    [$process, $pipes] = $child;
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Tracking fixture process failed: ' . $error . $output);
    }
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

function trackingWait(callable $ready): void
{
    $end = hrtime(true) + 5_000_000_000;
    do {
        if ($ready()) {
            return;
        }
        usleep(20_000);
    } while (hrtime(true) < $end);
    throw new RuntimeException('Timed out waiting for tracking fixture.');
}

$config = App::config();
$key = tempnam(sys_get_temp_dir(), 'meta-test-key-');
file_put_contents($key, random_bytes(32));
chmod($key, 0600);
$invoices = $key . '-invoices';
mkdir($invoices, 0700);
register_shutdown_function(static function () use ($key, $invoices): void {
    if (is_file($key . '-transport')) {
        unlink($key . '-transport');
    }
    unlink($key);
    rmdir($invoices);
});
$config['encryption']['master_key_path'] = $key;
$config['storage']['invoices_path'] = $invoices;
$config['app']['base_url'] = 'https://tracking.example.test';
$config['meta_tracking'] = ['production_dataset_id' => MetaAdsSettings::WEBSITE_DATASET_ID, 'test_dataset_id' => '987654321'];

trackingEnvironment('development');
trackingCheck(MetaCapi::tableReady(), 'clean-install tracking schema');
trackingCheck(MetaAdsSettings::mode() === 'disabled', 'safe default tracking mode');
trackingCheck(!MetaAdsSettings::destinationAllowed('production', MetaAdsSettings::WEBSITE_DATASET_ID, null), 'development blocks production');
trackingCheck(!MetaAdsSettings::destinationAllowed('test', '987654321', 'TEST45678'), 'development blocks test delivery');
trackingEnvironment('staging');
trackingCheck(!MetaAdsSettings::destinationAllowed('production', MetaAdsSettings::WEBSITE_DATASET_ID, null), 'staging blocks production');
trackingCheck(!MetaAdsSettings::destinationAllowed('test', MetaAdsSettings::WEBSITE_DATASET_ID, 'TEST45678'), 'test code cannot select production dataset');
trackingCheck(!MetaAdsSettings::destinationAllowed('test', '987654321', null), 'test mode requires test code');
trackingEnvironment('testing');
trackingCheck(MetaAdsSettings::destinationAllowed('test', '987654321', 'TEST45678'), 'explicit testing environment accepts pinned test dataset');
trackingEnvironment('production', 'development');
trackingCheck(!MetaAdsSettings::destinationAllowed('production', MetaAdsSettings::WEBSITE_DATASET_ID, null), 'production mode requires the production database role');
trackingEnvironment('production');
trackingCheck(!MetaAdsSettings::destinationAllowed('test', '987654321', 'TEST45678'), 'production blocks test delivery');
trackingCheck(!MetaAdsSettings::destinationAllowed('production', MetaAdsSettings::WEBSITE_DATASET_ID, 'TEST45678'), 'production requires no test code');
trackingEnvironment('staging');

$pdo->exec("INSERT INTO customers (mobile, name, email, is_active) VALUES ('9700012345', 'Meta test', 'fixture@example.test', 1)");
$customer = (int) $pdo->lastInsertId();
$_SESSION['customer_id'] = $customer;
$_SERVER['HTTP_USER_AGENT'] = 'TrackingFixture/1.0';
$pdo->prepare("INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default)
    VALUES (?, 'Home', 'Test road', 'Indore', 'Madhya Pradesh', '452001', 1)")->execute([$customer]);
$address = (int) $pdo->lastInsertId();
$zone = (int) $pdo->query("SELECT id FROM delivery_zones WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
if (!$zone) {
    throw new RuntimeException('Fixture requires a delivery zone.');
}
$pdo->prepare("UPDATE delivery_zones SET match_value = ?, minimum_order_amount = 0 WHERE id = ?")->execute(['452001', $zone]);
$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
$variant = (int) $pdo->query('SELECT MIN(id) FROM product_variants WHERE is_active = 1')->fetchColumn();
$pdo->prepare('UPDATE product_variants SET weight_kg = 0.5, stock_qty = 500 WHERE id = ?')->execute([$variant]);

$transportCalls = [];
$response = ['status' => 200, 'json' => ['events_received' => 1]];
PaymentHttp::$testHandler = static function (string $method, string $url, array $body) use (&$transportCalls, &$response): array {
    $transportCalls[] = [$url, $body];
    return $response;
};
AppSettings::set(MetaAdsSettings::KEY_TRACKING_MODE, 'test');
AppSettings::set(MetaAdsSettings::KEY_CAPI_ENABLED, '1');
AppSettings::set(MetaAdsSettings::KEY_DATASET_ID, '987654321');
AppSettings::set(MetaAdsSettings::KEY_TEST_EVENT_CODE, 'TEST45678');
AppSettings::set(MetaAdsSettings::KEY_CAPI_ACCESS_TOKEN, 'synthetic-fixture-token-0123', true);

trackingCookie(true);
trackingCheck(MetaCapi::checkoutTrackingSnapshot() === null, 'browser cookie alone cannot grant CAPI consent');
trackingDecision($customer, false);
trackingCheck(MetaCapi::checkoutTrackingSnapshot() === null, 'denial collects no checkout context');
trackingDecision($customer, true);
trackingCookie(true, time() - MetaConsent::TTL_SECONDS - 1);
trackingCheck(MetaCapi::checkoutTrackingSnapshot() === null, 'expired browser consent collects no context');
trackingCookie(true);
$fixture = trackingFixture('cashfree', 'sandbox');
trackingComplete($fixture);
trackingCheck($transportCalls === [], 'real payment completion performs no outbound Meta I/O');
trackingCheck(!empty(trackingComplete($fixture)['idempotent']), 'duplicate payment completion remains idempotent');
$row = trackingRow($fixture);
trackingCheck($row['status'] === 'pending' && $row['event_id'] === MetaPixel::purchaseEventId($fixture['number']), 'one pending immutable Purchase ID');
trackingCheck((int) $pdo->query("SELECT JSON_CONTAINS_PATH(admin_meta_json, 'one', '$.meta_tracking')
    FROM orders WHERE id = " . $fixture['id'])->fetchColumn() === 0, 'capture scrubs order tracking context');
$event = json_decode($row['payload_json'], true);
trackingCheck($event['custom_data']['content_ids'] === ['v' . $variant]
    && $event['custom_data']['value'] === 100 && $event['custom_data']['currency'] === 'INR', 'canonical item identifiers and captured amount');
trackingCheck(!str_contains($row['payload_json'], 'fixture@example.test') && !str_contains($row['payload_json'], $fixture['number']),
    'outbox excludes raw contact details and order number from payload');
trackingCheck(MetaCapi::processDue()['sent'] === 1, 'worker accepts explicit positive response');
trackingCheck(str_ends_with($transportCalls[0][0], '/987654321/events') && $transportCalls[0][1]['test_event_code'] === 'TEST45678',
    'captured dataset and test code honored');

$fixture = trackingFixture('cashfree', 'sandbox', true);
trackingComplete($fixture);
$response = ['status' => 200, 'json' => ['events_received' => 0]];
MetaCapi::processDue();
$row = trackingRow($fixture);
trackingCheck($row['status'] === 'failed' && $row['attempts'] === 1 && strtotime($row['next_attempt_at']) > time()
    && !isset(json_decode($row['payload_json'], true)['scrubbed']), 'failed-to-captured transition queues and zero acceptance schedules retry');
trackingCheck(MetaCapi::processDue()['sent'] === 0, 'retry is held until due');
$pdo->exec("UPDATE meta_capi_events SET status = 'processing', worker_token = 'expired',
    processing_started_at = NOW() - INTERVAL 5 MINUTE WHERE id = " . $row['id']);
$response = ['status' => 200, 'json' => ['events_received' => 1]];
trackingCheck(MetaCapi::processDue()['sent'] === 1, 'expired processing lease reclaimed');
$stats = MetaCapi::stats();
trackingCheck((bool) $stats['last_sent_at'] && (bool) $stats['last_failure_at']
    && $stats['last_error'] === 'Meta accepted zero events.', 'success and failure reported independently');

foreach ([[0, [], true], [429, [], true], [503, [], true], [400, ['error' => ['is_transient' => true]], true],
    [400, ['error' => ['code' => 190, 'message' => 'synthetic-fixture-token-0123 fixture@example.test']], false],
    [400, ['error' => ['code' => 100]], false]] as [$status, $json, $retryable]) {
    [$ok, $retry, $detail] = MetaCapi::classifyResponse(['status' => $status, 'json' => $json]);
    trackingCheck(!$ok && $retry === $retryable && !str_contains($detail, 'fixture'), 'safe Graph classification ' . $status . ' ' . ($retryable ? 'retryable' : 'terminal'));
}

$fixture = trackingFixture('cashfree', 'sandbox');
trackingComplete($fixture);
$row = trackingRow($fixture);
$pdo->exec("UPDATE meta_capi_events SET status = 'processing', worker_token = 'held',
    processing_started_at = NOW() WHERE id = " . $row['id']);
$before = count($transportCalls);
trackingDecision($customer, false);
$pdo->exec("UPDATE meta_capi_events SET processing_started_at = NOW() - INTERVAL 5 MINUTE WHERE id = " . $row['id']);
trackingDecision($customer, true);
trackingCheck(MetaCapi::processDue()['suppressed'] === 1 && count($transportCalls) === $before,
    'withdrawal invalidates a leased event and re-grant cannot resurrect it');

$fixture = trackingFixture('cashfree', 'sandbox');
trackingComplete($fixture);
AppSettings::set(MetaAdsSettings::KEY_TEST_EVENT_CODE, 'TEST98765');
trackingCheck(MetaCapi::processDue()['quarantined'] === 1 && count($transportCalls) === $before, 'changed test destination scope is quarantined');
AppSettings::set(MetaAdsSettings::KEY_TEST_EVENT_CODE, 'TEST45678');

$fixture = trackingFixture('cashfree', 'sandbox');
trackingComplete($fixture);
AppSettings::set(MetaAdsSettings::KEY_DATASET_ID, MetaAdsSettings::WEBSITE_DATASET_ID);
trackingCheck(MetaCapi::processDue()['quarantined'] === 1 && count($transportCalls) === $before, 'dataset swap cannot redirect an existing event');
AppSettings::set(MetaAdsSettings::KEY_DATASET_ID, '987654321');

foreach (['cancelled', 'refund'] as $action) {
    $fixture = trackingFixture('cashfree', 'sandbox');
    trackingComplete($fixture);
    if ($action === 'cancelled') {
        $pdo->exec("UPDATE orders SET status = 'cancelled' WHERE id = " . $fixture['id']);
    } else {
        $pdo->exec('UPDATE payments SET amount_refunded_inr = 1 WHERE id = ' . $fixture['payment_id']);
    }
    trackingCheck(MetaCapi::processDue()['suppressed'] === 1 && count($transportCalls) === $before, $action . ' prevents pending Purchase delivery');
}

$fixture = trackingFixture('cashfree', 'sandbox');
trackingComplete($fixture);
$first = trackingStartChild('--worker', $key);
trackingWait(static fn (): bool => is_file($key . '-transport'));
$second = trackingStartChild('--worker', $key);
$firstResult = trackingFinishChild($first);
$secondResult = trackingFinishChild($second);
trackingCheck($firstResult['sent'] + $secondResult['sent'] === 1
    && count(file($key . '-transport')) === 1, 'two independent workers submit exactly one request');

$fixture = trackingFixture('cashfree', 'sandbox');
trackingComplete($fixture);
$pdo->beginTransaction();
$pdo->query("SELECT grant_id FROM meta_marketing_consent WHERE customer_id = " . $customer . " FOR UPDATE");
$worker = trackingStartChild('--worker', $key);
try {
    $separate = disposable_connect_pdo(AppEnvironment::databaseConfig(), AppEnvironment::databaseName());
    trackingWait(static function () use ($separate, $fixture): bool {
        return $separate->query("SELECT status FROM meta_capi_events WHERE order_id = " . $fixture['id'])->fetchColumn()
            === 'processing';
    });
    $pdo->exec("UPDATE meta_marketing_consent SET grant_id = NULL, expires_at = NULL WHERE customer_id = " . $customer);
    $pdo->commit();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
trackingCheck(trackingFinishChild($worker)['suppressed'] === 1
    && count(file($key . '-transport')) === 1, 'withdrawal commits while worker holds lease but before dispatch');
trackingDecision($customer, true);

AppSettings::set('razorpay.key_id', 'rzp_test_SyntheticTracking');
$fixture = trackingFixture('razorpay', 'test', true);
$rejected = PaymentService::handleRazorpayWebhook(['event' => 'payment.failed', 'payload' => [
    'payment' => ['entity' => ['id' => 'fail', 'order_id' => 'gw_' . $fixture['number'],
        'status' => 'failed', 'amount' => 10000, 'currency' => 'INR']],
]], 'webhook_fail_' . $fixture['number']);
trackingCheck(!$rejected['ok'] && trackingRow($fixture) === null, 'Razorpay failed webhook cannot complete or enqueue');
$pdo->beginTransaction();
$pdo->query("SELECT id FROM orders WHERE id = " . $fixture['id'] . " FOR UPDATE");
$webhook = trackingStartChild('--webhook', $key, $fixture);
$verification = trackingStartChild('--complete', $key, $fixture);
$pdo->commit();
$webhookResult = trackingFinishChild($webhook);
$verificationResult = trackingFinishChild($verification);
trackingCheck($webhookResult['ok'] && $verificationResult['ok']
    && (int) !empty($webhookResult['idempotent']) + (int) !empty($verificationResult['idempotent']) === 1
    && trackingRow($fixture)['status'] === 'pending', 'Razorpay webhook and verification completion race queues once');
trackingDecision($customer, false);
trackingDecision($customer, true);

trackingEnvironment('production');
AppSettings::set('payment.active_gateway', 'cashfree');
AppSettings::set('payment.test_mode', '0');
AppSettings::set('cashfree.enabled', '1');
AppSettings::set('cashfree.app_id', 'syntheticAppId');
AppSettings::set('cashfree.secret_key', 'syntheticCashfreeKey', true);
AppSettings::set(MetaAdsSettings::KEY_TRACKING_MODE, 'production');
AppSettings::set(MetaAdsSettings::KEY_TEST_EVENT_CODE, null);
AppSettings::set(MetaAdsSettings::KEY_DATASET_ID, MetaAdsSettings::WEBSITE_DATASET_ID);
AppSettings::set(MetaAdsSettings::KEY_PIXEL_ENABLED, '1');
AppSettings::set(MetaAdsSettings::KEY_PIXEL_ID, MetaAdsSettings::WEBSITE_DATASET_ID);
$fixture = trackingFixture('cashfree', 'sandbox');
trackingComplete($fixture);
trackingCheck(trackingRow($fixture) === null, 'sandbox initiation cannot produce a production Purchase');

$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = 'staging.example.test';
trackingCheck(!MetaPixel::configured(), 'production Pixel requires the configured HTTPS storefront host');
$_SERVER['HTTP_HOST'] = 'tracking.example.test';
$fixture = trackingFixture('cashfree', 'production');
trackingComplete($fixture);
trackingCheck(MetaCapi::claimBrowserPurchase($fixture['number'], $customer) === null, 'historical or different session cannot emit browser Purchase');
MetaCapi::rememberBrowserCheckout($fixture['number']);
$browser = MetaCapi::claimBrowserPurchase($fixture['number'], $customer);
trackingCheck($browser['content_ids'] === ['v' . $variant], 'checkout session claims the original browser Purchase');
MetaCapi::rememberBrowserCheckout($fixture['number']);
trackingCheck(MetaCapi::claimBrowserPurchase($fixture['number'], $customer) === null, 'refresh and repeated browser claims do not emit another Purchase');
trackingCheck(count($transportCalls) === $before, 'production-shaped fixtures sent no Meta traffic');

echo "PASS {$checks} tracking checks\n";
