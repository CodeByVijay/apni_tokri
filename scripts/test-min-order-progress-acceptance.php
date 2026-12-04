<?php

declare(strict_types=1);

/**
 * Min-order progress + global/zone display rules (disposable DB).
 *
 * CLI: php scripts/run-in-disposable-db.php scripts/test-min-order-progress-acceptance.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();
TestScriptSafety::assertSafeToMutateSettings();

$fail = 0;
function moaOk(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}

$pdo = Database::pdo();
$zoneA = '452010';
$variantId = (int) $pdo->query("SELECT id FROM product_variants WHERE sku='TMP-0-500' LIMIT 1")->fetchColumn();
$price = (float) $pdo->query("SELECT price FROM product_variants WHERE id=$variantId")->fetchColumn();

$probe = DeliveryService::evaluatePincode($zoneA);
$zoneId = (int) ($probe['zone']['id'] ?? 0);
moaOk($zoneId > 0, 'fixture zone for 452010');
$pdo->prepare('UPDATE delivery_zones SET minimum_order_amount=? WHERE id=?')->execute([149.0, $zoneId]);

AppSettings::set('marketing.min_order_enabled', '1');
AppSettings::set('marketing.min_order_amount_inr', '99');

function moaGuestCart(int $variantId, int $qty, float $price): void
{
    $sid = 'moa_' . bin2hex(random_bytes(5));
    $_SESSION['guest_cart_sid'] = $sid;
    $pdo = Database::pdo();
    $pdo->prepare('INSERT INTO carts (session_id, created_at, updated_at) VALUES (?, NOW(), NOW())')->execute([$sid]);
    $cid = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price, created_at) VALUES (?,?,?,?,NOW())')
        ->execute([$cid, $variantId, $qty, $price]);
}

function moaSelect(array $over): void
{
    $v = DeliverySessionAddress::validate(array_merge([
        'address_type' => 'Home', 'house_number' => '1', 'street' => 'Scheme 54',
        'area' => 'Vijay Nagar', 'city' => 'Indore', 'state' => 'Madhya Pradesh',
        'pincode' => '452010', 'latitude' => '22.7197', 'longitude' => '75.8577',
        'location_confirmed' => '1',
    ], $over));
    DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability($v['clean']));
}

CustomerAuth::logout();
DeliverySessionAddress::clear();
moaGuestCart($variantId, 2, $price);
$totals = DemoCart::totals();
moaOk(empty($totals['delivery_quote_accurate']), 'no location: quote inaccurate');
moaOk(($totals['min_order_source'] ?? '') !== 'zone', 'no location: no zone minimum in totals');
AppSettings::set('marketing.min_order_enabled', '0');
DeliverySessionAddress::clear();
moaGuestCart($variantId, 2, $price);
$totalsZoneOnly = DemoCart::totals();
moaOk(empty(CartMinOrderBanner::shouldShow($totalsZoneOnly)), 'global off + no location: no misleading zone min UI');
AppSettings::set('marketing.min_order_enabled', '1');
AppSettings::set('marketing.min_order_amount_inr', '99');
moaOk(empty(CartMinOrderBanner::shouldShow($totals)), 'no location: min-order slider hidden (incl global fallback)');
$payloadNoLoc = CouponOfferService::cartAjaxPayload($totals);
moaOk(trim((string) ($payloadNoLoc['min_order_banner_html'] ?? '')) === '', 'no location: empty min-order ajax html');

moaSelect([]);
$totals = DemoCart::totals();
moaOk(!empty($totals['delivery_quote_accurate']), 'with location: quote accurate');
moaOk(($totals['min_order_source'] ?? '') === 'zone', 'with location: zone overrides global');
moaOk((float) ($totals['min_order_amount_inr'] ?? 0) === 149.0, 'with location: zone minimum amount');
$banner = CartMinOrderBanner::fromTotals($totals);
moaOk(!empty($banner['visible']) && ($banner['state'] ?? '') === 'progress', 'below zone min: progress state');
$payload = CouponOfferService::cartAjaxPayload($totals);
moaOk(str_contains((string) $payload['min_order_banner_html'], 'at-dlvp--min-order'), 'ajax: min-order partial class');
moaOk(str_contains((string) $payload['delivery_banner_html'], 'data-cart-delivery-banner'), 'ajax: delivery banner present');
moaOk(CartMinOrderBanner::checkoutBlockedByMinimum($totals), 'below zone min: blocks cart checkout');

$pdo->exec('DELETE FROM cart_items');
moaGuestCart($variantId, (int) ceil(149 / $price) + 2, $price);
moaSelect([]);
$totals = DemoCart::totals();
moaOk(!empty($totals['min_order_met']), 'above zone min: min met');
$metBanner = CartMinOrderBanner::fromTotals($totals);
moaOk(($metBanner['state'] ?? '') === 'min_met', 'above zone min: green min_met state');
moaOk(empty($metBanner['show_progress']), 'above zone min: no progress meter when met');
$metHtml = (string) (CouponOfferService::cartAjaxPayload($totals)['min_order_banner_html'] ?? '');
moaOk(!str_contains($metHtml, 'data-cart-min-order-progress'), 'ajax min_met: no progressbar markup');
moaOk(str_contains($metHtml, 'at-dlvp--success-row'), 'ajax min_met: compact success row');

$pdo->exec('UPDATE delivery_zones SET minimum_order_amount=NULL WHERE minimum_order_amount IS NOT NULL');
DeliverySessionAddress::clear();
moaSelect(['pincode' => $zoneA]);
$totals = DemoCart::totals();
moaOk(($totals['min_order_source'] ?? '') === 'global' && (float) ($totals['min_order_amount_inr'] ?? 0) === 99.0,
    'zone without override: global fallback 99');

moaSelect(['pincode' => '700001', 'area' => 'Park Street', 'city' => 'Kolkata', 'state' => 'West Bengal', 'latitude' => '22.5726', 'longitude' => '88.3639']);
$totals = DemoCart::totals();
$del = CartDeliveryBanner::fromTotals($totals);
moaOk(($del['state'] ?? '') === 'expansion' || empty($totals['delivery_serviceable']), 'unserviceable: expansion or not serviceable');
moaOk(str_contains((string) (CouponOfferService::cartAjaxPayload($totals)['delivery_banner_html'] ?? ''), 'data-cart-delivery-banner'),
    'unserviceable: delivery banner html');
moaOk(empty(CartMinOrderBanner::shouldShow($totals)), 'unserviceable: min-order slider hidden');

exit($fail > 0 ? 1 : 0);