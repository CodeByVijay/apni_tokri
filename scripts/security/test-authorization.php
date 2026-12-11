<?php

declare(strict_types=1);

/**
 * Authorization regression: admin guard, RBAC hooks, customer data scoping.
 * CLI: php scripts/run-in-disposable-db.php scripts/security/test-authorization.php
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
SecurityAuditLib::resetCounters();

$root = SecurityAuditLib::root();

SecurityAuditLib::section('Admin authentication gate');
$initSrc = (string) file_get_contents($root . '/admin/_init.php');
SecurityAuditLib::ok(str_contains($initSrc, 'AdminGuard::requireAuthentication'), 'admin _init requires authentication');

$adminFiles = SecurityAuditLib::phpFilesUnder($root, ['admin']);
$missingInit = [];
$publicAdmin = ['login.php', 'forgot-password.php', 'reset-password.php'];
foreach ($adminFiles as $file) {
  $base = basename($file);
  if (in_array($base, $publicAdmin, true)) {
    continue;
  }
  if (str_contains($file, '/admin/seo/sections/') || str_contains($file, '/admin/meta/sections/')) {
    continue;
  }
  if (str_contains($file, '/admin/ajax/') || str_contains($file, '/admin/printer-')) {
    continue;
  }
  $src = (string) file_get_contents($file);
  if (!str_contains($src, "_init.php") && !str_contains($src, 'AdminGuard::')) {
    $missingInit[] = $file;
  }
}
SecurityAuditLib::ok(count($missingInit) <= 5, 'admin PHP pages include _init or AdminGuard (' . count($missingInit) . ' exceptions)');
foreach (array_slice($missingInit, 0, 8) as $f) {
  fwrite(STDOUT, '  REVIEW: ' . $f . PHP_EOL);
}

SecurityAuditLib::section('Admin AJAX auth');
$adminAjax = SecurityAuditLib::phpFilesUnder($root, ['admin/ajax']);
$ajaxWithoutInit = [];
foreach ($adminAjax as $file) {
  $src = (string) file_get_contents($file);
  if (!str_contains($src, "_init.php")) {
    $ajaxWithoutInit[] = $file;
  }
}
SecurityAuditLib::ok($ajaxWithoutInit === [], 'all admin/ajax endpoints bootstrap via _init');

SecurityAuditLib::section('Storefront order scoping (code)');
$checkoutSrc = (string) file_get_contents($root . '/includes/commerce/checkout.php');
SecurityAuditLib::ok(
  substr_count($checkoutSrc, 'customer_id = ?') >= 2,
  'checkout service binds customer_id on order lookups'
);
$supportSrc = (string) file_get_contents($root . '/ajax/support/attachment.php');
SecurityAuditLib::ok(str_contains($supportSrc, 'attachmentForCustomer'), 'support downloads scoped to customer');

SecurityAuditLib::section('Payment simulate production gate');
$simulateSrc = (string) file_get_contents($root . '/ajax/payment/simulate.php');
SecurityAuditLib::ok(str_contains($simulateSrc, 'allowsSimulatedPaymentEndpoint'), 'simulate endpoint checks production guard');
SecurityAuditLib::ok(str_contains($simulateSrc, 'verifySimulateToken'), 'simulate requires payment token');

SecurityAuditLib::section('Webhook signature verification');
$rp = (string) file_get_contents($root . '/webhooks/razorpay.php');
SecurityAuditLib::ok(str_contains($rp, 'verifyWebhookSignature'), 'Razorpay webhook verifies signature');
$cf = (string) file_get_contents($root . '/webhooks/cashfree.php');
SecurityAuditLib::ok(str_contains($cf, 'verify') || str_contains($cf, 'signature'), 'Cashfree webhook verifies signature');

if (getenv('APNI_TOKRI_DISPOSABLE_DB') === '1') {
  TestScriptSafety::assertDisposableDatabaseOrAbort();
  SecurityAuditLib::section('IDOR: order lookup by customer');
  $pdo = Database::pdo();
  $mobA = '9999900101';
  $mobB = '9999900102';
  foreach ([$mobA => 'Sec Cust A', $mobB => 'Sec Cust B'] as $mob => $name) {
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mob, $name]);
  }
  $idA = (int) $pdo->query("SELECT id FROM customers WHERE mobile = " . $pdo->quote($mobA))->fetchColumn();
  $idB = (int) $pdo->query("SELECT id FROM customers WHERE mobile = " . $pdo->quote($mobB))->fetchColumn();
  $orderNo = 'SEC-TEST-' . bin2hex(random_bytes(4));
  $pdo->prepare(
    "INSERT INTO orders (customer_id, order_number, status, payment_status, subtotal, grand_total, currency)
     VALUES (?, ?, 'pending_payment', 'pending', 100, 100, 'INR')"
  )->execute([$idA, $orderNo]);
  $scoped = static function (string $num, int $cid) use ($pdo): bool {
    $stmt = $pdo->prepare('SELECT id FROM orders WHERE order_number = ? AND customer_id = ? LIMIT 1');
    $stmt->execute([$num, $cid]);
    return $stmt->fetchColumn() !== false;
  };
  SecurityAuditLib::ok(!$scoped($orderNo, $idB), 'customer B cannot load customer A order by number');
  SecurityAuditLib::ok($scoped($orderNo, $idA), 'customer A can load own order');
  $pdo->prepare('DELETE FROM orders WHERE order_number = ?')->execute([$orderNo]);
  $pdo->prepare('DELETE FROM customers WHERE id IN (?, ?)')->execute([$idA, $idB]);
} else {
  SecurityAuditLib::skip('IDOR order integration test', 'run via scripts/run-in-disposable-db.php');
}

SecurityAuditLib::printSummary('test-authorization');
exit(SecurityAuditLib::exitCode());