<?php

declare(strict_types=1);

/**
 * Phase 2 PDP countdown HTTP verification (uses config DB; does not require Install::isSchemaReady).
 *
 * CLI: php8.3 scripts/verify-pdp-offer-countdown-phase2-http.php [--cleanup]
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
$marker = 'PDP2_HTTP_' . bin2hex(random_bytes(2));
$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$slug = 'fresh-red-tomatoes';
$vid = (int) ($pdo->query(
    "SELECT v.id FROM product_variants v INNER JOIN products p ON p.id = v.product_id WHERE p.slug = " . $pdo->quote($slug) . " ORDER BY v.id LIMIT 1"
)->fetchColumn() ?: 0);

if ($cleanup) {
    $pdo->exec("DELETE FROM offer_customer_assignments WHERE offer_id IN (SELECT id FROM offers WHERE name LIKE 'PDP2_HTTP_%')");
    $pdo->exec("DELETE FROM offers WHERE name LIKE 'PDP2_HTTP_%'");
    echo "Cleaned PDP2_HTTP_* offers\n";
    exit(0);
}

if ($vid <= 0) {
    fwrite(STDERR, "No variant for {$slug}\n");
    exit(1);
}

$tz = new DateTimeZone('Asia/Kolkata');
$future = (new DateTimeImmutable('+5 days', $tz))->format('Y-m-d H:i:s');
$past = (new DateTimeImmutable('-2 days', $tz))->format('Y-m-d H:i:s');

$pdo->prepare(
    'INSERT INTO offers (name, scope, target_id, discount_type, discount_value, max_discount, min_cart_value,
     starts_at, ends_at, priority, stack_with_coupons, is_active)
     VALUES (?, ?, ?, ?, ?, NULL, NULL, NULL, ?, 20, 0, 1)'
)->execute([$marker . '_timed', 'variant', $vid, 'percent', 15.0, $future]);

OfferStorefront::resetProductCardIndex();

function httpGet(string $url): string
{
    $ctx = stream_context_create(['http' => ['timeout' => 25, 'header' => "User-Agent: PDP2HTTP/1.0\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);

    return is_string($body) ? $body : '';
}

$url = $base . '/product/' . rawurlencode($slug) . '?variant_id=' . $vid;
$html = httpGet($url);

$ok(str_contains($html, 'at-pdp-auto-offer'), 'PDP offer block renders');
$ok(str_contains($html, 'data-pdp-offer-countdown-wrap'), 'PDP countdown wrap');
$ok(str_contains($html, 'data-at-offer-countdown'), 'shared countdown markup');
$ok(str_contains($html, 'data-pdp-offer-map'), 'variant offer map');
$ok(!preg_match('/data-pdp-offer-countdown-wrap[^>]*>[\s\S]{0,1200}Valid till/i', $html), 'no Valid till duplicate near countdown');
$ok(str_contains($html, 'Automatically applied'), 'conditional foot copy preserved');
$ok(str_contains($html, 'at-product-form') || str_contains($html, 'data-at-product-form'), 'add to cart form present');

if (preg_match('/data-at-offer-countdown-secs[^>]*>(\d{2})</', $html, $m1)) {
    sleep(2);
    $html2 = httpGet($url);
    if (preg_match('/data-at-offer-countdown-secs[^>]*>(\d{2})</', $html2, $m2)) {
        $ok($m1[1] !== $m2[1] || $m1[1] === '00' || $m2[1] === '59', 'countdown seconds change across 2s poll (tick)');
    } else {
        $ok(false, 'countdown seconds element on second fetch');
    }
} else {
    $ok(false, 'countdown seconds element on first fetch');
}

$home = httpGet($base . '/');
$ok(
    preg_match('/at-home-trust-strip[\s\S]*at-home-offers[\s\S]*id="home-cats"/', $home) === 1,
    'homepage deals placement unchanged (phase 1)'
);

$js = httpGet($base . '/assets/js/offer-countdown.js');
$ok(substr_count($js, 'setInterval(tick, 1000)') === 1, 'single offer countdown interval in JS');

$pdo->prepare('UPDATE offers SET ends_at = ? WHERE name = ?')->execute([$past, $marker . '_timed']);
OfferStorefront::resetProductCardIndex();
$htmlExp = httpGet($url);
$ok(!str_contains($htmlExp, $marker . '_timed'), 'expired: timed offer name not on PDP');
$mapJson = '';
if (preg_match('/data-pdp-offer-map="([^"]+)"/', $htmlExp, $mj)) {
    $mapJson = html_entity_decode($mj[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}
$ok(!str_contains($mapJson, $marker . '_timed'), 'expired: timed offer absent from variant map JSON');

$pdo->exec("DELETE FROM offers WHERE name = " . $pdo->quote($marker . '_timed'));

echo $fail === 0 ? "\nAll PDP Phase 2 HTTP checks passed.\n" : "\n{$fail} failed.\n";
exit($fail > 0 ? 1 : 0);