<?php

declare(strict_types=1);

/**
 * Phase 3 final acceptance orchestrator.
 * php8.3 scripts/verify-guest-location-phase3-acceptance.php [--browser]
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$runBrowser = in_array('--browser', $argv ?? [], true);
$pass = 0;
$fail = 0;
$skip = 0;
$root = dirname(__DIR__);

$run = static function (string $script, array $args, string $label) use (&$pass, &$fail): void {
    $rc = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . implode(' ', array_map('escapeshellarg', $args)), $rc);
    if ($rc === 0) {
        echo "OK: {$label}" . PHP_EOL;
        ++$pass;
    } else {
        echo "FAIL: {$label} (exit {$rc})" . PHP_EOL;
        ++$fail;
    }
};

$sk = static function (string $label) use (&$skip): void {
    echo 'SKIP: ' . $label . PHP_EOL;
    ++$skip;
};

$run($root . '/scripts/test-delivery-address-sync-phase3.php', [], 'Phase 3 address sync unit suite');
$run($root . '/scripts/verify-guest-location-phase2-acceptance.php', [], 'Phase 2 acceptance regression');
$run($root . '/scripts/test-guest-location-phase1.php', [], 'Phase 1 unit regression');

$boot = file_get_contents($root . '/includes/bootstrap.php');
if (is_string($boot) && str_contains($boot, 'DeliveryAddressSync::reconcileActiveSessionForLoggedInCustomer()')) {
    echo "OK: bootstrap reconciles delivery session after hydrate" . PHP_EOL;
    ++$pass;
} else {
    echo "FAIL: bootstrap reconcile hook missing" . PHP_EOL;
    ++$fail;
}

if ($runBrowser) {
    $pwDir = getenv('AT_PLAYWRIGHT_NODE_PATH') ?: '/tmp/at-playwright-accept';
    $mjs = $root . '/scripts/verify-guest-location-phase1-browser.mjs';
    if (is_dir($pwDir) && is_file($mjs)) {
        $base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
        copy($mjs, $pwDir . '/run.mjs');
        $rc = 0;
        passthru('cd ' . escapeshellarg($pwDir) . ' && AT_BASE=' . escapeshellarg($base) . ' node run.mjs', $rc);
        if ($rc === 0) {
            echo "OK: Playwright responsive regression" . PHP_EOL;
            ++$pass;
        } else {
            echo "FAIL: Playwright (exit {$rc})" . PHP_EOL;
            ++$fail;
        }
    } else {
        $sk('Playwright (/tmp/at-playwright-accept)');
    }
} else {
    $sk('browser (--browser)');
}

echo PHP_EOL . "P3_ACCEPTANCE_SUMMARY pass={$pass} fail={$fail} skip={$skip}" . PHP_EOL;
$ready = $fail === 0;
echo $ready ? "PHASE_3_READY\n" : "PHASE_3_NOT_READY\n";
exit($ready ? 0 : 1);