<?php

declare(strict_types=1);

/**
 * HTTP login + verify OTP (fresh + returning), loopback IP isolation.
 * php8.3 scripts/test-login-otp-http.php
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

$base = getenv('VT_HTTP_BASE') ?: 'http://localhost/veggie_tokri';
$mobileNew = '9811133301';
$mobileRet = '9811133302';

$pdo = Database::pdo();
// Local HTTP uses ::1; clear loopback hour window so fresh-mobile login reflects policy (not polluted QA rows).
$pdo->exec(
    "DELETE FROM customer_otp_attempts
     WHERE ip_address IN ('127.0.0.1', '::1')
       AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
);
$pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile IN (?,?)')->execute([$mobileNew, $mobileRet]);
$pdo->prepare('DELETE FROM customers WHERE mobile IN (?,?)')->execute([$mobileNew, $mobileRet]);
$pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
    $mobileRet,
    'Returning Http',
    'ret-http@example.invalid',
]);

$loginPost = static function (string $base, string $mobile, string $jar): array {
    $login = glHttp($base . '/login', 'GET', [], '', $jar, false);
    $csrf = glCsrf($login['body']);
    $post = glHttp($base . '/login', 'POST', ['mobile' => $mobile], $csrf, $jar, false);

    return [$login, $post, $csrf];
};

$jar = sys_get_temp_dir() . '/vt-login-http-' . getmypid() . '.jar';
@unlink($jar);

[, $freshPost,] = $loginPost($base, $mobileNew, $jar);
$ok($freshPost['code'] === 302 || str_contains($freshPost['headers'], 'verify-otp'), 'fresh: redirects to verify-otp');
$ok(!str_contains($freshPost['body'], OtpSendPolicy::WAIT_MESSAGE), 'fresh: no mobile wait in body');

$verify = glHttp($base . '/verify-otp', 'GET', [], '', $jar, false);
$ok(str_contains($verify['body'], 'Verify your number'), 'fresh: verify heading for new registration');

@unlink($jar);
$jarRet = sys_get_temp_dir() . '/vt-login-http-ret-' . getmypid() . '.jar';
[, $retPost,] = $loginPost($base, $mobileRet, $jarRet);
$ok($retPost['code'] === 302 || str_contains($retPost['headers'], 'verify-otp'), 'returning: login redirect');
$verifyRet = glHttp($base . '/verify-otp', 'GET', [], '', $jarRet, false);
$ok(str_contains($verifyRet['body'], 'Welcome back,'), 'returning: masked welcome on verify');

[, $coolPost,] = $loginPost($base, $mobileRet, $jarRet);
$ok($coolPost['code'] === 200, 'cooldown: remains on login');
$ok(
    str_contains($coolPost['body'], OtpSendPolicy::WAIT_MESSAGE)
        || str_contains($coolPost['body'], OtpSendPolicy::WAIT_NETWORK_MESSAGE),
    'cooldown: wait notice on login'
);
$ok(str_contains($coolPost['body'], 'at-alert--error'), 'cooldown: error alert styling on login');
$ok(str_contains($coolPost['body'], 'value="' . $mobileRet . '"'), 'cooldown: preserves mobile input');
$ok(str_contains($coolPost['body'], 'data-send-until='), 'cooldown: login countdown attribute');

$pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile IN (?,?)')->execute([$mobileNew, $mobileRet]);
$pdo->prepare('DELETE FROM customers WHERE mobile=?')->execute([$mobileRet]);
@unlink($jar);
@unlink($jarRet);
echo "HTTP login OTP checks passed.\n";