<?php

declare(strict_types=1);

/**
 * Phase 5B — extended offer order scenarios (disposable DB, simulate gateway).
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/includes/admin_assisted_test_helpers.php';
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';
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
$db = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
disposable_apply_migration_file($pdo, $db, dirname(__DIR__) . '/database/migrations/1.52.0_order_offer_snapshot.sql');
$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
DeliveryConfig::resetCache();
AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();

$fix = $pdo->query(
    "SELECT p.slug, p.id AS product_id, p.category_id, v.id AS variant_id, v.price
     FROM products p INNER JOIN product_variants v ON v.product_id=p.id AND v.is_active=1
     WHERE p.status='published' AND p.slug LIKE 'tmp-%' ORDER BY v.price DESC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$slug = (string) ($fix['slug'] ?? '');
$productId = (int) ($fix['product_id'] ?? 0);
$categoryId = (int) ($fix['category_id'] ?? 0);
$variantId = (int) ($fix['variant_id'] ?? 0);
$price = (float) ($fix['price'] ?? 0);
$qty = max(2, (int) ceil(200 / max(0.01, $price)));
$marker = 'P5B_' . bin2hex(random_bytes(2));

$mkCustomer = static function (string $mobile) use ($pdo): array {
    $pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile=?)')->execute([$mobile]);
    $pdo->prepare('DELETE FROM carts WHERE customer_id IN (SELECT id FROM customers WHERE mobile=?)')->execute([$mobile]);
    $pdo->prepare('DELETE FROM customer_addresses WHERE customer_id IN (SELECT id FROM customers WHERE mobile=?)')->execute([$mobile]);
    $pdo->prepare('DELETE FROM customers WHERE mobile=?')->execute([$mobile]);
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'P5B']);
    $cid = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO customer_addresses (customer_id, label, line1, area, city, state, pincode, is_default, receiver_name, receiver_phone)
         VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
    )->execute([$cid, 'Home', 'L1', 'VN', 'Indore', 'MP', '452010', 'P5B', $mobile]);
    return ['id' => $cid, 'addr' => (int) $pdo->lastInsertId()];
};

$cust = $mkCustomer('9700777' . random_int(100, 999));
$custId = $cust['id'];
$addrId = $cust['addr'];

$reconcile = static function (array $row, array $totals, string $label) use ($ok): void {
    $offer = (float) ($row['offer_discount'] ?? 0);
    $coupon = (float) ($row['coupon_discount'] ?? 0);
    $disc = (float) ($row['discount_total'] ?? 0);
    $grand = (float) ($row['grand_total'] ?? 0);
    $sub = (float) ($row['subtotal'] ?? 0);
    $fee = (float) ($row['delivery_fee'] ?? 0);
    $ok(abs($disc - ($offer + $coupon)) < 0.001, "{$label}: discount_total = offer + coupon");
    $ok(abs($grand - ($sub - $disc + $fee)) < 0.001, "{$label}: grand_total exact");
    $ok(abs($grand - (float) ($totals['total'] ?? 0)) < 0.001, "{$label}: matches cart total");
    $ok(abs($offer - (float) ($totals['offer_discount'] ?? 0)) < 0.001, "{$label}: offer_discount");
    $ok(abs($coupon - (float) ($totals['coupon_discount'] ?? 0)) < 0.001, "{$label}: coupon_discount");
};

$place = static function (?string $coupon = null, ?int $loginId = null, ?int $useAddrId = null) use ($custId, $addrId, $slug, $variantId, $qty, $pdo, $reconcile): ?array {
    $uid = $loginId ?? $custId;
    $aid = $useAddrId ?? $addrId;
    CustomerAuth::loginById($uid);
    CartService::clear();
    CartService::add($slug, (string) $variantId, $qty);
    if ($coupon) {
        CartService::applyCoupon($coupon);
    }
    $totals = CartService::totals($aid, 'auto', null);
    $nonce = CheckoutService::freshNonce();
    $placed = CheckoutService::placeOrder([
        'checkout_nonce' => $nonce,
        'address_id' => $aid,
        'delivery_slot' => 'auto',
        'delivery_date' => '',
        'customer_name' => 'P5B',
        'customer_email' => 'p5b-' . $uid . '@example.invalid',
    ]);
    if (empty($placed['ok'])) {
        echo '  place fail: ' . ($placed['message'] ?? '') . "\n";
        return null;
    }
    $row = $pdo->query('SELECT * FROM orders WHERE order_number=' . $pdo->quote((string) $placed['order_number']))->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }
    $reconcile($row, $totals, 'place');
    return ['row' => $row, 'totals' => $totals];
};

$saveOffer = static function (array $post) use ($marker): int {
    $post['name'] = $marker . '_' . ($post['name'] ?? 'x');
    $post['is_active'] = '1';
    $post['customer_mode'] = $post['customer_mode'] ?? OfferAdminService::CUSTOMERS_ALL;
    $r = OfferAdminService::save(null, $post);
    return (int) ($r['id'] ?? 0);
};

foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}

// Category
$saveOffer(['name' => 'cat', 'scope' => 'category', 'target_id' => (string) $categoryId, 'discount_type' => 'percent', 'discount_value' => '10']);
$r = $place();
$ok($r && (float) $r['row']['offer_discount'] > 0, 'category offer discount');

// Product
foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}
$saveOffer(['name' => 'prod', 'scope' => 'product', 'target_id' => (string) $productId, 'discount_type' => 'fixed', 'discount_value' => '5']);
$r = $place();
$ok($r && (float) $r['row']['offer_discount'] >= 4.99, 'product offer discount');

// Variant
foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}
$saveOffer(['name' => 'var', 'scope' => 'variant', 'target_id' => (string) $variantId, 'discount_type' => 'percent', 'discount_value' => '15']);
$r = $place();
$ok($r && (float) $r['row']['offer_discount'] > 0, 'variant offer discount');

// Max cap
foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}
$saveOffer(['name' => 'cap', 'scope' => 'store', 'target_id' => '', 'discount_type' => 'percent', 'discount_value' => '50', 'max_discount' => '10']);
$totCap = PricingService::totalsFromLines(
    [['qty' => $qty, 'unit_price' => $price, 'product_id' => $productId, 'category_id' => $categoryId, 'variant_id' => $variantId]],
    null,
    null,
    $custId
);
$ok(abs((float) ($totCap['offer_discount'] ?? 0) - 10.0) < 0.01, 'max discount cap in totals');
$r = $place();
$ok($r && abs((float) $r['row']['offer_discount'] - 10.0) < 0.01, 'max cap persisted');

// Non-stackable
foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}
$coupon = 'P5BNS' . strtoupper(bin2hex(random_bytes(2)));
$pdo->prepare('DELETE FROM coupons WHERE code=?')->execute([$coupon]);
$pdo->prepare(
    'INSERT INTO coupons (code, discount_type, discount_value, min_cart_value, is_active, starts_at, ends_at)
     VALUES (?,?,?,1,1,DATE_SUB(NOW(),INTERVAL 1 DAY),DATE_ADD(NOW(),INTERVAL 7 DAY))'
)->execute([$coupon, 'fixed', 7]);
$saveOffer(['name' => 'nostack', 'scope' => 'store', 'target_id' => '', 'discount_type' => 'fixed', 'discount_value' => '6', 'stack_with_coupons' => '0']);
CustomerAuth::loginById($custId);
CartService::clear();
CartService::add($slug, (string) $variantId, $qty);
$cp = CartService::applyCoupon($coupon);
$ok(empty($cp['ok']), 'non-stackable blocks coupon when offer applies');

// Competing offers (higher priority wins)
foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}
$pdo->prepare('DELETE FROM coupons WHERE code=?')->execute([$coupon]);
$idLow = $saveOffer(['name' => 'low', 'scope' => 'store', 'target_id' => '', 'discount_type' => 'fixed', 'discount_value' => '3', 'priority' => '1']);
$idHigh = $saveOffer(['name' => 'high', 'scope' => 'store', 'target_id' => '', 'discount_type' => 'fixed', 'discount_value' => '9', 'priority' => '50']);
$r = $place();
$ok($r && (int) ($r['row']['offer_id'] ?? 0) === $idHigh && abs((float) $r['row']['offer_discount'] - 9.0) < 0.01, 'competing: higher priority offer wins');

// Customer-assigned
foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}
$other = $mkCustomer('9700666' . random_int(100, 999));
$saveOffer([
    'name' => 'private',
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'fixed',
    'discount_value' => '11',
    'customer_mode' => OfferAdminService::CUSTOMERS_SELECTED,
    'customer_ids' => [(string) $custId],
]);
CustomerAuth::loginById($other['id']);
$linesOther = [['qty' => 1, 'unit_price' => $price, 'product_id' => $productId, 'category_id' => $categoryId, 'variant_id' => $variantId]];
$bestOther = PromotionService::bestAutomaticOffer($linesOther, $other['id']);
$ok((float) ($bestOther['discount'] ?? 0) === 0.0, 'unassigned customer: no private offer');
CustomerAuth::loginById($custId);
$r = $place(null, $custId, $addrId);
$ok($r && (float) $r['row']['offer_discount'] >= 10.99, 'assigned customer gets private offer');

// First-order
foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}
$firstCust = $mkCustomer('9700555' . random_int(100, 999));
$pdo->prepare('DELETE FROM orders WHERE customer_id=?')->execute([$firstCust['id']]);
$saveOffer(['name' => 'first', 'scope' => 'first_order', 'target_id' => '', 'discount_type' => 'fixed', 'discount_value' => '4']);
$ok(PromotionService::isFirstPaidOrderCustomer($firstCust['id']), 'first-order customer has no paid orders');
$linesFirst = [['qty' => $qty, 'unit_price' => $price, 'product_id' => $productId, 'category_id' => $categoryId, 'variant_id' => $variantId]];
$bestFirst = PromotionService::bestAutomaticOffer($linesFirst, $firstCust['id']);
$ok((float) ($bestFirst['discount'] ?? 0) >= 3.99, 'first-order offer in promotion engine');
CustomerAuth::loginById($firstCust['id']);
CartService::clear();
CartService::add($slug, (string) $variantId, $qty);
$cartTot = CartService::totals($firstCust['addr'], 'auto', null);
$ok((float) ($cartTot['offer_discount'] ?? 0) >= 3.99, 'first-order offer in cart totals');
$r = $place(null, $firstCust['id'], $firstCust['addr']);
if ($r === null) {
    echo "  first-order place returned null\n";
    ++$fail;
} else {
    $od = (float) $r['row']['offer_discount'];
    $ok($od >= 3.99, 'first-order offer on new customer (row discount=' . $od . ')');
}

// Expired before placement
foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}
$expId = $saveOffer(['name' => 'exp', 'scope' => 'store', 'target_id' => '', 'discount_type' => 'fixed', 'discount_value' => '20', 'ends_at' => date('Y-m-d H:i:s', strtotime('-1 hour'))]);
CustomerAuth::loginById($custId);
$lines = [['qty' => $qty, 'unit_price' => $price, 'product_id' => $productId, 'category_id' => $categoryId, 'variant_id' => $variantId]];
$best = PromotionService::bestAutomaticOffer($lines, $custId);
$ok((float) ($best['discount'] ?? 0) === 0.0, 'expired offer: no discount at placement time');
$r = $place();
$ok($r && (float) $r['row']['offer_discount'] === 0.0, 'expired offer: zero snapshot');

// Admin-assisted + custom discount
foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}
$superId = stage14_p1_super_admin_id($pdo);
stage14_p1_session($superId);
Permission::clearCache();
$bundle = admin_assisted_quote_and_place([
    'customer_id' => $custId,
    'address_id' => $addrId,
    'lines' => json_encode([['variant_id' => $variantId, 'quantity' => 1]], JSON_THROW_ON_ERROR),
    'apply_delivery_charges' => '1',
    'free_delivery' => '0',
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'custom_discount_enabled' => '1',
    'custom_discount_type' => 'flat',
    'custom_discount_value' => '12',
    'custom_discount_reason' => 'P5B test',
]);
$ok(!empty($bundle['ok']), 'admin assisted place');
$ao = $pdo->query('SELECT * FROM orders WHERE id=' . (int) ($bundle['place']['order_id'] ?? 0))->fetch(PDO::FETCH_ASSOC);
$ok(is_array($ao) && (string) ($ao['order_source'] ?? '') === 'admin_assisted', 'admin_assisted source');
$meta = json_decode((string) ($ao['admin_meta_json'] ?? '{}'), true);
$ok(is_array($meta) && !empty($meta['custom_discount']), 'admin custom discount visible in meta');

foreach ($pdo->query("SELECT id FROM offers WHERE name LIKE " . $pdo->quote($marker . '%')) as $or) {
    OfferRepository::deleteForAdmin((int) $or['id']);
}

echo ($fail === 0 ? "ALL OK\n" : "FAILURES: {$fail}\n");
exit($fail > 0 ? 1 : 0);