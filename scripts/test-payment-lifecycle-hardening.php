<?php

declare(strict_types=1);

/**
 * Runs payment lifecycle hardening verification (disposable DB + optional Playwright).
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-payment-lifecycle-hardening.php [--browser]
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$runBrowser = in_array('--browser', $_SERVER['argv'] ?? [], true)
    || getenv('APNI_PAY_HARDENING_BROWSER') === '1';
if ($runBrowser && PHP_SAPI === 'cli' && session_status() === PHP_SESSION_NONE) {
    AppSession::start(App::config()['session'] ?? []);
}
$root = dirname(__DIR__);
$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $m . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

if ($runBrowser) {
    $pdo = Database::pdo();
    AppSettings::set('payment.test_mode', '1');
    AppSettings::set('payment.active_gateway', 'simulate');
    AppSettings::resetCache();
    $mobile = '9811444' . random_int(100, 999);
    $pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
    $pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'Br']);
    $custId = (int) $pdo->lastInsertId();
    CustomerAuth::loginById($custId);
    $sessionId = session_id();
    $sessionCookieName = session_name();
    session_write_close();
    $no = 'AT-BR-' . bin2hex(random_bytes(2));
    $pdo->prepare(
        'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, payment_expires_at, placed_at)
         VALUES (?, ?, ?, 100,0,0,100, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE), NOW())'
    )->execute([$no, $custId, OrderStatus::CANCELLED, 'pending']);
    $port = 19890 + random_int(0, 30);
    require_once __DIR__ . '/includes/customer_remember_test_helpers.php';
    $serverEnv = remember_integration_base_env();
    $serverCmd = sprintf(
        'php8.3 -S 127.0.0.1:%d -t %s %s',
        $port,
        escapeshellarg($root),
        escapeshellarg($root . '/scripts/dev-php-router.php')
    );
    $proc = proc_open($serverCmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $serverEnv);
    if (is_resource($proc)) {
        fclose($pipes[0]);
        usleep(400000);
        $base = 'http://127.0.0.1:' . $port;
        $pw = $root . '/storage/acceptance-tools/node_modules/playwright/index.js';
        if (is_file($pw)) {
            $node = trim((string) shell_exec('command -v node') ?: 'node');
            $cmd = escapeshellarg($node) . ' ' . escapeshellarg($root . '/scripts/verify-payment-lifecycle-browser.mjs');
            putenv('APNI_PAY_BROWSER_BASE=' . $base);
            putenv('APNI_PAY_BROWSER_ORDER=' . $no);
            putenv('APNI_PAY_BROWSER_SESS=' . $sessionId);
            putenv('APNI_PAY_BROWSER_SESS_NAME=' . $sessionCookieName);
            passthru($cmd, $brc);
            $ok($brc === 0, 'verify-payment-lifecycle-browser.mjs exit 0');
        } else {
            $ok(false, 'Playwright missing for --browser');
        }
        proc_terminate($proc);
        proc_close($proc);
    } else {
        $ok(false, 'disposable HTTP server for browser');
    }
}

$phpBin = defined('PHP_BINARY') && PHP_BINARY !== '' ? PHP_BINARY : 'php8.3';
foreach ([
    'test-payment-eligibility-cancelled.php',
    'test-payment-initiate-cancel-race.php',
    'test-payment-initiate-cancel-race-concurrent.php',
    'test-payment-gateway-expiry-alignment.php',
] as $script) {
    $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($root . '/scripts/' . $script);
    passthru($cmd, $rc);
    $ok($rc === 0, $script . ' exit 0');
}

echo PHP_EOL . ($fail === 0 ? 'Payment lifecycle hardening suite passed.' : "{$fail} suite failure(s).") . PHP_EOL;
exit($fail === 0 ? 0 : 1);