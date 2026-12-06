<?php

declare(strict_types=1);

/**
 * Subscription payment page markup + simulate HTTP (no real gateway).
 * php8.3 scripts/seed-subscription-payment-layout-fixture.php
 * php8.3 scripts/test-subscription-payment-page-layout.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/restore-sms-settings.php';
require_once dirname(__DIR__) . '/scripts/lib/guest-location-http.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (!CommerceGateway::useDatabase()) {
    fwrite(STDERR, "Database required.\n");
    exit(1);
}

AppSettings::set('sms.operation_mode', OtpSmsService::MODE_TEST);
AppSettings::set('sms.test.fixed_otp', '112233');

if (getenv('APNI_TOKRI_DISPOSABLE_DB') === '1') {
    TestScriptSafety::assertDisposableDatabaseOrAbort();
}

$passed = 0;
$failed = 0;
$ok = static function (bool $pass, string $label) use (&$passed, &$failed): void {
    echo ($pass ? 'OK  ' : 'FAIL') . ' ' . $label . PHP_EOL;
    $pass ? ++$passed : ++$failed;
};

$base = rtrim((string) (getenv('VT_HTTP_BASE') ?: 'http://localhost/veggie_tokri'), '/');
putenv('VT_HTTP_BASE=' . $base);
passthru('php8.3 ' . escapeshellarg(dirname(__DIR__) . '/scripts/seed-subscription-payment-layout-fixture.php'));
$fixturePath = sys_get_temp_dir() . '/at-subscription-payment-layout-fixture.json';
$fx = json_decode((string) file_get_contents($fixturePath), true);
if (!is_array($fx)) {
    fwrite(STDERR, "Invalid fixture after seed.\n");
    exit(1);
}

$pdo = Database::pdo();
$subNumber = (string) ($fx['subscription_number'] ?? '');
$row = $pdo->prepare('SELECT id, status FROM customer_subscriptions WHERE subscription_number = ?');
$row->execute([$subNumber]);
$subRow = $row->fetch(PDO::FETCH_ASSOC);
$ok(is_array($subRow) && (string) ($subRow['status'] ?? '') === 'pending_payment', 'fixture subscription exists in CLI database');

if (getenv('APNI_TOKRI_DISPOSABLE_DB') === '1') {
    $expectedDb = (string) getenv('APNI_TOKRI_TEST_DB_NAME');
    $cliDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $ok($cliDb === $expectedDb, 'CLI disposable database ' . $expectedDb);
    $probe = glHttp($base . '/ajax/health/test-db-identity.php', 'GET', [], '', '', false);
    $probeJson = json_decode($probe['body'], true);
    $httpDb = is_array($probeJson) ? (string) ($probeJson['database'] ?? '') : '';
    $ok($probe['code'] === 200 && $httpDb === $expectedDb, 'HTTP disposable database matches CLI');
}

$base = rtrim((string) $fx['base'], '/');
$mobile = (string) $fx['mobile'];
$jar = sys_get_temp_dir() . '/at-sub-pay-layout-' . getmypid() . '.jar';
@unlink($jar);

$pdo->exec(
    "DELETE FROM customer_otp_attempts WHERE ip_address IN ('127.0.0.1', '::1') AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
);
$pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile = ?')->execute([$mobile]);

$login = glHttp($base . '/login', 'GET', [], '', $jar, false);
$csrf = glCsrf($login['body']);
$post = glHttp($base . '/login', 'POST', ['mobile' => $mobile], $csrf, $jar, false);
$ok($post['code'] === 302 || str_contains($post['headers'], 'verify-otp'), 'login redirects to verify-otp');

$verifyGet = glHttp($base . '/verify-otp', 'GET', [], '', $jar, false);
$csrfV = glCsrf($verifyGet['body']);
$verifyPost = glHttp(
    $base . '/verify-otp',
    'POST',
    ['otp' => '112233', 'remember' => '0'],
    $csrfV,
    $jar,
    false
);
$ok($verifyPost['code'] === 302 || !str_contains($verifyPost['body'], 'Invalid OTP'), 'OTP verify accepted');

$payUrl = $base . '/subscription-payment?sub=' . rawurlencode($subNumber);
$page = glHttp($payUrl, 'GET', [], '', $jar, false);
$ok($page['code'] === 200, 'subscription payment page 200');
$body = $page['body'];

if (!str_contains($body, 'at-payment-page')) {
    $snippet = preg_replace('/\s+/', ' ', strip_tags($body));
    $snippet = substr((string) $snippet, 0, 240);
    echo 'DIAG payment body snippet: ' . $snippet . PHP_EOL;
    if (str_contains($body, 'Subscription not found')) {
        echo 'DIAG likely cause: HTTP/CLI database mismatch or stale fixture subscription_number.' . PHP_EOL;
    } elseif (str_contains($body, 'login') && str_contains($body, 'mobile')) {
        echo 'DIAG likely cause: customer session not established after OTP.' . PHP_EOL;
    }
}
$ok(str_contains($body, 'at-payment-page'), 'at-payment-page wrapper');
$ok(str_contains($body, 'at-checkout-pay__card'), 'checkout pay summary card');
$ok(!str_contains($body, 'at-summary-list'), 'legacy at-summary-list removed');
$ok(str_contains($body, 'at-checkout-pay__amount'), 'amount uses checkout pay amount class');
$ok(str_contains($body, 'id="at-pay-simulate"'), 'simulate controls when simulate mode');
$ok(str_contains($body, 'Card details never touch our servers'), 'security copy preserved');

preg_match('/data-token="([^"]+)"/', $body, $tokenM);
preg_match('/data-idempotency="([^"]+)"/', $body, $idemM);
$token = $tokenM[1] ?? '';
$idem = $idemM[1] ?? '';
$ok($token !== '' && $idem !== '', 'checkout session data attributes on simulate wrap');

$successPayload = [
    '_csrf_token' => $csrfV,
    'payment_token' => $token,
    'idempotency_key' => $idem,
    'subscription_number' => $subNumber,
    'outcome' => 'success',
];
$succRes = glHttp($base . '/ajax/payment/simulate.php', 'POST', $successPayload, $csrfV, $jar, true);
$succJson = json_decode($succRes['body'], true);
$ok(is_array($succJson) && !empty($succJson['success']), 'simulate success AJAX success');
$ok(
    is_array($succJson) && str_contains((string) ($succJson['data']['redirect'] ?? ''), 'subscription-details'),
    'simulate success redirect to subscription-details'
);

// Fresh pending subscription for failure flow (failure marks sub payment_failed).
putenv('VT_HTTP_BASE=' . $base);
passthru('php8.3 ' . escapeshellarg(dirname(__DIR__) . '/scripts/seed-subscription-payment-layout-fixture.php'));
$fx2 = json_decode((string) file_get_contents($fixturePath), true);
$subFail = (string) ($fx2['subscription_number'] ?? '');
$mobile2 = (string) ($fx2['mobile'] ?? '');
$ok($subFail !== '' && $subFail !== $subNumber, 'failure fixture uses new subscription');
@unlink($jar);
$jar = sys_get_temp_dir() . '/at-sub-pay-layout-fail-' . getmypid() . '.jar';
$pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile = ?')->execute([$mobile2]);
$login2 = glHttp($base . '/login', 'GET', [], '', $jar, false);
$csrf2 = glCsrf($login2['body']);
glHttp($base . '/login', 'POST', ['mobile' => $mobile2], $csrf2, $jar, false);
$verify2 = glHttp($base . '/verify-otp', 'GET', [], '', $jar, false);
$csrfV2 = glCsrf($verify2['body']);
glHttp($base . '/verify-otp', 'POST', ['otp' => '112233', 'remember' => '0'], $csrfV2, $jar, false);

$payFailUrl = $base . '/subscription-payment?sub=' . rawurlencode($subFail);
$failPage = glHttp($payFailUrl, 'GET', [], '', $jar, false);
preg_match('/data-token="([^"]+)"/', $failPage['body'], $ft);
preg_match('/data-idempotency="([^"]+)"/', $failPage['body'], $fi);
$failPayload = [
    '_csrf_token' => $csrfV2,
    'payment_token' => $ft[1] ?? '',
    'idempotency_key' => $fi[1] ?? '',
    'subscription_number' => $subFail,
    'outcome' => 'fail',
];
$failRes = glHttp($base . '/ajax/payment/simulate.php', 'POST', $failPayload, $csrfV2, $jar, true);
$failJson = json_decode($failRes['body'], true);
$ok(is_array($failJson) && !empty($failJson['success']), 'simulate failure AJAX success');
$ok(
    is_array($failJson) && str_contains((string) ($failJson['data']['redirect'] ?? ''), 'failed=1'),
    'simulate failure redirect includes failed=1'
);

@unlink($jar);
if ($failed > 0) {
    echo $failed . ' failed, ' . $passed . ' passed.' . PHP_EOL;
    exit(1);
}
echo 'All subscription payment layout checks passed (' . $passed . ').' . PHP_EOL;