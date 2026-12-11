<?php

declare(strict_types=1);

/**
 * Phase 2 final acceptance orchestrator.
 * php8.3 scripts/verify-guest-location-phase2-acceptance.php [--browser]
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

$sk = static function (string $label) use (&$skip): void {
    echo 'SKIP: ' . $label . PHP_EOL;
    ++$skip;
};

$run($root . '/scripts/test-customer-delivery-selection-phase2.php', [], 'Phase 2 DB/login/logout unit suite');
$run($root . '/scripts/test-guest-location-phase1.php', [], 'Phase 1 unit regression');
$run($root . '/scripts/test-guest-location-cookie-roundtrip.php', [], 'guest cookie HTTP round-trip');
$run($root . '/scripts/verify-guest-location-phase1-acceptance.php', ['--skip-regression'], 'Phase 1 HTTP acceptance regression');

$boot = file_get_contents($root . '/includes/bootstrap.php');
$orderOk = is_string($boot)
    && ($p = strpos($boot, 'GuestLocationRemember::maybeRestoreToSession()')) !== false
    && ($r = strpos($boot, 'CustomerRememberAuth::maybeRestoreFromCookie()')) !== false
    && ($h = strpos($boot, 'CustomerDeliverySelection::maybeHydrateSessionForLoggedInCustomer()')) !== false
    && $p < $r && $r < $h;
if ($orderOk) {
    echo "OK: bootstrap order guest → remember-me → account hydrate" . PHP_EOL;
    ++$pass;
} else {
    echo "FAIL: bootstrap restore order" . PHP_EOL;
    ++$fail;
}

if ($runBrowser) {
    $pwDir = getenv('AT_PLAYWRIGHT_NODE_PATH') ?: '/tmp/at-playwright-accept';
    $mjs = $root . '/scripts/verify-guest-location-phase1-browser.mjs';
    if (!is_dir($pwDir) || !is_file($mjs)) {
        $sk('Playwright responsive/browser (install /tmp/at-playwright-accept)');
    } else {
        $base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
        copy($mjs, $pwDir . '/run.mjs');
        $rc = 0;
        passthru('cd ' . escapeshellarg($pwDir) . ' && AT_BASE=' . escapeshellarg($base) . ' node run.mjs', $rc);
        if ($rc === 0) {
            echo "OK: Playwright Phase 1+2 popup responsive suite" . PHP_EOL;
            ++$pass;
        } else {
            echo "FAIL: Playwright suite (exit {$rc})" . PHP_EOL;
            ++$fail;
        }
    }
} else {
    $sk('browser (--browser)');
}

echo PHP_EOL . "P2_ACCEPTANCE_SUMMARY orchestrator_pass={$pass} fail={$fail} skip={$skip}" . PHP_EOL;
$ready = $fail === 0;
echo $ready ? "PHASE_2_READY\n" : "PHASE_2_NOT_READY\n";
exit($ready ? 0 : 1);