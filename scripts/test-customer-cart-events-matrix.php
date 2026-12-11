<?php

declare(strict_types=1);

/**
 * All 11 cart activity event types + coupon matrix + admin read-only.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-customer-cart-events-matrix.php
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
    echo ($c ? 'OK' : 'FAIL') . ': ' . $m . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
disposable_apply_migration_file($pdo, $dbName, dirname(__DIR__) . '/database/migrations/1.54.0_customer_cart_events.sql');
CartActivityService::resetReadyCache();
AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::resetCache();
$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
DeliveryConfig::resetCache();

$types = array_keys(CartActivityService::adminLabelMap());
$ok(count($types) === 11, 'service defines 11 event types');

$pdo->exec("INSERT INTO categories (name, slug) VALUES ('V', 'mx-" . bin2hex(random_bytes(2)) . "')");
$cat = (int) $pdo->lastInsertId();
$slug = 'mx-p-' . bin2hex(random_bytes(2));
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'Tom', ?, 'T', 'published')")
    ->execute([$cat, $slug]);
$pid = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 40, 100, 1)')
    ->execute([$pid, '500 g', 'M500']);
$vid = (int) $pdo->lastInsertId();

$mobile = '9812444' . random_int(100, 999);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'Mx']);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default, receiver_name, receiver_phone)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)'
)->execute([$custId, 'H', 'L1', 'Indore', 'MP', '452010', 'Mx User', $mobile]);
$addrId = (int) $pdo->lastInsertId();

$evtBefore = (int) $pdo->query('SELECT COUNT(*) FROM customer_cart_events WHERE customer_id = ' . $custId)->fetchColumn();
AdminCustomerCartActivityReadService::timelineForCustomer($custId, 5, null, 0);
$evtAfterAdminRead = (int) $pdo->query('SELECT COUNT(*) FROM customer_cart_events WHERE customer_id = ' . $custId)->fetchColumn();
$ok($evtAfterAdminRead === $evtBefore, 'admin read does not insert events');

ob_start();
AppSession::start(App::config()['session'] ?? []);
CustomerAuth::loginById($custId);
CartService::add($slug, (string) $vid, 2);
CartService::updateQty((string) $vid, 4);
CartService::updateQty((string) $vid, 3);
CartService::remove((string) $vid);
CartService::add($slug, (string) $vid, 2);

$couponOk = 'MXSAVE10';
$pdo->prepare(
    'INSERT INTO coupons (code, discount_type, discount_value, min_cart_value, is_active, starts_at, ends_at)
     VALUES (?, ?, ?, 0, 1, DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 30 DAY))'
)->execute([$couponOk, 'percent', 10]);
CartService::applyCoupon($couponOk);
$removed = CartService::removeCoupon();
$ok(!empty($removed['ok']), 'coupon removed');

$expired = 'MXEXPIRED';
$pdo->prepare(
    'INSERT INTO coupons (code, discount_type, discount_value, is_active, starts_at, ends_at)
     VALUES (?, ?, ?, 1, DATE_SUB(NOW(), INTERVAL 30 DAY), DATE_SUB(NOW(), INTERVAL 1 DAY))'
)->execute([$expired, 'percent', 5]);
$pdo->prepare('UPDATE carts SET coupon_code = ? WHERE customer_id = ?')->execute([$expired, $custId]);
CartService::totals();

$guestSid = bin2hex(random_bytes(16));
$pdo->prepare('INSERT INTO carts (session_id) VALUES (?)')->execute([$guestSid]);
$gCart = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,1,40)')->execute([$gCart, $vid]);
$_SESSION['guest_cart_sid'] = $guestSid;
CartService::mergeGuestIntoCustomer($custId);

AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();
$placed = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $addrId,
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'Mx User',
    'customer_email' => 'mx@example.invalid',
]);
$ok(!empty($placed['ok']), 'order placed for events');
$orderNo = (string) ($placed['order_number'] ?? '');
$orderId = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($orderNo))->fetchColumn();
if ($orderId > 0) {
    $pay = $pdo->query('SELECT idempotency_key, amount FROM payments WHERE order_id = ' . $orderId)->fetch(PDO::FETCH_ASSOC);
    if (is_array($pay)) {
        PaymentService::completePayment($orderNo, 'simulate', 'mx_p', 'mx_g', (float) $pay['amount'], 'INR', (string) $pay['idempotency_key'], 'mx_e');
    }
}
ob_end_clean();

$seen = [];
$rows = $pdo->query(
    'SELECT DISTINCT event_type FROM customer_cart_events WHERE customer_id = ' . $custId
)->fetchAll(PDO::FETCH_COLUMN);
foreach ($rows as $t) {
    $seen[(string) $t] = true;
}
$required = [
    CartActivityService::TYPE_PRODUCT_ADDED,
    CartActivityService::TYPE_QUANTITY_INCREASED,
    CartActivityService::TYPE_QUANTITY_DECREASED,
    CartActivityService::TYPE_PRODUCT_REMOVED,
    CartActivityService::TYPE_COUPON_APPLIED,
    CartActivityService::TYPE_COUPON_REMOVED,
    CartActivityService::TYPE_COUPON_CLEARED_INVALID,
    CartActivityService::TYPE_GUEST_MERGED,
    CartActivityService::TYPE_ORDER_PLACED,
    CartActivityService::TYPE_PURCHASED_REMOVED,
];
foreach ($required as $rtype) {
    $ok(isset($seen[$rtype]), 'event recorded: ' . $rtype);
}
$placedCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM customer_cart_events WHERE customer_id = {$custId} AND event_type = 'order_placed'"
)->fetchColumn();
$ok($placedCount === 1, 'single order_placed (not duplicate purchase)');
$invalidCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM customer_cart_events WHERE customer_id = {$custId} AND event_type = 'coupon_cleared_invalid'"
)->fetchColumn();
$ok($invalidCount >= 1, 'coupon invalidation recorded');

// cart_cleared optional if not triggered — trigger clear
ob_start();
AppSession::start(App::config()['session'] ?? []);
CustomerAuth::loginById($custId);
CartService::add($slug, (string) $vid, 1);
CartService::clear();
ob_end_clean();
$ok(
    (int) $pdo->query(
        "SELECT COUNT(*) FROM customer_cart_events WHERE customer_id = {$custId} AND event_type = 'cart_cleared'"
    )->fetchColumn() >= 1,
    'event recorded: cart_cleared'
);

echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);