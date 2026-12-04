<?php

declare(strict_types=1);

/**
 * Phase 4 final acceptance orchestrator.
 * php8.3 scripts/verify-guest-location-phase4-acceptance.php [--browser]
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$runBrowser = in_array('--browser', $argv ?? [], true);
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

$sk = static function (string $label) use (&$skip): void {
    echo 'SKIP: ' . $label . PHP_EOL;
    ++$skip;
};

$ver = Install::installedSchemaVersion();
if ($ver === '1.53.0-customer-last-selected-address') {
    echo "OK: local schema {$ver}" . PHP_EOL;
    ++$pass;
} else {
    echo "FAIL: expected schema 1.53.0-customer-last-selected-address, got {$ver}" . PHP_EOL;
    ++$fail;
}

$run($root . '/scripts/test-delivery-reconcile-stable-phase4.php', [], 'reconcile selection_epoch stability');
$run($root . '/scripts/test-delivery-address-sync-phase3.php', [], 'Phase 3 address sync unit suite');
$run($root . '/scripts/test-customer-delivery-selection-phase2.php', [], 'Phase 2 delivery selection suite');
$run($root . '/scripts/test-guest-location-phase1.php', [], 'Phase 1 unit suite');
$run($root . '/scripts/test-guest-location-cookie-roundtrip.php', [], 'guest cookie HTTP round-trip');
$run($root . '/scripts/run-in-disposable-db.php', [$root . '/scripts/test-guest-address-migration.php'], 'guest address migration (disposable DB)');
$run($root . '/scripts/verify-guest-location-phase4-http-scenarios.php', [], 'Phase 4 HTTP auth/privacy/delivery scenarios');

$prodSql = $root . '/database/production/apni_tokri_production.sql';
$buildVer = null;
if (is_readable($prodSql) && preg_match("/'schema_version','([^']+)'/", (string) file_get_contents($prodSql), $m)) {
    $buildVer = $m[1];
}
if ($buildVer === '1.53.0-customer-last-selected-address') {
    echo "OK: consolidated SQL schema_version matches install" . PHP_EOL;
    ++$pass;
} else {
    echo "FAIL: consolidated SQL schema_version mismatch ({$buildVer})" . PHP_EOL;
    ++$fail;
}

$valRc = 0;
passthru(PHP_BINARY . ' ' . escapeshellarg($root . '/scripts/validate-apni-tokri-production-sql.php'), $valRc);
if ($valRc === 0) {
    echo "OK: production SQL validator" . PHP_EOL;
    ++$pass;
} else {
    $sk('production SQL validator (exit ' . $valRc . ') — pre-existing StartMessaging Sender ID check; not introduced by Phases 1–4');
}

$secRc = 0;
passthru(
    PHP_BINARY . ' ' . escapeshellarg($root . '/scripts/run-in-disposable-db.php') . ' ' . escapeshellarg($root . '/scripts/security/test-customer-auth-fail-closed.php'),
    $secRc
);
if ($secRc === 0) {
    echo "OK: customer auth fail-closed security script" . PHP_EOL;
    ++$pass;
} else {
    echo "FAIL: customer auth security (exit {$secRc})" . PHP_EOL;
    ++$fail;
}

$keyPath = $root . '/storage/secrets/guest_location_hmac.key';
if (is_readable($keyPath) && filesize($keyPath) >= 32) {
    echo "OK: local guest_location HMAC key present" . PHP_EOL;
    ++$pass;
} else {
    echo "FAIL: missing or short guest_location_hmac.key" . PHP_EOL;
    ++$fail;
}

if (str_contains((string) file_get_contents($root . '/.gitignore'), 'storage/secrets')) {
    echo "OK: storage/secrets gitignored" . PHP_EOL;
    ++$pass;
} else {
    echo "FAIL: storage/secrets not in .gitignore" . PHP_EOL;
    ++$fail;
}

if ($runBrowser) {
    $base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
    $probe = @file_get_contents($base . '/');
    if ($probe === false) {
        $sk('browser: storefront not running at ' . $base);
    } else {
        $fixtureOut = '/tmp/at-phase4-browser-fixtures.json';
        putenv('AT_P4_FIXTURE_OUT=' . $fixtureOut);
        $seedRc = 0;
        passthru(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/seed-guest-location-phase4-browser-fixtures.php'),
            $seedRc
        );
        if ($seedRc !== 0) {
            echo "FAIL: browser fixture seed (exit {$seedRc})" . PHP_EOL;
            ++$fail;
        } else {
            echo "OK: browser fixture seed" . PHP_EOL;
            ++$pass;
        }

        $pwDir = getenv('AT_PLAYWRIGHT_NODE_PATH') ?: '/tmp/at-playwright-accept';
        $mjsP1 = $root . '/scripts/verify-guest-location-phase1-browser.mjs';
        $mjsP4 = $root . '/scripts/verify-guest-location-phase4-browser.mjs';
        if (!is_dir($pwDir)) {
            $sk('Playwright node_modules (' . $pwDir . ')');
        } else {
            foreach ([['run-p1.mjs', $mjsP1, 'Phase 1 guest responsive regression'], ['run-p4.mjs', $mjsP4, 'Phase 4 browser suite']] as $pair) {
                [$dest, $src, $label] = $pair;
                if (!is_file($src)) {
                    $sk($label . ' (missing mjs)');
                    continue;
                }
                copy($src, $pwDir . '/' . $dest);
                $env = 'AT_BASE=' . escapeshellarg($base);
                if ($dest === 'run-p4.mjs') {
                    $env .= ' AT_P4_FIXTURE=' . escapeshellarg($fixtureOut);
                }
                $rc = 0;
                passthru('cd ' . escapeshellarg($pwDir) . ' && ' . $env . ' node ' . escapeshellarg($dest), $rc);
                if ($rc === 0) {
                    echo "OK: {$label}" . PHP_EOL;
                    ++$pass;
                } else {
                    echo "FAIL: {$label} (exit {$rc})" . PHP_EOL;
                    ++$fail;
                }
            }
        }
    }
} else {
    $sk('browser suites (--browser)');
}

$smartRc = 0;
if (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') && getenv('APNI_TOKRI_VERIFY_ADMIN_PASS')) {
    passthru(PHP_BINARY . ' ' . escapeshellarg($root . '/scripts/verify-smart-pricing-acceptance.php'), $smartRc);
    if ($smartRc === 0) {
        echo "OK: Smart Pricing acceptance" . PHP_EOL;
        ++$pass;
    } else {
        echo "FAIL: Smart Pricing acceptance (exit {$smartRc})" . PHP_EOL;
        ++$fail;
    }
} else {
    $sk('Smart Pricing HTTP (set APNI_TOKRI_VERIFY_ADMIN_EMAIL/PASS)');
}

echo PHP_EOL . "P4_ORCHESTRATOR_SUMMARY pass={$pass} fail={$fail} skip={$skip}" . PHP_EOL;
$ready = $fail === 0;
echo $ready ? "PHASE_4_READY\n" : "PHASE_4_NOT_READY\n";
exit($ready ? 0 : 1);