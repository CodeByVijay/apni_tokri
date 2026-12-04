<?php

declare(strict_types=1);

/**
 * Stable guest cart + serviceable location for benefits / checkout-loader browser tests.
 *
 * php8.3 scripts/seed-cart-benefits-browser-fixtures.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/guest-location-http.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$out = getenv('AT_CART_BENEFITS_FIXTURE_OUT') ?: '/tmp/at-cart-benefits-browser-fixtures.json';
$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$pdo = Database::pdo();
$pin = '452010';
$probe = DeliveryService::evaluatePincode($pin);
$zoneId = (int) ($probe['zone']['id'] ?? 0);
if ($zoneId <= 0 || empty($probe['serviceable'])) {
    fwrite(STDERR, "Pincode {$pin} must be serviceable\n");
    exit(1);
}

$hasZoneMinCol = (bool) $pdo->query(
    "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'delivery_zones' AND COLUMN_NAME = 'minimum_order_amount' LIMIT 1"
)->fetchColumn();
$zoneBackup = $pdo->query('SELECT free_above' . ($hasZoneMinCol ? ', minimum_order_amount' : '') . ' FROM delivery_zones WHERE id = ' . $zoneId)
    ->fetch(PDO::FETCH_ASSOC);
$minOrder = 149.0;
$freeAbove = max(499.0, (float) ($probe['zone']['free_above'] ?? 499));
AppSettings::set('marketing.min_order_enabled', '1');
AppSettings::resetCache();

$variantRow = $pdo->query(
    "SELECT pv.id, pv.price, pv.stock_qty, pv.weight_kg, p.slug FROM product_variants pv
     INNER JOIN products p ON p.id = pv.product_id
     WHERE p.status = 'published' AND pv.is_active = 1 AND pv.stock_qty >= 8
     ORDER BY pv.weight_kg ASC, pv.stock_qty DESC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$variantId = (int) ($variantRow['id'] ?? 0);
$productSlug = (string) ($variantRow['slug'] ?? '');
$unitPrice = (float) ($variantRow['price'] ?? 0);
$stockQty = (int) ($variantRow['stock_qty'] ?? 0);
$weightBackup = $pdo->query('SELECT weight_kg FROM product_variants WHERE id = ' . $variantId)->fetchColumn();
if ($variantId <= 0 || $unitPrice <= 0 || $productSlug === '') {
    fwrite(STDERR, "Need in-stock published variant for browser seed\n");
    exit(1);
}
if ($weightBackup === null || (float) $weightBackup <= 0) {
    $pdo->prepare('UPDATE product_variants SET weight_kg = 0.35 WHERE id = ?')->execute([$variantId]);
}

$qtyNeeded = (int) max(
    (int) ceil($freeAbove / $unitPrice) + 1,
    (int) ceil($minOrder / $unitPrice) + 2,
    3
);
$qtyHigh = min($stockQty, max($qtyNeeded, 3));
$qtyLow = max(1, min($qtyHigh - 1, (int) floor($minOrder / $unitPrice) - 1));
if ($qtyLow >= $qtyHigh) {
    $qtyLow = max(1, (int) floor($qtyHigh / 2));
}

// Keep thresholds achievable within seeded stock (presentation test only).
$merchHigh = $unitPrice * $qtyHigh;
$minOrder = max($unitPrice * 2.5, min($minOrder, round($merchHigh * 0.45, 2)));
$freeAbove = min($freeAbove, max($minOrder + 1.0, round($merchHigh * 0.85, 2)));
$qtyLow = 1;
if ($hasZoneMinCol) {
    $pdo->prepare('UPDATE delivery_zones SET minimum_order_amount = ?, free_above = ? WHERE id = ?')
        ->execute([$minOrder, $freeAbove, $zoneId]);
} else {
    $pdo->prepare('UPDATE delivery_zones SET free_above = ? WHERE id = ?')->execute([$freeAbove, $zoneId]);
}
AppSettings::set('marketing.min_order_amount_inr', (string) $minOrder);
DeliveryConfig::resetCache();

$jar = tempnam(sys_get_temp_dir(), 'at-benefits-br-');
if ($jar === false) {
    exit(1);
}
@unlink($jar);

$home = glHttp($base . '/', 'GET', [], '', $jar, false);
$csrf = glCsrf($home['body'] ?? '');
if ($csrf === '') {
    fwrite(STDERR, "No CSRF on homepage\n");
    exit(1);
}

$guestLoc = [
    'address_type' => 'Home',
    'house_number' => '10',
    'street' => 'Scheme 54',
    'area' => 'CBenefits Browser',
    'city' => 'Indore',
    'state' => 'Madhya Pradesh',
    'pincode' => $pin,
    'latitude' => '22.7197',
    'longitude' => '75.8577',
    'location_confirmed' => '1',
];
$sel = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', $guestLoc, $csrf, $jar)['body'] ?? '');
if (empty($sel['success'])) {
    fwrite(STDERR, 'select-address failed: ' . json_encode($sel) . "\n");
    exit(1);
}

$add = glJsonBody(glHttp($base . '/ajax/cart/add.php', 'POST', [
    'product_slug' => $productSlug,
    'variant_id' => (string) $variantId,
    'qty' => (string) $qtyHigh,
], $csrf, $jar)['body'] ?? '');
if (empty($add['success'])) {
    fwrite(STDERR, 'Cart add failed: ' . json_encode($add) . "\n");
    exit(1);
}

$cartHtmlMid = glHttp($base . '/cart', 'GET', [], '', $jar, false)['body'] ?? '';
$lineKey = '';
if (preg_match('/class="at-line-item"[^>]*data-line-key="([^"]+)"/', $cartHtmlMid, $m)) {
    $lineKey = $m[1];
}

$quoteOk = false;
for ($tryQty = $qtyHigh; $tryQty >= max(1, $qtyLow); $tryQty--) {
    if ($lineKey !== '' && $tryQty < $qtyHigh) {
        glJsonBody(glHttp($base . '/ajax/cart/update.php', 'POST', [
            'line_key' => $lineKey,
            'qty' => (string) $tryQty,
        ], $csrf, $jar)['body'] ?? '');
    }
    $refresh = glJsonBody(glHttp($base . '/ajax/cart/refresh.php', 'POST', [], $csrf, $jar)['body'] ?? '');
    $totalsTry = $refresh['data']['totals'] ?? [];
    $quoteOk = !empty($totalsTry['delivery_quote_accurate'])
        && trim((string) ($totalsTry['delivery_quote_message'] ?? '')) === '';
    if ($quoteOk) {
        $qtyHigh = $tryQty;
        break;
    }
}
if (!$quoteOk) {
    fwrite(STDERR, "Could not obtain accurate delivery quote for browser seed\n");
    exit(1);
}

$cartHtml = glHttp($base . '/cart', 'GET', [], '', $jar, false)['body'] ?? '';
if ($lineKey === '' && preg_match('/class="at-line-item"[^>]*data-line-key="([^"]+)"/', $cartHtml, $m)) {
    $lineKey = $m[1];
}

$payload = [
    'base' => $base,
    'cookieJar' => $jar,
    'variantId' => $variantId,
    'productSlug' => $productSlug,
    'lineKey' => $lineKey,
    'qtyHigh' => $qtyHigh,
    'qtyLow' => $qtyLow,
    'minOrder' => $minOrder,
    'freeAbove' => $freeAbove,
    'unitPrice' => $unitPrice,
    'zoneId' => $zoneId,
    'zoneBackup' => $zoneBackup,
    'hasZoneMinCol' => $hasZoneMinCol,
    'variantIdForRestore' => $variantId,
    'weightKgBackup' => $weightBackup,
];

file_put_contents($out, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "Wrote {$out}\nSEED_CART_BENEFITS_OK\n";