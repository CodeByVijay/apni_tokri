<?php

declare(strict_types=1);

/**
 * Targeted Phase 2 safety confirmation (disposable DB).
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-targeted-phase2-safety-confirmation.php
 */
ob_start();
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();
TestScriptSafety::assertSafeToMutateSettings();

$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail): void {
    echo ($c ? 'PASS' : 'FAIL') . ': ' . $m . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
disposable_apply_migration_file($pdo, $dbName, dirname(__DIR__) . '/database/migrations/1.54.0_customer_cart_events.sql');
disposable_apply_migration_file($pdo, $dbName, dirname(__DIR__) . '/database/migrations/1.54.1_order_cart_cleanup_reservations.sql');
CartActivityService::resetReadyCache();
AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();
$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
DeliveryConfig::resetCache();

$pdo->exec("INSERT INTO categories (name, slug) VALUES ('V', 'tc-" . bin2hex(random_bytes(2)) . "')");
$cat = (int) $pdo->lastInsertId();
$slug = 'tc-p-' . bin2hex(random_bytes(2));
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'T', ?, 'T', 'published')")
    ->execute([$cat, $slug]);
$pid = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 40, 100, 1)')
    ->execute([$pid, '500g', 'TC500']);
$vid = (int) $pdo->lastInsertId();

$mobile = '98133' . random_int(100000, 999999);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'T']);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default, receiver_name, receiver_phone)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)'
)->execute([$custId, 'H', 'L1', 'Indore', 'MP', '452010', 'T User', $mobile]);

$qty = static function (int $cartId, int $variantId) use ($pdo): int {
    $v = $pdo->query('SELECT quantity FROM cart_items WHERE cart_id = ' . $cartId . ' AND variant_id = ' . $variantId)->fetchColumn();

    return $v === false ? 0 : (int) $v;
};

// --- (1) Legacy exempt paid: duplicate payment callbacks ---
$pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$custId]);
$cartLegacy = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,7,40)')->execute([$cartLegacy, $vid]);
$legNo = 'AT-LEG-PAY-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt)
     VALUES (?, ?, ?, 160,0,0,160,?,NOW(),1)'
)->execute([$legNo, $custId, 'confirmed', 'paid']);
$legId = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($legNo))->fetchColumn();
$pdo->prepare(
    'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
     VALUES (?, ?, ?, ?, 4, 40, 160)'
)->execute([$legId, $vid, 'T', '500g']);
$idempotencyLeg = 'leg-idem-' . bin2hex(random_bytes(4));
$pdo->prepare(
    'INSERT INTO payments (order_id, idempotency_key, amount, currency, status, gateway) VALUES (?,?,?,?,?,?)'
)->execute([$legId, $idempotencyLeg, 160.0, 'INR', 'captured', 'simulate']);
PaymentService::completePayment($legNo, 'simulate', 'lg1', 'gw1', 160.0, 'INR', $idempotencyLeg, 'ev1');
PaymentService::completePayment($legNo, 'simulate', 'lg2', 'gw2', 160.0, 'INR', $idempotencyLeg, 'ev2');
$ok($qty($cartLegacy, $vid) === 7, '(1) legacy exempt: duplicate payment callbacks do not subtract cart');

// --- (2) Pending persisted with payment transaction ---
$p2mobile = '98' . random_int(10000000, 99999999);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$p2mobile, 'P2']);
$p2 = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default, receiver_name, receiver_phone)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)'
)->execute([$p2, 'H', 'L1', 'Indore', 'MP', '452010', 'P2 User', $p2mobile]);
$p2addr = (int) $pdo->query('SELECT id FROM customer_addresses WHERE customer_id = ' . $p2 . ' LIMIT 1')->fetchColumn();
AppSession::start(App::config()['session'] ?? []);
CustomerAuth::loginById($p2);
CartService::clear();
CartService::add($slug, (string) $vid, 3);
$placed2 = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $p2addr,
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'P2 User',
    'customer_email' => 'p2@example.invalid',
]);
$ok(!empty($placed2['ok']), '(2) checkout places unpaid order (' . (string) ($placed2['message'] ?? 'no message') . ')');
$ono2 = (string) ($placed2['order_number'] ?? '');
$oid2 = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($ono2))->fetchColumn();
$pay2 = $oid2 > 0
    ? $pdo->query('SELECT idempotency_key, amount FROM payments WHERE order_id = ' . $oid2)->fetch(PDO::FETCH_ASSOC)
    : false;
