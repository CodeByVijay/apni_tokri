<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

Security::sendSecurityHeaders(Security::isHttps());

if (DemoCart::items() === []) {
    header('Location: ' . url_base() . '/cart', true, 302);
    exit;
}

$error = '';
$selectedAddressId = '';
$checkoutAddressExplicit = false;
$checkoutPostAction = '';
// Issue fresh nonce on page load only. Rotating before POST handling invalidates the hidden
// checkout_nonce submitted with place_order (same request).
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_SESSION['checkout_nonce'])) {
    $checkoutNonce = CheckoutService::freshNonce();
} else {
    $checkoutNonce = (string) $_SESSION['checkout_nonce'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
    $checkoutPostAction = $action;

    $persistedCheckout = AppEnvironment::usePersistedStorefront();
    $dbAddressMode = $persistedCheckout && CustomerAuth::check() && CustomerAuth::id() !== null;

    if (($action === 'add_address' || $action === 'update_address') && $dbAddressMode) {
        // Same validation and persistence as my-addresses.php (AddressInput via CustomerAccountService).
        // The customer id always comes from the session; any posted customer id is ignored.
        $addrPostValues = AddressInput::formValuesFromPost($_POST);
        $editAddressId = isset($_POST['address_id']) && is_string($_POST['address_id']) && ctype_digit($_POST['address_id']) ? (int) $_POST['address_id'] : 0;
        if ($action === 'add_address') {
            $res = CustomerAccountService::addAddress((int) CustomerAuth::id(), $_POST, false);
        } else {
            $res = CustomerAccountService::updateAddress((int) CustomerAuth::id(), $editAddressId, $_POST);
        }
        if (!empty($res['ok']) && !empty($res['id'])) {
            header('Location: ' . url_base() . '/checkout?address=' . (int) $res['id'], true, 303);
            exit;
        }
        $addrFormErrors = $res['errors'] ?? ['form' => 'Could not save address.'];
        $addrFormOpenMode = $action === 'update_address' ? 'update' : 'add';
        $addrFormOpenId = $editAddressId;
    } elseif ($action === 'add_address') {
        if (AppEnvironment::usePersistedStorefront()) {
            $_SESSION['checkout_return'] = url_base() . '/checkout';
            header('Location: ' . url_base() . '/login', true, 302);
            exit;
        }
        // Demo/session mode (no database): legacy single-line form.
        $line1 = isset($_POST['line1']) && is_string($_POST['line1']) ? trim($_POST['line1']) : '';
        $pin = isset($_POST['pincode']) && is_string($_POST['pincode']) ? trim($_POST['pincode']) : '';
        $result = CustomerService::addAddress($line1, $pin);
        if (!$result['ok']) {
            $error = $result['message'] ?? 'Could not save address.';
        } elseif (!empty($result['id'])) {
            $selectedAddressId = (string) $result['id'];
        }
    }

    if ($action === 'place_order') {
        if (!CustomerService::isLoggedIn()) {
            $_SESSION['checkout_return'] = url_base() . '/checkout';
            header('Location: ' . url_base() . '/login', true, 302);
            exit;
        }
        $result = CheckoutService::placeOrder([
            'checkout_nonce' => $_POST['checkout_nonce'] ?? '',
            'address_id' => $_POST['address_id'] ?? '',
            'delivery_selection_epoch' => $_POST['delivery_selection_epoch'] ?? '',
            'delivery_slot' => $_POST['delivery_slot'] ?? '',
            'delivery_date' => $_POST['delivery_date'] ?? '',
            'payment_sim' => $_POST['payment_sim'] ?? 'success',
            'customer_name' => $_POST['customer_name'] ?? '',
            'customer_email' => $_POST['customer_email'] ?? '',
        ]);
        if (!$result['ok']) {
            WebsiteAnalytics::event('checkout_validation_failure', ['reason' => 'order_not_placed'], 'checkout', true);
            $error = $result['message'] ?? 'Checkout failed.';
            $checkoutNonce = CheckoutService::freshNonce();
        } elseif (!empty($result['redirect'])) {
            header('Location: ' . $result['redirect'], true, 302);
            exit;
        }
    }
}

$loggedIn = CustomerService::isLoggedIn();
if (!$loggedIn) {
    $_SESSION['checkout_return'] = url_base() . '/checkout';
}
$persistedCheckout = AppEnvironment::usePersistedStorefront();
$dbAddressMode = $persistedCheckout && $loggedIn && CustomerAuth::id() !== null;
$addressRows = $dbAddressMode ? CustomerAccountService::listAddresses((int) CustomerAuth::id()) : [];
if ($dbAddressMode) {
    $addresses = array_map(static function (array $r): array {
        return ['id' => (string) $r['id']] + $r;
    }, $addressRows);
} elseif ($persistedCheckout) {
    $addresses = [];
} else {
    $addresses = CustomerService::addresses();
}
$addrFormErrors = $addrFormErrors ?? [];
$addrFormOpenMode = $addrFormOpenMode ?? '';
$addrFormOpenId = $addrFormOpenId ?? 0;
$addrProfile = $dbAddressMode ? (CustomerAccountService::profile((int) CustomerAuth::id()) ?? []) : [];
$addrFormValues = isset($addrPostValues) ? $addrPostValues : AddressInput::blankFormValues($addrProfile);
$checkoutProfileForForm = CustomerService::profile();
$checkoutContactName = trim((string) ($checkoutProfileForForm['name'] ?? ''));
$checkoutContactEmail = trim((string) ($checkoutProfileForForm['email'] ?? ''));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['customer_name']) && is_string($_POST['customer_name'])) {
        $checkoutContactName = trim($_POST['customer_name']);
    }
    if (isset($_POST['customer_email']) && is_string($_POST['customer_email'])) {
        $checkoutContactEmail = trim($_POST['customer_email']);
    }
}
if ($dbAddressMode && $addrFormOpenMode === '' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['address']) && is_string($_GET['address']) && ctype_digit($_GET['address'])) {
        $selectedAddressId = $_GET['address'];
        $checkoutAddressExplicit = true;
    }
    if (isset($_GET['edit_address']) && is_string($_GET['edit_address']) && ctype_digit($_GET['edit_address'])) {
        $editRow = CustomerAccountService::findAddress((int) CustomerAuth::id(), (int) $_GET['edit_address']);
        if ($editRow !== null) {
            $addrFormOpenMode = 'update';
            $addrFormOpenId = (int) $editRow['id'];
            $addrFormValues = AddressInput::formValuesFromRow($editRow, $addrProfile);
            $selectedAddressId = (string) $editRow['id'];
        }
    }
}
$canShowDeliverySlots = $loggedIn && $addresses !== [];
$slotWindow = DeliveryConfig::slotsEnabled() && $canShowDeliverySlots
    ? DeliverySlotService::checkoutWindow()
    : ['dates' => []];
