<?php

declare(strict_types=1);

/**
 * Phase 2 — cart cleanup idempotency, guest merge, activity recording.
 * php8.3 scripts/run-in-disposable-db.php scripts/test-customer-cart-activity.php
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

if (PHP_SAPI === 'cli') {
    AppSession::start(App::config()['session'] ?? []);
}

$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $m . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);
$mig = disposable_apply_migration_file(
    $pdo,
    $dbName,
    $root . '/database/migrations/1.54.0_customer_cart_events.sql'
);
$ok(!empty($mig['ok']), 'apply migration 1.54.0 on disposable DB' . (empty($mig['message']) ? '' : ' — ' . $mig['message']));
CartActivityService::resetReadyCache();
$ok(CartActivityService::tableReady($pdo) && CartActivityService::cleanupColumnsReady($pdo), 'activity + cleanup schema ready');
AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::resetCache();

$pdo->exec("INSERT INTO categories (name, slug) VALUES ('Veg', 'tmp-act-veg-" . bin2hex(random_bytes(2)) . "')");
$cat = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'Tom', ?, 'T', 'published')")
    ->execute([$cat, 'tmp-act-' . bin2hex(random_bytes(2))]);
$pid = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 40, 1000, 1)')
    ->execute([$pid, '500 g', 'V500']);
$vid = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 70, 1000, 1)')
    ->execute([$pid, '1 kg', 'V1K']);
$vid2 = (int) $pdo->lastInsertId();

$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
DeliveryConfig::resetCache();
AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();

$qtyOf = static function (int $cartId, int $variantId) use ($pdo): ?int {
    $s = $pdo->prepare('SELECT quantity FROM cart_items WHERE cart_id = ? AND variant_id = ?');
    $s->execute([$cartId, $variantId]);
    $v = $s->fetchColumn();

    return $v === false ? null : (int) $v;
};

$slugRow = $pdo->query('SELECT slug FROM products WHERE id = ' . $pid)->fetch(PDO::FETCH_ASSOC);
$slug = (string) ($slugRow['slug'] ?? '');

$makeCustomer = static function (string $mobile) use ($pdo): array {
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'Test User']);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default, receiver_name, receiver_phone)
         VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)'
    )->execute([$id, 'Home', 'L1', 'Indore', 'MP', '452010', 'Test User', $mobile]);

    return ['id' => $id, 'address_id' => (int) $pdo->lastInsertId()];
};

// --- Duplicate callback / legacy exempt ---
$legacyCust = $makeCustomer('9812001' . random_int(100, 999));
$legacyOrder = 'AT-LEG-' . bin2hex(random_bytes(3));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt)
     VALUES (?, ?, ?, 100, 0, 0, 100, ?, NOW(), 1)'
)->execute([$legacyOrder, $legacyCust['id'], 'confirmed', 'paid']);
$legacyId = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($legacyOrder))->fetchColumn();
$pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$legacyCust['id']]);
$legacyCart = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,?,?)')
    ->execute([$legacyCart, $vid, 5, 40]);
CartService::removeLinesForPaidOrder($legacyId, $legacyCust['id']);
$ok($qtyOf($legacyCart, $vid) === 5, 'legacy exempt paid order does not subtract on callback');

// --- Duplicate callback reproduction ---
$cust = $makeCustomer('9812002' . random_int(100, 999));
CustomerAuth::loginById($cust['id']);
CartService::add($slug, (string) $vid, 4);
$placed = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $cust['address_id'],
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'Test User',
    'customer_email' => 't@example.invalid',
]);
$ok(!empty($placed['ok']), 'checkout place order for cleanup test' . (empty($placed['message']) ? '' : ' — ' . $placed['message']));
if (empty($placed['ok'])) {
    echo 'failures=' . ($fail + 1) . PHP_EOL;
    exit(1);
}
$orderNo = (string) ($placed['order_number'] ?? '');
$orderId = $orderNo !== ''
    ? (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($orderNo))->fetchColumn()
    : 0;
$pay = $orderId > 0
    ? $pdo->query('SELECT idempotency_key, amount FROM payments WHERE order_id = ' . $orderId . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC)
    : false;
$ok(is_array($pay), 'payment row created for checkout order');
$cartId = (int) $pdo->query('SELECT id FROM carts WHERE customer_id = ' . $cust['id'] . ' LIMIT 1')->fetchColumn();
CartService::add($slug, (string) $vid, 3);
PaymentService::completePayment($orderNo, 'simulate', 'p1_' . $orderNo, 'gw_' . $orderNo, (float) $pay['amount'], 'INR', (string) $pay['idempotency_key'], 'e1');
$ok($qtyOf($cartId, $vid) === 3, 'first payment cleanup leaves unpurchased qty');
CartService::add($slug, (string) $vid, 2);
PaymentService::completePayment($orderNo, 'simulate', 'p1_' . $orderNo, 'gw_' . $orderNo, (float) $pay['amount'], 'INR', (string) $pay['idempotency_key'], 'e2');
$afterDup = $qtyOf($cartId, $vid);
$ok($afterDup === 5, 'duplicate callback does not subtract again (cart stays 5)');
$marker = $pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $orderId)->fetchColumn();
$ok($marker !== null && $marker !== false, 'cleanup marker set after first successful cleanup');

// --- Guest merge retry ---
$holder = $makeCustomer('9812003' . random_int(100, 999));
$guestSid = bin2hex(random_bytes(16));
$pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$holder['id']]);
$hCart = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,2,40)')->execute([$hCart, $vid]);
$pdo->prepare('INSERT INTO carts (session_id) VALUES (?)')->execute([$guestSid]);
$gCart = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,3,40)')->execute([$gCart, $vid]);
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,1,70)')->execute([$gCart, $vid2]);
$pdo->exec('DROP TRIGGER IF EXISTS trg_test_merge_fail');
$pdo->exec(
    'CREATE TRIGGER trg_test_merge_fail BEFORE INSERT ON cart_items FOR EACH ROW
     BEGIN IF NEW.variant_id = ' . $vid2 . ' THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'fail\'; END IF; END'
);
$_SESSION['guest_cart_sid'] = $guestSid;
try {
    CartService::mergeGuestIntoCustomer($holder['id']);
} catch (Throwable $e) {
}
$pdo->exec('DROP TRIGGER IF EXISTS trg_test_merge_fail');
CartService::mergeGuestIntoCustomer($holder['id']);
$ok($qtyOf($hCart, $vid) === 5, 'guest merge retry does not double-add guest qty');
$ok((int) $pdo->query('SELECT COUNT(*) FROM carts WHERE id = ' . $gCart)->fetchColumn() === 0, 'guest cart deleted after merge');

// --- Activity dedupe order placed ---
$evtPlaced = (int) $pdo->query(
    'SELECT COUNT(*) FROM customer_cart_events WHERE order_id = ' . $orderId . " AND event_type = 'order_placed'"
)->fetchColumn();
$ok($evtPlaced >= 1, 'order placed recorded at checkout');
CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $cust['address_id'],
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'T',
    'customer_email' => 't@example.invalid',
]);
$evtPlaced2 = (int) $pdo->query(
    'SELECT COUNT(*) FROM customer_cart_events WHERE order_id = ' . $orderId . " AND event_type = 'order_placed'"
)->fetchColumn();
$ok($evtPlaced2 === $evtPlaced, 'reused checkout does not duplicate order_placed event');

// --- Admin read isolation ---
$other = $makeCustomer('9812004' . random_int(100, 999));
$tlA = AdminCustomerCartActivityReadService::timelineForCustomer($cust['id'], 50, null, 0);
$tlB = AdminCustomerCartActivityReadService::timelineForCustomer($other['id'], 50, null, 0);
$ok($tlA['state'] !== 'invalid_customer' && count($tlA['events']) > 0, 'customer A has activity rows');
$ok($tlB['state'] === 'empty' || $tlB['events'] === [], 'customer B isolated from A activity');

// --- No matching cart lines still sets marker ---
$emptyCust = $makeCustomer('9812005' . random_int(100, 999));
$emptyNo = 'AT-NOCART-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt)
     VALUES (?, ?, ?, 40, 0, 0, 40, ?, NOW(), 0)'
)->execute([$emptyNo, $emptyCust['id'], 'confirmed', 'paid']);
$emptyOrderId = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($emptyNo))->fetchColumn();
$pdo->prepare('INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
               VALUES (?, ?, ?, ?, 2, 40, 80)')->execute([$emptyOrderId, $vid, 'Tom', '500 g']);
CartService::removeLinesForPaidOrder($emptyOrderId, $emptyCust['id']);
$emptyMarker = $pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $emptyOrderId)->fetchColumn();
$ok($emptyMarker !== null && $emptyMarker !== false, 'cleanup marker set when customer has no cart lines');

// --- Pending order paid after migration (non-exempt) runs cleanup once ---
$pendCust = $makeCustomer('9812006' . random_int(100, 999));
$pendNo = 'AT-PEND-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt)
     VALUES (?, ?, ?, 40, 0, 0, 40, ?, NOW(), 0)'
)->execute([$pendNo, $pendCust['id'], 'pending', 'unpaid']);
$pendId = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($pendNo))->fetchColumn();
$pdo->prepare('INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
               VALUES (?, ?, ?, ?, 3, 40, 120)')->execute([$pendId, $vid, 'Tom', '500 g']);
$pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$pendCust['id']]);
$pendCart = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,6,40)')->execute([$pendCart, $vid]);
$pdo->prepare('UPDATE orders SET payment_status = ?, status = ? WHERE id = ?')->execute(['paid', 'confirmed', $pendId]);
CartService::removeLinesForPaidOrder($pendId, $pendCust['id']);
$ok($qtyOf($pendCart, $vid) === 3, 'post-migration paid order subtracts matching qty once');
CartService::removeLinesForPaidOrder($pendId, $pendCust['id']);
$ok($qtyOf($pendCart, $vid) === 3, 'retry does not subtract again for non-exempt paid order');

// --- Pagination: stable id tie-break when created_at matches ---
$pagCust = $makeCustomer('9812007' . random_int(100, 999));
$pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$pagCust['id']]);
$pagCart = (int) $pdo->lastInsertId();
$ts = '2026-06-01 12:00:00';
for ($i = 0; $i < 55; ++$i) {
    $pdo->prepare(
        'INSERT INTO customer_cart_events (customer_id, cart_id, event_type, dedupe_key, qty_before, qty_after, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$pagCust['id'], $pagCart, 'quantity_increased', 'pag:' . $i, 1, 2, $ts]);
}
$pdo->prepare(
    'INSERT INTO customer_cart_events (customer_id, cart_id, event_type, dedupe_key, qty_before, qty_after, created_at)
     VALUES (?, ?, ?, ?, 1, 2, ?)'
)->execute([$pagCust['id'], $pagCart, 'quantity_increased', 'pag:older-high-id', '2026-05-01 10:00:00']);
$pdo->prepare(
    'INSERT INTO customer_cart_events (customer_id, cart_id, event_type, dedupe_key, qty_before, qty_after, created_at)
     VALUES (?, ?, ?, ?, 1, 2, ?)'
)->execute([$pagCust['id'], $pagCart, 'quantity_increased', 'pag:newer-low-id', '2026-07-01 10:00:00']);
$allIds = [];
$pageNo = 0;
$cursorAt = null;
$cursorId = 0;
do {
    $page = AdminCustomerCartActivityReadService::timelineForCustomer($pagCust['id'], 25, $cursorAt, $cursorId);
    foreach ($page['events'] as $ev) {
        $allIds[] = (int) $ev['id'];
    }
    ++$pageNo;
    if (empty($page['has_more'])) {
        break;
    }
    $cursorAt = (string) ($page['next_before_created_at'] ?? '');
    $cursorId = (int) ($page['next_before_id'] ?? 0);
    $ok($cursorAt !== '' && $cursorId > 0, 'pagination page ' . $pageNo . ' cursor complete');
} while ($pageNo < 10);
$uniqueIds = array_values(array_unique($allIds));
$totalEvents = (int) $pdo->query(
    'SELECT COUNT(*) FROM customer_cart_events WHERE customer_id = ' . $pagCust['id']
)->fetchColumn();
$ok(count($uniqueIds) === $totalEvents && $totalEvents >= 57, 'pagination loads every event without skip or duplicate');

// --- Guest activity attribution inside successful merge ---
$attrCust = $makeCustomer('9812008' . random_int(100, 999));
$attrSid = bin2hex(random_bytes(16));
$pdo->prepare('INSERT INTO carts (session_id) VALUES (?)')->execute([$attrSid]);
$attrGuest = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,1,40)')->execute([$attrGuest, $vid]);
$pdo->prepare(
    'INSERT INTO customer_cart_events (customer_id, cart_id, event_type, dedupe_key, qty_before, qty_after, created_at)
     VALUES (NULL, ?, ?, ?, 0, 1, ?)'
)->execute([$attrGuest, 'product_added', 'guest-only:' . bin2hex(random_bytes(2)), '2025-01-02 08:00:00']);
$_SESSION['guest_cart_sid'] = $attrSid;
CartService::mergeGuestIntoCustomer($attrCust['id']);
$guestLeft = (int) $pdo->query(
    'SELECT COUNT(*) FROM customer_cart_events WHERE cart_id = ' . $attrGuest . ' AND customer_id IS NULL'
)->fetchColumn();
$attrCount = (int) $pdo->query(
    'SELECT COUNT(*) FROM customer_cart_events WHERE cart_id = ' . $attrGuest . ' AND customer_id = ' . $attrCust['id']
)->fetchColumn();
$ok($guestLeft === 0 && $attrCount >= 1, 'guest cart events attributed to customer after merge');

$pdo->exec('DROP TRIGGER IF EXISTS trg_test_merge_fail');

echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);