AppSettings::set('commerce.cart_cleanup_active', '0');
AppSettings::resetCache();
$res2 = is_array($pay2)
    ? PaymentService::completePayment(
        $ono2,
        'simulate',
        'p2a',
        'g2a',
        (float) $pay2['amount'],
        'INR',
        (string) $pay2['idempotency_key'],
        'e2a'
    )
    : ['ok' => false];
$ok(!empty($res2['ok']), '(2) payment completes with cleanup paused');
$row2 = $oid2 > 0
    ? $pdo->query('SELECT cart_lines_cleanup_pending, cart_lines_removed_at FROM orders WHERE id = ' . $oid2)->fetch(PDO::FETCH_ASSOC)
    : false;
$ok(is_array($row2) && (int) ($row2['cart_lines_cleanup_pending'] ?? 0) === 1, '(2) pending=1 set when payment commits with cleanup paused');
$ok(is_array($row2) && $row2['cart_lines_removed_at'] === null, '(2) no fabricated cleanup marker');
AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::resetCache();

// --- (3) Deferred cleanup vs quantities added after payment ---
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['98135' . random_int(100000, 999999), 'P3']);
$p3 = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$p3]);
$p3cart = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,2,40)')->execute([$p3cart, $vid]);
$ono3 = 'AT-P3-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt, cart_lines_cleanup_pending)
     VALUES (?, ?, ?, 80,0,0,80,?,NOW(),0,1)'
)->execute([$ono3, $p3, 'confirmed', 'paid']);
$oid3 = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($ono3))->fetchColumn();
$pdo->prepare(
    'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
     VALUES (?, ?, ?, ?, 2, 40, 80)'
)->execute([$oid3, $vid, 'T', '500g']);
Database::transaction(static function () use ($oid3, $p3): void {
    CartService::captureCartCleanupReservationsOnConnection(Database::pdo(), $oid3, $p3);
});
$pdo->prepare('DELETE FROM cart_items WHERE cart_id = ?')->execute([$p3cart]);
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,5,40)')->execute([$p3cart, $vid]);
CartService::reconcilePendingCartCleanups(10);
$ok($qty($p3cart, $vid) === 5, '(3) clear + re-add: deferred cleanup preserves 5 new units');

// --- (4) Reconcile failure keeps pending ---
$ono4 = 'AT-P4-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt, cart_lines_cleanup_pending)
     VALUES (?, ?, ?, 80,0,0,80,?,NOW(),0,1)'
)->execute([$ono4, $p3, 'confirmed', 'paid']);
$oid4 = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($ono4))->fetchColumn();
$pdo->prepare(
    'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
     VALUES (?, ?, ?, ?, 2, 40, 80)'
)->execute([$oid4, $vid, 'T', '500g']);
$pdo->prepare('UPDATE cart_items SET quantity = 4 WHERE cart_id = ? AND variant_id = ?')->execute([$p3cart, $vid]);
$b4 = CartService::reconcilePendingCartCleanupsBatch(50, false);
$ok((int) ($b4['failed'] ?? 0) >= 1, '(4) reconcile failure reported');
$ok((int) $pdo->query('SELECT cart_lines_cleanup_pending FROM orders WHERE id = ' . $oid4)->fetchColumn() === 1, '(4) failed order stays pending');

ob_end_flush();
echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);