// $checkoutSlots keeps the previous contract: only currently-bookable slots.
$checkoutSlots = [];
$defaultSlotSlug = null;
$defaultSlotDate = null;
foreach ($slotWindow['dates'] as $winDate) {
    foreach (($winDate['slots'] ?? []) as $winSlot) {
        if (empty($winSlot['available'])) {
            continue;
        }
        $checkoutSlots[] = $winSlot;
        if ($defaultSlotSlug === null) {
            $defaultSlotSlug = (string) ($winSlot['slug'] ?? '');
            $defaultSlotDate = (string) ($winSlot['delivery_date'] ?? '');
        }
    }
}
$defaultSlotSlug = DeliveryConfig::slotsEnabled() ? $defaultSlotSlug : 'auto';
$defaultSlotDate = DeliveryConfig::slotsEnabled() ? $defaultSlotDate : null;
// Addresses are ordered default-first; a just-added address (or one re-posted with the form) wins.
// place_order keeps the session selection — a stale posted radio must not re-check the old address.
if ($selectedAddressId === '' && $checkoutPostAction !== 'place_order' && isset($_POST['address_id']) && is_string($_POST['address_id'])) {
    $selectedAddressId = $_POST['address_id'];
}
if ($dbAddressMode) {
    $preSnap = DeliverySessionAddress::current();
    if (is_array($preSnap) && ($preSnap['kind'] ?? '') === 'guest' && DeliverySessionAddress::guestSnapshotMigratable($preSnap)) {
        CustomerDeliverySelection::maybeMigrateCompleteGuestSnapshot((int) CustomerAuth::id());
        $addressRows = CustomerAccountService::listAddresses((int) CustomerAuth::id());
        $addresses = array_map(static function (array $r): array {
            return ['id' => (string) $r['id']] + $r;
        }, $addressRows);
    }
}
$validIds = array_map(static function (array $a): string {
    return (string) $a['id'];
}, $addresses);
if (!in_array($selectedAddressId, $validIds, true)) {
    // Header-selected delivery address outranks the default-first saved address.
    $sessionSelectedId = DeliverySessionAddress::selectedAddressRef();
    if ($sessionSelectedId !== null && in_array((string) $sessionSelectedId, $validIds, true)) {
        $selectedAddressId = (string) $sessionSelectedId;
    } else {
        $selectedAddressId = $addresses !== [] ? (string) ($addresses[0]['id'] ?? '') : '';
    }
}
$defaultAddressId = $loggedIn && $selectedAddressId !== '' ? (int) $selectedAddressId : null;
$selectedAddressRow = null;
foreach ($addressRows as $addrRow) {
    if ((string) $addrRow['id'] === $selectedAddressId) {
        $selectedAddressRow = $addrRow;
        break;
    }
}
// Keep DeliverySessionAddress in sync when checkout resolves a different saved id
// (e.g. ?address= after add/edit) so the header matches without an extra click.
if ($dbAddressMode
    && $selectedAddressRow !== null
    && $_SERVER['REQUEST_METHOD'] === 'GET'
    && $addrFormOpenMode === '') {
    $sessionRef = DeliverySessionAddress::selectedAddressRef();
    $sessionSnap = DeliverySessionAddress::current();
    $keepCompleteGuest = is_array($sessionSnap)
        && ($sessionSnap['kind'] ?? '') === 'guest'
        && DeliverySessionAddress::guestSnapshotMigratable($sessionSnap);
    if (($checkoutAddressExplicit || !$keepCompleteGuest)
        && ($sessionRef === null || (string) $sessionRef !== $selectedAddressId)) {
        $snapshot = DeliverySessionAddress::snapshotFromSavedRow($selectedAddressRow);
        DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability($snapshot));
        if ($checkoutAddressExplicit) {
            CustomerDeliverySelection::recordExplicitSavedSelection((int) CustomerAuth::id(), (int) $selectedAddressId);
        }
    }
}
$checkoutAddressPickCount = count($addressRows);
$checkoutAddressPickOpen = $addrFormOpenMode !== '' || ($dbAddressMode && isset($_GET['edit_address']));
$checkoutSelectedSlot = null;
$checkoutSlotOptionCount = 0;
if ($canShowDeliverySlots) {
    foreach ($slotWindow['dates'] ?? [] as $grpPick) {
        $checkoutSlotOptionCount += count($grpPick['slots'] ?? []);
        foreach (($grpPick['slots'] ?? []) as $sPick) {
            if (empty($sPick['available'])) {
                continue;
            }
            if ($defaultSlotSlug !== null
                && (string) ($sPick['slug'] ?? '') === (string) $defaultSlotSlug
                && (string) ($sPick['delivery_date'] ?? '') === (string) $defaultSlotDate) {
                $winText = trim((string) ($sPick['time_range'] ?? $sPick['window'] ?? ''));
                $rawLabel = trim((string) ($sPick['label'] ?? ''));
                $hasWin = $winText !== '' && $winText !== '—';
                $primaryText = $hasWin ? $winText : ($rawLabel !== '' ? $rawLabel : 'Standard delivery');
                $showSlotName = $hasWin && $rawLabel !== '' && !in_array(strtolower($rawLabel), ['today', 'tomorrow'], true);
                $checkoutSelectedSlot = [
                    'day' => (string) ($grpPick['title'] ?? ''),
                    'date' => (string) ($grpPick['sub'] ?? ''),
                    'window' => $primaryText,
                    'label' => $showSlotName ? $rawLabel : '',
                ];
                break 2;
            }
        }
    }
}
$totals = CartService::totals($defaultAddressId, $defaultSlotSlug, $defaultSlotDate);
// Meta InitiateCheckout — only the initial page entry counts as starting
// checkout; POST re-renders (failed place_order, address saves) must not refire.
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    MetaPixel::queueInitiateCheckout(DemoCart::items(), $totals);
    if (DemoCart::items() !== []) {
        WebsiteAnalytics::page();
        WebsiteAnalytics::delivery($totals);
    }
}
$paymentGwMeta = PaymentGatewayConfig::publicCheckoutConfig();
$paymentGatewayLabel = PaymentGatewayConfig::gatewayLabel((string) ($paymentGwMeta['gateway'] ?? 'simulate'));
$paymentUsesSimulate = PaymentGatewayConfig::useSimulatedCheckout();
$paymentLiveReady = PaymentGatewayConfig::assertLivePaymentsReady();
$paymentGatewayReady = $paymentUsesSimulate || !empty($paymentLiveReady['ok']);
$paymentGatewayBlockedMessage = $paymentGatewayReady
    ? ''
    : (string) ($paymentLiveReady['message'] ?? 'Payment gateway is not ready. Check Settings → Payment gateways.');
$slotsOkInitial = !DeliveryConfig::slotsEnabled() || ($canShowDeliverySlots && $checkoutSlots !== []);
$checkoutMinOrderMet = !CartMinOrderBanner::checkoutBlockedByMinimum($totals);
$checkoutHideLegacyMinOrderWarning = !CartMinOrderBanner::showLegacyCheckoutPayBlocked($totals);
$checkoutQuoteReady = $loggedIn
    && $addresses !== []
    && $slotsOkInitial
    && empty($totals['coupon_error'])
    && !empty($totals['delivery_quote_accurate'])
    && ($totals['delivery_serviceable'] ?? false)
    && trim((string) ($totals['delivery_quote_message'] ?? '')) === ''
    && $checkoutMinOrderMet;
