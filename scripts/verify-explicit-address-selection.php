<?php

declare(strict_types=1);

/**
 * Logged-in popup address selection must become the checkout/quote/order address.
 *
 * php8.3 scripts/verify-explicit-address-selection.php
 * APNI_TOKRI_VERIFY_BASE_URL=http://127.0.0.1/veggie_tokri
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/guest-location-http.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$pass = 0;
$fail = 0;
$ok = static function (bool $c, string $l) use (&$pass, &$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if ($c) {
        ++$pass;
    } else {
        ++$fail;
    }
};

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1/veggie_tokri'), '/');
$probe = glHttp($base . '/', 'GET', [], '', null, false);
if ($probe['code'] !== 200) {
    fwrite(STDERR, "Storefront not reachable at {$base} (HTTP {$probe['code']})\n");
    exit(2);
}

$pdo = Database::pdo();
$otpFixed = '482910';
$prevMode = (string) (AppSettings::get('sms.operation_mode') ?? '');
$prevOtp = (string) (AppSettings::get('sms.test.fixed_otp') ?? '');
$mobiles = [];
$jars = [];

$nearLat = '22.7540000';
$nearLng = '75.8799211';
$farLat = '22.7990000';
$farLng = '75.8799211';

function vxSync(?array $data): array
{
    $sync = is_array($data['sync'] ?? null) ? $data['sync'] : [];

    return [
        'session' => (int) ($sync['session_address_id'] ?? 0),
        'last' => (int) ($sync['last_selected_address_id'] ?? 0),
        'default' => (int) ($sync['default_address_id'] ?? 0),
        'epoch' => (int) ($sync['selection_epoch'] ?? ($data['selection_epoch'] ?? 0)),
        'kind' => (string) ($data['selected_kind'] ?? ''),
        'serviceable' => $data['serviceable'] ?? null,
        'zone' => (string) ($data['service_zone'] ?? ''),
        'saved' => (int) ($data['selected_saved_id'] ?? 0),
    ];
}

function vxCheckedAddress(string $html): string
{
    if (!preg_match_all('/<input\b[^>]*name="address_id"[^>]*>/i', $html, $tags)) {
        return '';
    }
    foreach ($tags[0] as $tag) {
        if (preg_match('/\bchecked\b/i', $tag) && preg_match('/\bvalue="(\d+)"/', $tag, $v)) {
            return $v[1];
        }
    }

    return '';
}

function vxHeaderTitle(string $html): string
{
    if (preg_match('/data-at-loc-title[^>]*>([^<]*)</', $html, $m)) {
        return html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    return '';
}

function vxSlot(string $html): array
{
    if (preg_match('/name="delivery_slot"[^>]*value="([^"]+)"[^>]*data-delivery-date="([^"]*)"[^>]*\bchecked\b/i', $html, $m)) {
        return [$m[1], $m[2]];
    }
    if (preg_match('/name="delivery_slot"[^>]*value="([^"]+)"[^>]*data-delivery-date="([^"]*)"/i', $html, $m)) {
        return [$m[1], $m[2]];
    }

    return ['auto', ''];
}

function vxNonce(string $html): string
{
    if (preg_match('/name="checkout_nonce"\s+value="([^"]+)"/', $html, $m)) {
        return $m[1];
    }

    return '';
}

function vxEpoch(string $html): string
{
    if (preg_match('/name="delivery_selection_epoch"[^>]*value="(\d+)"/', $html, $m)) {
        return $m[1];
    }

    return '';
}

function vxInsertAddr(PDO $pdo, int $cid, string $label, string $area, int $def, string $pin): int
{
    $pdo->prepare(
        'INSERT INTO customer_addresses (customer_id, label, line1, house_number, street, area, city, state, pincode, is_default, receiver_name, receiver_phone)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$cid, $label, '1, ' . $area, '1', 'Street', $area, 'Indore', 'Madhya Pradesh', $pin, $def, 'Receiver', '9876543210']);

    return (int) $pdo->lastInsertId();
}

function vxForm(string $type, string $area, string $pin, string $lat, string $lng): array
{
    return [
        'address_type' => $type,
        'house_number' => '18',
        'street' => 'Delivery Road',
        'area' => $area,
        'city' => 'Indore',
        'state' => 'Madhya Pradesh',
        'pincode' => $pin,
        'latitude' => $lat,
        'longitude' => $lng,
        'location_confirmed' => ($lat !== '' && $lng !== '') ? '1' : '0',
    ];
}

function vxCleanup(PDO $pdo, array $mobiles): void
{
    if ($mobiles === []) {
        return;
    }
    $placeholders = implode(',', array_fill(0, count($mobiles), '?'));
    $ids = $pdo->prepare("SELECT id FROM customers WHERE mobile IN ($placeholders)");
    $ids->execute(array_values($mobiles));
    $customerIds = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN) ?: []);
    if ($customerIds === []) {
        return;
    }
    $cin = implode(',', $customerIds);
    $orderIds = $pdo->query("SELECT id FROM orders WHERE customer_id IN ($cin)")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    if ($orderIds !== []) {
        $oin = implode(',', array_map('intval', $orderIds));
        $tables = $pdo->query(
            "SELECT TABLE_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'order_id'"
        )->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($tables as $table) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', (string) $table)) {
                continue;
            }
            try {
                $pdo->exec('DELETE FROM `' . $table . '` WHERE order_id IN (' . $oin . ')');
            } catch (Throwable $e) {
            }
        }
        try {
            $pdo->exec('DELETE FROM orders WHERE id IN (' . $oin . ')');
        } catch (Throwable $e) {
        }
    }
    $cartIds = $pdo->query("SELECT id FROM carts WHERE customer_id IN ($cin)")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    if ($cartIds !== []) {
        $cartIn = implode(',', array_map('intval', $cartIds));
        try {
            $pdo->exec('DELETE FROM cart_items WHERE cart_id IN (' . $cartIn . ')');
        } catch (Throwable $e) {
        }
        try {
            $pdo->exec('DELETE FROM carts WHERE id IN (' . $cartIn . ')');
        } catch (Throwable $e) {
        }
    }
    $pdo->exec('DELETE FROM customer_addresses WHERE customer_id IN (' . $cin . ')');
    try {
        $pdo->exec('DELETE FROM customer_remember_tokens WHERE customer_id IN (' . $cin . ')');
    } catch (Throwable $e) {
    }
    $pdo->exec('DELETE FROM customers WHERE id IN (' . $cin . ')');
    $delOtp = $pdo->prepare("DELETE FROM customer_otp_attempts WHERE mobile IN ($placeholders)");
    $delOtp->execute(array_values($mobiles));
}

try {
    glEnsureFixedTestOtp($otpFixed);
    $variant = $pdo->query(
        'SELECT p.slug, pv.id vid FROM products p
         JOIN product_variants pv ON pv.product_id = p.id
         WHERE p.status = "published" AND pv.is_active = 1 AND pv.stock_qty > 0
         ORDER BY pv.id LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
    $ok(is_array($variant), 'fixture: in-stock variant');
    if (!is_array($variant)) {
        throw new RuntimeException('no variant');
    }

    $mobileA = '9812' . substr((string) random_int(100000, 999999), -6);
    $mobileB = '9813' . substr((string) random_int(100000, 999999), -6);
    $mobileNew = '9814' . substr((string) random_int(100000, 999999), -6);
    $mobiles = [$mobileA, $mobileB, $mobileNew];
    $tag = 'SYNC' . bin2hex(random_bytes(2));
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobileA, 'Sync Buyer']);
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobileB, 'Other Buyer']);
    $cA = (int) $pdo->query('SELECT id FROM customers WHERE mobile=' . $pdo->quote($mobileA))->fetchColumn();
    $cB = (int) $pdo->query('SELECT id FROM customers WHERE mobile=' . $pdo->quote($mobileB))->fetchColumn();
    $homeId = vxInsertAddr($pdo, $cA, 'Home', $tag . 'HomeDefault', 1, '452010');
    $officeId = vxInsertAddr($pdo, $cA, 'Office', $tag . 'OfficeOld', 0, '452001');
    $otherId = vxInsertAddr($pdo, $cB, 'Home', $tag . 'OtherHome', 1, '452010');
    CustomerDeliverySelection::recordExplicitSavedSelection($cA, $officeId);
    $ok($homeId > 0 && $officeId > 0 && $homeId !== $officeId, 'fixture: two saved addresses');

    $auth = glHttpOtpLoginReturning($base, $mobileA, $otpFixed);
    $jars[] = $auth['jar'];
    $ok($auth['ok'], 'login: customer A');
    if (!$auth['ok']) {
        throw new RuntimeException('login failed');
    }
    $jar = $auth['jar'];

    $homeHtml = glHttp($base . '/', 'GET', [], '', $jar, false);
    $csrf = glCsrf($homeHtml['body']);
    $ok($csrf !== '', 'login: csrf');
    $ok(str_contains(vxHeaderTitle($homeHtml['body']), $tag . 'OfficeOld'), 'login: header restores last-selected office area');

    $add = glJsonBody(glHttp($base . '/ajax/cart/add.php', 'POST', [
        'product_slug' => (string) $variant['slug'],
        'variant_id' => (string) $variant['vid'],
        'qty' => '5',
    ], $csrf, $jar)['body']);
    $ok(!empty($add['success']), 'cart: add item');

    $selOffice = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', [
        'saved_address_id' => (string) $officeId,
    ], $csrf, $jar)['body']);
    $officeSync = vxSync(is_array($selOffice['data'] ?? null) ? $selOffice['data'] : null);
    $ok(!empty($selOffice['success']) && $officeSync['session'] === $officeId && $officeSync['last'] === $officeId, 'select existing office: session and last-selected');
    $ok($officeSync['default'] === $homeId, 'select existing office: default address unchanged');
    $officeEpoch = $officeSync['epoch'];

    $checkoutOffice = glHttp($base . '/checkout', 'GET', [], '', $jar, false);
    $ok(vxCheckedAddress($checkoutOffice['body']) === (string) $officeId, 'before fix path: checkout radio is the office id');
    $ok(str_contains($checkoutOffice['body'], CartDeliveryBanner::MSG_UPDATE_ADDRESS), 'before fix path: office without coordinates shows the coord blocker');
    $ok(str_contains(vxHeaderTitle($checkoutOffice['body']), $tag . 'OfficeOld'), 'before fix path: header matches office');

    $gpsArea = $tag . 'GpsHome';
    $gps = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', vxForm('Home', $gpsArea, '452011', $nearLat, $nearLng), $csrf, $jar)['body']);
    $gpsData = is_array($gps['data'] ?? null) ? $gps['data'] : null;
    $gpsSync = vxSync($gpsData);
    $gpsId = $gpsSync['session'];
    $ok(!empty($gps['success']) && $gpsSync['kind'] === 'saved' && $gpsId > 0 && $gpsId !== $officeId && $gpsId !== $homeId, 'gps save: new saved id selected');
    $ok($gpsSync['saved'] === $gpsId && $gpsSync['last'] === $gpsId, 'gps save: response id, session and last-selected agree');
    $ok($gpsSync['default'] === $homeId, 'gps save: existing default preserved');
    $ok($gpsSync['epoch'] > $officeEpoch, 'gps save: selection epoch advanced');
    $ok($gpsSync['serviceable'] === true, 'gps save: new address is serviceable');
    $gpsMsg = (string) ($gpsData['cart']['totals']['delivery_quote_message'] ?? '');
    $ok($gpsMsg !== CartDeliveryBanner::MSG_UPDATE_ADDRESS, 'gps save: cart quote is not the old-address coord blocker');
    $feeNear = (float) ($gpsData['cart']['totals']['delivery_fee'] ?? 0);
    $ok($feeNear > 0, 'gps save: cart quote has a delivery fee');
    $countAfterGps = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=' . $cA . ' AND archived_at IS NULL')->fetchColumn();
    $ok($countAfterGps === 3, 'gps save: one new row, no duplicate');

    $dup = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', vxForm('Home', $gpsArea, '452011', $nearLat, $nearLng), $csrf, $jar)['body']);
    $dupSync = vxSync(is_array($dup['data'] ?? null) ? $dup['data'] : null);
    $countAfterDup = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=' . $cA . ' AND archived_at IS NULL')->fetchColumn();
    $ok(!empty($dup['success']) && $dupSync['session'] === $gpsId && $countAfterDup === 3, 'repeat same address: same id, no duplicate');
    $ok($dupSync['epoch'] === $gpsSync['epoch'], 'repeat same address: epoch unchanged');

    $checkoutNew = glHttp($base . '/checkout', 'GET', [], '', $jar, false);
    $ok(vxCheckedAddress($checkoutNew['body']) === (string) $gpsId, 'refresh checkout: radio is the new id');
    $ok(str_contains(vxHeaderTitle($checkoutNew['body']), $gpsArea), 'refresh checkout: header is the new area');
    $ok(str_contains($checkoutNew['body'], 'data-at-dl-current-title') && str_contains($checkoutNew['body'], $gpsArea), 'refresh checkout: popup current area is the new address');
    $ok(!str_contains($checkoutNew['body'], CartDeliveryBanner::MSG_UPDATE_ADDRESS), 'refresh checkout: coord blocker is gone for the pinned address');
    $ok(str_contains($checkoutNew['body'], 'value="' . $gpsId . '"'), 'refresh checkout: new id is in the address list');
    [$slot, $slotDate] = vxSlot($checkoutNew['body']);
    $nonce = vxNonce($checkoutNew['body']);
    $epochField = vxEpoch($checkoutNew['body']);
    $ok($nonce !== '' && $epochField === (string) $gpsSync['epoch'], 'refresh checkout: nonce and epoch field match the session');

    $quoteNew = glJsonBody(glHttp($base . '/ajax/checkout/quote.php', 'POST', [
        'address_id' => (string) $gpsId,
        'delivery_slot' => $slot,
        'delivery_date' => $slotDate,
    ], $csrf, $jar)['body']);
    $quoteData = is_array($quoteNew['data'] ?? null) ? $quoteNew['data'] : [];
    $quoteSync = is_array($quoteData['checkout']['sync'] ?? null) ? $quoteData['checkout']['sync'] : [];
    $ok(!empty($quoteNew['success']) && (int) ($quoteData['checkout']['address_id'] ?? 0) === $gpsId, 'quote: uses the new address id');
    $ok((int) ($quoteSync['session_address_id'] ?? 0) === $gpsId, 'quote: session id matches the quoted id');
    $ok((string) ($quoteData['checkout']['quote_message'] ?? '') !== CartDeliveryBanner::MSG_UPDATE_ADDRESS, 'quote: not the old-address blocker');
    $actionId = (string) ($quoteData['checkout']['action']['id'] ?? '');
    $ok($actionId !== 'address_incomplete' && $actionId !== '', 'quote: smart action is not the old-address incomplete state (' . $actionId . ')');

    $quoteStale = glJsonBody(glHttp($base . '/ajax/checkout/quote.php', 'POST', [
        'address_id' => (string) $officeId,
        'delivery_slot' => $slot,
        'delivery_date' => $slotDate,
    ], $csrf, $jar)['body']);
    $staleData = is_array($quoteStale['data'] ?? null) ? $quoteStale['data'] : [];
    $staleSel = vxSync(is_array($staleData['selection'] ?? null) ? $staleData['selection'] : null);
    $ok(!empty($quoteStale['success']) && !empty($staleData['stale_address']) && $staleSel['session'] === $gpsId, 'stale quote: old office id cannot overwrite the new selection');

    $cartPage = glHttp($base . '/cart', 'GET', [], '', $jar, false);
    $ok(str_contains(vxHeaderTitle($cartPage['body']), $gpsArea), 'cart page: header stays on the new address');
    $ok(!str_contains($cartPage['body'], CartDeliveryBanner::MSG_UPDATE_ADDRESS), 'cart page: quote is not the office blocker');
    $backCheckout = glHttp($base . '/checkout', 'GET', [], '', $jar, false);
    $ok(vxCheckedAddress($backCheckout['body']) === (string) $gpsId, 'cart then checkout: radio still the new id');

    $farArea = $tag . 'FarZone';
    $far = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', vxForm('Work', $farArea, '452010', $farLat, $farLng), $csrf, $jar)['body']);
    $farSync = vxSync(is_array($far['data'] ?? null) ? $far['data'] : null);
    $farId = $farSync['session'];
    $feeFar = (float) (($far['data']['cart']['totals']['delivery_fee'] ?? 0));
    $ok(!empty($far['success']) && $farId > 0 && $farId !== $gpsId && $farSync['kind'] === 'saved', 'map/far zone: new saved id selected');
    $ok($farSync['default'] === $homeId && $farSync['last'] === $farId, 'map/far zone: default unchanged, last-selected updated');
    $ok($farSync['serviceable'] === true && $feeFar > 0 && abs($feeFar - $feeNear) > 0.001, 'zone switch: delivery fee changed (' . $feeNear . ' -> ' . $feeFar . ')');
    $zoneNear = (string) ($gpsData['service_zone'] ?? '');
    $ok($farSync['zone'] !== '' && $farSync['zone'] !== $zoneNear, 'zone switch: zone name changed');

    $backA = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', [
        'saved_address_id' => (string) $gpsId,
    ], $csrf, $jar)['body']);
    $backOffice = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', [
        'saved_address_id' => (string) $officeId,
    ], $csrf, $jar)['body']);
    $backFinal = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', [
        'saved_address_id' => (string) $gpsId,
    ], $csrf, $jar)['body']);
    $rapid = vxSync(is_array($backFinal['data'] ?? null) ? $backFinal['data'] : null);
    $ok(!empty($backA['success']) && !empty($backOffice['success']) && $rapid['session'] === $gpsId && $rapid['last'] === $gpsId, 'rapid A -> B -> A finishes on A');

    $incomplete = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', [
        'address_type' => 'Home',
        'house_number' => '',
        'street' => '',
        'area' => '',
        'city' => 'Indore',
        'state' => 'Madhya Pradesh',
        'pincode' => '452011',
    ], $csrf, $jar)['body']);
    $afterBad = vxSync(glAjaxData(glHttp($base . '/ajax/delivery/selection-state.php', 'POST', [], $csrf, $jar)['body']));
    $ok(empty($incomplete['success']) && $afterBad['session'] === $gpsId, 'incomplete save: rejected and previous selection kept');

    $badPin = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', vxForm('Home', $tag . 'Outside', '110001', '28.6139000', '77.2090000'), $csrf, $jar)['body']);
    $afterOutside = vxSync(glAjaxData(glHttp($base . '/ajax/delivery/selection-state.php', 'POST', [], $csrf, $jar)['body']));
    $outsideCount = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=' . $cA . ' AND pincode="110001" AND archived_at IS NULL')->fetchColumn();
    $ok(empty($badPin['success']) && $afterOutside['session'] === $gpsId && $outsideCount === 0, 'unserviceable pin: save rejected and the serviceable selection stays');
    $reselect = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', [
        'saved_address_id' => (string) $gpsId,
    ], $csrf, $jar)['body']);
    $ok((vxSync(is_array($reselect['data'] ?? null) ? $reselect['data'] : null)['session']) === $gpsId, 'reselect serviceable address after outside pin');

    $manual = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', vxForm('Home', $tag . 'Manual', '452011', '', ''), $csrf, $jar)['body']);
    $manualSync = vxSync(is_array($manual['data'] ?? null) ? $manual['data'] : null);
    $manualMsg = (string) ($manual['data']['cart']['totals']['delivery_quote_message'] ?? '');
    $ok(!empty($manual['success']) && $manualSync['session'] > 0 && $manualSync['session'] !== $officeId && $manualMsg === CartDeliveryBanner::MSG_UPDATE_ADDRESS, 'manual address without pin: blocker is for that address');
    glHttp($base . '/ajax/delivery/select-address.php', 'POST', ['saved_address_id' => (string) $gpsId], $csrf, $jar);

    $state = vxSync(glAjaxData(glHttp($base . '/ajax/delivery/selection-state.php', 'POST', [], $csrf, $jar)['body']));
    $ok($state['session'] === $gpsId && $state['last'] === $gpsId && $state['default'] === $homeId, 'selection-state: ids agree before payment');

    $payPage = glHttp($base . '/checkout', 'GET', [], '', $jar, false);
    [$slot, $slotDate] = vxSlot($payPage['body']);
    $staleNonce = vxNonce($payPage['body']);
    $staleEpoch = (string) $officeEpoch;
    $stalePlace = glHttp($base . '/checkout', 'POST', [
        'action' => 'place_order',
        'checkout_nonce' => $staleNonce,
        'address_id' => (string) $officeId,
        'delivery_selection_epoch' => $staleEpoch,
        'delivery_slot' => $slot,
        'delivery_date' => $slotDate,
        'payment_sim' => 'success',
        'customer_name' => 'Sync Buyer',
        'customer_email' => '',
    ], glCsrf($payPage['body']), $jar, false);
    $ok(str_contains($stalePlace['body'], 'delivery address was updated'), 'stale tab: payment rejected');
    $ok(vxCheckedAddress($stalePlace['body']) === (string) $gpsId, 'stale tab: re-rendered checkout keeps the new radio');
    $orderCountAfterStale = (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE customer_id=' . $cA . ' AND customer_address_id=' . $officeId)->fetchColumn();
    $ok($orderCountAfterStale === 0, 'stale tab: no order stored for the office id');

    $payPage2 = str_contains($stalePlace['body'], 'name="checkout_nonce"') ? $stalePlace : glHttp($base . '/checkout', 'GET', [], '', $jar, false);
    $place = glHttp($base . '/checkout', 'POST', [
        'action' => 'place_order',
        'checkout_nonce' => vxNonce($payPage2['body']),
        'address_id' => (string) $gpsId,
        'delivery_selection_epoch' => vxEpoch($payPage2['body']),
        'delivery_slot' => vxSlot($payPage2['body'])[0],
        'delivery_date' => vxSlot($payPage2['body'])[1],
        'payment_sim' => 'success',
        'customer_name' => 'Sync Buyer',
        'customer_email' => '',
    ], glCsrf($payPage2['body']), $jar, false);
    $orderRow = $pdo->query('SELECT id, customer_address_id FROM orders WHERE customer_id=' . $cA . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $orderHint = '';
    if (!is_array($orderRow) && preg_match('/class="at-alert[^"]*"[^>]*>([^<]{0,160})/', $place['body'], $orderHm)) {
        $orderHint = trim(html_entity_decode(strip_tags($orderHm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    $ok(is_array($orderRow) && (int) $orderRow['customer_address_id'] === $gpsId, 'order snapshot: customer_address_id is the latest selected id' . ($orderHint !== '' ? ' (' . $orderHint . ')' : ''));
    $ok($place['code'] === 200 || $place['code'] === 302, 'order: place request completed (' . $place['code'] . ')');

    $editArea = $tag . 'Edited';
    $editPage = glHttp($base . '/my-addresses?edit=' . $gpsId, 'GET', [], '', $jar, false);
    $edit = glHttp($base . '/my-addresses', 'POST', [
        'action' => 'update',
        'address_id' => (string) $gpsId,
        'label_type' => 'Home',
        'house_number' => '18',
        'street' => 'Delivery Road',
        'area' => $editArea,
        'addr_city' => 'Indore',
        'addr_state' => 'Madhya Pradesh',
        'pincode' => '452011',
        'latitude' => $nearLat,
        'longitude' => $nearLng,
        'location_confirmed' => '1',
        'receiver_name' => 'Receiver',
        'receiver_phone' => '9876543210',
        'address_confirmed' => '1',
    ], glCsrf($editPage['body']), $jar, false);
    $afterEdit = vxSync(glAjaxData(glHttp($base . '/ajax/delivery/selection-state.php', 'POST', [], glCsrf(glHttp($base . '/', 'GET', [], '', $jar, false)['body']), $jar)['body']));
    $editedId = $afterEdit['session'];
    $ok($edit['code'] === 200 && $editedId > 0 && str_contains(vxHeaderTitle(glHttp($base . '/', 'GET', [], '', $jar, false)['body']), $editArea), 'edit selected address: header follows the updated area');
    $archived = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE id=' . $gpsId . ' AND archived_at IS NOT NULL')->fetchColumn();
    if ($archived === 1) {
        $ok($editedId !== $gpsId, 'edit after order: session moved off the archived id');
        $ok((int) $pdo->query('SELECT customer_address_id FROM orders WHERE id=' . (int) $orderRow['id'])->fetchColumn() === $gpsId, 'edit after order: original order snapshot unchanged');
    } else {
        $ok($editedId === $gpsId, 'edit selected address: same id remains selected');
    }

    $activeIds = array_map('intval', $pdo->query('SELECT id FROM customer_addresses WHERE customer_id=' . $cA . ' AND archived_at IS NULL')->fetchAll(PDO::FETCH_COLUMN) ?: []);
    $deleteTarget = $editedId;
    $delPage = glHttp($base . '/my-addresses', 'GET', [], '', $jar, false);
    glHttp($base . '/my-addresses', 'POST', [
        'action' => 'delete',
        'address_id' => (string) $deleteTarget,
    ], glCsrf($delPage['body']), $jar, false);
    $afterDelete = vxSync(glAjaxData(glHttp($base . '/ajax/delivery/selection-state.php', 'POST', [], glCsrf(glHttp($base . '/', 'GET', [], '', $jar, false)['body']), $jar)['body']));
    $ok($afterDelete['session'] !== $deleteTarget && $afterDelete['session'] > 0, 'delete selected address: session falls back to another saved id');
    $ok($afterDelete['last'] !== $deleteTarget, 'delete selected address: last-selected cleared off the deleted id');

    $authB = glHttpOtpLoginReturning($base, $mobileB, $otpFixed);
    $jars[] = $authB['jar'];
    $ok($authB['ok'], 'login: customer B');
    $steal = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', [
        'saved_address_id' => (string) $homeId,
    ], glCsrf(glHttp($base . '/', 'GET', [], '', $authB['jar'], false)['body']), $authB['jar'])['body']);
    $bState = vxSync(glAjaxData(glHttp($base . '/ajax/delivery/selection-state.php', 'POST', [], glCsrf(glHttp($base . '/', 'GET', [], '', $authB['jar'], false)['body']), $authB['jar'])['body']));
    $ok(empty($steal['success']) && $bState['session'] !== $homeId && $bState['session'] !== $gpsId, 'ownership: customer B cannot select customer A address');
    $ok(!str_contains(glHttp($base . '/', 'GET', [], '', $authB['jar'], false)['body'], $gpsArea), 'ownership: customer B page does not contain customer A area');

    glHttpLogout($base, $jar);
    $loggedOut = glHttp($base . '/', 'GET', [], '', $jar, false);
    $loggedOutAccount = glHttp($base . '/my-account', 'GET', [], '', $jar, false);
    $ok(str_contains($loggedOutAccount['body'], 'name="mobile"'), 'logout: account page requires a fresh login');
    $ok(!str_contains($loggedOut['body'], 'data-at-dl-saved="' . $homeId . '"') && !str_contains($loggedOut['body'], '9876543210'), 'logout: saved address ids and receiver phone are not on the page');

    $guestJar = tempnam(sys_get_temp_dir(), 'at-sync-g');
    $jars[] = $guestJar;
    $guestHome = glHttp($base . '/', 'GET', [], '', $guestJar, false);
    $guestArea = $tag . 'GuestKeep';
    $guestSave = glJsonBody(glHttp($base . '/ajax/delivery/select-address.php', 'POST', vxForm('Home', $guestArea, '452011', $nearLat, $nearLng), glCsrf($guestHome['body']), $guestJar)['body']);
    $guestSync = vxSync(is_array($guestSave['data'] ?? null) ? $guestSave['data'] : null);
    $ok(!empty($guestSave['success']) && $guestSync['kind'] === 'guest' && $guestSync['session'] === 0, 'guest save: stays a guest snapshot until login');
    glHttp($base . '/ajax/cart/add.php', 'POST', [
        'product_slug' => (string) $variant['slug'],
        'variant_id' => (string) $variant['vid'],
        'qty' => '2',
    ], glCsrf($guestHome['body']), $guestJar);
    $beforeGuestLogin = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=' . $cA . ' AND archived_at IS NULL')->fetchColumn();
    $guestAuth = glHttpOtpLoginReturning($base, $mobileA, $otpFixed, $guestJar);
    $ok($guestAuth['ok'], 'guest then OTP login');
    $afterGuest = vxSync(glAjaxData(glHttp($base . '/ajax/delivery/selection-state.php', 'POST', [], glCsrf(glHttp($base . '/', 'GET', [], '', $guestJar, false)['body']), $guestJar)['body']));
    $afterGuestCount = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=' . $cA . ' AND archived_at IS NULL')->fetchColumn();
    $ok($afterGuest['kind'] === 'saved' && $afterGuest['session'] > 0 && str_contains(vxHeaderTitle(glHttp($base . '/', 'GET', [], '', $guestJar, false)['body']), $guestArea), 'guest login: migrated address stays selected');
    $ok($afterGuestCount === $beforeGuestLogin + 1, 'guest login: one migrated row, no extra duplicate');
    $guestCheckout = glHttp($base . '/checkout', 'GET', [], '', $guestJar, false);
    $ok(vxCheckedAddress($guestCheckout['body']) === (string) $afterGuest['session'], 'guest login: checkout radio is the migrated id');

    $regJar = tempnam(sys_get_temp_dir(), 'at-sync-r');
    $jars[] = $regJar;
    $regHome = glHttp($base . '/', 'GET', [], '', $regJar, false);
    $regArea = $tag . 'RegKeep';
    glHttp($base . '/ajax/delivery/select-address.php', 'POST', vxForm('Home', $regArea, '452011', $nearLat, $nearLng), glCsrf($regHome['body']), $regJar);
    glHttp($base . '/ajax/cart/add.php', 'POST', [
        'product_slug' => (string) $variant['slug'],
        'variant_id' => (string) $variant['vid'],
        'qty' => '2',
    ], glCsrf($regHome['body']), $regJar);
    glClearOtpCooldown($mobileNew);
    $regLogin = glHttp($base . '/login', 'GET', [], '', $regJar, false);
    $regLoginPost = glHttp($base . '/login', 'POST', ['mobile' => $mobileNew], glCsrf($regLogin['body']), $regJar, false);
    $regVerify = glHttp($base . '/verify-otp', 'POST', [
        'otp' => $otpFixed,
        'name' => 'New Buyer',
        'consent' => '1',
    ], glCsrf($regLoginPost['body']), $regJar, false);
    $regAccount = glHttp($base . '/my-account', 'GET', [], '', $regJar, false);
    $ok(!str_contains($regAccount['body'], 'name="mobile"'), 'guest then registration');
    $cNew = (int) $pdo->query('SELECT id FROM customers WHERE mobile=' . $pdo->quote($mobileNew))->fetchColumn();
    $regState = vxSync(glAjaxData(glHttp($base . '/ajax/delivery/selection-state.php', 'POST', [], glCsrf(glHttp($base . '/', 'GET', [], '', $regJar, false)['body']), $regJar)['body']));
    $regCount = $cNew > 0 ? (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=' . $cNew . ' AND archived_at IS NULL')->fetchColumn() : 0;
    $ok($cNew > 0 && $regState['session'] > 0 && $regState['session'] === $regState['default'] && $regCount === 1, 'registration: single migrated address is selected');
    $regHomeAfter = glHttp($base . '/', 'GET', [], '', $regJar, false);
    $ok(str_contains(vxHeaderTitle($regHomeAfter['body']), $regArea), 'registration: header keeps the guest area');
    glHttp($base . '/ajax/cart/add.php', 'POST', [
        'product_slug' => (string) $variant['slug'],
        'variant_id' => (string) $variant['vid'],
        'qty' => '2',
    ], glCsrf($regHomeAfter['body']), $regJar);
    $regCheckout = glHttp($base . '/checkout', 'GET', [], '', $regJar, false);
    $ok(vxCheckedAddress($regCheckout['body']) === (string) $regState['session'], 'registration: checkout radio matches the migrated id');

    $ok((int) $otherId > 0, 'fixture: customer B default exists');
} catch (Throwable $e) {
    $ok(false, 'exception: ' . $e->getMessage());
} finally {
    foreach ($jars as $jar) {
        if (is_string($jar) && $jar !== '') {
            @unlink($jar);
        }
    }
    try {
        vxCleanup($pdo, $mobiles);
    } catch (Throwable $e) {
        fwrite(STDERR, "cleanup: " . $e->getMessage() . PHP_EOL);
    }
    try {
        AppSettings::set('sms.operation_mode', $prevMode !== '' ? $prevMode : OtpSmsService::MODE_TEST);
        AppSettings::set('sms.test.fixed_otp', $prevOtp);
        AppSettings::resetCache();
    } catch (Throwable $e) {
        fwrite(STDERR, "otp restore: " . $e->getMessage() . PHP_EOL);
    }
}

echo PHP_EOL . "EXPLICIT_ADDRESS_SELECTION pass={$pass} fail={$fail}" . PHP_EOL;
exit($fail > 0 ? 1 : 0);
