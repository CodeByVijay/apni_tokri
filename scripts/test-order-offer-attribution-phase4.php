<?php

declare(strict_types=1);

/**
 * Phase 4 — order offer snapshot persistence (disposable DB).
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-order-offer-attribution-phase4.php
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
    $sql = file_get_contents($mig);
    if ($sql !== false) {
        foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', $sql))) as $chunk) {
            if ($chunk !== '' && !str_starts_with($chunk, '--')) {
                try {
                    $pdo->exec($chunk);
                } catch (Throwable $e) {
                    if (!str_contains($e->getMessage(), 'Duplicate column')) {
                        throw $e;
                    }
                }
            }
        }
    }
}

$ok(OrderDiscountAttribution::columnsReady($pdo), 'schema: offer snapshot columns');

$line = ['qty' => 2, 'unit_price' => 100.0, 'product_id' => 1, 'category_id' => 1, 'variant_id' => 1];
$totals = [
    'subtotal' => 200.0,
    'offer_discount' => 20.0,
    'coupon_discount' => 10.0,
    'offer_id' => 42,
    'offer_label' => 'Test Offer Snap',
    'coupon_code' => 'TSAVE',
    'delivery_fee' => 0,
    'total' => 170.0,
];
$snap = OrderDiscountAttribution::snapshotFromCheckoutTotals($totals);
$ok($snap['offer_id'] === 42 && $snap['offer_discount'] === 20.0 && $snap['coupon_discount'] === 10.0, 'snapshot from totals');
$ok($snap['offer_name'] === 'Test Offer Snap', 'snapshot offer name');

$customerId = (int) ($pdo->query('SELECT id FROM customers WHERE is_active = 1 LIMIT 1')->fetchColumn() ?: 0);
$addrId = 0;
if ($customerId > 0) {
    $addrId = (int) ($pdo->query('SELECT id FROM customer_addresses WHERE customer_id = ' . $customerId . ' LIMIT 1')->fetchColumn() ?: 0);
}
$ok($customerId > 0 && $addrId > 0, 'fixture customer + address');

$orderNo = 'P4TEST' . bin2hex(random_bytes(3));
$bindings = OrderDiscountAttribution::insertBindings($totals);
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, customer_address_id, status, subtotal, discount_total,
     delivery_fee, grand_total, payment_status, coupon_code, offer_id, offer_name, offer_discount, coupon_discount, placed_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
)->execute([
    $orderNo,
    $customerId,
    $addrId,
    'confirmed',
    200.0,
    30.0,
    0.0,
    170.0,
    'paid',
    'TSAVE',
    ...$bindings,
]);
$orderId = (int) $pdo->lastInsertId();
$row = $pdo->query('SELECT * FROM orders WHERE id = ' . $orderId)->fetch(PDO::FETCH_ASSOC);
$ok(is_array($row) && (float) $row['offer_discount'] === 20.0, 'persisted offer_discount');
$pres = OrderDiscountAttribution::presentation($row ?: []);
$ok(count($pres['lines']) === 2, 'presentation: separate offer + coupon lines');
$ok(!$pres['legacy_combined_only'], 'not legacy combined');

$rowAfterDelete = $pdo->query('SELECT offer_name, offer_discount FROM orders WHERE id = ' . $orderId)->fetch(PDO::FETCH_ASSOC);
$ok((float) ($rowAfterDelete['offer_discount'] ?? 0) === 20.0 && (string) ($rowAfterDelete['offer_name'] ?? '') === 'Test Offer Snap', 'snapshot fields remain on order row');

$legacyNo = 'P4LEG' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, coupon_code, placed_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
)->execute([$legacyNo, $customerId, 'confirmed', 100.0, 15.0, 0.0, 85.0, 'paid', 'OLD']);
$legacy = $pdo->query('SELECT * FROM orders WHERE order_number = ' . $pdo->quote($legacyNo))->fetch(PDO::FETCH_ASSOC);
$legacyPres = OrderDiscountAttribution::presentation($legacy ?: []);
$ok($legacyPres['legacy_combined_only'] && count($legacyPres['lines']) === 1, 'legacy order: single discount line');

$post = [
    'name' => 'P4_snap_' . bin2hex(random_bytes(2)),
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'fixed',
    'discount_value' => '5',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'is_active' => '1',
];
$save = OfferAdminService::save(null, $post);
$liveOfferId = (int) ($save['id'] ?? 0);
if ($liveOfferId > 0) {
    $t2 = array_merge($totals, ['offer_id' => $liveOfferId, 'offer_label' => $post['name'], 'offer_discount' => 5.0]);
    $b2 = OrderDiscountAttribution::insertBindings($t2);
    $on2 = 'P4IMM' . bin2hex(random_bytes(2));
    $pdo->prepare(
        'INSERT INTO orders (order_number, customer_id, customer_address_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status,
         offer_id, offer_name, offer_discount, coupon_discount, placed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())'
    )->execute([$on2, $customerId, $addrId, 'confirmed', 50.0, 5.0, 0.0, 45.0, 'paid', ...$b2]);
    $immId = (int) $pdo->lastInsertId();
    OfferRepository::deleteForAdmin($liveOfferId);
    $immRow = $pdo->query('SELECT * FROM orders WHERE id = ' . $immId)->fetch(PDO::FETCH_ASSOC);
    $immPres = OrderDiscountAttribution::presentation($immRow ?: []);
    $ok(($immPres['offer_name'] ?? '') === $post['name'] && (float) ($immPres['offer_discount'] ?? 0) === 5.0, 'immutable snapshot after offer deleted');
    $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$immId]);
}

$pdo->prepare('DELETE FROM orders WHERE id IN (?, ?)')->execute([$orderId, (int) ($legacy['id'] ?? 0)]);

echo $fail === 0 ? "\nPhase 4 order offer attribution tests passed.\n" : "\n{$fail} failed.\n";
exit($fail === 0 ? 0 : 1);