$checkoutCartIssue = null;
$checkoutAddressIssue = null;
if ($loggedIn) {
    try {
        $checkoutCartIssue = CheckoutAction::cartIssueMessage();
    } catch (Throwable $e) {
        error_log('checkout cart issue: ' . get_class($e));
    }
    if ($selectedAddressRow !== null) {
        try {
            $profileForAddress = CustomerService::profile();
            $checkoutAddressIssue = CheckoutAction::addressIssue(
                $selectedAddressRow,
                is_array($profileForAddress) ? $profileForAddress : null
            );
        } catch (Throwable $e) {
            error_log('checkout address issue: ' . get_class($e));
        }
    }
}
if ($checkoutCartIssue !== null || $checkoutAddressIssue !== null) {
    $checkoutQuoteReady = false;
}
$checkoutSlotsEnabled = DeliveryConfig::slotsEnabled();
$checkoutActionContext = [
    'logged_in' => $loggedIn,
    'contact_name' => $checkoutContactName,
    'contact_email' => $checkoutContactEmail,
    'has_address' => $loggedIn && $selectedAddressId !== '',
    'address_issue' => $checkoutAddressIssue ?? '',
    'totals' => $totals,
    'slots_enabled' => $checkoutSlotsEnabled,
    'has_slot_selection' => !$checkoutSlotsEnabled || $checkoutSlots !== [],
    'slot_rejected' => false,
    'slots_available' => !$checkoutSlotsEnabled || $checkoutSlots !== [],
    'cart_issue' => $checkoutCartIssue ?? '',
    'gateway_ready' => $paymentGatewayReady,
    'gateway_message' => $paymentGatewayBlockedMessage,
    'quote_busy' => false,
];
$checkoutSmartAction = CheckoutAction::resolve($checkoutActionContext);
$checkoutServerAction = CheckoutAction::resolve($checkoutActionContext + ['skip_contact' => true]);
$checkoutPriced = CheckoutAction::deliveryPriced($totals);
$checkoutStickyLabel = $checkoutPriced ? 'Total to pay' : 'Items payable';
$checkoutStickyAmount = $checkoutPriced ? (float) $totals['total'] : CheckoutAction::itemsPayable($totals);
$checkoutActionNote = trim((string) ($checkoutSmartAction['note'] ?? ''));
$checkoutActionHref = static function (array $action): string {
    $base = url_base();
    switch ((string) ($action['target'] ?? '')) {
        case 'login':
            return $base . '/login';
        case 'contact':
            return '#checkout-contact';
        case 'address':
            return '#checkout-address';
        case 'slot':
            return '#checkout-slot';
        case 'browse':
            return ($base === '' ? '' : $base) . '/';
        case 'cart':
            return $base . '/cart';
        case 'coupon':
            return '#checkout-coupon';
        default:
            return '#checkout-payment';
    }
};
$checkoutActionButton = static function (string $id, array $action, string $extraClass) use ($checkoutActionHref, $totals): void {
    $icon = at_icon((string) ($action['icon'] ?? 'info'), 'w-5 h-5');
    $label = Security::escape((string) ($action['label'] ?? ''));
    $amount = '';
    if (!empty($action['show_amount'])) {
        $amount = ' <span data-checkout-pay-amount>' . Security::escape(catalogue_format_price((float) $totals['total'])) . '</span>';
    }
    $attrs = ' id="' . Security::escape($id) . '" data-checkout-action-btn data-checkout-action="'
        . Security::escape((string) ($action['id'] ?? '')) . '" data-checkout-target="'
        . Security::escape((string) ($action['target'] ?? '')) . '"';
    $class = trim('at-btn at-btn--primary at-focusable at-checkout-action-btn ' . $extraClass);
    if (!empty($action['disabled'])) {
        $attrs .= ' aria-disabled="true"';
    }
    if (!empty($action['submit'])) {
        echo '<button type="submit"' . $attrs . ' class="' . $class . '"'
            . (!empty($action['disabled']) ? ' disabled' : '') . '>'
            . $icon . ' <span data-checkout-action-label>' . $label . '</span>' . $amount . '</button>';

        return;
    }
    $loginAttr = (($action['id'] ?? '') === 'login') ? ' data-checkout-login' : '';
    echo '<a href="' . Security::escape($checkoutActionHref($action)) . '"' . $attrs . $loginAttr
        . ' class="' . $class . '">'
        . $icon . ' <span data-checkout-action-label>' . $label . '</span>' . $amount . '</a>';
};

/** Map-free address form whenever persisted checkout addresses are used; optional search when autocomplete is enabled in settings. */
$checkoutAddrMapFree = $dbAddressMode;

layout_public_start([
    'seo' => SeoMetadata::noindex('Checkout — Veggie Tokri'),
    'activeNav' => 'cart',
    'showBottomNav' => false,
    'loadAddressMap' => false,
    'loadAddressAutocompleteJs' => $checkoutAddrMapFree,
]);
require APNI_TOKRI_ROOT . '/includes/partials/demo-banner.php';
?>
<div class="at-pagehead">
    <div class="at-container pb-5">
        <nav class="at-breadcrumb" aria-label="Breadcrumb"><a href="<?= Security::escape(url_base()) ?>/cart">Cart</a><span class="sep">/</span><span aria-current="page">Checkout</span></nav>
        <div class="flex flex-wrap items-end justify-between gap-3">
            <h1 class="at-h1">Checkout</h1>
            <div class="at-steps-bar" aria-label="Checkout progress"><span class="is-done"><b>✓</b>Cart</span><i class="line"></i><span class="is-current"><b>2</b>Details</span><i class="line"></i><span><b>3</b>Payment</span></div>
        </div>
    </div>
</div>

