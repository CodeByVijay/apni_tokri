<?php

declare(strict_types=1);

/**
 * Post-verify fresh login must not hit resend cooldown; pending challenge still does.
 * php8.3 scripts/run-in-disposable-db.php scripts/test-otp-after-verify-login.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/restore-sms-settings.php';
require_once dirname(__DIR__) . '/scripts/lib/guest-location-http.php';

AppSettings::set('sms.operation_mode', OtpSmsService::MODE_TEST);
AppSettings::set('sms.test.fixed_otp', '112233');

$ok = static function (bool $pass, string $label): void {
    echo ($pass ? 'OK  ' : 'FAIL') . ' ' . $label . PHP_EOL;
    if (!$pass) {
        exit(1);
    }
};

$mobileNew = '9811122201';
$mobileRet = '9811122202';
$pdo = Database::pdo();
foreach ([$mobileNew, $mobileRet] as $m) {
    $pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile = ?')->execute([$m]);
    $pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$m]);
}
$pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
    $mobileRet,
    'Return Verify',
    'ret-v@example.invalid',
]);

OtpResendCooldown::$bypassForTests = false;
$ip = '127.0.0.1';

// New registration path: send → verify → no pending → immediate login OTP allowed.
CustomerAuth::issueOtp($mobileNew);
$ok(OtpResendCooldown::hasPendingChallenge($mobileNew), 'after send: pending challenge exists');
$ok(OtpResendCooldown::remainingSeconds($mobileNew) > 0, 'after send: resend cooldown active');

$resReg = CustomerAuth::verifyOtpWithRegistration($mobileNew, '112233', [
    'name' => 'Fresh After Verify',
    'email' => '',
    'consent' => '1',
]);
$ok(!empty($resReg['ok']), 'registration verify succeeds');
$ok(!OtpResendCooldown::hasPendingChallenge($mobileNew), 'after verify: no pending challenge');
$ok(OtpResendCooldown::dbRemainingSeconds($mobileNew) === 0, 'after verify: no db resend cooldown');
$ok(OtpSendPolicy::remainingSecondsUntilSend($mobileNew, $ip) === 0, 'after verify: policy allows send');

CustomerAuth::issueOtp($mobileNew);
$ok(true, 'after verify: immediate fresh login OTP issued (new customer)');

// Returning customer: send → verify login → logout session keys → login again.
CustomerAuth::issueOtp($mobileRet);
$resLogin = CustomerAuth::verifyOtpWithRegistration($mobileRet, '112233', []);
$ok(!empty($resLogin['ok']), 'returning verify succeeds');
CustomerService::logout();
$ok(OtpResendCooldown::dbRemainingSeconds($mobileRet) === 0, 'after logout: no resend cooldown from completed challenge');
CustomerAuth::issueOtp($mobileRet);
$ok(true, 'after logout: returning customer fresh login OTP issued');

// Pending: resend/login still blocked within cooldown; rolling limit untouched.
$pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile = ?')->execute([$mobileNew]);
CustomerAuth::issueOtp($mobileNew);
$stmt = $pdo->prepare('SELECT COUNT(*) FROM customer_otp_attempts WHERE mobile = ?');
$stmt->execute([$mobileNew]);
$cntBefore = (int) $stmt->fetchColumn();
try {
    CustomerAuth::issueOtp($mobileNew);
    $ok(false, 'pending: immediate second send must fail');
} catch (OtpRequestException $e) {
    $ok($e->errorCode() === OtpSmsService::ERR_RESEND_COOLDOWN, 'pending: cooldown blocks second send');
}
$stmt->execute([$mobileNew]);
$ok((int) $stmt->fetchColumn() === $cntBefore, 'pending block: no extra attempt row inserted');

// Rolling limit: three sends within window still blocks fourth even after verify on unrelated flow.
$mobileCap = '9811122203';
$pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile = ?')->execute([$mobileCap]);
for ($i = 0; $i < 3; $i++) {
    CustomerAuth::issueOtp($mobileCap);
    $pdo->prepare(
        'UPDATE customer_otp_attempts SET created_at = DATE_SUB(NOW(), INTERVAL ? SECOND), verified_at = NOW() WHERE mobile = ? AND verified_at IS NULL'
    )->execute([OtpResendCooldown::cooldownSeconds() + 5, $mobileCap]);
}
$stmt = $pdo->prepare('SELECT COUNT(*) FROM customer_otp_attempts WHERE mobile = ?');
$stmt->execute([$mobileCap]);
$ok((int) $stmt->fetchColumn() === 3, 'rate window: three attempt rows retained');
try {
    CustomerAuth::issueOtp($mobileCap);
    $ok(false, 'rate window: fourth send must fail');
} catch (OtpRequestException $e) {
    $ok($e->errorCode() === OtpSmsService::ERR_RESEND_COOLDOWN, 'rate window: fourth blocked by policy');
}

$base = getenv('VT_HTTP_BASE') ?: 'http://localhost/veggie_tokri';
$pdo->exec(
    "DELETE FROM customer_otp_attempts WHERE ip_address IN ('127.0.0.1', '::1')
     AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
);
$mobileHttp = '9811122204';
$pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile = ?')->execute([$mobileHttp]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobileHttp]);
CustomerAuth::issueOtp($mobileHttp);
CustomerAuth::verifyOtpWithRegistration($mobileHttp, '112233', [
    'name' => 'Http After Verify',
    'email' => '',
    'consent' => '1',
]);

$jar = sys_get_temp_dir() . '/vt-after-verify-' . getmypid() . '.jar';
@unlink($jar);
$login = glHttp($base . '/login', 'GET', [], '', $jar, false);
$csrf = glCsrf($login['body']);
$post = glHttp($base . '/login', 'POST', ['mobile' => $mobileHttp], $csrf, $jar, false);
$ok($post['code'] === 302 || str_contains($post['headers'], 'verify-otp'), 'HTTP: post-verify login reaches verify-otp');
$ok(!str_contains($post['body'], OtpSendPolicy::WAIT_MESSAGE), 'HTTP: post-verify login not cooldown-blocked');
$ok(str_contains($post['body'], 'at-alert--error') === false || !str_contains($post['body'], OtpSendPolicy::WAIT_MESSAGE), 'HTTP: no wait error on success path');

foreach ([$mobileNew, $mobileRet, $mobileCap, $mobileHttp] as $m) {
    $pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile = ?')->execute([$m]);
    $pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$m]);
}
@unlink($jar);
echo "All post-verify login checks passed.\n";