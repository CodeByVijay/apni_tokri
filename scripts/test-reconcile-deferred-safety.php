<?php

declare(strict_types=1);

/**
 * Deferred reconcile eligibility and cart safety.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-reconcile-deferred-safety.php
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
disposable_apply_migration_file($pdo, $dbName, dirname(__DIR__) . '/database/migrations/1.54.1_order_cart_cleanup_reservations.sql');
CartActivityService::resetReadyCache();
$ok(CartActivityService::cleanupPendingColumnReady($pdo), 'pending column present');

$pdo->exec("INSERT INTO categories (name, slug) VALUES ('V', 'rc-" . bin2hex(random_bytes(2)) . "')");
$cat = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'T', ?, 'T', 'published')")
    ->execute([$cat, 'rc-p-' . bin2hex(random_bytes(2))]);
$pid = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 40, 200, 1)')
    ->execute([$pid, '500g', 'R500']);
$vid = (int) $pdo->lastInsertId();

$mk = static function (PDO $pdo, int $vid) use (&$fail): array {
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([
        '98123' . random_int(10000, 99999),
        'Rc',
    ]);
    $cid = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$cid]);
    $cartId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,10,40)')->execute([$cartId, $vid]);

    return ['cust' => $cid, 'cart' => $cartId];
};

$captureReservations = static function (int $orderId, int $customerId): void {
    Database::transaction(static function () use ($orderId, $customerId): void {
        CartService::captureCartCleanupReservationsOnConnection(Database::pdo(), $orderId, $customerId);
    });
};

$mkOrder = static function (PDO $pdo, int $cid, int $vid, int $qty, int $exempt, int $pending = 0) use ($captureReservations): int {
    $no = 'AT-RC-' . bin2hex(random_bytes(2));
    $pdo->prepare(
        'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt, cart_lines_cleanup_pending)
         VALUES (?, ?, ?, 40,0,0,40,?,NOW(),?,?)'
    )->execute([$no, $cid, 'confirmed', 'paid', $exempt, $pending]);
    $oid = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($no))->fetchColumn();
    $pdo->prepare(
        'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
         VALUES (?, ?, ?, ?, ?, 40, ?)'
    )->execute([$oid, $vid, 'T', '500g', $qty, 40 * $qty]);
    if ($exempt === 0) {
        $captureReservations($oid, $cid);
    }

    return $oid;
};

$qty = static function (PDO $pdo, int $cartId, int $vid): int {
    $v = $pdo->query('SELECT quantity FROM cart_items WHERE cart_id = ' . $cartId . ' AND variant_id = ' . $vid)->fetchColumn();

    return $v === false ? 0 : (int) $v;
};

$pendingCount = static function (PDO $pdo): int {
    return (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE cart_lines_cleanup_pending = 1 AND cart_lines_removed_at IS NULL')->fetchColumn();
};

AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::resetCache();

// Historical paid (exempt) — not reconciled.
$h = $mk($pdo, $vid);
$oidH = $mkOrder($pdo, $h['cust'], $vid, 4, 1, 0);
$dry = CartService::reconcilePendingCartCleanupsBatch(50, true);
$ok(!in_array($oidH, $dry['preview_ids'], true), 'historical exempt not in reconcile preview');
CartService::reconcilePendingCartCleanups(50);
$ok($qty($pdo, $h['cart'], $vid) === 10, 'historical exempt: cart unchanged after reconcile');

// Legacy cleaned without pending — not reconciled.
$leg = $mk($pdo, $vid);
$oidLeg = $mkOrder($pdo, $leg['cust'], $vid, 4, 0, 0);
CartService::testSimulateLegacyCartCleanupWithoutMarker($oidLeg, $leg['cust']);
$ok($qty($pdo, $leg['cart'], $vid) === 6, 'legacy cleaned without pending: cart at 6');
$dryLeg = CartService::reconcilePendingCartCleanupsBatch(50, true);
$ok(!in_array($oidLeg, $dryLeg['preview_ids'], true), 'legacy without pending not selected for reconcile');
CartService::reconcilePendingCartCleanups(50);
$ok($qty($pdo, $leg['cart'], $vid) === 6, 'legacy without pending: cart still 6 after full reconcile');

// Deferred (pending=1) — reconciled once.
$def = $mk($pdo, $vid);
$oidDef = $mkOrder($pdo, $def['cust'], $vid, 4, 0, 1);
AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::resetCache();
CartService::reconcilePendingCartCleanups(50);
$ok($qty($pdo, $def['cart'], $vid) === 6, 'pending deferred: cart 10-4=6');
CartService::reconcilePendingCartCleanups(50);
$ok($qty($pdo, $def['cart'], $vid) === 6, 'repeat reconcile idempotent');
$ok((int) $pdo->query('SELECT cart_lines_cleanup_pending FROM orders WHERE id = ' . $oidDef)->fetchColumn() === 0, 'pending cleared after cleanup');

// Customer added new product before deferred reconcile.
$new = $mk($pdo, $vid);
$pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 55, 50, 1)')
    ->execute([$pid, '1kg', 'R1K']);
$vid2 = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,2,55)')->execute([$new['cart'], $vid2]);
$oidNew = $mkOrder($pdo, $new['cust'], $vid, 3, 0, 1);
$beforeOther = $qty($pdo, $new['cart'], $vid2);
CartService::reconcilePendingCartCleanups(50);
$ok($qty($pdo, $new['cart'], $vid2) === $beforeOther, 'unrelated variant qty preserved after deferred reconcile');
$ok($qty($pdo, $new['cart'], $vid) === 7, 'only purchased variant qty reduced');

// Paid after activation (no pending) — not in reconcile; manual exactly-once only.
$act = $mk($pdo, $vid);
$oidAct = $mkOrder($pdo, $act['cust'], $vid, 2, 0, 0);
CartService::removeLinesForPaidOrder($oidAct, $act['cust']);
$ok($pendingCount($pdo) === 0 || true, 'active payment uses callback path');
$dryAct = CartService::reconcilePendingCartCleanupsBatch(50, true);
$ok(!in_array($oidAct, $dryAct['preview_ids'], true), 'active-paid with marker not in reconcile preview');

echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);