<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed', 405);
}
Csrf::requireValid();

// Two selection modes:
//  - saved_address_id: pick an existing saved address (logged-in customers only, ownership-checked)
//  - structured form fields: guest selection, or a logged-in save that becomes a customer address
$savedRaw = isset($_POST['saved_address_id']) && is_string($_POST['saved_address_id']) ? trim($_POST['saved_address_id']) : '';
$explicitSavedId = 0;

if ($savedRaw !== '') {
    if (!CustomerService::isLoggedIn()) {
        Ajax::error('Please log in to use a saved address.', 403, 'auth_required');
    }
    if (ctype_digit($savedRaw)) {
        $row = CustomerService::address((int) $savedRaw);
        if ($row === null) {
            Ajax::error('That saved address is no longer available.', 404, 'not_found');
        }
        $snapshot = DeliverySessionAddress::snapshotFromSavedRow($row);
    } else {
        // Session-demo backend uses string ids (addr-1, addr-2, ...); returns [] when demo is off.
        $demo = null;
        foreach (SessionCustomerBackend::addresses() as $a) {
            if ((string) ($a['id'] ?? '') === $savedRaw) {
                $demo = $a;
                break;
            }
        }
        if ($demo === null) {
            Ajax::error('That saved address is no longer available.', 404, 'not_found');
        }
        $snapshot = DeliverySessionAddress::snapshotFromSavedRow([
            'id' => $demo['id'] ?? null,
            'label' => (string) ($demo['label'] ?? 'Home'),
            'street' => (string) ($demo['line1'] ?? ''),
            'line1' => (string) ($demo['line1'] ?? ''),
            'area' => (string) ($demo['city'] ?? ''),
            'city' => (string) ($demo['city'] ?? ''),
            'pincode' => (string) ($demo['pincode'] ?? ''),
        ]);
    }
} else {
    $authId = CustomerService::isLoggedIn() ? CustomerAuth::id() : null;
    if ($authId !== null && $authId > 0 && AppEnvironment::usePersistedStorefront()) {
        // Already authenticated: a complete popup address must be saved and selected.
        // A guest snapshot would update the header while checkout kept the previous radio.
        $persisted = DeliverySessionAddress::persistLoggedInFormSelection((int) $authId, $_POST);
        if (empty($persisted['ok']) || empty($persisted['snapshot']) || empty($persisted['id'])) {
            $errors = is_array($persisted['errors'] ?? null) ? $persisted['errors'] : [];
            $first = $errors !== [] ? (string) reset($errors) : 'Please review the highlighted fields.';
            Ajax::error($first !== '' ? $first : 'Please review the highlighted fields.', 422, 'validation', $errors);
        }
        $snapshot = $persisted['snapshot'];
        $explicitSavedId = (int) $persisted['id'];
    } else {
        $result = DeliverySessionAddress::validate($_POST);
        if (!empty($result['errors'])) {
            $first = (string) reset($result['errors']);
            Ajax::error($first !== '' ? $first : 'Please review the highlighted fields.', 422, 'validation', $result['errors']);
        }
        $snapshot = $result['clean'];
    }
}

$snapshot = DeliverySessionAddress::refreshServiceability($snapshot);
$selectingSaved = $savedRaw !== '' || $explicitSavedId > 0;
if ($selectingSaved && empty($snapshot['serviceable'])) {
    $copy = DeliveryCustomerMessages::sessionUnserviceableCopy(true);
    $snapshot['service_heading'] = $copy['service_heading'];
    $snapshot['service_message'] = $copy['service_message'];
}
DeliverySessionAddress::store($snapshot);
if (($snapshot['kind'] ?? '') === 'guest') {
    GuestLocationRemember::persistFromSnapshot($snapshot);
} else {
    GuestLocationRemember::clearCookie();
    $recordId = $explicitSavedId > 0 ? $explicitSavedId : (ctype_digit($savedRaw) ? (int) $savedRaw : 0);
    if (CustomerService::isLoggedIn() && $recordId > 0) {
        $cid = CustomerAuth::id();
        if ($cid !== null && $cid > 0) {
            CustomerDeliverySelection::recordExplicitSavedSelection($cid, $recordId);
        }
    }
}

// Fresh cart quote for the just-stored selection so cart/checkout UIs can update
// without a reload. Server-side CartService resolves the session address — never
// trust client-supplied coordinates or fees.
$cartPayload = null;
$cartError = null;
try {
    if (CartService::itemCount() > 0) {
        $cartPayload = CouponOfferService::cartAjaxPayload(CartService::totals(), CouponOfferService::cartPageAjaxOptions());
        $cartPayload['count'] = CartService::itemCount();
    }
} catch (Throwable $e) {
    error_log('select-address cart quote: ' . $e->getMessage());
    $cartError = 'Could not refresh the delivery quote. Please try again.';
}

$payload = DeliveryAddressSync::storefrontSelectionPayload();
Ajax::success($payload, DeliveryCustomerMessages::selectAddressSuccessToast((bool) ($payload['serviceable'] ?? false)));