<div class="at-container py-6 md:py-8 grid lg:grid-cols-[1fr_24rem] gap-6 lg:gap-10 items-start at-checkout-grid">
    <div class="grid gap-4 at-checkout-main">
        <?php if ($error !== ''): ?>
            <div class="at-alert at-alert--error" role="alert"><?= at_icon('info', 'w-5 h-5 flex-shrink-0') ?><span><?= Security::escape($error) ?></span></div>
        <?php endif; ?>
        <?php
        if (DemoCart::items() !== []) {
            $minOrderProgressCheckoutBrowse = true;
            $deliveryProgressCheckout = true;
            require APNI_TOKRI_ROOT . '/includes/partials/cart-checkout-benefits.php';
        }
        $checkoutCoverageShow = $loggedIn && $addresses !== []
            && !empty($totals['delivery_quote_accurate'])
            && empty($totals['delivery_serviceable']);
        if ($checkoutCoverageShow):
            $checkoutCov = DeliveryCustomerMessages::checkoutCoverageBanner();
        ?>
            <div class="at-alert at-alert--expansion text-sm" role="status" data-checkout-coverage-banner>
                <p class="at-delivery-coverage__heading mb-1"><?= Security::escape($checkoutCov['heading']) ?></p>
                <p class="at-delivery-coverage__text mb-0"><?= Security::escape($checkoutCov['message']) ?></p>
            </div>
        <?php endif; ?>

        <section class="at-checkout-block" id="checkout-contact">
            <div class="at-checkout-block__head"><span class="at-checkout-block__num">1</span><h2 class="at-h3">Contact</h2></div>
            <?php if ($loggedIn): ?>
                <?php
                $checkoutAvatarInitial = $checkoutContactName !== ''
                    ? strtoupper(mb_substr($checkoutContactName, 0, 1))
                    : strtoupper(mb_substr((string) ($checkoutProfileForForm['mobile'] ?? 'C'), 0, 1));
                ?>
                <p class="flex items-center gap-3">
                    <span class="at-avatar"><?= Security::escape($checkoutAvatarInitial) ?></span>
                    <span class="text-sm at-muted">Registered mobile<br><strong class="text-[var(--at-ink)] font-semibold"><?= Security::escape($checkoutProfileForForm['mobile'] ?? '') ?></strong></span>
                </p>
                <div class="at-checkout-contact-fields mt-4 grid gap-4">
                    <div>
                        <label class="at-label" for="checkout-customer-name">Your name</label>
                        <input id="checkout-customer-name" name="customer_name" type="text" autocomplete="name"
                               form="checkout-form" class="at-input at-focusable" maxlength="100"
                               placeholder="Enter your name" value="<?= Security::escape($checkoutContactName) ?>">
                    </div>
                    <div>
                        <label class="at-label" for="checkout-customer-email">Email address <span class="at-muted font-normal">(optional)</span></label>
                        <input id="checkout-customer-email" name="customer_email" type="email" inputmode="email" autocomplete="email"
                               form="checkout-form" class="at-input at-focusable" maxlength="191"
                               placeholder="name@example.com" value="<?= Security::escape($checkoutContactEmail) ?>">
                        <p class="text-xs at-muted mt-1.5">Used for order updates.</p>
                    </div>
                </div>
            <?php else: ?>
                <p class="text-sm at-muted">Log in with your mobile number to continue.</p>
                <a href="<?= Security::escape(url_base()) ?>/login" class="at-btn at-btn--primary at-focusable mt-3" data-checkout-login>Log in with mobile OTP</a>
            <?php endif; ?>
        </section>

        <section class="at-checkout-block" id="checkout-address">
            <div class="at-checkout-block__head justify-between flex-wrap gap-2">
                <span class="flex items-center gap-3"><span class="at-checkout-block__num">2</span><h2 class="at-h3">Delivery address</h2></span>
                <span class="flex flex-wrap items-center gap-2 sm:gap-3">
                    <?php if ($dbAddressMode && $addresses !== []): ?>
                        <button type="button" class="at-checkout-pick__change at-focusable" data-checkout-pick-target="address" aria-controls="checkout-address-panel" aria-expanded="<?= $checkoutAddressPickOpen ? 'true' : 'false' ?>">Change</button>
                    <?php endif; ?>
                    <?php if ($loggedIn && $persistedCheckout): ?>
                        <a href="<?= Security::escape(url_base()) ?>/my-addresses" class="text-xs font-semibold text-[var(--at-green)] hover:underline at-focusable">Add or manage addresses</a>
                    <?php endif; ?>
                </span>
            </div>
            <?php if ($persistedCheckout && !$loggedIn): ?>
                <p class="text-sm at-muted">Log in with your mobile OTP to add and choose a delivery address.</p>
            <?php elseif ($loggedIn && $addresses === []): ?>
                <p class="text-sm at-muted">Add a delivery address below to continue.</p>
            <?php endif; ?>
            <?php if ($dbAddressMode): require_once APNI_TOKRI_ROOT . '/includes/partials/address-summary.php'; ?>
                <?php if ($addresses !== [] && $selectedAddressRow !== null): ?>
                    <div class="at-checkout-pick<?= $checkoutAddressPickOpen ? ' is-expanded' : '' ?>" data-checkout-pick="address" data-collapsed="<?= $checkoutAddressPickOpen ? 'false' : 'true' ?>" data-checkout-pick-open="<?= $checkoutAddressPickOpen ? '1' : '0' ?>">
                        <div class="at-checkout-pick__summary" data-checkout-address-summary>
                            <div class="at-checkout-pick__summary-card at-addr-card--static is-selected">
                                <div class="at-checkout-pick__summary-title" data-checkout-pick-summary-title>
                                    <span class="at-addr-card__title"><?= Security::escape((string) ($selectedAddressRow['label'] ?? '')) ?><?php if ((int) ($selectedAddressRow['is_default'] ?? 0) === 1): ?> <span class="at-badge at-badge--success">Default</span><?php endif; ?> <span class="at-badge at-badge--success">Selected</span></span>
                                </div>
                                <div class="at-checkout-pick__summary-body" data-checkout-pick-summary-body>
                                    <?php
                                    $summaryInner = at_address_summary_html($selectedAddressRow);
                                    $summaryInner = preg_replace('/<span class="at-addr-card__title">.*?<\/span>/s', '', $summaryInner) ?? $summaryInner;
                                    echo $summaryInner;
                                    ?>
                                    <?php if (!empty($selectedAddressRow['delivery_instructions'])): ?><span class="at-addr-card__meta block text-xs">Instructions: <?= Security::escape((string) $selectedAddressRow['delivery_instructions']) ?></span><?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php if ($checkoutAddressPickCount > 1): ?>
                            <div class="at-checkout-pick__more" data-checkout-pick-expand<?= $checkoutAddressPickOpen ? ' hidden' : '' ?>>
                                <button type="button" class="at-checkout-pick__more-btn at-focusable" data-checkout-pick-toggle aria-expanded="<?= $checkoutAddressPickOpen ? 'true' : 'false' ?>" aria-controls="checkout-address-panel">
                                    View all addresses (<?= (int) $checkoutAddressPickCount ?>)
                                    <span class="at-checkout-pick__chev" aria-hidden="true"><?= at_icon('chevron-down', 'w-4 h-4') ?></span>
                                </button>
                            </div>
                        <?php endif; ?>
                        <div class="at-checkout-pick__panel" id="checkout-address-panel" data-checkout-pick-panel<?= $checkoutAddressPickOpen ? '' : ' hidden' ?>>
                            <div class="grid gap-3" role="radiogroup" aria-label="Saved delivery addresses">
                                <?php foreach ($addressRows as $addr): $isSel = (string) $addr['id'] === $selectedAddressId; ?>
                                    <label class="at-addr-card">
                                        <input type="radio" name="address_id" value="<?= (int) $addr['id'] ?>" class="mt-1" form="checkout-form" <?= $isSel ? 'checked' : '' ?>>
                                        <span class="at-addr-card__body">
                                            <?= at_address_summary_html($addr) ?>
                                            <?php if (!empty($addr['delivery_instructions'])): ?><span class="at-addr-card__meta block text-xs">Instructions: <?= Security::escape((string) $addr['delivery_instructions']) ?></span><?php endif; ?>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <div class="at-addr-card__actions">
                                <a class="at-btn at-btn--secondary at-btn--sm at-focusable" data-checkout-edit href="<?= Security::escape(url_base()) ?>/checkout?edit_address=<?= (int) $selectedAddressId ?>#checkout-address-form">Edit address</a>
                            </div>
                            <div class="at-checkout-pick__less-wrap">
                                <button type="button" class="at-checkout-pick__less at-focusable" data-checkout-pick-close>Show less</button>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if ($loggedIn): ?>
                    <details class="at-card at-card--flat mt-3" id="checkout-address-form" <?= ($addrFormOpenMode !== '' || $addresses === []) ? 'open' : '' ?>>
                        <summary class="at-card__body !py-3 cursor-pointer font-bold text-[var(--at-green)] flex items-center gap-2"><?= at_icon('plus', 'w-4 h-4') ?><?= $addrFormOpenMode === 'update' ? 'Edit delivery address' : 'Add a new address' ?></summary>
                        <div class="at-card__body !pt-0">
                            <?php
                            $addrFormAction = url_base() . '/checkout#checkout-address-form';
                            $addrFormMode = $addrFormOpenMode === 'update' ? 'update' : 'add';
                            $addrFormId = (int) $addrFormOpenId;
                            $addrFormErrors = $addrFormErrors;
                            $addrFormCancelUrl = url_base() . '/checkout' . ($selectedAddressId !== '' ? '?address=' . (int) $selectedAddressId : '');
                            $addrFormShowDefault = false;
                            $addrFormHidden = [];
                            $addrFormAddAction = 'add_address';
                            $addrFormUpdateAction = 'update_address';
                            $addrFormUid = 'co';
                            $addrAutocompleteClientConfig = AddressAutocompleteSettings::publicClientConfig();
                            require APNI_TOKRI_ROOT . '/includes/partials/address-form-checkout.php';
                            ?>
                        </div>
                    </details>
                <?php endif; ?>
            <?php elseif (!$persistedCheckout): ?>
            <form method="post" class="grid gap-3">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="add_address">
                <?php foreach ($addresses as $addr): ?>
                    <label class="at-option">
                        <input type="radio" name="address_id" value="<?= Security::escape($addr['id']) ?>" class="mt-1" form="checkout-form" <?= (string) $addr['id'] === $selectedAddressId ? 'checked' : '' ?>>
                        <span class="text-sm"><strong><?= Security::escape($addr['label']) ?></strong><?= ($addr['is_default'] ?? '0') === '1' ? ' <span class="at-badge at-badge--success ml-1">Default</span>' : '' ?><br><?= Security::escape($addr['line1']) ?>, <?= Security::escape($addr['city']) ?> — <?= Security::escape($addr['pincode']) ?></span>
                    </label>
                <?php endforeach; ?>
                <details class="at-card at-card--flat" <?= $error !== '' ? 'open' : '' ?>>
                    <summary class="at-card__body !py-3 cursor-pointer font-bold text-[var(--at-green)] flex items-center gap-2"><?= at_icon('plus', 'w-4 h-4') ?>Add a new address</summary>
                    <div class="at-card__body !pt-0 grid sm:grid-cols-2 gap-3">
                        <div class="sm:col-span-2"><label class="at-label" for="line1">Address</label><input id="line1" name="line1" class="at-input at-focusable" placeholder="House / flat, street, area"></div>
                        <div><label class="at-label" for="pincode">Area code</label><input id="pincode" name="pincode" class="at-input at-focusable" placeholder="452001" inputmode="numeric" maxlength="6" autocomplete="postal-code"></div>
                        <div class="flex items-end"><button type="submit" class="at-btn at-btn--secondary at-btn--block at-focusable">Save address</button></div>
                    </div>
                </details>
            </form>
            <?php endif; ?>
        </section>

        <section class="at-checkout-block" id="checkout-slot">
            <div class="at-checkout-block__head justify-between flex-wrap gap-2">
                <span class="flex items-center gap-3"><span class="at-checkout-block__num">3</span><h2 class="at-h3">Choose your delivery slot</h2></span>
                <?php if ($canShowDeliverySlots && $checkoutSelectedSlot !== null && $checkoutSlotOptionCount > 0): ?>
                    <button type="button" class="at-checkout-pick__change at-focusable" data-checkout-pick-target="slot" aria-controls="checkout-slot-panel" aria-expanded="false">Change</button>
                <?php endif; ?>
            </div>
            <?php if ($persistedCheckout && !$loggedIn): ?>
                <p class="text-sm at-muted">Log in and choose a delivery address to see available slots.</p>
            <?php elseif (DeliveryConfig::slotsEnabled()): ?>
                <?php if ($loggedIn && $addresses === []): ?>
                    <p class="text-sm at-muted">Add a delivery address above to see available slots.</p>
                <?php elseif ($canShowDeliverySlots && ($slotWindow['dates'] ?? []) === []): ?>
                    <p class="at-alert at-alert--warning text-sm"><?= Security::escape(DeliveryCustomerMessages::slotUnavailable()) ?></p>
                <?php elseif ($canShowDeliverySlots): ?>
                    <?php $initialSlotDate = $defaultSlotDate; ?>
                    <?php if ($checkoutSelectedSlot !== null): ?>
                    <div class="at-checkout-pick" data-checkout-pick="slot" data-collapsed="true" data-checkout-pick-open="0">
                        <div class="at-checkout-pick__summary" data-checkout-slot-summary>
                            <div class="at-checkout-pick__summary-card is-selected">
                                <p class="at-checkout-pick__slot-day" data-checkout-slot-day>
                                    <?= Security::escape($checkoutSelectedSlot['day']) ?><?php if ($checkoutSelectedSlot['date'] !== ''): ?> · <?= Security::escape($checkoutSelectedSlot['date']) ?><?php endif; ?>
                                </p>
                                <p class="at-checkout-pick__slot-window" data-checkout-slot-window><?= Security::escape($checkoutSelectedSlot['window']) ?></p>
                                <?php if ($checkoutSelectedSlot['label'] !== ''): ?>
                                    <p class="at-checkout-pick__slot-name" data-checkout-slot-name><?= Security::escape($checkoutSelectedSlot['label']) ?></p>
                                <?php else: ?>
                                    <p class="at-checkout-pick__slot-name" data-checkout-slot-name hidden></p>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($checkoutSlotOptionCount > 1): ?>
                            <div class="at-checkout-pick__more" data-checkout-pick-expand>
                                <button type="button" class="at-checkout-pick__more-btn at-focusable" data-checkout-pick-toggle aria-expanded="false" aria-controls="checkout-slot-panel">
                                    Change delivery slot
                                    <span class="at-checkout-pick__chev" aria-hidden="true"><?= at_icon('chevron-down', 'w-4 h-4') ?></span>
                                </button>
                            </div>
                        <?php endif; ?>
                        <div class="at-checkout-pick__panel" id="checkout-slot-panel" data-checkout-pick-panel hidden>
                    <?php endif; ?>
                    <div class="at-slot-groups" data-checkout-slot-grid>
                        <?php foreach (($slotWindow['dates'] ?? []) as $grp):
                            $grpSlots = $grp['slots'] ?? [];
                            $grpSub = (string) ($grp['sub'] ?? '');
                            ?>
                            <div class="at-slot-group">
                                <p class="at-slot-group__head">
                                    <span class="at-slot-group__day"><?= Security::escape((string) ($grp['title'] ?? '')) ?></span>
                                    <?php if ($grpSub !== ''): ?><span class="at-slot-group__date">· <?= Security::escape($grpSub) ?></span><?php endif; ?>
                                </p>
                                <?php if ($grpSlots === []): ?>
                                    <p class="text-sm at-muted">No delivery slots available<?= $grpSub !== '' ? ' on ' . Security::escape($grpSub) : ' for this date' ?>.</p>
                                <?php else: ?>
                                <div class="at-slot-group__grid">
                                    <?php foreach ($grpSlots as $s):
                                        $winText = trim((string) ($s['time_range'] ?? $s['window'] ?? ''));
                                        $rawLabel = trim((string) ($s['label'] ?? ''));
                                        $hasWin = $winText !== '' && $winText !== '—';
                                        $primaryText = $hasWin ? $winText : ($rawLabel !== '' ? $rawLabel : 'Standard delivery');
                                        $showSlotName = $hasWin && $rawLabel !== '' && !in_array(strtolower($rawLabel), ['today', 'tomorrow'], true);
                                        $isDbSlot = (int) ($s['id'] ?? 0) > 0;
                                        $slotAvail = !empty($s['available']);
                                        $slotChecked = $slotAvail && $defaultSlotSlug !== null
                                            && (string) ($s['slug'] ?? '') === $defaultSlotSlug
                                            && (string) ($s['delivery_date'] ?? '') === (string) $defaultSlotDate;
                                        $remCount = (int) ($s['remaining'] ?? 0);
                                        $showRem = $slotAvail && $isDbSlot && $remCount > 0 && $remCount <= 10;
                                        $disabledReason = (string) ($s['disabled_reason'] ?? '');
                                        ?>
                                        <label class="at-option at-slot-card<?= $slotAvail ? '' : ' is-disabled' ?>">
                                            <input type="radio" name="delivery_slot" form="checkout-form" value="<?= Security::escape((string) $s['slug']) ?>" class="mt-0.5"
                                                   data-delivery-date="<?= Security::escape((string) ($s['delivery_date'] ?? '')) ?>" <?= $slotChecked ? 'checked' : '' ?> <?= $slotAvail ? '' : 'disabled' ?>>
                                            <span class="at-slot-card__body">
                                                <strong class="at-slot-card__window"><?= Security::escape($primaryText) ?></strong>
                                                <?php
                                                $slotMeta = [];
                                                if ($showSlotName) {
                                                    $slotMeta[] = '<span>' . Security::escape($rawLabel) . '</span>';
                                                }
                                                if (!$slotAvail) {
                                                    $slotMeta[] = '<span class="at-badge">' . ($disabledReason === 'full' ? 'Full' : 'Unavailable') . '</span>';
                                                }
                                                if ($showRem) {
                                                    $slotMeta[] = '<span class="at-slot-card__rem">' . ($remCount === 1 ? '1 slot left' : $remCount . ' slots left') . '</span>';
                                                }
                                                if ($slotMeta !== []):
                                                ?>
                                                    <span class="at-slot-card__meta"><?= implode('<span aria-hidden="true">·</span>', $slotMeta) ?></span>
                                                <?php endif; ?>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($checkoutSelectedSlot !== null): ?>
                            <div class="at-checkout-pick__less-wrap">
                                <button type="button" class="at-checkout-pick__less at-focusable" data-checkout-pick-close>Show less</button>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                    <p class="text-xs at-muted mt-3">Delivery slot availability is checked when you place your order.</p>
                <?php endif; ?>
            <?php else: ?>
                <p class="text-sm"><?= Security::escape(DeliverySlotService::automaticEta()) ?></p>
                <input type="hidden" name="delivery_slot" form="checkout-form" value="auto">
            <?php endif; ?>
        </section>

        <section class="at-checkout-block at-checkout-pay" id="checkout-payment">
            <div class="at-checkout-block__head"><span class="at-checkout-block__num">4</span><h2 class="at-h3">Payment</h2></div>
            <?php if (CommerceGateway::useDatabase()): ?>
                <div class="at-checkout-pay__card" data-checkout-pay-allowed>
                    <div class="at-checkout-pay__row">
                        <span class="at-checkout-pay__label">Payment method</span>
                        <span class="at-checkout-pay__value"><?= Security::escape($paymentGatewayLabel) ?>
                            <?php if (!empty($paymentGwMeta['test_mode'])): ?><span class="at-badge">Test</span><?php endif; ?>
                            <?php if ($paymentUsesSimulate): ?><span class="at-badge at-badge--warning">Simulated</span><?php endif; ?>
                        </span>
                    </div>
                    <div class="at-checkout-pay__row">
                        <span class="at-checkout-pay__label" data-checkout-pay-card-label><?= $checkoutPriced ? 'Total payable' : 'Items payable' ?></span>
                        <span class="at-checkout-pay__value at-checkout-pay__amount tabular-nums" data-checkout-pay-card-amount><?= Security::escape(catalogue_format_price($checkoutPriced ? (float) $totals['total'] : $checkoutStickyAmount)) ?></span>
                    </div>
                    <p class="at-checkout-pay__hint text-xs at-muted">Pay via UPI, cards or netbanking on the next screen.</p>
                    <?php if (!$paymentGatewayReady): ?>
                        <p class="at-alert at-alert--warning text-sm mt-2" role="alert"><?= Security::escape($paymentGatewayBlockedMessage !== '' ? $paymentGatewayBlockedMessage : 'Online payment is temporarily unavailable. Ask the store admin to check gateway credentials under Settings → Payment gateways.') ?></p>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="at-option !cursor-default" data-checkout-pay-allowed>
                    <span class="text-[var(--at-green)] mt-0.5"><?= at_icon('wallet', 'w-5 h-5') ?></span>
                    <span class="text-sm"><strong>Pay online</strong><br><span class="at-muted">UPI, cards and netbanking preview — use the demo buttons below.</span></span>
                </div>
            <?php endif; ?>
            <?php
            $checkoutTermsUrl = CmsPageService::publicPageUrl('terms');
            $checkoutRefundUrl = CmsPageService::publicPageUrl('refund-policy');
            $checkoutShippingUrl = CmsPageService::publicPageUrl('shipping-policy');
            ?>

            <form id="checkout-form" method="post" class="mt-4">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="place_order">
                <input type="hidden" name="checkout_nonce" value="<?= Security::escape($checkoutNonce) ?>">
                <input type="hidden" name="delivery_selection_epoch" id="checkout-selection-epoch" value="<?= (int) DeliverySessionAddress::selectionEpoch() ?>">
                <?php if (DeliveryConfig::slotsEnabled() && $canShowDeliverySlots && ($checkoutSlots ?? []) !== []): ?>
                    <input type="hidden" name="delivery_date" form="checkout-form" id="checkout-delivery-date" value="<?= Security::escape($initialSlotDate ?? '') ?>">
                <?php endif; ?>
                <?php if (!$loggedIn): ?><p class="at-alert at-alert--warning mb-3 text-sm"><?= at_icon('lock', 'w-5 h-5 flex-shrink-0') ?><span>Log in with your mobile number to place your order.</span></p><?php endif; ?>
                <?php
                $canPay = $loggedIn && $addresses !== [];
                $slotsOk = $slotsOkInitial;
                ?>
                <div class="at-alert at-alert--warning text-sm mb-3 hidden" data-checkout-quote-error role="alert"></div>
                <div class="at-checkout-pay__blocked px-3.5 py-3.5 rounded-lg bg-[var(--at-yellow-100)] border border-[var(--at-yellow-200,var(--at-line))] text-sm space-y-1.5<?= ($checkoutMinOrderMet || $checkoutHideLegacyMinOrderWarning) ? ' hidden' : '' ?>" data-checkout-pay-blocked role="status">
                    <p class="font-semibold text-[var(--at-yellow-ink)] leading-snug">
                        Add <span class="font-bold tabular-nums" data-checkout-pay-blocked-shortfall><?= Security::escape(catalogue_format_price((float) ($totals['min_order_shortfall'] ?? 0))) ?></span> more in products to place your order.
                    </p>
                    <p class="text-xs text-[var(--at-yellow-ink)] leading-snug">
                        Minimum order: <span class="font-semibold tabular-nums" data-checkout-pay-blocked-min><?= Security::escape(catalogue_format_price((float) ($totals['min_order_amount_inr'] ?? 0))) ?></span> · Items after discounts: <span class="font-semibold tabular-nums" data-checkout-pay-blocked-merch><?= Security::escape(catalogue_format_price((float) ($totals['min_order_merchandise_inr'] ?? 0))) ?></span>
                    </p>
                    <p class="text-xs at-muted">Delivery charge does not count towards the minimum order.</p>
                    <div class="pt-1.5">
                        <a href="<?= Security::escape(url_base()) ?>/" class="at-btn at-btn--secondary at-btn--sm at-focusable">Browse products</a>
                    </div>
                </div>
                <p class="at-checkout-action__note" data-checkout-action-note<?= $checkoutActionNote === '' ? ' hidden' : '' ?>><?= Security::escape($checkoutActionNote) ?></p>
                <div class="flex flex-col sm:flex-row gap-3" data-checkout-pay-allowed>
                    <?php if (CommerceGateway::useDatabase()): ?>
                        <?php $checkoutActionButton('checkout-proceed-pay', $checkoutSmartAction, 'at-btn--lg flex-1'); ?>
                    <?php else: ?>
                        <button type="submit" name="payment_sim" value="success" class="at-btn at-btn--primary at-btn--lg at-focusable flex-1" <?= $canPay ? '' : 'disabled' ?>><?= at_icon('lock', 'w-5 h-5') ?> Pay <?= Security::escape(catalogue_format_price((float) $totals['total'])) ?> (demo success)</button>
                        <button type="submit" name="payment_sim" value="fail" class="at-btn at-btn--secondary at-btn--lg at-focusable" <?= $canPay ? '' : 'disabled' ?>>Simulate payment failure</button>
                    <?php endif; ?>
                </div>
                <div data-checkout-pay-allowed>
                    <?php require APNI_TOKRI_ROOT . '/includes/partials/checkout-policy-ack.php'; ?>
                </div>
            </form>
        </section>
    </div>

    <aside class="at-summary grid gap-4" data-checkout-summary>
        <div class="at-card at-checkout-items"><div class="at-card__body">
            <div class="flex items-center justify-between gap-3"><h2 class="at-card__title">Your items</h2><a href="<?= Security::escape(url_base()) ?>/cart" class="text-sm font-semibold text-[var(--at-green)] at-focusable">Edit cart</a></div>
            <ul class="mt-3 grid gap-3">
                <?php foreach (CartService::items() as $it): ?>
                    <li class="flex gap-3 items-center">
                        <span class="w-12 h-12 rounded-lg overflow-hidden bg-[var(--at-cream-2)] flex-shrink-0"><?php if (!empty($it['image'])): ?><img src="<?= Security::escape((string) $it['image']) ?>" alt="" class="w-full h-full object-cover"><?php endif; ?></span>
                        <span class="flex-1 min-w-0 text-sm"><strong class="block truncate"><?= Security::escape((string) $it['name']) ?></strong><span class="at-muted"><?= Security::escape((string) $it['label']) ?> × <?= (int) $it['qty'] ?></span></span>
                        <span class="font-bold text-sm"><?= Security::escape(catalogue_format_price((float) $it['unit_price'] * (int) $it['qty'])) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div></div>
        <?php $coCouponApplied = catalogue_cart_coupon_applied($totals); $coAppliedCode = $coCouponApplied ? trim((string) $totals['coupon_code']) : ''; ?>
        <div data-cart-auto-offer-host>
            <?php
            try {
                $autoOfferCtx = CartAutomaticOfferService::forCart(
                    CartService::currentPricingLines(),
                    CustomerAuth::id(),
                    $totals
                );
                require APNI_TOKRI_ROOT . '/includes/partials/cart-automatic-offer.php';
            } catch (Throwable $e) {
                error_log('checkout automatic offer: ' . get_class($e));
            }
            ?>
        </div>
        <div class="at-card at-checkout-coupon-card" id="checkout-coupon">
            <details class="at-checkout-coupon"<?= $coCouponApplied ? ' open' : '' ?>>
                <summary class="at-checkout-coupon__head at-focusable">
                    <span class="at-checkout-coupon__icon"><?= at_icon('tag', 'w-4 h-4') ?></span>
                    <span class="at-checkout-coupon__text">
                        <span class="at-checkout-coupon__title">Offers &amp; coupons</span>
                        <span class="at-checkout-coupon__sub" data-at-coupon-sub>Select an offer or enter a coupon code</span>
                    </span>
                    <span class="at-checkout-coupon__chev" aria-hidden="true"><?= at_icon('chevron-down', 'w-4 h-4') ?></span>
                </summary>
                <div class="at-checkout-coupon__body">
                    <div data-at-offers-wrap data-offers-ctx="checkout">
                        <?php
                        try {
                            $offers = CouponOfferService::forCurrentCart($totals);
                        } catch (Throwable $e) {
                            error_log('checkout offers: ' . get_class($e));
                            $offers = [];
                        }
                        require APNI_TOKRI_ROOT . '/includes/partials/cart-offers.php';
                        ?>
                    </div>
                    <?php require APNI_TOKRI_ROOT . '/includes/partials/cart-coupon-entry.php'; ?>
                </div>
            </details>
        </div>
        <?php
        $suppressSummaryMinOrder = true;
        $showDeliveryProgressInSummary = false;
        require APNI_TOKRI_ROOT . '/includes/partials/cart-summary.php';
        ?>
        <p class="text-xs at-muted flex gap-2"><?= at_icon('shield', 'w-4 h-4 flex-shrink-0') ?>Delivery charge depends on your address and eligible items.</p>
    </aside>
