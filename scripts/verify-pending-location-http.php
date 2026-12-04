<?php

declare(strict_types=1);

/**
 * HTTP acceptance for pending-location cart banner (no browser).
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/scripts/lib/guest-location-http.php';

$base = rtrim(getenv('AT_BASE') ?: 'http://127.0.0.1:8893', '/');
$pass = 0;
$fail = 0;
function plOk(bool $c, string $l): void
{
    global $pass, $fail;
    if ($c) {
        $pass++;
        echo "OK: $l\n";
    } else {
        $fail++;
        echo "FAIL: $l\n";
    }
}

$jar = tempnam(sys_get_temp_dir(), 'at-pl-');
@unlink($jar);
$home = glHttp($base . '/', 'GET', [], '', $jar, false);
$csrf = glCsrf($home['body'] ?? '');
plOk(($home['code'] ?? 0) === 200, 'homepage 200');
plOk(str_contains($home['body'] ?? '', 'at-home-trust-strip'), 'homepage trust strip');
plOk(!str_contains($home['body'] ?? '', 'data-cart-delivery-banner'), 'homepage no cart banner');

$add = glJsonBody(glHttp($base . '/ajax/cart/add.php', 'POST', [
    'product_slug' => 'fresh-red-tomatoes',
    'variant_id' => '2',
    'qty' => '2',
], $csrf, $jar)['body'] ?? '');
plOk(!empty($add['success']), 'guest add to cart');

$cart = glHttp($base . '/cart.php', 'GET', [], '', $jar, false);
$html = $cart['body'] ?? '';
plOk(($cart['code'] ?? 0) === 200, 'cart 200');
preg_match('/<div[^>]+data-cart-delivery-banner[^>]*data-delivery-banner-state="pending_location"/', $html, $bnPending);
plOk($bnPending !== [], 'cart pending_location state');
plOk(str_contains($html, 'Select your delivery location'), 'cart pending title');
plOk(!str_contains($html, 'FREE delivery at'), 'cart no assumed FREE delivery at');
plOk(!preg_match('/data-cart-delivery-banner[\s\S]*data-cart-delivery-progress/', $html), 'cart banner has no progressbar');
plOk(str_contains($html, 'data-cart-delivery-banner-cta') && str_contains($html, 'data-at-open-modal="#at-delivery-modal"'), 'cart Select Location modal CTA');
plOk(str_contains($html, 'data-cart-delivery') && str_contains($html, '—'), 'cart delivery charge pending');

$totals = $add['data']['totals'] ?? null;
if (is_array($totals)) {
    plOk(empty($totals['delivery_quote_accurate']), 'totals quote not accurate');
    $bn = CartDeliveryBanner::fromTotals($totals);
    plOk(empty($bn['show_progress']), 'totals banner no progress');
    plOk(($totals['min_order_source'] ?? 'none') !== 'zone', 'totals no provisional zone minimum');
    plOk(str_contains($html, 'data-cart-min-order-host'), 'cart min-order host present');
    plOk(!preg_match('/data-cart-min-order-host[^>]*>[\s\S]*?data-cart-min-order-banner/', $html), 'cart hides min-order bar without location');
    plOk(!CartMinOrderBanner::showLegacyOrderSummaryWarning($totals), 'legacy summary gate off without location');
    plOk(
        !str_contains($html, 'data-cart-min-order')
            || preg_match('/data-cart-min-order[^>]*\bhidden\b/', $html) === 1,
        'legacy min-order summary not shown'
    );
    $minPayload = trim((string) (CouponOfferService::cartAjaxPayload($totals)['min_order_banner_html'] ?? ''));
    plOk($minPayload === '', 'ajax min-order html empty without location');
    plOk(str_contains($html, 'data-cart-checkout-mode="location"') || str_contains($html, 'Select Delivery Location'), 'cart checkout CTA prompts for location');
    plOk(!str_contains($html, 'pointer-events-none opacity-50') || str_contains($html, 'data-cart-checkout-mode="location"'), 'cart CTAs not min-disabled without location');
}

$guestLoc = [
    'address_type' => 'Home',
    'house_number' => '42-B',
    'street' => 'Scheme 54',
    'area' => 'Palasia',
    'city' => 'Indore',
    'state' => 'Madhya Pradesh',
    'pincode' => '452010',
    'latitude' => '22.7197',
    'longitude' => '75.8577',
    'location_confirmed' => '1',
];
$payload = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', $guestLoc, $csrf, $jar)['body'] ?? '');
plOk(!empty($payload['success']), 'guest select serviceable location');
$cartPayload = $payload['data']['cart'] ?? null;
$htmlAfter = (string) ($cartPayload['delivery_banner_html'] ?? '');
plOk($htmlAfter !== '' && !str_contains($htmlAfter, 'pending_location'), 'after location: banner leaves pending state');
$quoteAccurate = !empty($cartPayload['totals']['delivery_quote_accurate']);
$quoteMsg = trim((string) ($cartPayload['totals']['delivery_quote_message'] ?? ''));
if ($quoteAccurate) {
    plOk(str_contains($htmlAfter, 'data-cart-delivery-progress'), 'ajax restores progress HTML when quote accurate');
} else {
    echo "SKIP: local quote not accurate after select ($quoteMsg) — progress restore verified in disposable DB tests\n";
}

$bad = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', array_merge($guestLoc, [
    'pincode' => '700001',
    'area' => 'Park Street',
    'city' => 'Kolkata',
    'state' => 'West Bengal',
    'latitude' => '22.5726',
    'longitude' => '88.3639',
]), glCsrf(glHttp($base . '/cart.php', 'GET', [], '', $jar, false)['body'] ?? ''), $jar)['body'] ?? '');
plOk(!empty($bad['success']), 'unserviceable selection stored');
$badHtml = (string) ($bad['data']['cart']['delivery_banner_html'] ?? '');
plOk(str_contains($badHtml, 'expansion') || str_contains($badHtml, 'at-delivery-coverage'), 'unserviceable expansion banner');
plOk(!str_contains($badHtml, 'FREE delivery at'), 'unserviceable no FREE delivery at');

@unlink($jar);
echo PHP_EOL . "PENDING_LOCATION_HTTP pass={$pass} fail={$fail}" . PHP_EOL;
exit($fail > 0 ? 1 : 0);