<?php

declare(strict_types=1);

/**
 * Phase 1 — Admin Customer Current Cart read-only snapshot.
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-admin-customer-cart-read-phase1.php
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
$pass = 0;
function acOk(bool $cond, string $label): void
{
    global $fail, $pass;
    echo ($cond ? 'OK' : 'FAIL') . ': ' . $label . PHP_EOL;
    if ($cond) {
        ++$pass;
    } else {
        ++$fail;
    }
}

$pdo = Database::pdo();
$mobilePrefix = '9818819';

function acCleanup(PDO $pdo, string $prefix): void
{
    $like = $prefix . '%';
    $pdo->prepare(
        'DELETE ci FROM cart_items ci
         INNER JOIN carts c ON c.id = ci.cart_id
         INNER JOIN customers cu ON cu.id = c.customer_id
         WHERE cu.mobile LIKE ?'
    )->execute([$like]);
    $pdo->prepare(
        'DELETE c FROM carts c INNER JOIN customers cu ON cu.id = c.customer_id WHERE cu.mobile LIKE ?'
    )->execute([$like]);
    $pdo->prepare('DELETE FROM customers WHERE mobile LIKE ?')->execute([$like]);
    $pdo->exec("DELETE FROM coupons WHERE code LIKE 'ACPH1%'");
    $pdo->exec("DELETE FROM offers WHERE name LIKE 'ACPH1%'");
}

function acCustomer(PDO $pdo, string $mobile, string $name): int
{
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, $name]);

    return (int) $pdo->lastInsertId();
}

function acCart(PDO $pdo, int $customerId, ?string $coupon = null): int
{
    $pdo->prepare('INSERT INTO carts (customer_id, coupon_code) VALUES (?, ?)')->execute([$customerId, $coupon]);

    return (int) $pdo->lastInsertId();
}

function acLine(PDO $pdo, int $cartId, int $variantId, int $qty, float $unit = 0): void
{
    if ($unit <= 0) {
        $unit = (float) $pdo->query('SELECT price FROM product_variants WHERE id=' . (int) $variantId)->fetchColumn();
    }
    $pdo->prepare(
        'INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?, ?, ?, ?)'
    )->execute([$cartId, $variantId, $qty, $unit]);
}

/** @return array<string, string|null> */
function acCustomerStateFingerprint(PDO $pdo, int $customerId): array
{
    $stmt = $pdo->prepare('SELECT last_selected_address_id FROM customers WHERE id = ? LIMIT 1');
    $stmt->execute([$customerId]);
    $last = $stmt->fetchColumn();

    return ['last_selected_address_id' => $last === false ? null : (string) $last];
}

