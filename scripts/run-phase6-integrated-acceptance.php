<?php

declare(strict_types=1);

/**
 * Phase 6 integrated acceptance orchestrator (use php8.3).
 *
 * CLI: php8.3 scripts/run-phase6-integrated-acceptance.php
 */
if (PHP_SAPI !== 'cli') {
    exit(2);
}

$php = trim((string) shell_exec('command -v php8.3')) ?: 'php';
if (!str_contains($php, '8.3')) {
    fwrite(STDERR, "Use PHP 8.3 CLI (default `php` may be 8.5 and fail DB ping).\n");
}
$root = dirname(__DIR__);
$fail = 0;
$pass = 0;
$skip = 0;
$run = static function (string $label, string $cmd) use (&$fail, &$pass, &$skip, $root): void {
    echo "\n=== {$label} ===\n";
    $out = [];
    $code = 0;
    exec('cd ' . escapeshellarg($root) . ' && ' . $cmd . ' 2>&1', $out, $code);
    echo implode("\n", $out) . "\n";
    if ($code !== 0) {
        ++$fail;
        echo "EXIT {$code}\n";
    } else {
        ++$pass;
    }
    foreach ($out as $line) {
        if (str_starts_with($line, 'SKIP:')) {
            ++$skip;
        }
    }
};

$run('CLI schema', escapeshellarg($php) . ' -r ' . escapeshellarg(
    'require "includes/bootstrap.php"; exit(Install::isSchemaReady()?0:1);'
));

$fixtures = [
    escapeshellarg($php) . ' scripts/fixtures/ensure-phase6-combo-fixture.php',
    escapeshellarg($php) . ' scripts/test-offer-expiry-refresh-phase5.php',
    escapeshellarg($php) . ' scripts/verify-storefront-offers-phase2-acceptance.php --keep-seed',
    escapeshellarg($php) . ' scripts/verify-pdp-offer-countdown-phase2-http.php',
    escapeshellarg($php) . ' scripts/verify-cart-offer-countdown-phase3-http.php',
    escapeshellarg($php) . ' scripts/verify-product-card-badges-phase4-http.php',
    escapeshellarg($php) . ' scripts/verify-offer-expiry-phase5-http.php',
    escapeshellarg($php) . ' scripts/verify-pending-location-http.php',
    escapeshellarg($php) . ' scripts/test-product-card-promo-badges-phase4.php',
];

foreach ($fixtures as $i => $cmd) {
    $run('Suite ' . ($i + 1), $cmd);
}

$run('Disposable DB offer expiry', escapeshellarg($php) . ' scripts/run-in-disposable-db.php scripts/test-offer-expiry-refresh-phase5.php');

$pwRoot = $root . '/storage/acceptance-tools';
if (is_dir($pwRoot . '/node_modules/playwright')) {
    $run('Live expiry browser', 'node scripts/verify-phase6-live-expiry.mjs');
} else {
    echo "\nSKIP: Playwright not installed (npm install --prefix storage/acceptance-tools playwright)\n";
    ++$skip;
}

echo "\n=== SUMMARY ===\n";
echo "Suites passed: {$pass}\n";
echo "Suites failed: {$fail}\n";
echo "Skip lines: {$skip}\n";
exit($fail > 0 ? 1 : 0);