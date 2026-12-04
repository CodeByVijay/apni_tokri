<?php

declare(strict_types=1);

/**
 * Build static HTML previews for acceptance screenshots (disposable DB).
 * php scripts/run-in-disposable-db.php scripts/generate-min-order-visual-fixtures.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

TestScriptSafety::assertDisposableDatabaseOrAbort();
TestScriptSafety::assertSafeToMutateSettings();

$outDir = dirname(__DIR__) . '/storage/acceptance/min-order-progress/fixtures';
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Cannot create $outDir\n");
    exit(1);
}

$pdo = Database::pdo();
$variantId = (int) $pdo->query("SELECT id FROM product_variants WHERE sku='TMP-0-500' LIMIT 1")->fetchColumn();
$price = (float) $pdo->query("SELECT price FROM product_variants WHERE id=$variantId")->fetchColumn();
$zoneA = '452010';
$probe = DeliveryService::evaluatePincode($zoneA);
$zoneId = (int) ($probe['zone']['id'] ?? 0);
$pdo->prepare('UPDATE delivery_zones SET minimum_order_amount=? WHERE id=?')->execute([200.0, $zoneId]);
$zoneFree = (float) ($probe['zone']['free_above'] ?? 499);

AppSettings::set('marketing.min_order_enabled', '1');
AppSettings::set('marketing.min_order_amount_inr', '99');

function gfxCart(int $variantId, int $qty, float $price): void
{
    $sid = 'gfx_' . bin2hex(random_bytes(4));
    $_SESSION['guest_cart_sid'] = $sid;
    $pdo = Database::pdo();
    $pdo->exec('DELETE FROM cart_items');
    $pdo->prepare('INSERT INTO carts (session_id, created_at, updated_at) VALUES (?, NOW(), NOW())')->execute([$sid]);
    $cid = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price, created_at) VALUES (?,?,?,?,NOW())')
        ->execute([$cid, $variantId, $qty, $price]);
}

function gfxSelect(): void
{
    $v = DeliverySessionAddress::validate([
        'address_type' => 'Home', 'house_number' => '1', 'street' => 'Scheme 54',
        'area' => 'Vijay Nagar', 'city' => 'Indore', 'state' => 'Madhya Pradesh',
        'pincode' => '452010', 'latitude' => '22.7197', 'longitude' => '75.8577',
        'location_confirmed' => '1',
    ]);
    DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability($v['clean']));
}

$css = '/assets/css/apni-tokri.css';
$sections = [];

CustomerAuth::logout();
DeliverySessionAddress::clear();
gfxCart($variantId, 2, $price);
$totals = DemoCart::totals();
$deliveryBanner = CartDeliveryBanner::fromTotals($totals);
$minOrderBanner = CartMinOrderBanner::fromTotals($totals);
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-min-order-progress.php';
$minHtml = ob_get_clean();
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-delivery-progress.php';
$delHtml = ob_get_clean();
$sections[] = ['id' => 'pending-location', 'title' => 'No selected location', 'min' => $minHtml, 'del' => $delHtml];

gfxSelect();
gfxCart($variantId, 2, $price);
$totals = DemoCart::totals();
$deliveryBanner = CartDeliveryBanner::fromTotals($totals);
$minOrderBanner = CartMinOrderBanner::fromTotals($totals);
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-min-order-progress.php';
$minBelow = ob_get_clean();
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-delivery-progress.php';
$delBelow = ob_get_clean();
$sections[] = ['id' => 'below-minimum', 'title' => 'Minimum below threshold + free delivery progress', 'min' => $minBelow, 'del' => $delBelow];

$exactQty = (int) ceil(200 / $price);
gfxCart($variantId, $exactQty, $price);
gfxSelect();
$totals = DemoCart::totals();
$deliveryBanner = CartDeliveryBanner::fromTotals($totals);
$minOrderBanner = CartMinOrderBanner::fromTotals($totals);
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-min-order-progress.php';
$minExact = ob_get_clean();
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-delivery-progress.php';
$delExact = ob_get_clean();
$sections[] = ['id' => 'min-exact', 'title' => 'Minimum order completed', 'min' => $minExact, 'del' => $delExact];

$aboveQty = $exactQty + 3;
gfxCart($variantId, $aboveQty, $price);
gfxSelect();
$totals = DemoCart::totals();
$deliveryBanner = CartDeliveryBanner::fromTotals($totals);
$minOrderBanner = CartMinOrderBanner::fromTotals($totals);
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-min-order-progress.php';
$minAbove = ob_get_clean();
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-delivery-progress.php';
$delAbove = ob_get_clean();
$sections[] = ['id' => 'above-minimum', 'title' => 'Minimum above threshold', 'min' => $minAbove, 'del' => $delAbove];

$freeQty = (int) ceil($zoneFree / $price) + 2;
gfxCart($variantId, $freeQty, $price);
gfxSelect();
$totals = DemoCart::totals();
$deliveryBanner = CartDeliveryBanner::fromTotals($totals);
$minOrderBanner = CartMinOrderBanner::fromTotals($totals);
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-min-order-progress.php';
$minFree = ob_get_clean();
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-delivery-progress.php';
$delFree = ob_get_clean();
$sections[] = ['id' => 'free-unlocked', 'title' => 'Free delivery unlocked', 'min' => $minFree, 'del' => $delFree];

gfxSelect(['pincode' => '700001', 'area' => 'Park Street', 'city' => 'Kolkata', 'state' => 'West Bengal', 'latitude' => '22.5726', 'longitude' => '88.3639']);
gfxCart($variantId, 2, $price);
$totals = DemoCart::totals();
$deliveryBanner = CartDeliveryBanner::fromTotals($totals);
$minOrderBanner = CartMinOrderBanner::fromTotals($totals);
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-min-order-progress.php';
$minUns = ob_get_clean();
ob_start();
require dirname(__DIR__) . '/includes/partials/cart-delivery-progress.php';
$delUns = ob_get_clean();
$sections[] = ['id' => 'unserviceable', 'title' => 'Unserviceable location', 'min' => $minUns, 'del' => $delUns];

$body = '';
foreach ($sections as $s) {
    $body .= '<section class="at-container" id="' . htmlspecialchars($s['id'], ENT_QUOTES) . '" style="padding:1.5rem 1rem;max-width:52rem;margin:0 auto">';
    $body .= '<h2 style="font-size:1rem;margin:0 0 1rem;color:#555">' . htmlspecialchars($s['title'], ENT_QUOTES) . '</h2>';
    $body .= $s['min'] . $s['del'];
    $body .= '</section>';
}

$html = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
    . '<link rel="stylesheet" href="' . $css . '"></head><body style="background:#f6f8f6;margin:0">' . $body . '</body></html>';
file_put_contents($outDir . '/states.html', $html);
echo "Wrote {$outDir}/states.html (" . count($sections) . " sections)\n";