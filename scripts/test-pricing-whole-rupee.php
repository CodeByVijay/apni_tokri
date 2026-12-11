<?php

declare(strict_types=1);

/**
 * Whole-rupee psychological rounding (end59) and regular price ceil.
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-whole-rupee.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();
Install::ensureConnection();
PricingMarginAdmin::saveRegularPriceMarkup(['regular_price_markup_pct' => '25']);

$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$table = [
    [17.90, 19.0],
    [23.90, 25.0],
    [28.90, 29.0],
    [37.90, 39.0],
    [48.20, 49.0],
    [55.90, 59.0],
    [85.90, 89.0],
    [96.50, 99.0],
    [25.0, 25.0],
    [29.0, 29.0],
];

foreach ($table as [$in, $exp]) {
    $got = PricingCalculator::roundUp($in, 'end59');
    $ok(abs($got - $exp) < 0.001, sprintf('end59: ₹%.2f → ₹%.0f', $in, $exp));
}

$ok(PricingCalculator::roundUpWholeRupee59(24.4444) === 25.0, 'margin floor price 24.444 → 25');
$ok(PricingMarginAdmin::regularPriceFromSale(25.0) === 32.0, 'regular 25 @ 25% → 32');
$ok(PricingMarginAdmin::regularPriceFromSale(29.0) === 37.0, 'regular 29 @ 25% → 37');
$ok(PricingMarginAdmin::regularPriceFromSale(39.0) === 49.0, 'regular 39 @ 25% → 49');
$ok(PricingMarginAdmin::regularPriceFromSale(59.0) === 74.0, 'regular 59 @ 25% → 74');
$ok(PricingMarginAdmin::regularPriceFromSale(17.90) === 23.0, 'legacy fractional sale ceil regular');

$ok(PricingCalculator::isWholeRupee(25.0), 'isWholeRupee 25');
$ok(!PricingCalculator::isWholeRupee(17.90), 'isWholeRupee rejects paise');
$ok(PricingCalculator::roundingMode() === 'end59' || PricingCalculator::saveRoundingMode('end59')['ok'], 'end59 default available');

echo PHP_EOL . ($fail === 0 ? 'ALL WHOLE-RUPEE CHECKS PASSED' : "$fail FAILED") . PHP_EOL;
exit($fail === 0 ? 0 : 1);