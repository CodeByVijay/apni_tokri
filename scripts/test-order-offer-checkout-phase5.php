<?php

declare(strict_types=1);

/**
 * Phase 5 — storefront CheckoutService::placeOrder with offer attribution (disposable DB + simulate gateway).
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-order-offer-checkout-phase5.php
 */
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
    echo ($c ? 'OK' : 'FAIL') . "  {$m}\n";
    if (!$c) {
        $fail++;
    }
};

$pdo = Database::pdo();
$mig = dirname(__DIR__) . '/database/migrations/1.52.0_order_offer_snapshot.sql';
if (is_file($mig)) {
  disposable_apply_migration_file($pdo, (string) $pdo->query('SELECT DATABASE()')->fetchColumn(), $mig);
}
$ok(OrderDiscountAttribution::columnsReady($pdo), 'migration 1.52: snapshot columns');

AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();
$ok(PaymentGatewayConfig::useSimulatedCheckout(), 'simulate checkout active');

$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
DeliveryConfig::resetCache();
$ok(!DeliveryConfig::slotsEnabled(), 'delivery slots disabled for checkout fixture');

$mobile = '9700888' . random_int(100, 999);
$pdo->prepare('DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?))')->execute([$mobile]);
$pdo->prepare('DELETE FROM payments WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?))')->execute([$mobile]);
$pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
$pdo->prepare('DELETE FROM carts WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
$pdo->prepare('DELETE FROM customer_addresses WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);

$pdo->prepare('INSERT INTO customers (mobile, name, email, is_active) VALUES (?, ?, ?, 1)')
    ->execute([$mobile, 'P5 Checkout', 'p5checkout@example.invalid']);
$custId = (int) $pdo->lastInsertId();
$pin = '452010';
$probe = DeliveryService::evaluatePincode($pin);
$ok(!empty($probe['serviceable']), "fixture pin {$pin} serviceable");
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, area, city, state, pincode, is_default, receiver_name, receiver_phone)
     VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
)->execute([$custId, 'Home', '9 Test Lane', 'Vijay Nagar', 'Indore', 'MP', $pin, 'P5 Checkout', $mobile]);
$addrId = (int) $pdo->lastInsertId();

