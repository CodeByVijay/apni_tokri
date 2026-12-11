<?php

declare(strict_types=1);

/**
 * Phase 6 final release closure (cleanup, HTTP security, browser verification).
 *
 * CLI: php8.3 scripts/run-phase6-release-closure.php
 */
if (PHP_SAPI !== 'cli') {
    exit(2);
}

$root = dirname(__DIR__);
require_once $root . '/includes/bootstrap.php';

$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');

echo "=== Fixture cleanup ===\n";
$cleanScripts = [
    'scripts/fixtures/ensure-phase6-combo-fixture.php --cleanup',
    'scripts/fixtures/seed-phase6-short-offer.php --cleanup',
    'scripts/fixtures/seed-phase6-closure-pdp.php --cleanup',
    'scripts/verify-storefront-offers-phase2-acceptance.php --cleanup',
    'scripts/verify-cart-offer-countdown-phase3-http.php --cleanup',
    'scripts/verify-product-card-badges-phase4-http.php --cleanup',
    'scripts/verify-pdp-offer-countdown-phase2-http.php --cleanup',
];
foreach ($cleanScripts as $rel) {
    $parts = explode(' ', $rel, 2);
    $script = $root . '/' . $parts[0];
    $args = $parts[1] ?? '';
    passthru(PHP_BINARY . ' ' . escapeshellarg($script) . ($args !== '' ? ' ' . $args : ''), $code);
}

if (Install::isSchemaReady()) {
    $pdo = Database::pdo();
    $ok((int) $pdo->query("SELECT COUNT(*) FROM offers WHERE name LIKE 'PHASE6%'")->fetchColumn() === 0, 'DB: no PHASE6 offers');
    $ok((int) $pdo->query("SELECT COUNT(*) FROM products WHERE sku LIKE 'PHASE6_RTC_%'")->fetchColumn() === 0, 'DB: no RTC combo fixture');
}

echo "\n=== refresh.php security & cache ===\n";
$jar = tempnam(sys_get_temp_dir(), 'p6cl');
$fetch = static function (string $method, string $url, ?string $body = null) use ($jar): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
    }
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
 	if (!is_string($raw)) {
        return ['code' => 0, 'headers' => '', 'body' => ''];
    }
    $parts = preg_split("/\r\n\r\n/", $raw, 2);

    return ['code' => $code, 'headers' => $parts[0] ?? '', 'body' => $parts[1] ?? ''];
};

$get405 = $fetch('GET', $base . '/ajax/cart/refresh.php');
$ok($get405['code'] === 405, 'refresh.php rejects GET');

$home = $fetch('GET', $base . '/cart');
preg_match('/meta name="csrf-token" content="([^"]+)"/', $home['body'], $cm);
$csrf = $cm[1] ?? '';
$postOk = $fetch('POST', $base . '/ajax/cart/refresh.php', http_build_query(['_csrf_token' => $csrf]));
$ok(str_contains(strtolower($postOk['headers']), 'cache-control: no-store'), 'refresh.php Cache-Control no-store (Ajax envelope)');
$ok(str_contains(strtolower($postOk['headers']), 'pragma: no-cache'), 'refresh.php Pragma no-cache');
$json = json_decode($postOk['body'], true);
$ok(is_array($json) && !empty($json['success']), 'refresh.php POST with CSRF succeeds');
$bad = $fetch('POST', $base . '/ajax/cart/refresh.php', http_build_query(['_csrf_token' => 'invalid']));
$ok($bad['code'] === 403 || $bad['code'] === 400 || empty(json_decode($bad['body'], true)['success'] ?? false), 'refresh.php rejects invalid CSRF');
@unlink($jar);

echo "\n=== Cart concurrency guards (static) ===\n";
$cartJsPath = $root . '/assets/js/cart.js';
$cartJsSrc = is_readable($cartJsPath) ? (string) file_get_contents($cartJsPath) : '';
$ok(str_contains($cartJsSrc, 'seq !== offerExpiryRefreshSeq'), 'cart.js ignores stale offer-expiry refresh responses');
$ok(str_contains($cartJsSrc, 'seq !== cartMutationSeq'), 'cart.js ignores stale cart mutation responses');
$ok(str_contains($cartJsSrc, 'seq !== quoteSeq'), 'checkout quote ignores stale quote responses');

echo "\n=== Asset cache-busting ===\n";
foreach (['assets/js/cart.js', 'assets/js/offer-countdown.js', 'assets/js/catalogue.js', 'assets/css/apni-tokri.css'] as $rel) {
    $url = asset_url($rel);
    $ok(str_contains($url, '?v='), "{$rel} asset_url includes ?v= filemtime");
    $fetchUrl = preg_match('#^https?://#i', $url) ? $url : $base . '/' . ltrim($url, '/');
    $head = $fetch('GET', $fetchUrl);
    $ok($head['code'] === 200, "{$rel} reachable with cache-bust query");
}
$mtime = (int) (@filemtime($root . '/assets/js/cart.js') ?: 0);
$ok(str_contains(asset_url('assets/js/cart.js'), '?v=' . $mtime), 'cart.js ?v= matches current filemtime');

echo "\n=== Browser closure (checkout pay, network, PDP) ===\n";
$fixtureOut = getenv('AT_CLOSING_FIXTURE_OUT') ?: '/tmp/at-closing-fixtures.json';
passthru(PHP_BINARY . ' ' . escapeshellarg($root . '/scripts/seed-delivery-closing-fixtures.php'), $seedCode);
$ok($seedCode === 0 && is_readable($fixtureOut), 'closing checkout customer seeded');

$prevGw = AppSettings::get('payment.active_gateway', 'simulate');
AppSettings::set('payment.active_gateway', 'simulate');
putenv('AT_CLOSING_FIXTURE=' . $fixtureOut);
putenv('AT_SIMULATE_CHECKOUT=1');
$mjs = $root . '/scripts/verify-phase6-release-closure.mjs';
$node = trim((string) shell_exec('command -v node'));
if ($node === '' || !is_readable($mjs)) {
    $ok(false, 'node or closure mjs missing');
} elseif (!is_dir($root . '/storage/acceptance-tools/node_modules/playwright')) {
    $ok(false, 'Playwright not present — run npm install in storage/acceptance-tools for browser closure');
} else {
    passthru(escapeshellarg($node) . ' ' . escapeshellarg($mjs), $browserCode);
    $ok($browserCode === 0, 'browser release closure script exit 0');
}
AppSettings::set('payment.active_gateway', $prevGw);
$ok(AppSettings::get('payment.active_gateway') === $prevGw, 'payment.active_gateway restored after simulate test');

passthru(PHP_BINARY . ' ' . escapeshellarg($root . '/scripts/restore-delivery-closing-fixtures.php') . ' ' . escapeshellarg($fixtureOut));
passthru(PHP_BINARY . ' ' . escapeshellarg($root . '/scripts/fixtures/seed-phase6-short-offer.php') . ' --cleanup');
passthru(PHP_BINARY . ' ' . escapeshellarg($root . '/scripts/fixtures/seed-phase6-closure-pdp.php') . ' --cleanup');
@unlink($fixtureOut);

echo "\nCLOSURE_SUMMARY fail={$fail}\n";
exit($fail > 0 ? 1 : 0);