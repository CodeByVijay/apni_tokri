<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed', 405);
}
Csrf::requireValid();

if (!CustomerAuth::check() || CustomerAuth::id() === null) {
    Ajax::error('Please log in to continue.', 401);
}
if (CartService::items() === []) {
    Ajax::error('Your cart is empty.');
}

$addressId = isset($_POST['address_id']) && is_string($_POST['address_id']) && ctype_digit($_POST['address_id'])
    ? (int) $_POST['address_id']
    : 0;
if ($addressId < 1) {
    Ajax::error('Select a delivery address.');
}

$customerId = (int) CustomerAuth::id();
$address = CustomerService::address($addressId, $customerId);
if ($address === null) {
    Ajax::error('Select a valid delivery address.');
}

$sessionSavedId = (int) (DeliverySessionAddress::selectedAddressId() ?? 0);
if ($sessionSavedId > 0 && $sessionSavedId !== $addressId) {
    // Another selection won. Do not price the stale posted address.
    Ajax::success([
        'stale_address' => true,
        'selection' => DeliveryAddressSync::storefrontSelectionPayload(),
    ]);
}

$slot = isset($_POST['delivery_slot']) && is_string($_POST['delivery_slot']) ? trim($_POST['delivery_slot']) : '';
$deliveryDate = isset($_POST['delivery_date']) && is_string($_POST['delivery_date']) ? trim($_POST['delivery_date']) : '';
if (!DeliveryConfig::slotsEnabled()) {
    $slot = $slot === '' ? 'auto' : $slot;
    $deliveryDate = '';
} elseif ($slot === '') {
    Ajax::error('Choose a delivery slot.');
} elseif (!DeliveryService::validateSlot($slot)) {
    Ajax::error('Choose a valid delivery slot.');
} else {
    $dateErr = DeliverySlotService::validateCustomerSlotDate($slot, $deliveryDate);
    if ($dateErr !== null) {
        Ajax::error($dateErr);
    }
}

$totals = CartService::totals($addressId, $slot, $deliveryDate !== '' ? $deliveryDate : null);
if (!empty($totals['coupon_error'])) {
    Ajax::error((string) $totals['coupon_error']);
}

$minOrderMet = empty($totals['min_order_enabled']) || !empty($totals['min_order_met']);
$cartIssue = null;
$addressIssue = null;
try {
    $cartIssue = CheckoutAction::cartIssueMessage();
    $quoteProfile = CustomerService::profile();
    $addressIssue = CheckoutAction::addressIssue($address, is_array($quoteProfile) ? $quoteProfile : null);
} catch (Throwable $e) {
    error_log('checkout quote eligibility: ' . get_class($e));
}
$canPay = !empty($totals['delivery_quote_accurate'])
    && ($totals['delivery_serviceable'] ?? false)
    && trim((string) ($totals['delivery_quote_message'] ?? '')) === ''
    && $minOrderMet
    && $cartIssue === null
    && $addressIssue === null;

$quoteMsg = trim((string) ($totals['delivery_quote_message'] ?? ''));
$failureCode = isset($totals['delivery_quote_failure_code']) ? (string) $totals['delivery_quote_failure_code'] : '';
$checkoutCoverage = !empty($totals['delivery_quote_accurate'])
    && empty($totals['delivery_serviceable']);
if (!$checkoutCoverage && ($quoteMsg === '' || $canPay)) {
    $checkoutHeading = '';
    $checkoutBody = '';
} elseif (DeliveryCustomerMessages::isCoverageFailureCode($failureCode) || DeliveryCustomerMessages::isExpansionCoverageMessage($quoteMsg) || $checkoutCoverage) {
    $cov = DeliveryCustomerMessages::checkoutCoverageBanner();
    $checkoutHeading = $cov['heading'];
    $checkoutBody = $cov['message'];
    $quoteMsg = $checkoutBody;
} else {
    $checkoutHeading = '';
    $checkoutBody = $quoteMsg;
}

$payload = CouponOfferService::cartAjaxPayload($totals, ['min_order_checkout_browse' => true]);
$smartAction = CheckoutAction::resolve([
    'logged_in' => true,
    'skip_contact' => true,
    'has_address' => true,
    'address_issue' => $addressIssue ?? '',
    'totals' => $totals,
    'slots_enabled' => DeliveryConfig::slotsEnabled(),
    'has_slot_selection' => true,
    'slot_rejected' => false,
    'slots_available' => true,
    'cart_issue' => $cartIssue ?? '',
    'gateway_ready' => true,
    'quote_busy' => false,
]);
$payload['checkout'] = [
    'can_pay' => $canPay,
    'address_id' => $addressId,
    'selection_epoch' => DeliverySessionAddress::selectionEpoch(),
    'sync' => DeliveryAddressSync::selectionIdTrace(),
    'delivery_slot' => $slot,
    'delivery_date' => $deliveryDate,
    'quote_message' => $quoteMsg,
    'quote_heading' => $checkoutHeading,
    'quote_expansion' => $checkoutHeading !== '',
    'min_order_met' => $minOrderMet,
    'min_order_message' => (string) ($totals['min_order_message'] ?? ''),
    'min_order_shortfall' => (float) ($totals['min_order_shortfall'] ?? 0),
    'cart_issue' => $cartIssue ?? '',
    'address_issue' => $addressIssue ?? '',
    'action' => $smartAction,
];

WebsiteAnalytics::delivery($totals);
Ajax::success($payload);
