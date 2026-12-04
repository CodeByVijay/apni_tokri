<?php

declare(strict_types=1);

/**
 * Reproduce migration→old-php→new-php duplicate cleanup; verify deferred cleanup gate.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-deployment-transition-cart-cleanup.php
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
$root = dirname(__DIR__);
disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.54.0_customer_cart_events.sql');
CartActivityService::resetReadyCache();

$setupProduct = static function (PDO $pdo): array {
    $pdo->exec("INSERT INTO categories (name, slug) VALUES ('V', 'dep-veg-" . bin2hex(random_bytes(2)) . "')");
    $cat = (int) $pdo->lastInsertId();
    $slug = 'dep-prod-' . bin2hex(random_bytes(2));
    $pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'T', ?, 'T', 'published')")
        ->execute([$cat, $slug]);
    $pid = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 40, 500, 1)')
        ->execute([$pid, '500g', 'D500']);
    $vid = (int) $pdo->lastInsertId();

    return ['slug' => $slug, 'vid' => $vid];
};

$makeCustCart = static function (PDO $pdo, int $vid, int $qty): array {
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([
        '98129' . random_int(10000, 99999),
        'Dep',
    ]);
    $custId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$custId]);
    $cartId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,?,40)')
        ->execute([$cartId, $vid, $qty]);

    return ['custId' => $custId, 'cartId' => $cartId];
};

$makePaidOrder = static function (PDO $pdo, int $custId, int $vid, int $orderQty): int {
    $orderNo = 'AT-DEP-' . bin2hex(random_bytes(2));
    $pdo->prepare(
        'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at, cart_lines_cleanup_exempt)
         VALUES (?, ?, ?, 160, 0, 0, 160, ?, NOW(), 0)'
    )->execute([$orderNo, $custId, 'confirmed', 'paid']);
    $orderId = (int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($orderNo))->fetchColumn();
    $pdo->prepare(
        'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
         VALUES (?, ?, ?, ?, ?, 40, ?)'
    )->execute([$orderId, $vid, 'T', '500g', $orderQty, 40 * $orderQty]);

    return $orderId;
};

$qtyOf = static function (PDO $pdo, int $cartId, int $vid): int {
    $v = $pdo->query('SELECT quantity FROM cart_items WHERE cart_id = ' . $cartId . ' AND variant_id = ' . $vid)->fetchColumn();

    return $v === false ? 0 : (int) $v;
};

['vid' => $vid] = $setupProduct($pdo);

// --- Reproduce dangerous window (old subtract + new exactly-once, cleanup active) ---
AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::resetCache();
$repro = $makeCustCart($pdo, $vid, 7);
$reproOrder = $makePaidOrder($pdo, $repro['custId'], $vid, 4);
CartService::testSimulateLegacyCartCleanupWithoutMarker($reproOrder, $repro['custId']);
$ok($qtyOf($pdo, $repro['cartId'], $vid) === 3, 'repro: legacy subtract without marker leaves cart at 3');
$ok($pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $reproOrder)->fetchColumn() === null, 'repro: marker null after legacy');
CartService::removeLinesForPaidOrder($reproOrder, $repro['custId']);
$ok($qtyOf($pdo, $repro['cartId'], $vid) === 0, 'repro: duplicate new-php cleanup over-subtracts (unsafe transition)');
$ok($pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $reproOrder)->fetchColumn() !== null, 'repro: marker set after second cleanup');

// --- Safe strategy: cleanup paused during deploy, then enable + exactly-once ---
AppSettings::set('commerce.cart_cleanup_active', '0');
AppSettings::resetCache();
$safe = $makeCustCart($pdo, $vid, 7);
$safeOrder = $makePaidOrder($pdo, $safe['custId'], $vid, 4);
CartService::testSimulateLegacyCartCleanupWithoutMarker($safeOrder, $safe['custId']);
$ok($qtyOf($pdo, $safe['cartId'], $vid) === 3, 'safe sim: legacy ran while paused (old-php window)');
CartService::removeLinesForPaidOrder($safeOrder, $safe['custId']);
$ok($qtyOf($pdo, $safe['cartId'], $vid) === 3, 'safe: new-php defers cleanup while cart_cleanup_active=0');
$ok($pdo->query('SELECT cart_lines_removed_at FROM orders WHERE id = ' . $safeOrder)->fetchColumn() === null, 'safe: no marker while deferred');
$dryBefore = CartService::reconcilePendingCartCleanupsBatch(50, true);
$ok(!in_array($safeOrder, $dryBefore['preview_ids'], true), 'safe: legacy-only order not in reconcile without pending flag');
CartService::markCartCleanupDeferred($safeOrder);
$dryAfter = CartService::reconcilePendingCartCleanupsBatch(50, true);
$ok(in_array($safeOrder, $dryAfter['preview_ids'], true), 'safe: pending-flagged order eligible for reconcile');

AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::resetCache();
$reconciled = CartService::reconcilePendingCartCleanups(50);
$ok($reconciled >= 1, 'safe: reconcile runs exactly-once after activation');
$ok($qtyOf($pdo, $safe['cartId'], $vid) === 0, 'safe: cart correct after reconcile (3 - 4 floored to 0)');
CartService::removeLinesForPaidOrder($safeOrder, $safe['custId']);
$ok($qtyOf($pdo, $safe['cartId'], $vid) === 0, 'safe: duplicate callback no-op after marker');

echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);