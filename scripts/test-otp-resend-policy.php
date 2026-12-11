<?php

declare(strict_types=1);

/**
 * OTP resend cooldown + rate-limit unified deadline and customer copy.
 * php8.3 scripts/run-in-disposable-db.php scripts/test-otp-resend-policy.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/restore-sms-settings.php';

AppSettings::set('sms.operation_mode', OtpSmsService::MODE_TEST);
AppSettings::set('sms.test.fixed_otp', '112233');

$ok = static function (bool $pass, string $label): void {
    echo ($pass ? 'OK  ' : 'FAIL') . ' ' . $label . PHP_EOL;
    if (!$pass) {
        exit(1);
    }
};

$mobile = '9811166601';
$pdo = Database::pdo();
$pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile = ?')->execute([$mobile]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);

OtpResendCooldown::$bypassForTests = false;
OtpResendCooldown::clear();

$ip = '127.0.0.1';

CustomerAuth::issueOtp($mobile);
$until1 = OtpSendPolicy::retryAvailableAtUnix($mobile, $ip);
$rem1 = OtpSendPolicy::remainingSecondsUntilSend($mobile, $ip);
$ok($rem1 > 0 && $rem1 <= OtpResendCooldown::cooldownSeconds(), 'initial send starts cooldown window');

try {
    CustomerAuth::issueOtp($mobile);
    $ok(false, 'immediate second send must be blocked');
} catch (OtpRequestException $e) {
    $ok($e->errorCode() === OtpSmsService::ERR_RESEND_COOLDOWN, 'immediate block uses resend_cooldown code');
    $ok($e->getMessage() === OtpSendPolicy::WAIT_MESSAGE, 'customer wait copy');
    $policyRem = OtpSendPolicy::remainingSecondsUntilSend($mobile, $ip);
    $ok(abs($e->remainingSeconds() - $policyRem) <= 1, 'exception remaining matches policy');
    $ok($e->remainingSeconds() === $rem1, 'exception matches page policy remaining');
}

// Cooldown elapsed → second send succeeds.
$pdo->prepare(
    'UPDATE customer_otp_attempts SET created_at = DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE mobile = ?'
)->execute([OtpResendCooldown::cooldownSeconds() + 5, $mobile]);
$ok(OtpSendPolicy::remainingSecondsUntilSend($mobile, $ip) === 0, 'cooldown cleared after backdate');
CustomerAuth::issueOtp($mobile);
$stmt = $pdo->prepare('SELECT COUNT(*) FROM customer_otp_attempts WHERE mobile = ?');
$stmt->execute([$mobile]);
$ok((int) $stmt->fetchColumn() === 2, 'second send creates second attempt row');

$untilAfter2 = OtpSendPolicy::retryAvailableAtUnix($mobile, $ip);
$ok($untilAfter2 > time(), 'second send restarts unified retry deadline');

// Third send after cooldown.
$pdo->prepare(
    'UPDATE customer_otp_attempts SET created_at = DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE mobile = ?'
)->execute([OtpResendCooldown::cooldownSeconds() + 5, $mobile]);
CustomerAuth::issueOtp($mobile);
$stmt->execute([$mobile]);
$ok((int) $stmt->fetchColumn() === 3, 'third send within mobile limit');

// Fourth blocked by rolling window (default limit 3).
$pdo->prepare(
    'UPDATE customer_otp_attempts SET created_at = DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE mobile = ?'
)->execute([OtpResendCooldown::cooldownSeconds() + 5, $mobile]);
try {
    CustomerAuth::issueOtp($mobile);
    $ok(false, 'fourth send must hit rolling limit');
} catch (OtpRequestException $e) {
    $ok($e->getMessage() === OtpSendPolicy::WAIT_MESSAGE, 'rate limit uses same customer copy');
    $policyRem = OtpSendPolicy::remainingSecondsUntilSend($mobile, $ip);
    $coolOnly = OtpResendCooldown::remainingSeconds($mobile);
    $ok($policyRem >= $coolOnly, 'rate-limit deadline is not shorter than cooldown-only timer');
    $ok(abs($e->remainingSeconds() - $policyRem) <= 1, 'rate-limit exception uses unified remaining');
}

// Only one active unverified OTP after supersede on send.
$active = (int) $pdo->query(
    "SELECT COUNT(*) FROM customer_otp_attempts WHERE mobile = " . $pdo->quote($mobile)
    . " AND verified_at IS NULL AND expires_at > NOW()"
)->fetchColumn();
$ok($active === 1, 'resend supersedes prior active OTP rows');

// Verify still works with latest issued OTP (fixed test mode).
$res = CustomerAuth::verifyOtpWithRegistration($mobile, '112233', [
    'name' => 'Resend Test',
    'email' => '',
    'consent' => '1',
]);
$ok(!empty($res['ok']), 'successful OTP verification after resend flow');
OtpResendCooldown::clear();

$js = (string) file_get_contents(dirname(__DIR__) . '/assets/js/otp-resend.js');
$ok(str_contains($js, 'retry_until'), 'otp-resend.js uses retry_until from server');
$ok(str_contains($js, 'inFlight'), 'otp-resend.js blocks duplicate AJAX resend');
$verify = (string) file_get_contents(dirname(__DIR__) . '/verify-otp.php');
$ok(str_contains($verify, 'OtpSendPolicy::restrictionState'), 'verify-otp uses unified retry deadline');

$pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile = ?')->execute([$mobile]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
echo "All OTP resend policy checks passed.\n";