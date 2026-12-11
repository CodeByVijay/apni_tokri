<?php

declare(strict_types=1);

/**
 * Checkout / payment security static + disposable DB checks.
 * php scripts/run-in-disposable-db.php scripts/security/test-checkout-payment.php
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
TestScriptSafety::assertDisposableDatabaseOrAbort();
SecurityAuditLib::resetCounters();

$root = SecurityAuditLib::root();
$verify = (string) file_get_contents($root . '/ajax/payment/verify.php');
SecurityAuditLib::ok(str_contains($verify, 'Csrf::requireValid'), 'payment verify requires CSRF');
SecurityAuditLib::ok(str_contains($verify, 'CustomerAuth'), 'payment verify requires customer');

$paySvc = (string) file_get_contents($root . '/includes/payment/service.php');
SecurityAuditLib::ok(str_contains($paySvc, 'storeWebhookEvent'), 'webhook idempotency storage');
SecurityAuditLib::ok(str_contains($paySvc, 'handleRazorpayWebhook') || str_contains($paySvc, 'Razorpay'), 'Razorpay webhook handler present');

$checkout = (string) file_get_contents($root . '/includes/commerce/checkout.php');
SecurityAuditLib::ok(substr_count($checkout, 'grand_total') > 3, 'checkout computes grand_total server-side');

$quote = (string) file_get_contents($root . '/ajax/checkout/quote.php');
SecurityAuditLib::ok(str_contains($quote, 'CartService::totals'), 'checkout quote uses server cart totals');

SecurityAuditLib::printSummary('test-checkout-payment');
exit(SecurityAuditLib::exitCode());