<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed', 405);
}
Csrf::requireValid();

$pin = isset($_POST['pincode']) && is_string($_POST['pincode']) ? $_POST['pincode'] : '';
$latRaw = isset($_POST['latitude']) && is_string($_POST['latitude']) ? $_POST['latitude'] : '';
$lngRaw = isset($_POST['longitude']) && is_string($_POST['longitude']) ? $_POST['longitude'] : '';
$coords = AddressInput::parseCoordinates($latRaw, $lngRaw);
if ($coords['error'] !== null) {
    Ajax::error($coords['error']);
}
$result = DeliveryContext::forPin($pin, $coords['lat'], $coords['lng']);
$clearedAddress = false;
if ($result['serviceable']) {
    DeliveryContext::setPin($result['pin']);
    // A pincode check is a selection: if it conflicts with the session delivery address,
    // the pin wins and the stale address snapshot must not survive (keeps header consistent).
    $cur = DeliverySessionAddress::current();
    if ($cur !== null && (string) ($cur['pincode'] ?? '') !== (string) $result['pin']) {
        DeliverySessionAddress::clear();
        $clearedAddress = true;
    }
}

$requiresMap = !empty($result['requires_map_pin']);
$checked = !$requiresMap && preg_match('/^[0-9]{6}$/D', (string) ($result['pin'] ?? '')) === 1;
if ($checked) {
    $state = (bool) $result['serviceable'];
    WebsiteAnalytics::event('delivery_serviceability_checked', [
        'serviceable' => $state, 'zone_id' => $result['zone']['id'] ?? null,
    ]);
    if (!$state) {
        WebsiteAnalytics::event('delivery_not_serviceable', ['serviceable' => false], null, true);
    }
}
if (!empty($result['serviceable'])) {
    $customerMessage = (string) $result['message'];
} elseif ($requiresMap) {
    $customerMessage = (string) ($result['message'] ?? DeliveryCustomerMessages::mapPinRequiredHeadline());
} else {
    $customerMessage = DeliveryCustomerMessages::pinCheckUnavailable();
}
$data = [
    'serviceable' => $result['serviceable'],
    'cleared_address' => $clearedAddress,
    'requires_map_pin' => $requiresMap,
    'message' => $customerMessage,
    'message_detail' => $requiresMap ? ($result['message_detail'] ?? null) : null,
    'zone' => $result['zone']['name'] ?? null,
    'totals' => CartService::itemCount() > 0 ? CartService::totals() : null,
];

Ajax::success($data, $customerMessage);
