<?php

declare(strict_types=1);

/**
 * Write a static HTML fixture for browser height measurement (disposable DB).
 * php8.3 scripts/run-in-disposable-db.php scripts/render-benefits-bundle-fixture.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$out = dirname(__DIR__) . '/storage/acceptance/_tmp-benefits-bundle.html';
@mkdir(dirname($out), 0775, true);

$pdo = Database::pdo();
$variantId = (int) $pdo->query("SELECT id FROM product_variants WHERE sku='TMP-0-500' LIMIT 1")->fetchColumn();
$price = (float) $pdo->query("SELECT price FROM product_variants WHERE id=$variantId")->fetchColumn();
$zoneA = '452010';
$probe = DeliveryService::evaluatePincode($zoneA);
$zoneId = (int) ($probe['zone']['id'] ?? 0);
$pdo->prepare('UPDATE delivery_zones SET minimum_order_amount=? WHERE id=?')->execute([149.0, $zoneId]);
AppSettings::set('marketing.min_order_enabled', '1');

$_SESSION['guest_cart_sid'] = 'fixture_ben_' . bin2hex(random_bytes(3));
$pdo->exec('DELETE FROM cart_items');
$sid = (string) $_SESSION['guest_cart_sid'];
$pdo->prepare('INSERT INTO carts (session_id, created_at, updated_at) VALUES (?, NOW(), NOW())')->execute([$sid]);
$cid = (int) $pdo->lastInsertId();
$freeAbove = (float) ($probe['zone']['free_above'] ?? 499);
$qty = (int) ceil(max($freeAbove, 149) / $price) + 2;
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price, created_at) VALUES (?,?,?,?,NOW())')
    ->execute([$cid, $variantId, $qty, $price]);

$v = DeliverySessionAddress::validate([
    'address_type' => 'Home', 'house_number' => '1', 'street' => 'Scheme 54',
    'area' => 'Vijay Nagar', 'city' => 'Indore', 'state' => 'Madhya Pradesh',
    'pincode' => '452010', 'latitude' => '22.7197', 'longitude' => '75.8577',
    'location_confirmed' => '1',
]);
DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability($v['clean']));

$totals = DemoCart::totals();
$minOrderProgressCheckoutBrowse = false;
$deliveryProgressCheckout = false;
ob_start();
require APNI_TOKRI_ROOT . '/includes/partials/cart-checkout-benefits.php';
$bundle = ob_get_clean();

$cssPath = realpath(APNI_TOKRI_ROOT . '/assets/css/apni-tokri.css');
$html = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
    . '<link rel="stylesheet" href="file://' . $cssPath . '"></head><body style="margin:12px;max-width:430px">'
    . $bundle . '</body></html>';

file_put_contents($out, $html);
echo $out . PHP_EOL;