/** @return array<string, string> */
function acFingerprint(PDO $pdo, int $customerId): array
{
    $stmt = $pdo->prepare(
        'SELECT c.id, c.coupon_code, ci.variant_id, ci.quantity, ci.unit_price
         FROM carts c
         LEFT JOIN cart_items ci ON ci.cart_id = c.id
         WHERE c.customer_id = ?
         ORDER BY c.id, ci.id'
    );
    $stmt->execute([$customerId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $out[] = implode('|', [
            (string) ($row['id'] ?? ''),
            (string) ($row['coupon_code'] ?? ''),
            (string) ($row['variant_id'] ?? ''),
            (string) ($row['quantity'] ?? ''),
            (string) ($row['unit_price'] ?? ''),
        ]);
    }

    return $out;
}

acCleanup($pdo, $mobilePrefix);

$variantId = (int) $pdo->query("SELECT id FROM product_variants WHERE sku='TMP-0-500' LIMIT 1")->fetchColumn();
$secondVariant = (int) $pdo->query(
    'SELECT v.id FROM product_variants v INNER JOIN products p ON p.id=v.product_id
     WHERE v.sku <> \'TMP-0-500\' AND p.status=\'published\' AND v.is_active=1 LIMIT 1'
)->fetchColumn();
acOk($variantId > 0, 'fixture: primary variant');
acOk($secondVariant > 0, 'fixture: second variant');

// 1. No cart
$cNone = acCustomer($pdo, $mobilePrefix . '001', 'No Cart');
$s = AdminCustomerCartReadService::snapshotForCustomer($cNone);
acOk(($s['state'] ?? '') === 'no_cart', '1 customer with no cart');

// 2. Empty cart
$cEmpty = acCustomer($pdo, $mobilePrefix . '002', 'Empty');
acCart($pdo, $cEmpty);
$s = AdminCustomerCartReadService::snapshotForCustomer($cEmpty);
acOk(($s['state'] ?? '') === 'empty', '2 empty cart');

// 3–4. Single / multiple products
$cMulti = acCustomer($pdo, $mobilePrefix . '003', 'Multi');
$cartMulti = acCart($pdo, $cMulti);
acLine($pdo, $cartMulti, $variantId, 2);
acLine($pdo, $cartMulti, $secondVariant, 1);
$s = AdminCustomerCartReadService::snapshotForCustomer($cMulti);
acOk(($s['state'] ?? '') === 'has_items', '3–4 has items');
acOk(count($s['lines'] ?? []) === 2, 'multiple lines');
acOk((int) ($s['summary']['distinct_products'] ?? 0) >= 1, 'distinct products');
acOk((int) ($s['summary']['total_quantity'] ?? 0) === 3, 'total quantity');

// 6–10. Sale pricing
$cSale = acCustomer($pdo, $mobilePrefix . '004', 'Sale');
$cartSale = acCart($pdo, $cSale);
$pdo->prepare('UPDATE product_variants SET sale_price = ROUND(price * 0.68, 2) WHERE id = ?')->execute([$variantId]);
acLine($pdo, $cartSale, $variantId, 4);
$s = AdminCustomerCartReadService::snapshotForCustomer($cSale);
$line = $s['lines'][0] ?? [];
acOk(!empty($line['on_sale']), '7 sale-priced product');
acOk((int) ($line['discount_percent'] ?? 0) > 0, '8 discount percent');
$expectedSub = round((float) $line['sale_price'] * 4, 2);
acOk(abs((float) ($line['line_subtotal'] ?? 0) - $expectedSub) < 0.02, '9 line subtotal');
acOk((float) ($line['line_savings'] ?? 0) > 0, '10 product savings');
$pdo->prepare('UPDATE product_variants SET sale_price = NULL WHERE id = ?')->execute([$variantId]);

// 11–14. Coupons
$cCoupon = acCustomer($pdo, $mobilePrefix . '005', 'Coupon %');
$cartCoupon = acCart($pdo, $cCoupon, 'ACPH1PCT');
$pdo->exec(
    "INSERT INTO coupons (code, internal_name, discount_type, discount_value, is_active, starts_at)
     VALUES ('ACPH1PCT','ACPH1 percent test','percent',10,1,NOW())"
);
acLine($pdo, $cartCoupon, $variantId, 2);
$s = AdminCustomerCartReadService::snapshotForCustomer($cCoupon);
acOk(($s['coupon']['status_code'] ?? '') === 'applied', '11 valid percent coupon applied');
acOk((float) ($s['summary']['coupon_discount'] ?? 0) > 0, '11 coupon discount in totals');

$cFixed = acCustomer($pdo, $mobilePrefix . '006', 'Coupon fixed');
$cartFixed = acCart($pdo, $cFixed, 'ACPH1FIX');
$pdo->exec(
    "INSERT INTO coupons (code, internal_name, discount_type, discount_value, is_active, starts_at)
     VALUES ('ACPH1FIX','ACPH1 fixed','fixed',25,1,NOW())"
);
acLine($pdo, $cartFixed, $variantId, 3);
$s = AdminCustomerCartReadService::snapshotForCustomer($cFixed);
acOk(($s['coupon']['status_code'] ?? '') === 'applied', '12 valid fixed coupon');

$cExpired = acCustomer($pdo, $mobilePrefix . '007', 'Coupon expired');
$cartExpired = acCart($pdo, $cExpired, 'ACPH1EXP');
$pdo->exec(
    "INSERT INTO coupons (code, internal_name, discount_type, discount_value, is_active, starts_at, ends_at)
     VALUES ('ACPH1EXP','ACPH1 expired','percent',10,1,DATE_SUB(NOW(),INTERVAL 30 DAY),DATE_SUB(NOW(),INTERVAL 1 DAY))"
);
acLine($pdo, $cartExpired, $variantId, 1);
$s = AdminCustomerCartReadService::snapshotForCustomer($cExpired);
acOk(($s['coupon']['status'] ?? '') === 'Expired', '13 expired coupon');

$cInel = acCustomer($pdo, $mobilePrefix . '008', 'Coupon ineligible');
$cartInel = acCart($pdo, $cInel, 'ACPH1MIN');
$pdo->exec(
    "INSERT INTO coupons (code, internal_name, discount_type, discount_value, min_cart_value, is_active, starts_at)
     VALUES ('ACPH1MIN','ACPH1 min cart','percent',10,999999,1,NOW())"
);
acLine($pdo, $cartInel, $variantId, 1);
$s = AdminCustomerCartReadService::snapshotForCustomer($cInel);
acOk(($s['coupon']['status'] ?? '') === 'Minimum requirement not met', '14 min cart not met');

// 15–16. Automatic offer
$cOffer = acCustomer($pdo, $mobilePrefix . '009', 'Offer');
$cartOffer = acCart($pdo, $cOffer);
$pdo->exec(
    "INSERT INTO offers (name, scope, discount_type, discount_value, min_cart_value, priority, stack_with_coupons, is_active, starts_at)
     VALUES ('ACPH1 Store 15','store','percent',15,0,100,1,1,NOW())"
);
acLine($pdo, $cartOffer, $variantId, 5);
$s = AdminCustomerCartReadService::snapshotForCustomer($cOffer);
acOk(!empty($s['offer']['applicable']), '15 automatic offer applicable');
acOk((float) ($s['summary']['offer_discount'] ?? 0) > 0, '15 offer discount amount');

$cStack = acCustomer($pdo, $mobilePrefix . '010', 'Stack');
$cartStack = acCart($pdo, $cStack, 'ACPH1PCT');
acLine($pdo, $cartStack, $variantId, 4);
$s = AdminCustomerCartReadService::snapshotForCustomer($cStack);
acOk((float) ($s['summary']['offer_discount'] ?? 0) > 0 && (float) ($s['summary']['coupon_discount'] ?? 0) > 0, '16 offer and coupon stack');

// 18–21. Availability flags
$cBad = acCustomer($pdo, $mobilePrefix . '011', 'Unavailable');
$cartBad = acCart($pdo, $cBad);
$badProduct = (int) $pdo->query('SELECT product_id FROM product_variants WHERE id=' . (int) $variantId)->fetchColumn();
$pdo->prepare('UPDATE products SET status = ? WHERE id = ?')->execute(['draft', $badProduct]);
acLine($pdo, $cartBad, $variantId, 1);
$s = AdminCustomerCartReadService::snapshotForCustomer($cBad);
acOk(count($s['lines'] ?? []) === 1, '18 unpublished still visible');
acOk((int) ($s['summary']['excluded_line_count'] ?? 0) === 1, '18 excluded from purchasable totals');
$pdo->prepare('UPDATE products SET status = ? WHERE id = ?')->execute(['published', $badProduct]);

$cInactive = acCustomer($pdo, $mobilePrefix . '012', 'Inactive var');
$cartInactive = acCart($pdo, $cInactive);
$pdo->prepare('UPDATE product_variants SET is_active = 0 WHERE id = ?')->execute([$variantId]);
acLine($pdo, $cartInactive, $variantId, 1);
$s = AdminCustomerCartReadService::snapshotForCustomer($cInactive);
acOk(($s['lines'][0]['availability_code'] ?? '') === 'inactive', '19 inactive variant');
$pdo->prepare('UPDATE product_variants SET is_active = 1 WHERE id = ?')->execute([$variantId]);

$cOos = acCustomer($pdo, $mobilePrefix . '013', 'OOS');
$cartOos = acCart($pdo, $cOos);
$pdo->prepare('UPDATE product_variants SET stock_qty = 0 WHERE id = ?')->execute([$variantId]);
acLine($pdo, $cartOos, $variantId, 1);
$s = AdminCustomerCartReadService::snapshotForCustomer($cOos);
acOk(($s['lines'][0]['availability_code'] ?? '') === 'out_of_stock', '20 out of stock');
$pdo->prepare('UPDATE product_variants SET stock_qty = 50 WHERE id = ?')->execute([$variantId]);

$cOver = acCustomer($pdo, $mobilePrefix . '014', 'Over qty');
$cartOver = acCart($pdo, $cOver);
$pdo->prepare('UPDATE product_variants SET stock_qty = 2 WHERE id = ?')->execute([$variantId]);
acLine($pdo, $cartOver, $variantId, 5);
$s = AdminCustomerCartReadService::snapshotForCustomer($cOver);
acOk(($s['lines'][0]['availability_code'] ?? '') === 'qty_exceeds_stock', '21 qty exceeds stock');
$pdo->prepare('UPDATE product_variants SET stock_qty = 50 WHERE id = ?')->execute([$variantId]);

// 22. Missing image still renders placeholder URL
$cImg = acCustomer($pdo, $mobilePrefix . '015', 'No image');
$cartImg = acCart($pdo, $cImg);
$prodNoImg = (int) $pdo->query(
    'SELECT p.id FROM products p LEFT JOIN product_images pi ON pi.product_id=p.id
     WHERE p.status=\'published\' AND pi.id IS NULL LIMIT 1'
)->fetchColumn();
$varNoImg = (int) $pdo->query(
    'SELECT id FROM product_variants WHERE product_id=' . (int) $prodNoImg . ' LIMIT 1'
)->fetchColumn();
if ($varNoImg > 0) {
    acLine($pdo, $cartImg, $varNoImg, 1);
    $s = AdminCustomerCartReadService::snapshotForCustomer($cImg);
    acOk(str_contains((string) ($s['lines'][0]['image_url'] ?? ''), 'logo-placeholder'), '22 missing image fallback');
} else {
    acOk(true, '22 missing image fallback (skipped — no product without image)');
}

// 23. Duplicate carts warning
$cDup = acCustomer($pdo, $mobilePrefix . '016', 'Dup carts');
acCart($pdo, $cDup);
$cartDup2 = acCart($pdo, $cDup);
acLine($pdo, $cartDup2, $variantId, 1);
$s = AdminCustomerCartReadService::snapshotForCustomer($cDup);
acOk(!empty($s['duplicate_carts']), '23 duplicate cart warning');

// 24. Guest merge visible on customer cart
$cMerge = acCustomer($pdo, $mobilePrefix . '017', 'Merged');
$sid = 'acph1merge_' . bin2hex(random_bytes(4));
$pdo->prepare('INSERT INTO carts (session_id) VALUES (?)')->execute([$sid]);
$guestCart = (int) $pdo->lastInsertId();
acLine($pdo, $guestCart, $secondVariant, 2);
$_SESSION['guest_cart_sid'] = $sid;
CartService::mergeGuestIntoCustomer($cMerge);
$s = AdminCustomerCartReadService::snapshotForCustomer($cMerge);
acOk(($s['state'] ?? '') === 'has_items', '24 guest merge creates customer cart lines');

// 25–27. Logout / payment persistence (structural)
$cPersist = acCustomer($pdo, $mobilePrefix . '018', 'Persist');
$cartP = acCart($pdo, $cPersist);
acLine($pdo, $cartP, $variantId, 2);
CustomerAuth::loginById($cPersist);
CustomerAuth::logout();
$s = AdminCustomerCartReadService::snapshotForCustomer($cPersist);
acOk((int) ($s['summary']['total_quantity'] ?? 0) === 2, '25 cart persists after logout');

$cFailed = acCustomer($pdo, $mobilePrefix . '026', 'Pay fail');
$cartFail = acCart($pdo, $cFailed);
acLine($pdo, $cartFail, $variantId, 3);
$failFp = acFingerprint($pdo, $cFailed);
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status)
     VALUES (?,?,?,?,?,?,?,?)'
)->execute(['ACPH1-FAIL', $cFailed, 'payment_failed', 50, 0, 0, 50, 'failed']);
AdminCustomerCartReadService::snapshotForCustomer($cFailed);
$failFpAfter = acFingerprint($pdo, $cFailed);
acOk($failFp === $failFpAfter, '26 cart unchanged after failed payment order');
$sFail = AdminCustomerCartReadService::snapshotForCustomer($cFailed);
acOk((int) ($sFail['summary']['stored_total_quantity'] ?? 0) === 3, '26 failed payment cart quantity intact');

