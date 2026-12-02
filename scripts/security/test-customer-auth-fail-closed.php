<?php

declare(strict_types=1);

/**
 * CustomerAuth fail-closed regression (disposable DB).
 * php scripts/run-in-disposable-db.php scripts/security/test-customer-auth-fail-closed.php
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
TestScriptSafety::assertDisposableDatabaseOrAbort();
SecurityAuditLib::resetCounters();

$src = (string) file_get_contents(SecurityAuditLib::root() . '/includes/auth.php');
SecurityAuditLib::ok(
  !preg_match('/catch \(Throwable[\s\S]{0,400}return true;/', $src),
  'customerIsActive does not fail open on Throwable'
);

$pdo = Database::pdo();
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['9999902201', 'FailClosed OK']);
$idOk = (int) $pdo->lastInsertId();
CustomerAuth::loginById($idOk);
SecurityAuditLib::ok(CustomerAuth::check() && CustomerAuth::id() === $idOk, 'active customer session validates');
CustomerAuth::logout();

$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['9999902203', 'FailClosed DB']);
$idDb = (int) $pdo->lastInsertId();
CustomerAuth::loginById($idDb);
putenv('APNI_TOKRI_TEST_FORCE_CUSTOMER_AUTH_DB_FAIL=1');
$checkAfterFail = CustomerAuth::check();
putenv('APNI_TOKRI_TEST_FORCE_CUSTOMER_AUTH_DB_FAIL');
SecurityAuditLib::ok(!$checkAfterFail, 'simulated DB failure fails closed');
SecurityAuditLib::ok(CustomerAuth::id() === null, 'session cleared after DB failure');
$notice = CustomerAuth::consumeAuthNotice();
SecurityAuditLib::ok($notice !== '' && !str_contains(strtolower($notice), 'sql'), 'safe auth notice without DB details');

$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['9999902202', 'FailClosed Off']);
$idOff = (int) $pdo->lastInsertId();
CustomerAuth::loginById($idOff);
$pdo->prepare('UPDATE customers SET is_active = 0 WHERE id = ?')->execute([$idOff]);
SecurityAuditLib::ok(!CustomerAuth::check(), 'disabled account cannot stay logged in');
$disabledNotice = CustomerAuth::consumeAuthNotice();
SecurityAuditLib::ok($disabledNotice !== '', 'disabled account sets user-facing notice');

CustomerAuth::logout();
$pdo->prepare('DELETE FROM customers WHERE id IN (?, ?, ?)')->execute([$idOk, $idOff, $idDb]);

SecurityAuditLib::printSummary('test-customer-auth-fail-closed');
exit(SecurityAuditLib::exitCode());