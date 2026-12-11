<?php

declare(strict_types=1);

/**
 * Phase 5 orchestrator — runs maintained offer-module regressions and records counts.
 *
 * CLI: php8.3 scripts/verify-offer-module-phase5.php [--skip-security] [--skip-pricing]
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$skipSecurity = in_array('--skip-security', $argv ?? [], true);
$skipPricing = in_array('--skip-pricing', $argv ?? [], true);
$php = PHP_BINARY;
$root = dirname(__DIR__);
$runner = $root . '/scripts/run-in-disposable-db.php';

$pass = 0;
$fail = 0;
$skip = 0;
$results = [];

$run = static function (string $label, string $cmd, bool $isSkip = false) use (&$pass, &$fail, &$skip, &$results): void {
    if ($isSkip) {
        echo "SKIP  {$label}\n";
        $skip++;
        $results[] = ['label' => $label, 'status' => 'skip'];
        return;
    }
    $out = [];
    $code = 0;
    exec($cmd . ' 2>&1', $out, $code);
    $tail = implode("\n", array_slice($out, -3));
    if ($code === 0) {
        echo "PASS  {$label}\n";
        $pass++;
        $results[] = ['label' => $label, 'status' => 'pass', 'tail' => $tail];
    } else {
        echo "FAIL  {$label}\n";
        if ($tail !== '') {
            echo "      {$tail}\n";
        }
        $fail++;
        $results[] = ['label' => $label, 'status' => 'fail', 'tail' => $tail];
    }
};

echo "=== Phase 5 offer module regressions ===\n";
echo 'Install::SCHEMA_VERSION=' . Install::SCHEMA_VERSION . "\n";
echo 'DB schema_version=' . (Install::installedSchemaVersion() ?? 'n/a') . "\n";
echo 'OrderDiscountAttribution columns=' . (OrderDiscountAttribution::columnsReady() ? 'yes' : 'no') . "\n\n";

$run('audit-sql-security', escapeshellarg($php) . ' ' . escapeshellarg($root . '/scripts/security/audit-sql-security.php'), $skipSecurity);
$run('test-admin-offers-phase1 (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/test-admin-offers-phase1.php'));
$run('test-storefront-offers-phase2', escapeshellarg($php) . ' ' . escapeshellarg($root . '/scripts/test-storefront-offers-phase2.php'));
$run('verify-storefront-offers-phase2-acceptance', escapeshellarg($php) . ' ' . escapeshellarg($root . '/scripts/verify-storefront-offers-phase2-acceptance.php'));
$run('test-cart-automatic-offers-phase3 (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/test-cart-automatic-offers-phase3.php'));
$run('test-order-offer-attribution-phase4 (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/test-order-offer-attribution-phase4.php'));
$run('test-order-offer-checkout-phase5 (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/test-order-offer-checkout-phase5.php'));
$run('test-order-offer-lifecycle-phase5b (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/test-order-offer-lifecycle-phase5b.php'));
$run('test-checkout-idempotency-phase5b (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/test-checkout-idempotency-phase5b.php'));
$run('test-invoice-offer-phase5b (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/test-invoice-offer-phase5b.php'));
$run('verify-customer-order-details-phase5b (HTTP)', escapeshellarg($php) . ' ' . escapeshellarg($root . '/scripts/verify-customer-order-details-phase5b.php'));
$run('test-migration-1.52-disposable', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/test-migration-1.52-disposable.php'));
$run('test-cart-price-validation (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/test-cart-price-validation.php'));
$run('test-checkout-payment (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/security/test-checkout-payment.php'));
$run('test-commerce-security (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/security/test-commerce-security.php'));
$run('test-authentication (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/security/test-authentication.php'));
$run('test-zone-min-order (disposable)', escapeshellarg($php) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($root . '/scripts/test-zone-min-order.php'));

if (!$skipPricing) {
    $run('pricing regression suite', 'bash ' . escapeshellarg($root . '/scripts/run-pricing-regression-suite.sh'));
}

echo "\n=== Summary: pass={$pass} fail={$fail} skip={$skip} ===\n";
exit($fail > 0 ? 1 : 0);