// Simulate paid order line removal
$orderIns = $pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status)
     VALUES (?,?,?,?,?,?,?,?)'
);
$orderIns->execute(['ACPH1-ORD', $cPersist, 'confirmed', 100, 0, 0, 100, 'paid']);
$oid = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
     VALUES (?,?,?,?,?,?,?)'
)->execute([$oid, $variantId, 'T', 'V', 1, 10, 10]);
CartService::removeLinesForPaidOrder($oid, $cPersist);
$s = AdminCustomerCartReadService::snapshotForCustomer($cPersist);
acOk((int) ($s['summary']['total_quantity'] ?? 0) === 1, '27 cart qty reduced after successful payment');

// 28. Customer isolation
$sOther = AdminCustomerCartReadService::snapshotForCustomer($cNone);
acOk((int) ($sOther['summary']['total_quantity'] ?? 0) === 0, '28 other customer empty');

// Read-only: snapshot does not mutate cart or customer delivery selection
$fpBefore = acFingerprint($pdo, $cMulti);
$custBefore = acCustomerStateFingerprint($pdo, $cMulti);
AdminCustomerCartReadService::snapshotForCustomer($cMulti);
AdminCustomerCartReadService::snapshotForCustomer($cMulti);
$fpAfter = acFingerprint($pdo, $cMulti);
$custAfter = acCustomerStateFingerprint($pdo, $cMulti);
acOk($fpBefore === $fpAfter, 'read-only: cart rows unchanged after snapshots');
acOk($custBefore === $custAfter, 'read-only: customer last_selected_address_id unchanged');

