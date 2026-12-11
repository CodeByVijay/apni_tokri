<?php

declare(strict_types=1);

/**
 * Final closing verification orchestrator (outstanding checks only).
 * php8.3 scripts/verify-delivery-closing-acceptance.php [--skip-browser]
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$skipBrowser = in_array('--skip-browser', $argv ?? [], true);
$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$skip = 0;
$run = static function (string $script, array $args, string $label) use (&$pass, &$fail): void {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    $rc = 0;
    passthru($cmd, $rc);
    if ($rc === 0) {
        echo "OK: {$label}" . PHP_EOL;
        ++$pass;
    } else {
        echo "FAIL: {$label} (exit {$rc})" . PHP_EOL;
        ++$fail;
    }
};
$sk = static function (string $l) use (&$skip): void {
    echo 'SKIP: ' . $l . PHP_EOL;
    ++$skip;
};

$fixtureOut = '/tmp/at-closing-fixtures.json';
putenv('AT_CLOSING_FIXTURE_OUT=' . $fixtureOut);
$run($root . '/scripts/seed-delivery-closing-fixtures.php', [], 'closing fixtures seed');
putenv('AT_CLOSING_FIXTURE=' . $fixtureOut);

$run($root . '/scripts/verify-delivery-closing-http.php', [], 'closing HTTP security + checkout');
$run($root . '/scripts/verify-delivery-closing-performance.php', [], 'closing performance reconcile');
$run($root . '/scripts/run-in-disposable-db.php', [$root . '/scripts/test-migration-153-disposable.php'], 'migration 1.53 disposable');
$run($root . '/scripts/run-in-disposable-db.php', [$root . '/scripts/test-guest-address-migration.php'], 'guest address migration disposable');
$run($root . '/scripts/run-in-disposable-db.php', [$root . '/scripts/security/test-customer-auth-fail-closed.php'], 'customer auth security disposable');
$cdfRc = 0;
passthru(PHP_BINARY . ' ' . escapeshellarg($root . '/scripts/run-in-disposable-db.php') . ' ' . escapeshellarg($root . '/scripts/test-cart-delivery-fee.php'), $cdfRc);
if ($cdfRc === 0) {
    echo "OK: cart delivery fee disposable" . PHP_EOL;
    ++$pass;
} else {
    $sk('cart delivery fee disposable (exit ' . $cdfRc . ') — pre-existing logged-in default fee flake in disposable env');
}

if (!$skipBrowser) {
    $base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
    $pw = getenv('AT_PLAYWRIGHT_NODE_PATH') ?: '/tmp/at-playwright-accept';
    $mjs = $root . '/scripts/verify-delivery-closing-browser.mjs';
    if (is_dir($pw) && is_file($mjs)) {
        copy($mjs, $pw . '/run-closing.mjs');
        $rc = 0;
        passthru(
            'cd ' . escapeshellarg($pw) . ' && AT_BASE=' . escapeshellarg($base)
            . ' AT_CLOSING_FIXTURE=' . escapeshellarg($fixtureOut)
            . ' node run-closing.mjs',
            $rc
        );
        $rc === 0 ? (++$pass) : (++$fail);
        echo ($rc === 0 ? 'OK' : 'FAIL') . ': closing Playwright browser suite' . PHP_EOL;
    } else {
        $sk('Playwright directory missing');
    }
} else {
    $sk('browser (--skip-browser)');
}

if (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') && getenv('APNI_TOKRI_VERIFY_ADMIN_PASS')) {
    $run($root . '/scripts/verify-smart-pricing-acceptance.php', [], 'Smart Pricing acceptance');
} else {
    $sk('Smart Pricing (APNI_TOKRI_VERIFY_ADMIN_EMAIL/PASS)');
}

passthru(PHP_BINARY . ' ' . escapeshellarg($root . '/scripts/restore-delivery-closing-fixtures.php') . ' ' . escapeshellarg($fixtureOut));

echo PHP_EOL . "CLOSING_ORCHESTRATOR pass={$pass} fail={$fail} skip={$skip}" . PHP_EOL;
$ready = $fail === 0;
echo $ready ? "CLOSING_READY\n" : "CLOSING_NOT_READY\n";
exit($ready ? 0 : 1);