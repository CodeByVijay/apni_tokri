<?php

declare(strict_types=1);

/**
 * Phase 5B — customer order-details HTTP + render checks (offer attribution display).
 *
 * CLI: APNI_TOKRI_VERIFY_BASE_URL=http://127.0.0.1:8893 php8.3 scripts/verify-customer-order-details-phase5b.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "FAIL: schema not ready\n");
    exit(1);
}
if (!OrderDiscountAttribution::columnsReady()) {
    fwrite(STDERR, "FAIL: order offer snapshot columns missing (run migration 1.52)\n");
    exit(1);
}
TestScriptSafety::assertSafeToMutateSettings();
if (AppEnvironment::isProduction()) {
    fwrite(STDERR, "FAIL: refuse on production\n");
    exit(1);
}

$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . "  {$m}\n";
    if (!$c) {
        $fail++;
    }
};

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$marker = 'P5BHTTP' . bin2hex(random_bytes(2));
$pdo = Database::pdo();
$mobile = '9700888' . random_int(100, 999);

$pdo->prepare('DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE order_number LIKE ?)')->execute([$marker . '%']);
$pdo->prepare('DELETE FROM orders WHERE order_number LIKE ?')->execute([$marker . '%']);
$pdo->prepare('DELETE FROM customer_addresses WHERE customer_id IN (SELECT id FROM customers WHERE mobile=?)')->execute([$mobile]);
$pdo->prepare('DELETE FROM customers WHERE mobile=?')->execute([$mobile]);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobile, 'P5B HTTP']);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, area, city, state, pincode, is_default, receiver_name, receiver_phone)
     VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
)->execute([$custId, 'Home', 'L1', 'VN', 'Indore', 'MP', '452010', 'P5B', $mobile]);

$mkOrder = static function (string $suffix, array $cols) use ($pdo, $marker, $custId): string {
    $no = $marker . '-' . $suffix;
    $defaults = [
        'order_number' => $no,
        'customer_id' => $custId,
        'customer_address_id' => (int) $pdo->query('SELECT id FROM customer_addresses WHERE customer_id=' . $custId . ' LIMIT 1')->fetchColumn(),
        'status' => 'confirmed',
        'subtotal' => 200.0,
        'discount_total' => 0.0,
        'delivery_fee' => 0.0,
        'grand_total' => 200.0,
        'payment_status' => 'paid',
        'placed_at' => date('Y-m-d H:i:s'),
    ];
    $row = array_merge($defaults, $cols);
    $sql = 'INSERT INTO orders (order_number, customer_id, customer_address_id, status, subtotal, discount_total,
            delivery_fee, grand_total, payment_status, coupon_code, offer_id, offer_name, offer_discount, coupon_discount, placed_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)';
    $pdo->prepare($sql)->execute([
        $row['order_number'],
        $row['customer_id'],
        $row['customer_address_id'],
        $row['status'],
        $row['subtotal'],
        $row['discount_total'],
        $row['delivery_fee'],
        $row['grand_total'],
        $row['payment_status'],
        $row['coupon_code'] ?? null,
        $row['offer_id'] ?? null,
        $row['offer_name'] ?? null,
        $row['offer_discount'] ?? 0,
        $row['coupon_discount'] ?? 0,
        $row['placed_at'],
    ]);
    $oid = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
         VALUES (?, 0, ?, ?, ?, ?, ?)'
    )->execute([$oid, 'Fixture item', '1 kg', 1, 200.0, 200.0]);

    return $no;
};

$scenarios = [
    'none' => [],
    'offer' => [
        'discount_total' => 20.0,
        'grand_total' => 180.0,
        'offer_id' => 1,
        'offer_name' => 'Auto offer',
        'offer_discount' => 20.0,
    ],
    'coupon' => [
        'discount_total' => 15.0,
        'grand_total' => 185.0,
        'coupon_code' => 'SAVE15',
        'coupon_discount' => 15.0,
    ],
    'both' => [
        'discount_total' => 30.0,
        'grand_total' => 170.0,
        'offer_id' => 2,
        'offer_name' => 'Stack offer',
        'offer_discount' => 20.0,
        'coupon_code' => 'SAVE10',
        'coupon_discount' => 10.0,
    ],
    'legacy' => [
        'discount_total' => 12.0,
        'grand_total' => 188.0,
        'coupon_code' => 'LEGOLD',
    ],
];

$orderNumbers = [];
foreach ($scenarios as $suffix => $cols) {
    $orderNumbers[$suffix] = $mkOrder($suffix, $cols);
}

if (!function_exists('curl_init')) {
    $ok(false, 'curl extension required');
    exit(1);
}

if (PHP_SAPI === 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    $sessionConfig = require APNI_TOKRI_ROOT . '/includes/config.php';
    AppSession::start(is_array($sessionConfig) ? ($sessionConfig['session'] ?? []) : []);
}

CustomerAuth::loginById($custId);
$sessionName = session_name();
$sessionId = session_id();
session_write_close();

$cookie = tempnam(sys_get_temp_dir(), 'atp5b');
$host = (string) parse_url($base, PHP_URL_HOST);
$port = (int) (parse_url($base, PHP_URL_PORT) ?: 80);
$secure = str_starts_with($base, 'https') ? 'TRUE' : 'FALSE';
file_put_contents(
    $cookie,
    "# Netscape HTTP Cookie File\n{$host}\tFALSE\t/\t{$secure}\t0\t{$sessionName}\t{$sessionId}\n"
);
$ok($sessionId !== '', 'customer session for HTTP');

$atCurl = static function (string $jar, string $url, array $opts = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 30,
    ] + $opts);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $body];
};

$parseBad = static function (string $html): bool {
    return str_contains($html, 'Parse error')
        || str_contains($html, 'Fatal error')
        || str_contains($html, 'Warning:')
        || str_contains($html, 'Undefined variable');
};

foreach ($orderNumbers as $label => $orderNo) {
    $res = $atCurl($cookie, $base . '/order-details?id=' . rawurlencode($orderNo));
    $ok($res['code'] === 200, "order-details HTTP 200 ({$label})");
    $ok(str_contains($res['body'], 'Price summary'), "price summary block ({$label})");
    $ok(!$parseBad($res['body']), "no PHP errors in HTML ({$label})");
    if ($label === 'offer' || $label === 'both') {
        $ok(str_contains($res['body'], 'Auto offer') || str_contains($res['body'], 'Stack offer'), "offer attribution visible ({$label})");
    }
    if ($label === 'coupon' || $label === 'both' || $label === 'legacy') {
        $ok(str_contains($res['body'], '−') || str_contains($res['body'], 'Discount'), "discount row present ({$label})");
    }
    if ($label === 'none') {
        $ok(!preg_match('/Price summary.*?is-saving/s', $res['body']), "no discount row when none ({$label})");
    }
}

$legacyNo = (string) ($pdo->query(
    "SELECT o.order_number FROM orders o
     WHERE o.discount_total > 0 AND IFNULL(o.offer_discount,0)=0 AND IFNULL(o.coupon_discount,0)=0
     AND o.customer_id = $custId LIMIT 1"
)->fetchColumn() ?: $orderNumbers['legacy']);
$legacyHit = $atCurl($cookie, $base . '/order-details?id=' . rawurlencode($legacyNo));
$ok($legacyHit['code'] === 200, 'legacy order HTTP 200');
$ok(str_contains($legacyHit['body'], 'Price summary') && !$parseBad($legacyHit['body']), 'legacy order renders price summary');

$pdo->prepare('DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE order_number LIKE ?)')->execute([$marker . '%']);
$pdo->prepare('DELETE FROM orders WHERE order_number LIKE ?')->execute([$marker . '%']);
$pdo->prepare('DELETE FROM customer_addresses WHERE customer_id=?')->execute([$custId]);
$pdo->prepare('DELETE FROM customers WHERE id=?')->execute([$custId]);
@unlink($cookie);

echo ($fail === 0 ? "ALL OK\n" : "FAILURES: {$fail}\n");
exit($fail > 0 ? 1 : 0);