$fixture = $pdo->query(
    "SELECT p.slug, p.id AS product_id, p.category_id, v.id AS variant_id, v.price
     FROM products p
     INNER JOIN product_variants v ON v.product_id = p.id AND v.is_active = 1
     WHERE p.status = 'published' AND p.slug LIKE 'tmp-%'
     ORDER BY v.price DESC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$ok($fixture !== false, 'fixture product');
if (!$fixture) {
    exit(1);
}
$slug = (string) $fixture['slug'];
$variantId = (int) $fixture['variant_id'];
$price = (float) $fixture['price'];
$qty = max(2, (int) ceil(150 / max(0.01, $price)));

$marker = 'P5_CHK_' . bin2hex(random_bytes(2));

/** @return array<string, mixed>|null */
$placeFresh = static function (?string $couponCode = null) use ($custId, $addrId, $slug, $variantId, $qty): ?array {
    CustomerAuth::loginById($custId);
    CartService::clear();
    $add = CartService::add($slug, (string) $variantId, $qty);
    if (empty($add['ok'])) {
        echo '  cart add fail: ' . ($add['message'] ?? '') . "\n";
        return null;
    }
    if ($couponCode !== null && $couponCode !== '') {
        $cp = CartService::applyCoupon($couponCode);
        if (empty($cp['ok'])) {
            return null;
        }
    }
    $totals = CartService::totals($addrId, 'auto', null);
    $nonce = CheckoutService::freshNonce();
    $placed = CheckoutService::placeOrder([
        'checkout_nonce' => $nonce,
        'address_id' => $addrId,
        'delivery_slot' => 'auto',
        'delivery_date' => '',
        'customer_name' => 'P5 Checkout',
        'customer_email' => 'p5checkout@example.invalid',
        'payment_sim' => 'success',
    ]);
    if (empty($placed['ok'])) {
        echo '  placeOrder message: ' . ($placed['message'] ?? '') . "\n";
        $address = CustomerService::address($addrId, $custId);
        $lines = CartService::items();
        $totalsDbg = CartService::totals($addrId, 'auto', null);
        return null;
    }
    $placed['totals_at_checkout'] = $totals;
    return $placed;
};

/** @param array<string, mixed> $orderRow */
$reconcile = static function (array $orderRow, array $totals, string $label) use ($ok, $pdo): void {
    $offer = (float) ($orderRow['offer_discount'] ?? 0);
    $coupon = (float) ($orderRow['coupon_discount'] ?? 0);
    $disc = (float) ($orderRow['discount_total'] ?? 0);
    $grand = (float) ($orderRow['grand_total'] ?? 0);
    $sub = (float) ($orderRow['subtotal'] ?? 0);
    $fee = (float) ($orderRow['delivery_fee'] ?? 0);
    $tOffer = (float) ($totals['offer_discount'] ?? 0);
    $tCoupon = (float) ($totals['coupon_discount'] ?? 0);
    $tTotal = (float) ($totals['total'] ?? 0);
    $ok(abs($offer - $tOffer) < 0.02, "{$label}: offer_discount matches cart totals");
    $ok(abs($coupon - $tCoupon) < 0.02, "{$label}: coupon_discount matches cart totals");
    $ok(abs($disc - ($offer + $coupon)) < 0.02, "{$label}: discount_total = offer + coupon");
    $expectedGrand = $sub - $disc + $fee;
    $ok(abs($grand - $expectedGrand) < 0.05, "{$label}: grand_total reconciles");
    $ok(abs($grand - $tTotal) < 0.15, "{$label}: persisted grand ≈ checkout cart total");
    global $mobile;
    $payInit = PaymentService::initiateForOrder(
        (int) $orderRow['id'],
        (string) $orderRow['order_number'],
        $grand,
        $mobile
    );
    $ok(!empty($payInit['ok']), "{$label}: payment init amount");
    if (!empty($payInit['ok'])) {
        $payAmt = (float) ($pdo->query('SELECT amount FROM payments WHERE order_id = ' . (int) $orderRow['id'] . ' ORDER BY id DESC LIMIT 1')->fetchColumn() ?: 0);
        $ok(abs($payAmt - $grand) < 0.02, "{$label}: payment row amount");
    }
};

// --- No automatic offer ---
CartService::clear();
CustomerAuth::loginById($custId);
$baseTotals = CartService::totals($addrId, 'auto', null);
$placedNone = $placeFresh();
$ok($placedNone !== null, 'place: no offer');
if ($placedNone !== null) {
    $row = $pdo->query('SELECT * FROM orders WHERE order_number = ' . $pdo->quote((string) $placedNone['order_number']))->fetch(PDO::FETCH_ASSOC);
    $ok(is_array($row), 'order row loaded');
    if (is_array($row)) {
        $ok((float) $row['offer_discount'] === 0.0 && (float) $row['coupon_discount'] === 0.0, 'no offer snapshot amounts');
        $reconcile($row, $placedNone['totals_at_checkout'] ?? $baseTotals, 'no-offer');
    }
}

// --- Store 10% offer ---
$saveStore = OfferAdminService::save(null, [
    'name' => $marker . ' store10',
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'percent',
    'discount_value' => '10',
    'min_cart_value' => '50',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'stack_with_coupons' => '1',
    'is_active' => '1',
]);
$storeOfferId = (int) ($saveStore['id'] ?? 0);
$ok($storeOfferId > 0, 'fixture store offer');

$placedOffer = $placeFresh();
$ok($placedOffer !== null, 'place: automatic store offer');
if ($placedOffer !== null) {
    $row = $pdo->query('SELECT * FROM orders WHERE order_number = ' . $pdo->quote((string) $placedOffer['order_number']))->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        $ok((int) ($row['offer_id'] ?? 0) === $storeOfferId, 'offer_id snapshot');
        $ok((string) ($row['offer_name'] ?? '') === $marker . ' store10', 'offer_name snapshot');
        $ok((float) $row['offer_discount'] > 0, 'offer_discount > 0');
        $reconcile($row, $placedOffer['totals_at_checkout'], 'store-offer');
        $orderIdSnap = (int) $row['id'];
        $pdo->prepare('UPDATE offers SET name = ?, discount_value = 99, is_active = 0 WHERE id = ?')
            ->execute(['Renamed evil', $storeOfferId]);
        $after = $pdo->query('SELECT offer_name, offer_discount, grand_total FROM orders WHERE id = ' . $orderIdSnap)->fetch(PDO::FETCH_ASSOC);
        $ok((string) ($after['offer_name'] ?? '') === $marker . ' store10', 'immutability: offer_name after admin edit');
        $ok(abs((float) ($after['offer_discount'] ?? 0) - (float) $row['offer_discount']) < 0.01, 'immutability: offer_discount');
        OfferRepository::deleteForAdmin($storeOfferId);
        $afterDel = $pdo->query('SELECT offer_id, offer_discount FROM orders WHERE id = ' . $orderIdSnap)->fetch(PDO::FETCH_ASSOC);
        $ok((int) ($afterDel['offer_id'] ?? 0) === $storeOfferId, 'immutability: offer_id after delete (no FK)');
        $ok(abs((float) ($afterDel['offer_discount'] ?? 0) - (float) $row['offer_discount']) < 0.01, 'immutability: discount after offer delete');
    }
}

