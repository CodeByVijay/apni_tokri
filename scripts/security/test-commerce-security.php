<?php

declare(strict_types=1);

/**
 * E-commerce business logic guards (cart prices, payment gates, coupons).
 * CLI: php scripts/run-in-disposable-db.php scripts/security/test-commerce-security.php
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
SecurityAuditLib::resetCounters();

$root = SecurityAuditLib::root();

SecurityAuditLib::section('Cart delegates to CartService');
$demoCart = (string) file_get_contents($root . '/includes/demo/cart.php');
SecurityAuditLib::ok(str_contains($demoCart, 'CartService::add'), 'DemoCart delegates add to CartService');
$ajaxAdd = (string) file_get_contents($root . '/ajax/cart/add.php');
SecurityAuditLib::ok(str_contains($ajaxAdd, 'Csrf::requireValid'), 'cart add requires CSRF');

SecurityAuditLib::section('Checkout quote requires login');
$quote = (string) file_get_contents($root . '/ajax/checkout/quote.php');
SecurityAuditLib::ok(str_contains($quote, 'CustomerAuth::check'), 'checkout quote requires customer session');

SecurityAuditLib::section('Production payment simulate');
if (AppEnvironment::isProduction()) {
  SecurityAuditLib::ok(!AppEnvironment::allowsSimulatedPaymentEndpoint(), 'simulate endpoint disabled in production');
} else {
  SecurityAuditLib::ok(true, 'simulate endpoint policy skipped (non-production env)');
}

if (getenv('APNI_TOKRI_DISPOSABLE_DB') === '1') {
  TestScriptSafety::assertDisposableDatabaseOrAbort();
  SecurityAuditLib::section('Negative unit price blocked from cart');
  $pdo = Database::pdo();
  $categoryId = (int) $pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
  if ($categoryId <= 0) {
    SecurityAuditLib::skip('cart negative price test', 'no categories');
  } else {
    $slug = 'sec-neg-price-' . bin2hex(random_bytes(3));
    $pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'Sec Neg', ?, 'SEC-NEG', 'published')")
      ->execute([$categoryId, $slug]);
    $productId = (int) $pdo->lastInsertId();
    $pdo->prepare(
      'INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active, sort_order) VALUES (?, ?, ?, ?, 5, 1, 0)'
    )->execute([$productId, 'Neg', 'SEC-NEG-V', -5]);
    $vid = (int) $pdo->lastInsertId();
    CatalogueGateway::reset();
    $r = CartService::add($slug, (string) $vid, 1);
    SecurityAuditLib::ok(isset($r['ok']) && $r['ok'] === false, 'negative display price cannot enter cart');
    $pdo->prepare('DELETE FROM product_variants WHERE product_id = ?')->execute([$productId]);
    $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
  }
} else {
  SecurityAuditLib::skip('cart negative price integration', 'run via scripts/run-in-disposable-db.php');
}

SecurityAuditLib::printSummary('test-commerce-security');
exit(SecurityAuditLib::exitCode());