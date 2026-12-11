<?php

declare(strict_types=1);

/**
 * Phase 5 HTTP checks: cart refresh endpoint, summary fallback shell, regressions.
 *
 * CLI: php8.3 scripts/verify-offer-expiry-phase5-http.php
 */
if (PHP_SAPI !== 'cli') {
    exit(2);
}

$config = require dirname(__DIR__) . '/includes/config.local.php';
$db = $config['database'] ?? [];
$pdo = new PDO(
    sprintf('mysql:host=%s;dbname=%s', $db['host'] ?? '127.0.0.1', $db['name'] ?? ''),
    (string) ($db['user'] ?? ''),
    (string) ($db['password'] ?? ''),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$pdo->exec("SET time_zone = '+05:30'");

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$jar = tempnam(sys_get_temp_dir(), 'p5ck');
$fetch = static function (string $method, string $url, ?string $body = null) use ($jar): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
    }
    $out = curl_exec($ch);

    return is_string($out) ? $out : '';
};

$row = $pdo->query(
    "SELECT p.slug, v.id AS vid FROM products p JOIN product_variants v ON v.product_id=p.id
     WHERE p.status='published' AND v.is_active=1 AND COALESCE(v.stock_qty,0)>0 LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$csrfPage = $fetch('GET', $base . '/cart');
preg_match('/meta name="csrf-token" content="([^"]+)"/', $csrfPage, $cm);
$csrf = $cm[1] ?? '';
$postAdd = http_build_query([
    '_csrf_token' => $csrf,
    'product_slug' => (string) $row['slug'],
    'variant_id' => (string) $row['vid'],
    'qty' => '3',
]);
$fetch('POST', $base . '/ajax/cart/add.php', $postAdd);

$refreshRes = json_decode($fetch('POST', $base . '/ajax/cart/refresh.php', http_build_query(['_csrf_token' => $csrf])), true);
$ok(is_array($refreshRes) && !empty($refreshRes['success']), 'cart refresh.php succeeds');
$ok(isset($refreshRes['data']['auto_offer_html']), 'refresh payload includes auto_offer_html');
$ok(isset($refreshRes['data']['totals']), 'refresh payload includes totals');

$cartHtml = $fetch('GET', $base . '/cart');
$ok(str_contains($cartHtml, 'data-cart-summary-offer-countdown-wrap'), 'cart: summary countdown hook');
if (preg_match('/data-cart-summary-offer-countdown-wrap[\s\S]{0,600}/', $cartHtml, $sm)) {
    $ok(str_contains($sm[0], 'data-at-offer-countdown'), 'cart: summary fallback countdown shell present');
}

$js = $fetch('GET', $base . '/assets/js/offer-countdown.js');
$ok(substr_count($js, 'setInterval(tick') === 1, 'single global countdown interval');
$ok(str_contains($js, 'at:offer-countdown-expired'), 'expiry custom event emitted');

$cartJs = $fetch('GET', $base . '/assets/js/cart.js');
$ok(str_contains($cartJs, 'refresh.php'), 'cart.js uses refresh endpoint on expiry');
$ok(str_contains($cartJs, 'AT_pendingOfferExpiryCheckout'), 'checkout pay gated during expiry quote');

@unlink($jar);

echo $fail === 0 ? "\nAll Phase 5 HTTP checks passed.\n" : "\n{$fail} failed.\n";
echo "SKIP: live browser wait-for-zero countdown (requires manual or Playwright timed fixture).\n";
exit($fail > 0 ? 1 : 0);