<?php

declare(strict_types=1);

/**
 * php8.3 scripts/test-guest-merge-concurrent-worker.php <customerId> <guestSid> <barrier>
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$customerId = (int) ($argv[1] ?? 0);
$guestSid = (string) ($argv[2] ?? '');
$barrier = (string) ($argv[3] ?? '');

$until = microtime(true) + 10.0;
while ($barrier !== '' && !is_file($barrier) && microtime(true) < $until) {
    usleep(3000);
}
usleep(25000);

$out = ['ok' => false];
try {
    ob_start();
    AppSession::start(App::config()['session'] ?? []);
    $_SESSION['guest_cart_sid'] = $guestSid;
    CartService::mergeGuestIntoCustomer($customerId);
    ob_end_clean();
    $out['ok'] = true;
} catch (Throwable $e) {
    $out['error'] = $e->getMessage();
}

echo json_encode($out) . PHP_EOL;
exit(!empty($out['ok']) ? 0 : 1);