// --- Coupon only ---
$couponCode = 'P5COUP' . strtoupper(bin2hex(random_bytes(2)));
$pdo->prepare('DELETE FROM coupons WHERE code = ?')->execute([$couponCode]);
$pdo->prepare(
    'INSERT INTO coupons (code, discount_type, discount_value, min_cart_value, is_active, starts_at, ends_at)
     VALUES (?, ?, ?, ?, 1, DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 7 DAY))'
)->execute([$couponCode, 'fixed', 5, 0]);

$placedCoupon = $placeFresh($couponCode);
$ok($placedCoupon !== null, 'place: coupon only');
if ($placedCoupon !== null) {
    $row = $pdo->query('SELECT * FROM orders WHERE order_number = ' . $pdo->quote((string) $placedCoupon['order_number']))->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        $ok((float) $row['coupon_discount'] >= 4.99, 'coupon_discount persisted');
        $ok(strtoupper((string) ($row['coupon_code'] ?? '')) === $couponCode, 'coupon_code persisted');
        $reconcile($row, $placedCoupon['totals_at_checkout'], 'coupon-only');
    }
}

// --- Offer + stackable coupon ---
$saveStore2 = OfferAdminService::save(null, [
    'name' => $marker . ' stack',
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'fixed',
    'discount_value' => '8',
    'min_cart_value' => '',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'stack_with_coupons' => '1',
    'is_active' => '1',
]);
$ok((int) ($saveStore2['id'] ?? 0) > 0, 'stackable offer');

$placedBoth = $placeFresh($couponCode);
$ok($placedBoth !== null, 'place: offer + coupon stack');
if ($placedBoth !== null) {
    $row = $pdo->query('SELECT * FROM orders WHERE order_number = ' . $pdo->quote((string) $placedBoth['order_number']))->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        $ok((float) $row['offer_discount'] > 0 && (float) $row['coupon_discount'] > 0, 'both attribution fields');
        $reconcile($row, $placedBoth['totals_at_checkout'], 'stacked');
        $pres = OrderDiscountAttribution::presentation($row);
        $ok(count($pres['lines']) >= 2, 'presentation: split lines');
    }
}

// Cleanup marker offers
foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}
$pdo->prepare('DELETE FROM coupons WHERE code = ?')->execute([$couponCode]);

echo ($fail === 0 ? "ALL OK\n" : "FAILURES: {$fail}\n");
exit($fail === 0 ? 0 : 1);