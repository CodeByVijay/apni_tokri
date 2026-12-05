<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

Security::sendSecurityHeaders(Security::isHttps());

if (!CustomerService::isLoggedIn()) {
    $_SESSION['checkout_return'] = url_base() . '/subscription-payment?' . ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . url_base() . '/login', true, 302);
    exit;
}

$subNumber = isset($_GET['sub']) && is_string($_GET['sub']) ? trim($_GET['sub']) : '';
$error = '';
$checkout = null;
$base = url_base();

if ($subNumber === '' || !CommerceGateway::useDatabase()) {
    header('Location: ' . $base . '/subscriptions', true, 302);
    exit;
}

$customerId = CustomerAuth::id();
if ($customerId === null) {
    header('Location: ' . $base . '/login', true, 302);
    exit;
}

$sub = CustomerSubscriptionRepository::findByNumberForCustomer($subNumber, $customerId);
if ($sub === null) {
    layout_public_start(['pageTitle' => 'Subscription payment — Veggie Tokri', 'activeNav' => 'account']);
    $emptyTitle = 'Subscription not found';
    $emptyMessage = 'This payment link is invalid.';
    $emptyActionHref = $base . '/subscriptions';
    $emptyActionLabel = 'Subscription plans';
    require APNI_TOKRI_ROOT . '/includes/partials/empty-state.php';
    layout_public_end();
    exit;
}

if ((string) $sub['status'] === 'active') {
    header('Location: ' . $base . '/subscription-details?sub=' . rawurlencode($subNumber), true, 302);
    exit;
}

$snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
$amount = (float) ($snapshot['price_paid'] ?? $sub['price_paid'] ?? 0);
$planName = (string) ($snapshot['name'] ?? 'Subscription');
$checkoutPricing = is_array($snapshot['checkout_pricing'] ?? null) ? $snapshot['checkout_pricing'] : [];
$checkoutCtx = is_array($snapshot['checkout_context'] ?? null) ? $snapshot['checkout_context'] : [];
$addrSnap = is_array($checkoutCtx['delivery_address_snapshot'] ?? null) ? $checkoutCtx['delivery_address_snapshot'] : [];

if ((string) $sub['status'] !== 'pending_payment') {
    $error = 'This subscription is not awaiting payment.';
}

$checkout = $_SESSION['checkout_payment'][$subNumber] ?? null;
if ($error === '' && ($checkout === null || !is_array($checkout))) {
    $subId = (int) $sub['id'];
    $mobile = (string) (CustomerService::profile()['mobile'] ?? '');
    $init = SubscriptionPaymentService::initiateForSubscription($subId, $subNumber, $amount, $mobile);
    if (!$init['ok']) {
        $error = $init['error'] ?? 'Could not start payment.';
    } else {
        $checkout = array_merge($init['checkout'] ?? [], ['payment_context' => 'subscription']);
        $_SESSION['checkout_payment'][$subNumber] = $checkout;
    }
}

$mode = is_array($checkout) ? (string) ($checkout['mode'] ?? 'simulate') : 'simulate';
$failed = isset($_GET['failed']);

