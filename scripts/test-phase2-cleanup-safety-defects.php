<?php

declare(strict_types=1);

/**
 * Phase 2 defect closure: cart line reservations + reconcile failure recovery + ambiguous callbacks.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-phase2-cleanup-safety-defects.php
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
$root = dirname(__DIR__);
disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.54.0_customer_cart_events.sql');
disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.54.1_order_cart_cleanup_reservations.sql');
CartActivityService::resetReadyCache();
AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();
$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
DeliveryConfig::resetCache();

$pdo->exec("INSERT INTO categories (name, slug) VALUES ('V', 'sd-" . bin2hex(random_bytes(2)) . "')");
$cat = (int) $pdo->lastInsertId();
$slug = 'sd-p-' . bin2hex(random_bytes(2));
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'T', ?, 'T', 'published')")
    ->execute([$cat, $slug]);
$pid = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 40, 500, 1)')
    ->execute([$pid, '500g', 'SD500']);
$vid = (int) $pdo->lastInsertId();

$qtyOf = static function (int $cartId, int $variantId) use ($pdo): int {
    $v = $pdo->query('SELECT quantity FROM cart_items WHERE cart_id = ' . $cartId . ' AND variant_id = ' . $variantId)->fetchColumn();

    return $v === false ? 0 : (int) $v;
};

$mkCustomerWithAddress = static function () use ($pdo): array {
    $mobile = '98' . random_int(10000000, 99999999);
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'SD']);
    $cid = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default, receiver_name, receiver_phone)
         VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)'
    )->execute([$cid, 'H', 'L1', 'Indore', 'MP', '452010', 'SD', $mobile]);

    return ['id' => $cid, 'mobile' => $mobile];
};

$payWithCleanupPaused = static function (string $orderNo, int $oid) use ($pdo): void {
    $pay = $pdo->query('SELECT idempotency_key, amount FROM payments WHERE order_id = ' . $oid)->fetch(PDO::FETCH_ASSOC);
    AppSettings::set('commerce.cart_cleanup_active', '0');
    AppSettings::resetCache();
    PaymentService::completePayment(
        $orderNo,
        'simulate',
        'sd_' . bin2hex(random_bytes(3)),
        'gw_' . bin2hex(random_bytes(3)),
        (float) $pay['amount'],
        'INR',
        (string) $pay['idempotency_key'],
        'ev_' . bin2hex(random_bytes(3))
    );
    AppSettings::set('commerce.cart_cleanup_active', '1');
    AppSettings::resetCache();
};

// --- (1) Clear cart, re-add 5 after deferred payment of 2 ---
$c1 = $mkCustomerWithAddress();
$addr1 = (int) $pdo->query('SELECT id FROM customer_addresses WHERE customer_id = ' . $c1['id'] . ' LIMIT 1')->fetchColumn();
AppSession::start(App::config()['session'] ?? []);
CustomerAuth::loginById($c1['id']);
CartService::clear();
CartService::add($slug, (string) $vid, 2);
$placed1 = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $addr1,
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'SD',
    'customer_email' => 'sd1@example.invalid',
]);
$ono1 = (string) ($placed1['order_number'] ?? '');
$oid1 = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($ono1))->fetchColumn();
$cart1 = (int) $pdo->query('SELECT id FROM carts WHERE customer_id = ' . $c1['id'] . ' LIMIT 1')->fetchColumn();
$payWithCleanupPaused($ono1, $oid1);
$ok($qtyOf($cart1, $vid) === 2, '(1a) cart still 2 while cleanup paused');
CartService::clear();
CartService::add($slug, (string) $vid, 5);
$ok($qtyOf($cart1, $vid) === 5, '(1b) after clear + add, cart has 5 new units');
CartService::reconcilePendingCartCleanups(50);
$ok($qtyOf($cart1, $vid) === 5, '(1) deferred cleanup preserves all 5 re-added units');

// --- Remove and re-add ---
$c2 = $mkCustomerWithAddress();
$addr2 = (int) $pdo->query('SELECT id FROM customer_addresses WHERE customer_id = ' . $c2['id'] . ' LIMIT 1')->fetchColumn();
CustomerAuth::loginById($c2['id']);
CartService::clear();
CartService::add($slug, (string) $vid, 2);
$placed2 = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $addr2,
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'SD',
    'customer_email' => 'sd2@example.invalid',
]);
$ono2 = (string) ($placed2['order_number'] ?? '');
$oid2 = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($ono2))->fetchColumn();
$cart2 = (int) $pdo->query('SELECT id FROM carts WHERE customer_id = ' . $c2['id'] . ' LIMIT 1')->fetchColumn();
$payWithCleanupPaused($ono2, $oid2);
CartService::remove((string) $vid);
CartService::add($slug, (string) $vid, 4);
$ok($qtyOf($cart2, $vid) === 4, '(2 prep) remove + re-add yields 4');
CartService::reconcilePendingCartCleanups(50);
$ok($qtyOf($cart2, $vid) === 4, '(2) remove + re-add: deferred cleanup does not subtract old purchase');

// --- Decrease then increase (same cart line id) ---
$c3 = $mkCustomerWithAddress();
$addr3 = (int) $pdo->query('SELECT id FROM customer_addresses WHERE customer_id = ' . $c3['id'] . ' LIMIT 1')->fetchColumn();
CustomerAuth::loginById($c3['id']);
CartService::clear();
CartService::add($slug, (string) $vid, 2);
$item3 = (int) $pdo->query('SELECT id FROM cart_items WHERE cart_id = (SELECT id FROM carts WHERE customer_id = ' . $c3['id'] . ' LIMIT 1) AND variant_id = ' . $vid)->fetchColumn();
$placed3 = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $addr3,
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'SD',
    'customer_email' => 'sd3@example.invalid',
]);
$ono3 = (string) ($placed3['order_number'] ?? '');
$oid3 = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($ono3))->fetchColumn();
$cart3 = (int) $pdo->query('SELECT id FROM carts WHERE customer_id = ' . $c3['id'] . ' LIMIT 1')->fetchColumn();
$payWithCleanupPaused($ono3, $oid3);
CartService::updateQty((string) $vid, 1);
CartService::updateQty((string) $vid, 6);
$stillSame = (int) $pdo->query('SELECT id FROM cart_items WHERE cart_id = ' . $cart3 . ' AND variant_id = ' . $vid)->fetchColumn();
$ok($stillSame === $item3, '(3) decrease/increase keeps cart_item id');
CartService::reconcilePendingCartCleanups(50);
$ok($qtyOf($cart3, $vid) === 4, '(3) decrease then increase: subtract reserved 2 from 6 → 4');

// --- Unchanged cart ---
$c4 = $mkCustomerWithAddress();
$addr4 = (int) $pdo->query('SELECT id FROM customer_addresses WHERE customer_id = ' . $c4['id'] . ' LIMIT 1')->fetchColumn();
CustomerAuth::loginById($c4['id']);
CartService::clear();
CartService::add($slug, (string) $vid, 2);
$placed4 = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $addr4,
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'SD',
    'customer_email' => 'sd4@example.invalid',
]);
$ono4 = (string) ($placed4['order_number'] ?? '');
$oid4 = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($ono4))->fetchColumn();
$cart4 = (int) $pdo->query('SELECT id FROM carts WHERE customer_id = ' . $c4['id'] . ' LIMIT 1')->fetchColumn();
$payWithCleanupPaused($ono4, $oid4);
CartService::reconcilePendingCartCleanups(50);
$ok($qtyOf($cart4, $vid) === 0, '(4) unchanged cart: purchased lines removed');

// --- Repeated payment callback ---
$c5 = $mkCustomerWithAddress();
$addr5 = (int) $pdo->query('SELECT id FROM customer_addresses WHERE customer_id = ' . $c5['id'] . ' LIMIT 1')->fetchColumn();
CustomerAuth::loginById($c5['id']);
CartService::clear();
CartService::add($slug, (string) $vid, 2);
$placed5 = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $addr5,
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'SD',
    'customer_email' => 'sd5@example.invalid',
]);
$ono5 = (string) ($placed5['order_number'] ?? '');
$oid5 = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($ono5))->fetchColumn();
$cart5 = (int) $pdo->query('SELECT id FROM carts WHERE customer_id = ' . $c5['id'] . ' LIMIT 1')->fetchColumn();
$pay = $pdo->query('SELECT idempotency_key, amount FROM payments WHERE order_id = ' . $oid5)->fetch(PDO::FETCH_ASSOC);
PaymentService::completePayment($ono5, 'simulate', 'p5a', 'g5a', (float) $pay['amount'], 'INR', (string) $pay['idempotency_key'], 'e5a');
PaymentService::completePayment($ono5, 'simulate', 'p5b', 'g5b', (float) $pay['amount'], 'INR', (string) $pay['idempotency_key'], 'e5b');
$ok($qtyOf($cart5, $vid) === 0, '(5) duplicate payment callback removes purchased qty once');

// --- (3) Ambiguous direct callback: non-exempt, pending=0, no marker, no snapshot ---
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['99' . random_int(10000000, 99999999), 'Amb']);
$cAmb = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$cAmb]);
$cartAmb = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,5,40)')->execute([$cartAmb, $vid]);
$onoAmb = 'AT-AMB-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt, cart_lines_cleanup_pending)
     VALUES (?, ?, ?, 80,0,0,80,?,NOW(),0,0)'
)->execute([$onoAmb, $cAmb, 'confirmed', 'paid']);
$oidAmb = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($onoAmb))->fetchColumn();
$pdo->prepare(
    'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
     VALUES (?, ?, ?, ?, 2, 40, 80)'
)->execute([$oidAmb, $vid, 'T', '500g']);
$ambThrown = false;
try {
    CartService::removeLinesForPaidOrder($oidAmb, $cAmb);
} catch (CartCleanupAmbiguousException $e) {
    $ambThrown = true;
}
$ok($ambThrown, '(3) ambiguous paid order throws instead of blind subtract');
$ok($qtyOf($cartAmb, $vid) === 5, '(3) ambiguous: cart quantity preserved');
$markerAmb = $pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $oidAmb)->fetchColumn();
$ok($markerAmb === null, '(3) ambiguous: no completion marker fabricated');
$idemAmb = 'amb-' . bin2hex(random_bytes(4));
$pdo->prepare(
    'INSERT INTO payments (order_id, idempotency_key, amount, currency, status, gateway) VALUES (?,?,?,?,?,?)'
)->execute([$oidAmb, $idemAmb, 80.0, 'INR', 'captured', 'simulate']);
PaymentService::completePayment($onoAmb, 'simulate', 'amb1', 'gw1', 80.0, 'INR', $idemAmb, 'ev1');
PaymentService::completePayment($onoAmb, 'simulate', 'amb2', 'gw2', 80.0, 'INR', $idemAmb, 'ev2');
$ok($qtyOf($cartAmb, $vid) === 5, '(3) duplicate payment callback on ambiguous order does not subtract');

// --- (2) Reconcile failure keeps pending; retry succeeds ---
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['97' . random_int(10000000, 99999999), 'Rec']);
$cRec = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$cRec]);
$cartRec = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,3,40)')->execute([$cartRec, $vid]);
$onoRec = 'AT-REC-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt, cart_lines_cleanup_pending)
     VALUES (?, ?, ?, 80,0,0,80,?,NOW(),0,1)'
)->execute([$onoRec, $cRec, 'confirmed', 'paid']);
$oidRec = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($onoRec))->fetchColumn();
$pdo->prepare(
    'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
     VALUES (?, ?, ?, ?, 2, 40, 80)'
)->execute([$oidRec, $vid, 'T', '500g']);
$stockBefore = (int) $pdo->query('SELECT stock_qty FROM product_variants WHERE id = ' . $vid)->fetchColumn();
$batchFail = CartService::reconcilePendingCartCleanupsBatch(50, false);
$ok((int) ($batchFail['failed'] ?? 0) >= 1, '(2) reconcile reports failure for missing snapshot');
$ok((int) $pdo->query('SELECT cart_lines_cleanup_pending FROM orders WHERE id = ' . $oidRec)->fetchColumn() === 1, '(2) failed cleanup stays pending');
$ok($qtyOf($cartRec, $vid) === 3, '(2) failed cleanup: cart unchanged');
$dryRec = CartService::reconcilePendingCartCleanupsBatch(50, true);
$ok(in_array($oidRec, $dryRec['preview_ids'], true), '(2) dry-run still lists failed pending order');
$ok((int) $pdo->query('SELECT stock_qty FROM product_variants WHERE id = ' . $vid)->fetchColumn() === $stockBefore, '(2) stock unchanged after failed cleanup');

Database::transaction(static function () use ($oidRec, $cRec): void {
    $pdo = Database::pdo();
    CartService::captureCartCleanupReservationsOnConnection($pdo, $oidRec, $cRec);
});
CartService::reconcilePendingCartCleanups(50);
$ok($qtyOf($cartRec, $vid) === 1, '(2) retry after snapshot: 3-2=1');
$ok((int) $pdo->query('SELECT cart_lines_cleanup_pending FROM orders WHERE id = ' . $oidRec)->fetchColumn() === 0, '(2) retry clears pending');
$ok($pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $oidRec)->fetchColumn() !== null, '(2) retry sets marker exactly once');

// --- Post-payment add on same cart_item (reserved qty only) ---
$c6 = $mkCustomerWithAddress();
$addr6 = (int) $pdo->query('SELECT id FROM customer_addresses WHERE customer_id = ' . $c6['id'] . ' LIMIT 1')->fetchColumn();
CustomerAuth::loginById($c6['id']);
CartService::clear();
CartService::add($slug, (string) $vid, 2);
$placed6 = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $addr6,
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'SD',
    'customer_email' => 'sd6@example.invalid',
]);
$ono6 = (string) ($placed6['order_number'] ?? '');
$oid6 = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($ono6))->fetchColumn();
$cart6 = (int) $pdo->query('SELECT id FROM carts WHERE customer_id = ' . $c6['id'] . ' LIMIT 1')->fetchColumn();
$payWithCleanupPaused($ono6, $oid6);
CartService::add($slug, (string) $vid, 1);
$ok($qtyOf($cart6, $vid) === 3, '(6 prep) post-payment add on same line → 3');
CartService::reconcilePendingCartCleanups(50);
$ok($qtyOf($cart6, $vid) === 1, '(6) only reserved 2 removed from 3 → 1');

ob_end_flush();
echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);