</div>
<?php if (CommerceGateway::useDatabase()): ?>
<div class="at-checkout-sticky-pay" data-checkout-pay-allowed role="region" aria-label="Payment total and pay button">
    <div class="at-checkout-sticky-pay__inner">
        <div class="at-checkout-sticky-pay__total">
            <span class="at-checkout-sticky-pay__label" data-checkout-sticky-label><?= Security::escape($checkoutStickyLabel) ?></span>
            <span class="at-checkout-sticky-pay__amt tabular-nums" data-checkout-sticky-total><?= Security::escape(catalogue_format_price($checkoutStickyAmount)) ?></span>
        </div>
        <?php $checkoutActionButton('checkout-sticky-pay', $checkoutSmartAction, 'at-checkout-sticky-pay__btn'); ?>
    </div>
    <p class="at-checkout-action__note at-checkout-action__note--sticky" data-checkout-action-note<?= $checkoutActionNote === '' ? ' hidden' : '' ?>><?= Security::escape($checkoutActionNote) ?></p>
    <?php
    $checkoutPolicyAckClass = 'at-checkout-policy-note--sticky';
    require APNI_TOKRI_ROOT . '/includes/partials/checkout-policy-ack.php';
    unset($checkoutPolicyAckClass);
    ?>
</div>
<?php endif; ?>
<?php if (($dbAddressMode && $addresses !== []) || ($checkoutSelectedSlot ?? null) !== null): ?>
<script defer src="<?= Security::escape(asset_url('assets/js/checkout-collapsible.js')) ?>"></script>
<?php endif; ?>
<?php if ($dbAddressMode): ?>
<script <?= Security::cspNonceAttr() ?>>
(function () {
    var links = document.querySelectorAll('[data-checkout-edit]');
    function syncAddressSelection() {
        var cards = document.querySelectorAll('label.at-addr-card');
        var sel = document.querySelector('input[name="address_id"][form="checkout-form"]:checked');
        for (var i = 0; i < cards.length; i++) {
            var radio = cards[i].querySelector('input[type="radio"][name="address_id"]');
            cards[i].classList.toggle('is-selected', !!(radio && sel && radio === sel));
        }
        if (sel) {
            for (var j = 0; j < links.length; j++) {
                links[j].href = links[j].href.replace(/edit_address=\d+/, 'edit_address=' + sel.value);
            }
        }
    }
    document.addEventListener('change', function (e) {
        var t = e.target;
        if (t && t.matches && t.matches('input[name="address_id"][form="checkout-form"]')) {
            syncAddressSelection();
        }
    });
    window.addEventListener('pageshow', syncAddressSelection);
    syncAddressSelection();
})();
</script>
<?php endif; ?>
<?php if ($dbAddressMode && $loggedIn && DemoCart::items() !== []): ?>
<script <?= Security::cspNonceAttr() ?>>
window.AT_CHECKOUT = {
    quoteUrl: <?= json_encode(url_base() . '/ajax/checkout/quote.php', JSON_THROW_ON_ERROR) ?>,
    csrf: <?= json_encode(Csrf::token(), JSON_THROW_ON_ERROR) ?>
};
</script>
<?php endif; ?>
<?php if (DeliveryConfig::slotsEnabled() && ($canShowDeliverySlots ?? false) && ($checkoutSlots ?? []) !== []): ?>
<script <?= Security::cspNonceAttr() ?>>
(function () {
    function syncDeliveryDateFromSlot() {
        var checked = document.querySelector('input[name="delivery_slot"][form="checkout-form"]:checked');
        var hidden = document.getElementById('checkout-delivery-date');
        if (!hidden) return;
        hidden.value = checked && checked.dataset.deliveryDate ? checked.dataset.deliveryDate : '';
    }
    document.addEventListener('change', function (e) {
        var t = e.target;
        if (t && t.matches && t.matches('input[name="delivery_slot"][form="checkout-form"]')) {
            syncDeliveryDateFromSlot();
        }
    });
    syncDeliveryDateFromSlot();
})();
</script>
<?php endif; ?>
<script <?= Security::cspNonceAttr() ?>>
window.AT_CHECKOUT_UX = {
  loggedIn: <?= $loggedIn ? 'true' : 'false' ?>,
  slotsEnabled: <?= $checkoutSlotsEnabled ? 'true' : 'false' ?>,
  gatewayReady: <?= $paymentGatewayReady ? 'true' : 'false' ?>,
  gatewayMessage: <?= json_encode($paymentGatewayBlockedMessage, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  loginUrl: <?= json_encode(url_base() . '/login', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  icons: <?= json_encode([
      'user' => at_icon('user', 'w-5 h-5'),
      'pin' => at_icon('pin', 'w-5 h-5'),
      'calendar' => at_icon('calendar', 'w-5 h-5'),
      'cart' => at_icon('cart', 'w-5 h-5'),
      'lock' => at_icon('lock', 'w-5 h-5'),
      'refresh' => at_icon('refresh', 'w-5 h-5'),
      'tag' => at_icon('tag', 'w-5 h-5'),
      'info' => at_icon('info', 'w-5 h-5'),
  ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  action: <?= json_encode($checkoutSmartAction, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  serverAction: <?= json_encode($checkoutServerAction, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  totals: <?= json_encode([
      'total' => (float) $totals['total'],
      'subtotal' => (float) ($totals['subtotal'] ?? 0),
      'offer_discount' => (float) ($totals['offer_discount'] ?? 0),
      'coupon_discount' => (float) ($totals['coupon_discount'] ?? 0),
      'delivery_quote_accurate' => !empty($totals['delivery_quote_accurate']),
      'delivery_serviceable' => !empty($totals['delivery_serviceable']),
      'delivery_quote_message' => (string) ($totals['delivery_quote_message'] ?? ''),
      'min_order_enabled' => !empty($totals['min_order_enabled']),
      'min_order_met' => !empty($totals['min_order_met']),
      'min_order_shortfall' => (float) ($totals['min_order_shortfall'] ?? 0),
      'coupon_error' => (string) ($totals['coupon_error'] ?? ''),
  ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  quoteBusy: false,
  paying: false,
  loginBusy: false,
  slotRejected: false
};
</script>
<?php layout_public_end(); ?>
