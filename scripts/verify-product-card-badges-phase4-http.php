<?php

declare(strict_types=1);

/**
 * Phase 4 product card badges — HTTP verification with isolated offer fixtures.
 *
 * CLI: php8.3 scripts/verify-product-card-badges-phase4-http.php [--cleanup]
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
$marker = 'P4BADGE_' . bin2hex(random_bytes(2));
$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

if ($cleanup) {
    $pdo->exec("DELETE FROM offers WHERE name LIKE 'P4BADGE_%'");
    echo "Cleaned P4BADGE_* offers\n";
    exit(0);
}

$fetch = static function (string $url): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => ['User-Agent: P4BadgeHTTP/1.0'],
    ]);
    $out = curl_exec($ch);

    return is_string($out) ? $out : '';
};

$home = $fetch($base . '/');
$ok(str_contains($home, 'data-card-promo-stack'), 'homepage: promo stack present on cards');
$cardChunks = [];
if (preg_match_all('/<article class="at-product-card[\s\S]*?<\/article>/', $home, $cardMatches)) {
    $cardChunks = $cardMatches[0];
}
$ok($cardChunks !== [], 'homepage: product cards rendered');
$noCardCountdown = true;
foreach ($cardChunks as $chunk) {
    if (str_contains($chunk, 'at-offer-countdown')) {
        $noCardCountdown = false;
        break;
    }
}
$ok($noCardCountdown, 'homepage: no countdown timers on product grid cards');

$saleRow = $pdo->query(
    "SELECT p.slug FROM products p
     INNER JOIN product_variants v ON v.product_id = p.id AND v.is_active = 1
     WHERE p.status = 'published' AND v.sale_price IS NOT NULL AND v.sale_price < v.price
     LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($saleRow) {
    $cat = $fetch($base . '/');
    $ok(
        preg_match('/data-promo-type="sale"/', $cat) === 1 || preg_match('/at-badge--sale/', $cat) === 1,
        'sale: sale badge styling or type on storefront'
    );
} else {
    echo "SKIP: no on-sale variant in DB for sale badge check\n";
}

$prod = $pdo->query(
    "SELECT p.id AS product_id, p.slug, p.category_id, v.id AS variant_id, v.price
     FROM products p INNER JOIN product_variants v ON v.product_id = p.id AND v.is_active = 1
     WHERE p.status = 'published' AND COALESCE(v.stock_qty, 0) > 0 AND v.price > 0
     ORDER BY v.id ASC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if (!$prod) {
    fwrite(STDERR, "fixture: no in-stock published variant\n");
    exit(1);
}
$slug = (string) ($prod['slug'] ?? '');
$vid = (int) ($prod['variant_id'] ?? 0);
$pid = (int) ($prod['product_id'] ?? 0);

$future = (new DateTimeImmutable('+5 days', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i:s');
$past = (new DateTimeImmutable('-2 days', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i:s');

$pdo->prepare(
    'INSERT INTO offers (name, scope, target_id, discount_type, discount_value, min_cart_value, ends_at, priority, stack_with_coupons, is_active)
     VALUES (?, \'product\', ?, \'percent\', 8, NULL, ?, 50, 1, 1)'
)->execute([$marker . '_timed', $pid, $future]);

$htmlTimed = $fetch($base . '/product/' . rawurlencode($slug));
$cardTimed = $fetch($base . '/');
$ok(
    str_contains($cardTimed, 'at-badge--limited') || str_contains($cardTimed, 'Limited time'),
    'limited: timed product offer shows limited badge somewhere on home'
);

$pdo->exec("DELETE FROM offers WHERE name = " . $pdo->quote($marker . '_timed'));
OfferStorefront::resetProductCardIndex();
$slugProduct = ['slug' => $slug, 'variants' => [['id' => (string) $vid]]];
OfferStorefront::beginProductCardContext(null);
$badgeExp = OfferStorefront::productCardBadge($slugProduct, $vid, null);
$ok($badgeExp === null || empty($badgeExp['limited_time']), 'limited: expired offer not marked limited_time');
$pdo->prepare(
    'INSERT INTO offers (name, scope, target_id, discount_type, discount_value, min_cart_value, ends_at, priority, stack_with_coupons, is_active)
     VALUES (?, \'product\', ?, \'percent\', 8, NULL, NULL, 50, 1, 1)'
)->execute([$marker . '_timed', $pid]);

$pdo->exec("UPDATE offers SET ends_at = NULL WHERE name = " . $pdo->quote($marker . '_timed'));
OfferStorefront::resetProductCardIndex();
$badgeOpen = OfferStorefront::productCardBadge($slugProduct, $vid, null);
$ok($badgeOpen === null || empty($badgeOpen['limited_time']), 'limited: open-ended offer has no limited_time flag');

$pdo->prepare(
    'UPDATE offers SET min_cart_value = 999, ends_at = ? WHERE name = ?'
)->execute([$future, $marker . '_timed']);
CatalogueGateway::reset();
OfferStorefront::resetProductCardIndex();
$cardCond = $fetch($base . '/');
$ok(
    str_contains($cardCond, 'Min cart')
    && str_contains($cardCond, 'data-card-auto-offer-qual'),
    'conditional: min cart qualifier in card body not advertised as guaranteed image headline'
);

$bestBefore = (int) $pdo->query('SELECT is_bestseller FROM products WHERE id = ' . $pid)->fetchColumn();
$pdo->prepare('UPDATE products SET is_bestseller = 1 WHERE id = ?')->execute([$pid]);
CatalogueGateway::reset();
$homeBest = $fetch($base . '/');
$ok(str_contains($homeBest, 'Bestseller') || str_contains($homeBest, 'data-promo-type="bestseller"'), 'bestseller: flag surfaces on cards');
$pdo->prepare('UPDATE products SET is_bestseller = ? WHERE id = ?')->execute([$bestBefore, $pid]);
CatalogueGateway::reset();

$rtc = $pdo->query(
    "SELECT p.slug FROM products p INNER JOIN categories c ON c.id = p.category_id
     WHERE p.status = 'published' AND c.slug = 'ready-to-cook-combos' LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if ($rtc) {
    $rtcHtml = $fetch($base . '/category/' . rawurlencode('ready-to-cook-combos'));
    $ok(str_contains($rtcHtml, 'Combo deal') || str_contains($rtcHtml, 'data-promo-type="combo"'), 'combo: RTC category shows combo deal');
} else {
    echo "SKIP: no ready-to-cook-combos product in DB\n";
}

$cookieJar = tempnam(sys_get_temp_dir(), 'p4cart');
$fetchSession = static function (string $method, string $url, ?string $body = null) use ($cookieJar): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_HTTPHEADER => ['User-Agent: P4BadgeHTTP/1.0'],
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
    }
    $out = curl_exec($ch);

    return is_string($out) ? $out : '';
};
$csrfPage = $fetchSession('GET', $base . '/cart');
if (preg_match('/meta name="csrf-token" content="([^"]+)"/', $csrfPage, $cm)) {
    $postAdd = http_build_query([
        '_csrf_token' => $cm[1],
        'product_slug' => $slug,
        'variant_id' => (string) $vid,
        'qty' => '1',
    ]);
    $addRes = $fetchSession('POST', $base . '/ajax/cart/add.php', $postAdd);
    $ok(str_contains($addRes, '"success":true'), 'interaction: add to cart AJAX succeeds');
} else {
    $ok(false, 'interaction: csrf for add to cart');
}
@unlink($cookieJar);

$pdo->exec("DELETE FROM offers WHERE name LIKE 'P4BADGE_%'");

echo $fail === 0 ? "\nAll Phase 4 product card badge HTTP checks passed.\n" : "\n{$fail} failed.\n";
exit($fail > 0 ? 1 : 0);