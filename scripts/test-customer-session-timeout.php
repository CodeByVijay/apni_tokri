<?php

declare(strict_types=1);

/**
 * Customer session idle/absolute timeout (server-side).
 * php scripts/run-in-disposable-db.php scripts/test-customer-session-timeout.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();
Install::ensureConnection();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
ob_start();

$fail = 0;
$check = static function (bool $condition, string $label): void {
    global $fail;
    echo ($condition ? 'OK' : 'FAIL') . ': ' . $label . PHP_EOL;
    if (!$condition) {
        ++$fail;
    }
};

$pdo = Database::pdo();
$mobile = '9' . substr((string) random_int(100000000, 999999999), 0, 9);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')
    ->execute([$mobile, 'Timeout Customer']);
$customerId = (int) $pdo->lastInsertId();
$customerId > 0 || exit('Fixture insert failed' . PHP_EOL);

$guestSid = bin2hex(random_bytes(8));
$otpMobile = '9' . substr((string) random_int(100000000, 999999999), 0, 9);

$clearSession = static function (): void {
    foreach (array_keys($_SESSION) as $k) {
        unset($_SESSION[$k]);
    }
};

$establish = static function (int $cid, ?int $issuedAt, ?int $lastActivity) use ($guestSid, $otpMobile): void {
    $_SESSION['customer_id'] = $cid;
    $_SESSION['guest_cart_sid'] = $guestSid;
    $_SESSION['otp_pending_mobile'] = $otpMobile;
    if ($issuedAt !== null) {
        $_SESSION['customer_auth_issued_at'] = $issuedAt;
    } else {
        unset($_SESSION['customer_auth_issued_at']);
    }
    if ($lastActivity !== null) {
        $_SESSION['customer_auth_last_activity'] = $lastActivity;
    } else {
        unset($_SESSION['customer_auth_last_activity']);
    }
};

$now = time();

$clearSession();
CustomerAuth::loginById($customerId);
$check(isset($_SESSION['customer_auth_issued_at'], $_SESSION['customer_auth_last_activity']), 'loginById stamps session timestamps');
$check(CustomerAuth::check() === true, 'fresh customer session valid');

$clearSession();
$establish($customerId, $now - 100, $now - 1900);
$check(CustomerAuth::check() === false, 'idle beyond 1800s expires session');
$check(!isset($_SESSION['customer_id']), 'expiry clears customer_id');
$check(isset($_SESSION['guest_cart_sid']) && $_SESSION['guest_cart_sid'] === $guestSid, 'expiry preserves guest_cart_sid');
$check(isset($_SESSION['otp_pending_mobile']) && $_SESSION['otp_pending_mobile'] === $otpMobile, 'expiry preserves otp_pending_mobile');
$notice = $_SESSION['customer_auth_notice'] ?? '';
$check(is_string($notice) && $notice !== '' && !str_contains($notice, (string) $customerId), 'expiry sets safe notice');

$clearSession();
$establish($customerId, $now - 29000, $now - 100);
$check(CustomerAuth::check() === false, 'absolute beyond 28800s expires session');

$clearSession();
$establish($customerId, $now - 100, $now - 900);
$check(CustomerAuth::check() === true, 'activity within idle window remains valid');

$pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);

echo PHP_EOL . ($fail === 0 ? 'ALL TESTS PASSED' : "FAILED ($fail)") . PHP_EOL;
ob_end_flush();
exit($fail === 0 ? 0 : 1);