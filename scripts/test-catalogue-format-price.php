<?php

declare(strict_types=1);

/**
 * catalogue_format_price display rules (customer-facing labels only).
 * php8.3 scripts/run-in-disposable-db.php scripts/test-catalogue-format-price.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$ok(catalogue_format_price(23.90) === '₹23.90', 'paise amount shows two decimals');
$ok(catalogue_format_price(17.90) === '₹17.90', '17.90 not rounded to whole rupee');
$ok(catalogue_format_price(24.0) === '₹24', 'whole rupee without decimals');
$ok(catalogue_format_price(100.0) === '₹100', 'hundred rupees compact');
$ok(catalogue_format_price(1234.56) === '₹1,234.56', 'thousands separator with paise');

echo PHP_EOL . ($fail === 0 ? 'ALL CHECKS PASSED' : $fail . ' CHECK(S) FAILED') . PHP_EOL;
exit($fail === 0 ? 0 : 1);