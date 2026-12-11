<?php

declare(strict_types=1);

/**
 * Authentication security regression (static + optional disposable DB checks).
 * CLI: php scripts/run-in-disposable-db.php scripts/security/test-authentication.php
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
SecurityAuditLib::resetCounters();

$root = SecurityAuditLib::root();

SecurityAuditLib::section('Password hashing');
$authSrc = (string) file_get_contents($root . '/includes/auth.php');
SecurityAuditLib::ok(str_contains($authSrc, 'password_verify'), 'admin login uses password_verify');
SecurityAuditLib::ok(str_contains($authSrc, 'password_hash'), 'password change uses password_hash');
$rbacSrc = (string) file_get_contents($root . '/includes/admin/rbac.php');
SecurityAuditLib::ok(str_contains($rbacSrc, 'PASSWORD_DEFAULT'), 'admin user passwords use PASSWORD_DEFAULT');

SecurityAuditLib::section('OTP storage');
SecurityAuditLib::ok(str_contains($authSrc, 'hash(') || str_contains($authSrc, 'password_hash'), 'customer OTP not stored plaintext in auth layer');

SecurityAuditLib::section('Session cookies');
$secSrc = (string) file_get_contents($root . '/includes/security.php');
SecurityAuditLib::ok(str_contains($secSrc, 'httponly') || str_contains($secSrc, 'HttpOnly'), 'session cookie hardening in AppSession');
$sessName = (string) (App::config()['session']['name'] ?? '');
SecurityAuditLib::ok($sessName !== '' && $sessName !== 'PHPSESSID', 'custom session cookie name configured');

SecurityAuditLib::section('Customer remember-me');
$rememberPath = $root . '/includes/auth/customer_remember_auth.php';
SecurityAuditLib::ok(is_file($rememberPath), 'customer remember-me module exists');
$rememberSrc = (string) file_get_contents($rememberPath);
SecurityAuditLib::ok(str_contains($rememberSrc, 'httponly') || str_contains($rememberSrc, 'HttpOnly'), 'remember cookie httponly');
SecurityAuditLib::ok(str_contains($rememberSrc, 'hash_equals') || str_contains($rememberSrc, 'hash('), 'remember token hashed at rest');

SecurityAuditLib::section('Admin session timeout');
SecurityAuditLib::ok(str_contains($authSrc, 'auth_epoch'), 'admin auth_epoch invalidation');
SecurityAuditLib::ok(str_contains($authSrc, 'idle') || str_contains($authSrc, 'SESSION_IDLE'), 'admin idle timeout enforced');

SecurityAuditLib::section('Login throttling');
SecurityAuditLib::ok(is_file($root . '/includes/admin/login_security.php'), 'admin login throttling module');
SecurityAuditLib::ok(is_file($root . '/includes/notifications/otp_rate_limit.php'), 'OTP rate limit module');

SecurityAuditLib::section('Customer session lifetime');
$customerAuth = (string) file_get_contents($root . '/includes/auth.php');
SecurityAuditLib::ok(str_contains($customerAuth, 'customer_auth_last_activity'), 'customer session tracks last activity');
SecurityAuditLib::ok(str_contains($customerAuth, 'customer_session'), 'customer session timeout reads security.customer_session config');

SecurityAuditLib::section('Logout CSRF');
$logoutSrc = (string) file_get_contents($root . '/logout.php');
SecurityAuditLib::ok(str_contains($logoutSrc, 'Csrf::requireValid') || str_contains($logoutSrc, 'REQUEST_METHOD'), 'storefront logout guards POST/CSRF');
$adminLogout = (string) file_get_contents($root . '/admin/logout.php');
SecurityAuditLib::ok(str_contains($adminLogout, 'Csrf::requireValid') || str_contains($adminLogout, 'POST'), 'admin logout POST/CSRF');

SecurityAuditLib::section('Customer active check (fail closed on DB error)');
$cia = (string) file_get_contents($root . '/includes/auth.php');
$failClosed = str_contains($cia, 'SESSION_AUTH_NOTICE')
  && !preg_match('/catch \(Throwable[\s\S]{0,500}return true;/', $cia);
SecurityAuditLib::ok($failClosed, 'customerIsActive fails closed on database errors');

SecurityAuditLib::section('Disposable DB integration');
if (getenv('APNI_TOKRI_DISPOSABLE_DB') === '1') {
  TestScriptSafety::assertDisposableDatabaseOrAbort();
  $pdo = Database::pdo();
  $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')
    ->execute(['9999900001', 'Sec Audit A']);
  $id = (int) $pdo->lastInsertId();
  CustomerAuth::loginById($id);
  $pdo->prepare('UPDATE customers SET is_active = 0 WHERE id = ?')->execute([$id]);
  $active = CustomerAuth::check();
  SecurityAuditLib::ok(!$active, 'deactivated customer cannot retain session');
  CustomerAuth::logout();
  $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$id]);
} else {
  SecurityAuditLib::skip('deactivated customer session test', 'run via scripts/run-in-disposable-db.php');
}

SecurityAuditLib::printSummary('test-authentication');
exit(SecurityAuditLib::exitCode());