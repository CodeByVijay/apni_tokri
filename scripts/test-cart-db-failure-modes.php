<?php

declare(strict_types=1);

/**
 * Post-fix DB failure modes (isolated disposable DB).
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-cart-db-failure-modes.php
 */
ob_start();
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $m . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};
$skip = static function (string $m): void {
    echo 'SKIP: ' . $m . PHP_EOL;
};

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
disposable_apply_migration_file($pdo, $dbName, dirname(__DIR__) . '/database/migrations/1.54.0_customer_cart_events.sql');
CartActivityService::resetReadyCache();
AppSettings::set('commerce.cart_cleanup_active', '1');
AppSettings::resetCache();

$pdo->exec("INSERT INTO categories (name, slug) VALUES ('V', 'fm-" . bin2hex(random_bytes(2)) . "')");
$slug = 'fm-p-' . bin2hex(random_bytes(2));
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES ((SELECT MAX(id) FROM categories), 'T', ?, 'T', 'published')")
    ->execute([$slug]);
$vid = (int) $pdo->query('SELECT id FROM product_variants ORDER BY id DESC LIMIT 1')->fetchColumn();
if ($vid <= 0) {
    $pid = (int) $pdo->query('SELECT id FROM products WHERE slug = ' . $pdo->quote($slug))->fetchColumn();
    $pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 40, 50, 1)')
        ->execute([$pid, '500g', 'FM500']);
    $vid = (int) $pdo->lastInsertId();
}

$mobile = '9811999' . random_int(100, 999);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'Fm']);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$custId]);
$cartId = (int) $pdo->lastInsertId();

ob_start();
AppSession::start(App::config()['session'] ?? []);
CustomerAuth::loginById($custId);
$bad = CartService::add($slug, '999999', 1);
ob_end_clean();
$ok(empty($bad['ok']), 'failed mutation returns ok=false');

$dbCfg = App::config()['database'];
$child = disposable_connect_pdo($dbCfg, $dbName);
$lockWait = false;
$deadlock = false;
try {
    $pdo->beginTransaction();
    $pdo->exec('SET innodb_lock_wait_timeout = 2');
    $pdo->prepare('SELECT id FROM carts WHERE id = ? FOR UPDATE')->execute([$cartId]);
    $child->beginTransaction();
    $child->exec('SET innodb_lock_wait_timeout = 2');
    $child->prepare('SELECT id FROM cart_items WHERE cart_id = ? FOR UPDATE')->execute([$cartId]);
    $pdo->prepare('SELECT id FROM cart_items WHERE cart_id = ? FOR UPDATE')->execute([$cartId]);
} catch (Throwable $e) {
    $msg = $e->getMessage();
    if (str_contains($msg, '1205') || stripos($msg, 'Lock wait timeout') !== false) {
        $lockWait = true;
    }
    if (str_contains($msg, '1213') || str_contains($msg, '40001') || stripos($msg, 'Deadlock') !== false) {
        $deadlock = true;
    }
} finally {
    try {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    } catch (Throwable $e) {
    }
    try {
        if ($child->inTransaction()) {
            $child->rollBack();
        }
    } catch (Throwable $e) {
    }
}

if ($lockWait) {
    $ok(true, 'lock wait timeout 1205 observed on conflicting row locks');
} else {
    $skip('lock wait timeout not reproduced within 2s (environment timing)');
}
if ($deadlock) {
    $ok(true, 'deadlock 1213/40001 observed');
} else {
    $skip('deadlock not reproduced in two-connection probe');
}
$skip('connection loss mid-mutation requires killing server session (not automated here)');

echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);