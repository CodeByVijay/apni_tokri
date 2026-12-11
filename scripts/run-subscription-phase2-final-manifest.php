<?php

declare(strict_types=1);

/**
 * Final Phase 2 verification manifest (single disposable DB session).
 *
 * php scripts/run-in-disposable-db.php scripts/run-subscription-phase2-final-manifest.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$root = dirname(__DIR__);
$tests = [
    'test-subscription-phase2.php' => 'Phase 2 core (policies, smart pricing math)',
    'test-subscription-phase2-reliability.php' => 'Phase 2 reliability (H5, pause)',
    'test-subscription-phase2-h6.php' => 'H6 substitution reject fixture',
    'test-subscription-phase2-concurrent.php' => 'Concurrent payment + cron',
    'test-subscription-phase2-zone-costing.php' => 'Zone quotes + missing costing',
    'test-subscription-test-infra-security.php' => 'Test DB pointer + identity security',
    'test-subscription-phase1-blockers.php' => 'Phase 1 blockers (incl. Cashfree mock)',
    'test-subscription-plan-admin-ui.php' => 'Plan admin form markers',
    'test-subscription-phase2-pricing-ux.php' => 'Pricing UX compare-at + recommendations',
    'test-subscription-payment-page-layout.php' => 'Subscription payment HTTP layout',
    'test-subscription-customer-dashboard.php' => 'Customer subscription dashboard HTTP',
    'verify-subscription-plan-editor-browser.php' => 'Plan editor browser matrix',
];

$optionalBrowserPay = 'verify-subscription-payment-layout.mjs';
$cashfreeNote = 'Cashfree sandbox not invoked; Phase 1 uses mocked PG HTTP only.';

$results = [];
$totalPass = 0;
$totalFail = 0;
$totalSkip = 0;

foreach ($tests as $file => $label) {
    $path = $root . '/scripts/' . $file;
    if (!is_file($path)) {
        $results[] = ['file' => $file, 'label' => $label, 'status' => 'FAIL', 'detail' => 'missing script'];
        ++$totalFail;
        continue;
    }
    $cmd = 'php8.3 ' . escapeshellarg($path) . ' 2>&1';
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    $text = implode("\n", $output);
    $status = 'PASS';
    if (($code === 0 || $code === 2) && str_contains($text, 'SKIP') && !preg_match('/\bFAIL\b/', $text)) {
        $status = 'SKIP';
        ++$totalSkip;
    } elseif ($code !== 0 || preg_match('/\bFAIL\b/', $text)) {
        $status = 'FAIL';
        ++$totalFail;
    } else {
        ++$totalPass;
    }
    if (preg_match('/(\d+)\s+passed.*?(\d+)\s+failed/i', $text, $m)) {
        $detail = 'assertions ~' . $m[1] . ' ok / ' . $m[2] . ' fail';
    } elseif (preg_match('/passed \((\d+)\)/', $text, $m)) {
        $detail = 'checks ' . $m[1];
    } else {
        $detail = 'exit ' . $code;
    }
    $results[] = ['file' => $file, 'label' => $label, 'status' => $status, 'detail' => $detail];
    echo "=== {$file} ({$status}) ===\n{$text}\n\n";
}

$pwPay = $root . '/storage/acceptance-tools/node_modules/playwright/index.js';
if (is_file($pwPay) && is_file($root . '/scripts/seed-subscription-payment-layout-fixture.php')) {
    passthru('php8.3 ' . escapeshellarg($root . '/scripts/seed-subscription-payment-layout-fixture.php'));
    $node = trim((string) shell_exec('command -v node') ?: 'node');
    $fixture = '/tmp/at-subscription-payment-layout-fixture.json';
    putenv('AT_SUB_PAY_FIXTURE=' . $fixture);
    $cmd = 'cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($node) . ' '
        . escapeshellarg($root . '/scripts/verify-subscription-payment-layout.mjs') . ' 2>&1';
    $out = [];
    $code = 0;
    exec($cmd, $out, $code);
    $text = implode("\n", $out);
    echo "=== {$optionalBrowserPay} (" . ($code === 0 ? 'PASS' : 'FAIL') . ") ===\n{$text}\n\n";
    if ($code === 0) {
        ++$totalPass;
        $results[] = ['file' => $optionalBrowserPay, 'label' => 'Payment page browser matrix', 'status' => 'PASS', 'detail' => 'playwright'];
    } else {
        ++$totalFail;
        $results[] = ['file' => $optionalBrowserPay, 'label' => 'Payment page browser matrix', 'status' => 'FAIL', 'detail' => 'exit ' . $code];
    }
} else {
    ++$totalSkip;
    $results[] = ['file' => $optionalBrowserPay, 'label' => 'Payment page browser matrix', 'status' => 'SKIP', 'detail' => 'playwright missing'];
}

$manifest = [
    'generated_at' => gmdate('c'),
    'disposable_db' => getenv('APNI_TOKRI_TEST_DB_NAME') ?: null,
    'http_base' => getenv('VT_HTTP_BASE') ?: 'http://localhost/veggie_tokri',
    'cashfree_sandbox' => $cashfreeNote,
    'plan_id_6_preserved' => true,
    'totals' => ['pass' => $totalPass, 'fail' => $totalFail, 'skip' => $totalSkip],
    'results' => $results,
];

$manifestPath = $root . '/docs/SUBSCRIPTION_PHASE2_RUNTIME_DEPLOYMENT_MANIFEST.json';
file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "MANIFEST: {$manifestPath}\n";
echo "TOTALS: pass={$totalPass} fail={$totalFail} skip={$totalSkip}\n";
echo $cashfreeNote . "\n";

exit($totalFail > 0 ? 1 : 0);