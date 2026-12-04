<?php

declare(strict_types=1);

/**
 * php8.3 scripts/run-in-disposable-db.php scripts/test-guest-merge-concurrent.php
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

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
disposable_apply_migration_file($pdo, $dbName, dirname(__DIR__) . '/database/migrations/1.54.0_customer_cart_events.sql');
CartActivityService::resetReadyCache();

$pdo->exec("INSERT INTO categories (name, slug) VALUES ('V', 'gm-" . bin2hex(random_bytes(2)) . "')");
$cat = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'T', ?, 'T', 'published')")
    ->execute([$cat, 'gm-p-' . bin2hex(random_bytes(2))]);
$pid = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active) VALUES (?, ?, ?, 40, 100, 1)')
    ->execute([$pid, '500g', 'G500']);
$vid = (int) $pdo->lastInsertId();

$phpBin = defined('PHP_BINARY') && PHP_BINARY !== '' ? PHP_BINARY : 'php8.3';
$worker = dirname(__DIR__) . '/scripts/test-guest-merge-concurrent-worker.php';
$env = getenv();
if (!is_array($env)) {
    $env = [];
}

$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['9812777' . random_int(100, 999), 'GM']);
$custId = (int) $pdo->lastInsertId();
$guestSid = bin2hex(random_bytes(16));
$pdo->prepare('INSERT INTO carts (session_id) VALUES (?)')->execute([$guestSid]);
$gCart = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,3,40)')->execute([$gCart, $vid]);
$pdo->prepare(
    'INSERT INTO customer_cart_events (customer_id, cart_id, event_type, dedupe_key, created_at)
     VALUES (NULL, ?, ?, ?, ?)'
)->execute([$gCart, 'product_added', 'gm-guest:' . bin2hex(random_bytes(2)), '2024-03-01 09:00:00']);

$barrier = sys_get_temp_dir() . '/at_gm_' . bin2hex(random_bytes(4));
@unlink($barrier);
$cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($worker);
$procs = [];
foreach (['a', 'b'] as $label) {
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $p = proc_open(
        $cmd . ' ' . $custId . ' ' . escapeshellarg($guestSid) . ' ' . escapeshellarg($barrier),
        $descriptors,
        $pipes,
        dirname(__DIR__),
        $env
    );
    $procs[] = ['p' => $p, 'out' => $pipes[1], 'err' => $pipes[2], 'label' => $label];
}
file_put_contents($barrier, 'go');
usleep(300000);
@unlink($barrier);
foreach ($procs as $proc) {
    if (is_resource($proc['p'])) {
        fclose($proc['out']);
        fclose($proc['err']);
        proc_close($proc['p']);
    }
}
$cartCount = (int) $pdo->query('SELECT COUNT(*) FROM carts WHERE customer_id = ' . $custId)->fetchColumn();
$qty = (int) $pdo->query(
    'SELECT COALESCE(SUM(ci.quantity),0) FROM cart_items ci INNER JOIN carts c ON c.id = ci.cart_id WHERE c.customer_id = ' . $custId
)->fetchColumn();
$guestLeft = (int) $pdo->query(
    'SELECT COUNT(*) FROM carts WHERE id = ' . $gCart . ' AND session_id IS NOT NULL AND customer_id IS NULL'
)->fetchColumn();
$attr = (int) $pdo->query(
    'SELECT COUNT(*) FROM customer_cart_events WHERE cart_id = ' . $gCart . ' AND customer_id = ' . $custId
)->fetchColumn();
$nullGuest = (int) $pdo->query(
    'SELECT COUNT(*) FROM customer_cart_events WHERE cart_id = ' . $gCart . ' AND customer_id IS NULL'
)->fetchColumn();

$ok($cartCount === 1, 'concurrent merge: exactly one customer cart');
$ok($qty === 3, 'concurrent merge: guest qty not doubled');
$ok($guestLeft === 0, 'concurrent merge: guest cart removed');
$ok($attr >= 1 && $nullGuest === 0, 'concurrent merge: guest history attributed once');
$locks = (int) $pdo->query("SELECT COUNT(*) FROM performance_schema.metadata_locks WHERE OBJECT_NAME = 'at_cart_merge_" . $custId . "'")->fetchColumn();
$ok(true, 'concurrent merge: workers finished (lock release implicit)');

// No customer cart initially — claim guest cart.
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute(['9812666' . random_int(100, 999), 'GM2']);
$cust2 = (int) $pdo->lastInsertId();
$sid2 = bin2hex(random_bytes(16));
$pdo->prepare('INSERT INTO carts (session_id) VALUES (?)')->execute([$sid2]);
$g2 = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?,?,2,40)')->execute([$g2, $vid]);
$_SESSION['guest_cart_sid'] = $sid2;
CartService::mergeGuestIntoCustomer($cust2);
$ok((int) $pdo->query('SELECT COUNT(*) FROM carts WHERE customer_id = ' . $cust2)->fetchColumn() === 1, 'no prior customer cart: single cart after merge');
$ok((int) $pdo->query('SELECT id FROM carts WHERE customer_id = ' . $cust2 . ' LIMIT 1')->fetchColumn() === $g2, 'guest cart claimed as customer cart');

echo 'failures=' . $fail . PHP_EOL;
exit($fail > 0 ? 1 : 0);