layout_public_start([
    'pageTitle' => 'Pay for subscription — Veggie Tokri',
    'activeNav' => 'account',
    'showBottomNav' => false,
]);
if ($mode === 'razorpay'): ?>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<?php elseif ($mode === 'cashfree'): ?>
<script src="https://sdk.cashfree.com/js/v3/cashfree.js"></script>
<?php endif;
?>
<div class="at-container py-8 md:py-12 max-w-lg at-payment-page min-w-0">
    <header class="space-y-2 max-w-full min-w-0">
        <h1 class="at-h1 text-balance">Complete subscription payment</h1>
        <p class="at-muted text-sm sm:text-base leading-relaxed min-w-0">
            <span class="block font-semibold text-[var(--at-ink)] break-words"><?= Security::escape($planName) ?></span>
            <span class="block mt-1">Subscription <span class="font-mono font-bold break-all"><?= Security::escape($subNumber) ?></span></span>
        </p>
    </header>

    <?php if ($failed): ?>
        <div class="at-alert at-alert--warning mt-4" role="alert">Payment did not complete. You can try again below.</div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="at-alert at-alert--error mt-4" role="alert"><?= Security::escape($error) ?></div>
    <?php endif; ?>

    <div class="at-card mt-6 max-w-full min-w-0">
        <div class="at-card__body grid gap-5 min-w-0">
            <div class="at-checkout-pay__card min-w-0">
                <div class="at-checkout-pay__row">
                    <span class="at-checkout-pay__label">Amount due</span>
                    <span class="at-checkout-pay__value at-checkout-pay__amount tabular-nums"><?= Security::escape(catalogue_format_price($amount)) ?></span>
                </div>
                <?php if ($checkoutPricing !== []): ?>
                    <div class="at-checkout-pay__row">
                        <span class="at-checkout-pay__label">Plan price</span>
                        <span class="at-checkout-pay__value tabular-nums"><?= Security::escape(catalogue_format_price((float) ($checkoutPricing['plan_price_inr'] ?? $amount))) ?></span>
                    </div>
                    <?php if ((float) ($checkoutPricing['delivery_charges_total_inr'] ?? 0) > 0.009): ?>
                        <div class="at-checkout-pay__row">
                            <span class="at-checkout-pay__label">Delivery charges (prepaid)</span>
                            <span class="at-checkout-pay__value tabular-nums"><?= Security::escape(catalogue_format_price((float) $checkoutPricing['delivery_charges_total_inr'])) ?></span>
                        </div>
                    <?php endif; ?>
                    <div class="at-checkout-pay__row at-checkout-pay__row--stack">
                        <span class="at-checkout-pay__label">Delivery policy</span>
                        <span class="at-checkout-pay__value text-sm leading-snug"><?= Security::escape((string) ($checkoutPricing['customer_policy_label'] ?? '')) ?></span>
                    </div>
                    <div class="at-checkout-pay__row">
                        <span class="at-checkout-pay__label">Daily vegetable allowance</span>
                        <span class="at-checkout-pay__value tabular-nums"><?= Security::escape(catalogue_format_price((float) ($checkoutPricing['net_daily_product_allowance_inr'] ?? 0))) ?></span>
                    </div>
                <?php endif; ?>
                <div class="at-checkout-pay__row">
                    <span class="at-checkout-pay__label">Deliveries</span>
                    <span class="at-checkout-pay__value tabular-nums"><?= (int) ($snapshot['delivery_count'] ?? 0) ?></span>
                </div>
                <?php if ($addrSnap !== []): ?>
                    <div class="at-checkout-pay__row at-checkout-pay__row--stack">
                        <span class="at-checkout-pay__label">Delivery address</span>
                        <span class="at-checkout-pay__value text-sm leading-snug">
                            <?= Security::escape((string) (($addrSnap['line1'] ?? '') . ', ' . ($addrSnap['city'] ?? '') . ' — ' . ($addrSnap['pincode'] ?? ''))) ?>
                        </span>
                    </div>
                <?php endif; ?>
                <div class="at-checkout-pay__row">
                    <span class="at-checkout-pay__label">Currency</span>
                    <span class="at-checkout-pay__value">INR</span>
                </div>
            </div>

            <?php if ($error === '' && $mode === 'simulate' && is_array($checkout)): ?>
                <p class="text-sm at-muted at-checkout-pay__hint">Simulated gateway. Subscription activates only after server verification.</p>
                <div class="flex flex-col sm:flex-row gap-3 w-full min-w-0" id="at-pay-simulate"
                    data-subscription="<?= Security::escape($subNumber) ?>"
                    data-token="<?= Security::escape((string) ($checkout['token'] ?? '')) ?>"
                    data-idempotency="<?= Security::escape((string) ($checkout['idempotency_key'] ?? '')) ?>">
                    <button type="button" class="at-btn at-btn--primary at-btn--lg at-focusable w-full sm:flex-1 min-w-0" data-outcome="success"><?= at_icon('lock', 'w-5 h-5') ?> Pay (simulated success)</button>
                    <button type="button" class="at-btn at-btn--secondary at-focusable w-full sm:w-auto min-w-0" data-outcome="fail">Simulate failure</button>
                </div>
            <?php elseif ($error === '' && $mode === 'razorpay' && is_array($checkout)): ?>
                <button type="button" id="at-razorpay-pay" class="at-btn at-btn--primary at-btn--lg at-focusable at-btn--block"
                    data-key-id="<?= Security::escape((string) ($checkout['key_id'] ?? '')) ?>"
                    data-amount="<?= (int) ($checkout['amount_paise'] ?? 0) ?>"
                    data-order-id="<?= Security::escape((string) ($checkout['gateway_order_id'] ?? '')) ?>"
                    data-idempotency="<?= Security::escape((string) ($checkout['idempotency_key'] ?? '')) ?>"
                    data-subscription-number="<?= Security::escape($subNumber) ?>"
                    data-customer-name="<?= Security::escape((string) (CustomerService::profile()['name'] ?? 'Customer')) ?>"
                    data-customer-mobile="<?= Security::escape((string) (CustomerService::profile()['mobile'] ?? '')) ?>">
                    <?= at_icon('wallet', 'w-5 h-5') ?> Pay with Razorpay
                </button>
            <?php elseif ($error === '' && $mode === 'cashfree' && is_array($checkout)): ?>
                <button type="button" id="at-cashfree-pay" class="at-btn at-btn--primary at-btn--lg at-focusable at-btn--block"
                    data-session="<?= Security::escape((string) ($checkout['payment_session_id'] ?? '')) ?>">
                    Pay with Cashfree
                </button>
                <p class="text-xs at-muted">After Cashfree redirects back, open subscription details to confirm activation (webhook verification).</p>
            <?php endif; ?>

            <p class="text-xs at-muted"><?= at_icon('shield', 'w-4 h-4 inline') ?> Card details never touch our servers.</p>
        </div>
    </div>
</div>
<script <?= Security::cspNonceAttr() ?>>
window.AT_PAYMENT = {
    csrf: <?= json_encode(Csrf::token(), JSON_THROW_ON_ERROR) ?>,
    verifyUrl: <?= json_encode($base . '/ajax/payment/verify.php', JSON_THROW_ON_ERROR) ?>,
    simulateUrl: <?= json_encode($base . '/ajax/payment/simulate.php', JSON_THROW_ON_ERROR) ?>
};
</script>
<?php layout_public_end(); ?>