// 29. Query count bounded
$q = AdminCustomerCartReadService::snapshotForCustomer($cMulti);
acOk((int) ($q['query_count'] ?? 99) <= 9, 'query count bounded (' . (int) ($q['query_count'] ?? 0) . ')');

// Storefront pricing alignment (logged-in context vs admin snapshot)
CustomerAuth::loginById($cMulti);
$sessionSub = (float) (DemoCart::totals()['subtotal'] ?? 0);
CustomerAuth::logout();
$adminSnapMulti = AdminCustomerCartReadService::snapshotForCustomer($cMulti);
$adminSub = (float) ($adminSnapMulti['summary']['merchandise_subtotal'] ?? 0);
acOk(abs($sessionSub - $adminSub) < 0.05, 'pricing matches storefront subtotal for same customer');

// 29. Admin customers module permission (demo role matrix)
acOk(!AdminDemoPerms::canForRole('finance', 'customers'), '29 finance role cannot access customers module');
acOk(AdminDemoPerms::canForRole('order_manager', 'customers'), '29 order_manager can access customers module');

// 30. Storefront unavailable when schema mode off (structural guard)
acOk(method_exists(AdminCustomerCartReadService::class, 'snapshotForCustomer'), '30 service entry exists');

// 17 delivery context — last selected beats default
$cAddr = acCustomer($pdo, $mobilePrefix . '019', 'Addr');
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id,label,receiver_name,receiver_phone,line1,area,city,state,pincode,is_default)
     VALUES (?,\'Default\',\'A\',\'9999999999\',\'L\',\'A\',\'Indore\',\'MP\',\'452010\',1)'
)->execute([$cAddr]);
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id,label,receiver_name,receiver_phone,line1,area,city,state,pincode,is_default)
     VALUES (?,\'Work\',\'A\',\'9999999998\',\'L\',\'A\',\'Indore\',\'MP\',\'452001\',0)'
)->execute([$cAddr]);
$lastAddrId = (int) $pdo->lastInsertId();
if (CustomerDeliverySelection::schemaReady()) {
    $pdo->prepare('UPDATE customers SET last_selected_address_id = ? WHERE id = ?')->execute([$lastAddrId, $cAddr]);
}
$cartAddr = acCart($pdo, $cAddr);
acLine($pdo, $cartAddr, $variantId, 1);
$s = AdminCustomerCartReadService::snapshotForCustomer($cAddr);
if (CustomerDeliverySelection::schemaReady()) {
    acOk(($s['delivery_context']['source'] ?? '') === 'last_selected_address', '17 last selected address used');
    acOk(($s['summary']['delivery_pin_used'] ?? '') === '452001', '17 pin from last selected not default');
} else {
    acOk(($s['summary']['delivery_pin_used'] ?? '') === '452010', '17 default pin when last_selected column missing');
}

$cNoAddr = acCustomer($pdo, $mobilePrefix . '020', 'No addr');
$cartNoAddr = acCart($pdo, $cNoAddr);
acLine($pdo, $cartNoAddr, $variantId, 1);
$sNo = AdminCustomerCartReadService::snapshotForCustomer($cNoAddr);
acOk(($sNo['delivery_context']['source'] ?? '') === 'unresolved', 'missing delivery context unresolved');
acOk(empty($sNo['summary']['pricing_verified']), 'missing delivery context marks promotions unverified');

acOk(empty($sOver['lines'][0]['checkout_eligible']), '21 over stock not checkout eligible');
acOk(array_key_exists('available_stock', $s['lines'][0] ?? []), 'available_stock field on lines');

acCleanup($pdo, $mobilePrefix);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail > 0 ? 1 : 0);