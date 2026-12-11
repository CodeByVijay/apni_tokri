<?php

declare(strict_types=1);

/**
 * Phase 3 final manifest: migration, integration, Phase 1/2 regression, browser where available.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/run-subscription-phase3-final-manifest.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$root = dirname(__DIR__);
$tests = [
    'test-migration-157-disposable.php' => '1.57.0 upgrade / rollback / reapply',
    'test-subscription-phase3.php' => 'Phase 3 unit (allowance, refund math, plan rules)',
    'test-subscription-phase3-integration.php' => 'Phase 3 integration markers',
    'test-subscription-phase2.php' => 'Phase 2 core regression',
    'test-subscription-phase2-pricing-ux.php' => 'Phase 2 pricing UX regression',
    'test-subscription-phase2-reliability.php' => 'Phase 2 reliability regression',
    'test-subscription-phase1-blockers.php' => 'Phase 1 blockers regression',
    'test-subscription-customer-dashboard.php' => 'Customer subscription dashboard HTTP',
    'test-subscription-payment-page-layout.php' => 'Subscription payment HTTP layout',
];

$results = [];
$totalPass = 0;
$totalFail = 0;
$totalSkip = 0;

foreach ($tests as $file => $label) {
    $path = $root . '/scripts/' . $file;
    if (!is_file($path)) {
        $results[] = ['file' => $file, 'status' => 'FAIL', 'detail' => 'missing'];
        ++$totalFail;
        continue;
    }
    $inner = $file === 'test-migration-157-disposable.php' || str_starts_with($file, 'test-subscription');
    $cmd = $inner
        ? 'php8.3 ' . escapeshellarg($path) . ' 2>&1'
        : 'php8.3 ' . escapeshellarg($root . '/scripts/run-in-disposable-db.php') . ' ' . escapeshellarg($path) . ' 2>&1';
    if ($file === 'test-migration-157-disposable.php') {
        $cmd = 'php8.3 ' . escapeshellarg($path) . ' 2>&1';
    }
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    $text = implode("\n", $output);
    $status = 'PASS';
    if ($code !== 0 || preg_match('/\bFAIL\b/', $text)) {
        $status = 'FAIL';
        ++$totalFail;
    } elseif (str_contains($text, 'SKIP') && !preg_match('/\d+ failed/', $text)) {
        $status = 'SKIP';
        ++$totalSkip;
    } else {
        ++$totalPass;
    }
    $results[] = ['file' => $file, 'label' => $label, 'status' => $status, 'detail' => 'exit ' . $code];
    echo "=== {$file} ({$status}) ===\n{$text}\n\n";
}

$browserScript = 'verify-subscription-plan-editor-browser.php';
$pw = $root . '/storage/acceptance-tools/node_modules/playwright/index.js';
if (is_file($pw) && is_file($root . '/scripts/' . $browserScript)) {
    $cmd = 'php8.3 ' . escapeshellarg($root . '/scripts/run-in-disposable-db.php') . ' '
        . escapeshellarg($root . '/scripts/' . $browserScript) . ' 2>&1';
    $out = [];
    $code = 0;
    exec($cmd, $out, $code);
    $text = implode("\n", $out);
    echo "=== {$browserScript} (" . ($code === 0 ? 'PASS' : 'FAIL') . ") ===\n{$text}\n\n";
    if ($code === 0) {
        ++$totalPass;
        $results[] = ['file' => $browserScript, 'status' => 'PASS', 'detail' => 'playwright plan editor'];
    } else {
        ++$totalFail;
        $results[] = ['file' => $browserScript, 'status' => 'FAIL', 'detail' => 'exit ' . $code];
    }
} else {
    ++$totalSkip;
    $results[] = ['file' => $browserScript, 'status' => 'SKIP', 'detail' => 'playwright not installed'];
}

$manifestPath = $root . '/docs/SUBSCRIPTION_PHASE3_RUNTIME_DEPLOYMENT_MANIFEST.json';
$manifest = [
    'generated_at' => gmdate('c'),
    'schema_version' => Install::SCHEMA_VERSION,
    'migrations' => ['1.57.0_subscription_phase3.sql'],
    'migrations_not_applied' => ['PROPOSED_1.56.0_subscription_phase2_delivery_context.sql'],
    'summary' => ['pass' => $totalPass, 'fail' => $totalFail, 'skip' => $totalSkip],
    'suites' => $results,
    'production_ready' => $totalFail === 0,
];
file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "MANIFEST: {$manifestPath}\n";
echo "PASS {$totalPass} FAIL {$totalFail} SKIP {$totalSkip}\n";
exit($totalFail > 0 ? 1 : 0);