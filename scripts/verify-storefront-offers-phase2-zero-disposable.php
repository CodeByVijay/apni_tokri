<?php

declare(strict_types=1);

/**
 * Isolated zero-offer storefront baseline (disposable DB only).
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . "  {$m}\n";
    if (!$c) {
        $fail++;
    }
};

OfferStorefront::resetProductCardIndex();
$cards = OfferStorefront::activeCards(null);
$ok($cards === [], 'engine: no active guest offer cards on fresh disposable');
$visible = OfferStorefront::visibleRows(null);
$ok($visible === [], 'engine: visibleRows empty');

echo ($fail === 0 ? "ALL OK\n" : "FAILURES: {$fail}\n");
exit($fail === 0 ? 0 : 1);