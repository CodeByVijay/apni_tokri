<?php

declare(strict_types=1);

/**
 * Checkout idempotency regression (disposable DB).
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
$db = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
disposable_apply_migration_file($pdo, $db, dirname(__DIR__) . '/database/migrations/1.52.0_order_offer_snapshot.sql');
$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
DeliveryConfig::resetCache();
AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();

$mobile = '9700999' . random_int(100, 999);
$pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'Idem Test']);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, area, city, state, pincode, is_default, receiver_name, receiver_phone)
     VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
)->execute([$custId, 'Home', 'L1', 'VN', 'Indore', 'MP', '452010', 'Idem', $mobile]);
$addrId = (int) $pdo->lastInsertId();
$slug = (string) ($pdo->query("SELECT slug FROM products WHERE slug LIKE 'tmp-%' LIMIT 1")->fetchColumn() ?: '');
$variantId = (int) ($pdo->query(
    "SELECT v.id FROM product_variants v INNER JOIN products p ON p.id=v.product_id WHERE p.slug=" . $pdo->quote($slug) . ' LIMIT 1'
)->fetchColumn() ?: 0);

CustomerAuth::loginById($custId);
CartService::clear();
CartService::add($slug, (string) $variantId, 2);
$lines = CartService::items();
$totals = CartService::totals($addrId, 'auto', null);
$spec = CheckoutIdempotencyService::buildSpec($custId, $addrId, 'auto', null, null, (float) $totals['total'], null, $lines);
$sig = (string) $spec['signature'];
$ok(strlen($sig) === 64 && ctype_xdigit($sig), 'signature is 64-char hex (fits VARCHAR 64)');
$ok(!str_starts_with($sig, 'sig:'), 'signature without sig: prefix');

$grand = (float) $totals['total'];
$sub = (float) $totals['subtotal'];
$fee = (float) ($totals['delivery_fee'] ?? 0);
$disc = (float) ($totals['coupon_discount'] ?? 0) + (float) ($totals['offer_discount'] ?? 0);
$pdo->prepare(
    "INSERT INTO orders (order_number, customer_id, customer_address_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, delivery_slot, checkout_nonce, placed_at)
     VALUES (?, ?, ?, 'pending_payment', ?, ?, ?, ?, 'pending', 'auto', ?, NOW())"
)->execute(['LEGIDEM01', $custId, $addrId, $sub, $disc, $fee, $grand, $sig]);
$legId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
     VALUES (?,?,?,?,?,?,?)'
)->execute([$legId, $variantId, 'Leg', '500g', 2, $lines[0]['unit_price'] ?? 40, 80]);
$found = CheckoutIdempotencyService::findEligibleUnpaidOrderForUpdate($pdo, $custId, $sig, $spec, $lines);
$ok(is_array($found) && (int) $found['id'] > 0, 'stored 64-char signature row found with matching lines');
$ref = new ReflectionClass(CheckoutIdempotencyService::class);
$m = $ref->getMethod('fetchOrderByCheckoutSignature');
$m->setAccessible(true);
$row = $m->invoke(null, $pdo, $custId, $sig);
$ok(is_array($row), 'fetchOrderByCheckoutSignature returns row');

$place = static function () use ($custId, $addrId): array {
    $nonce = CheckoutService::freshNonce();
    return CheckoutService::placeOrder([
        'checkout_nonce' => $nonce,
        'address_id' => $addrId,
        'delivery_slot' => 'auto',
        'delivery_date' => '',
        'customer_name' => 'Idem',
        'customer_email' => 'idem@example.invalid',
    ]);
};

$p1 = $place();
$ok(!empty($p1['ok']), 'first placeOrder');
$n1 = (string) ($p1['order_number'] ?? '');
$count1 = (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE customer_id = ' . $custId)->fetchColumn();

CustomerAuth::loginById($custId);
$p2 = $place();
$ok(!empty($p2['ok']), 'second placeOrder same cart');
$n2 = (string) ($p2['order_number'] ?? '');
$count2 = (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE customer_id = ' . $custId)->fetchColumn();
$ok($n1 === $n2 && $count2 === $count1, 'duplicate submission reuses unpaid order');

CartService::add($slug, (string) $variantId, 3);
$p3 = $place();
$ok(!empty($p3['ok']), 'place after qty change');
$n3 = (string) ($p3['order_number'] ?? '');
$count3 = (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE customer_id = ' . $custId)->fetchColumn();
$ok($n3 !== $n1 && $count3 > $count1, 'changed cart does not reuse incompatible order');

$row3 = $pdo->query('SELECT grand_total, offer_discount FROM orders WHERE order_number = ' . $pdo->quote($n3))->fetch(PDO::FETCH_ASSOC);
$tot3 = CartService::totals($addrId, 'auto', null);
$ok(abs((float) ($row3['grand_total'] ?? 0) - (float) $tot3['total']) < 0.02, 're-placed order grand_total matches cart after qty change');

echo ($fail === 0 ? "ALL OK\n" : "FAILURES: {$fail}\n");
exit($fail > 0 ? 1 : 0);