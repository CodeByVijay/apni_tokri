<?php

declare(strict_types=1);

/**
 * Phase 3 cart applied-offer countdown HTTP verification.
 *
 * CLI: php8.3 scripts/verify-cart-offer-countdown-phase3-http.php [--cleanup]
 */
if (PHP_SAPI !== 'cli') {
    exit(2);
}

$config = require dirname(__DIR__) . '/includes/config.local.php';
if (!is_array($config)) {
    fwrite(STDERR, "config.local.php missing\n");
    exit(2);
}
$db = $config['database'] ?? [];
$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
    $db['host'] ?? '127.0.0.1',
    (int) ($db['port'] ?? 3306),
    $db['name'] ?? '',
    $db['charset'] ?? 'utf8mb4'
);
$pdo = new PDO($dsn, (string) ($db['user'] ?? ''), (string) ($db['password'] ?? ''), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$pdo->exec("SET time_zone = '+05:30'");

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$cleanup = in_array('--cleanup', $argv ?? [], true);
$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$marker = 'CART3_HTTP_' . bin2hex(random_bytes(2));
$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

if ($cleanup) {
    $pdo->exec("DELETE FROM offers WHERE name LIKE 'CART3_HTTP_%'");
    echo "Cleaned CART3_HTTP_* offers\n";
    exit(0);
}

$row = $pdo->query(
    'SELECT p.slug, p.id AS product_id, p.category_id, v.id AS variant_id, v.price, COALESCE(v.stock_qty, 0) AS stock_qty
     FROM products p INNER JOIN product_variants v ON v.product_id = p.id AND v.is_active = 1
     WHERE p.status = \'published\'
     ORDER BY COALESCE(v.stock_qty, 0) DESC, v.id ASC LIMIT 1'
)->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    fwrite(STDERR, "fixture missing\n");
    exit(1);
}
$slug = (string) $row['slug'];
$vid = (int) $row['variant_id'];
$price = (float) $row['price'];
if ((int) $row['stock_qty'] < 10) {
    $pdo->prepare('UPDATE product_variants SET stock_qty = 50 WHERE id = ?')->execute([$vid]);
}
$qty = max(2, (int) ceil(600 / max(0.01, $price)));
$future = (new DateTimeImmutable('+4 days', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i:s');

$pdo->prepare(
    'INSERT INTO offers (name, scope, target_id, discount_type, discount_value, min_cart_value, ends_at, priority, stack_with_coupons, is_active)
     VALUES (?, \'store\', NULL, \'percent\', 10, 500, ?, 40, 1, 1)'
)->execute([$marker . '_store', $future]);

$cookieJar = tempnam(sys_get_temp_dir(), 'cart3ck');
$fetch = static function (string $method, string $url, ?string $body = null) use ($cookieJar): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_HTTPHEADER => ['User-Agent: Cart3HTTP/1.0'],
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
    }
    $out = curl_exec($ch);

    return is_string($out) ? $out : '';
};

$csrfPage = $fetch('GET', $base . '/cart');
if (!preg_match('/meta name="csrf-token" content="([^"]+)"/', $csrfPage, $cm)) {
    $ok(false, 'csrf meta on cart');
    @unlink($cookieJar);
    exit(1);
}
$csrf = $cm[1];
$postAdd = http_build_query([
    '_csrf_token' => $csrf,
    'product_slug' => $slug,
    'variant_id' => (string) $vid,
    'qty' => (string) $qty,
]);
$addRes = $fetch('POST', $base . '/ajax/cart/add.php', $postAdd);
$ok(str_contains($addRes, '"success":true'), 'ajax add to cart for fixture');

$cartHtml = $fetch('GET', $base . '/cart');
$ok(str_contains($cartHtml, 'data-cart-auto-applied-countdown-wrap'), 'cart: countdown in applied block');
$ok(str_contains($cartHtml, 'data-at-offer-countdown'), 'cart: shared countdown markup');
$autoPos = strpos($cartHtml, 'data-cart-auto-applied-countdown-wrap');
$sumPos = strpos($cartHtml, 'data-cart-summary-offer-countdown-wrap');
$ok($autoPos !== false && $sumPos !== false, 'cart: both countdown hooks present in DOM');
if ($autoPos !== false && $sumPos !== false) {
    $summarySnippet = substr($cartHtml, $sumPos, 400);
    $ok(
        str_contains($summarySnippet, 'hidden') || !preg_match('/data-countdown-end="[1-9]/', $summarySnippet),
        'cart: summary countdown suppressed while auto block active'
    );
    $countdownRoots = preg_match_all(
        '/\sdata-at-offer-countdown\s+data-countdown-end="[1-9]/',
        $cartHtml
    );
    $ok($countdownRoots === 1, 'cart: single active countdown instance (fallback shell may use end=0)');
}

if (preg_match('/data-at-offer-countdown-secs[^>]*>(\d{2})</', $cartHtml, $m1)) {
    sleep(2);
    $cart2 = $fetch('GET', $base . '/cart');
    if (preg_match('/data-at-offer-countdown-secs[^>]*>(\d{2})</', $cart2, $m2)) {
        $ok($m1[1] !== $m2[1] || $m1[1] === '00', 'cart: countdown ticks');
    }
}

if (preg_match('/data-line-key="([^"]+)"/', $cartHtml, $lk)) {
    $lineKey = $lk[1];
    $postLow = http_build_query([
        '_csrf_token' => $csrf,
        'line_key' => $lineKey,
        'qty' => '1',
    ]);
    $updLow = json_decode($fetch('POST', $base . '/ajax/cart/update.php', $postLow), true);
    $lowHtml = is_array($updLow) ? (string) (($updLow['data']['auto_offer_html'] ?? '')) : '';
    $ok(
        is_array($updLow) && !empty($updLow['success'])
        && (str_contains($lowHtml, 'data-cart-auto-unlock') || !preg_match('/data-countdown-end="[1-9]/', $lowHtml)),
        'ajax: applied countdown absent when offer below minimum'
    );
    $postHigh = http_build_query([
        '_csrf_token' => $csrf,
        'line_key' => $lineKey,
        'qty' => (string) $qty,
    ]);
    $updHigh = json_decode($fetch('POST', $base . '/ajax/cart/update.php', $postHigh), true);
    $highHtml = is_array($updHigh) ? (string) (($updHigh['data']['auto_offer_html'] ?? '')) : '';
    $ok(
        is_array($updHigh) && !empty($updHigh['success'])
        && str_contains($highHtml, 'data-cart-auto-applied-countdown-wrap')
        && preg_match('/\sdata-at-offer-countdown\s+data-countdown-end="[1-9]/', $highHtml) === 1,
        'ajax: applied countdown restored after quantity meets minimum'
    );
    $updDup = json_decode($fetch('POST', $base . '/ajax/cart/update.php', $postHigh), true);
    $dupHtml = is_array($updDup) ? (string) (($updDup['data']['auto_offer_html'] ?? '')) : '';
    $ok(
        preg_match_all('/\sdata-at-offer-countdown\s+data-countdown-end="/', $dupHtml) === 1,
        'ajax: single countdown root in auto_offer_html refresh'
    );
} else {
    $ok(false, 'ajax: line_key present for mutation tests');
}

$checkoutHtml = $fetch('GET', $base . '/checkout');
if (str_contains($checkoutHtml, 'data-checkout-summary')) {
    $ok(str_contains($checkoutHtml, 'data-cart-offer-countdown-wrap'), 'checkout: summary countdown wrap retained');
    $ok(!str_contains($checkoutHtml, 'data-cart-auto-applied-countdown-wrap'), 'checkout: no cart-primary countdown wrap');
}

$pdpHtml = $fetch('GET', $base . '/product/' . rawurlencode($slug));
$ok(!str_contains($pdpHtml, 'CART3_HTTP_') || str_contains($pdpHtml, 'at-pdp-auto-offer'), 'pdp unaffected');

$home = $fetch('GET', $base . '/');
$ok(preg_match('/at-home-trust-strip[\s\S]*at-home-offers[\s\S]*id="home-cats"/', $home) === 1, 'homepage placement unchanged');

$pdo->exec("DELETE FROM offers WHERE name LIKE 'CART3_HTTP_%'");
@unlink($cookieJar);

echo $fail === 0 ? "\nAll Cart Phase 3 HTTP checks passed.\n" : "\n{$fail} failed.\n";
exit($fail > 0 ? 1 : 0);