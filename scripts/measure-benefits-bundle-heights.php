<?php

declare(strict_types=1);

/**
 * Measure rendered benefits bundle states (disposable DB).
 * php8.3 scripts/run-in-disposable-db.php scripts/measure-benefits-bundle-heights.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$pdo = Database::pdo();
$variantId = (int) $pdo->query("SELECT id FROM product_variants WHERE sku='TMP-0-500' LIMIT 1")->fetchColumn();
$price = (float) $pdo->query("SELECT price FROM product_variants WHERE id=$variantId")->fetchColumn();
$zoneA = '452010';
$probe = DeliveryService::evaluatePincode($zoneA);
$zoneId = (int) ($probe['zone']['id'] ?? 0);
$pdo->prepare('UPDATE delivery_zones SET minimum_order_amount=? WHERE id=?')->execute([149.0, $zoneId]);
AppSettings::set('marketing.min_order_enabled', '1');

function mbhCart(int $variantId, int $qty, float $price): void
{
    $_SESSION['guest_cart_sid'] = 'mbh_' . bin2hex(random_bytes(4));
    $pdo = Database::pdo();
    $pdo->exec('DELETE FROM cart_items');
    $sid = (string) $_SESSION['guest_cart_sid'];
    $pdo->prepare('INSERT INTO carts (session_id, created_at, updated_at) VALUES (?, NOW(), NOW())')->execute([$sid]);
    $cid = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price, created_at) VALUES (?,?,?,?,NOW())')
        ->execute([$cid, $variantId, $qty, $price]);
}

function mbhLoc(): void
{
    $v = DeliverySessionAddress::validate([
        'address_type' => 'Home', 'house_number' => '1', 'street' => 'Scheme 54',
        'area' => 'Vijay Nagar', 'city' => 'Indore', 'state' => 'Madhya Pradesh',
        'pincode' => '452010', 'latitude' => '22.7197', 'longitude' => '75.8577',
        'location_confirmed' => '1',
    ]);
    DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability($v['clean']));
}

function renderBundle(array $totals, bool $checkoutBrowse = false): string
{
    $minOrderProgressCheckoutBrowse = $checkoutBrowse;
    $deliveryProgressCheckout = $checkoutBrowse;
    ob_start();
    require APNI_TOKRI_ROOT . '/includes/partials/cart-checkout-benefits.php';
    return (string) ob_get_clean();
}

/** Rough mobile height estimate from markup structure (legacy dual-card baseline ~340px). */
function estimateDualLegacy(): int
{
    return 340;
}

$results = [];

DeliverySessionAddress::clear();
mbhCart($variantId, 2, $price);
$results['pending_location'] = [
    'html_len' => strlen(renderBundle(DemoCart::totals())),
    'legacy_est' => estimateDualLegacy(),
];

mbhLoc();
mbhCart($variantId, 2, $price);
$below = DemoCart::totals();
$htmlIncomplete = renderBundle($below);
$results['both_incomplete'] = [
    'has_dual_progress' => substr_count($htmlIncomplete, 'data-cart-min-order-progress') === 1
        && substr_count($htmlIncomplete, 'data-cart-delivery-progress') === 1,
];

mbhCart($variantId, (int) ceil(149 / $price) + 3, $price);
$minMet = DemoCart::totals();
$htmlMinMet = renderBundle($minMet);
$results['min_met_only'] = [
    'success_rows' => substr_count($htmlMinMet, 'at-dlvp--success-row'),
    'min_progress' => substr_count($htmlMinMet, 'data-cart-min-order-progress'),
];

$freeAbove = (float) ($probe['zone']['free_above'] ?? 499);
mbhCart($variantId, (int) ceil(max($freeAbove, 149) / $price) + 2, $price);
$bothDone = DemoCart::totals();
$htmlBoth = renderBundle($bothDone);
$results['both_completed'] = [
    'success_rows' => substr_count($htmlBoth, 'at-dlvp--success-row'),
    'progress_bars' => substr_count($htmlBoth, 'data-cart-delivery-progress') + substr_count($htmlBoth, 'data-cart-min-order-progress'),
    'has_bundle' => str_contains($htmlBoth, 'data-cart-benefits-bundle'),
];

echo json_encode($results, JSON_PRETTY_PRINT) . PHP_EOL;