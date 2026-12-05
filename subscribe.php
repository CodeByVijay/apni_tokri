<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

Security::sendSecurityHeaders(Security::isHttps());

if (!CustomerService::isLoggedIn()) {
    $_SESSION['checkout_return'] = url_base() . '/subscribe?' . ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . url_base() . '/login', true, 302);
    exit;
}

$planId = isset($_GET['plan']) ? (int) $_GET['plan'] : 0;
$isRenewFlow = isset($_GET['renew']) && (string) $_GET['renew'] === '1';
$error = '';
$base = url_base();
$customerId = CustomerAuth::id();
if ($customerId === null) {
    header('Location: ' . $base . '/login', true, 302);
    exit;
}

if ($isRenewFlow) {
    $renewNonce = isset($_GET['nonce']) && is_string($_GET['nonce']) ? trim($_GET['nonce']) : '';
    $renewSess = $_SESSION['subscription_renewal_nonce'] ?? null;
    $renewOk = is_array($renewSess)
        && hash_equals((string) ($renewSess['token'] ?? ''), $renewNonce)
        && (int) ($renewSess['expires'] ?? 0) >= time()
        && (int) ($renewSess['plan_id'] ?? 0) === $planId;
    if (!$renewOk) {
        $error = 'Your renewal link expired. Start again from your subscription page.';
        $isRenewFlow = false;
    }
}

$selectedAddressId = isset($_GET['address_id']) ? (int) $_GET['address_id'] : 0;
$selectedSlot = isset($_GET['delivery_slot']) && is_string($_GET['delivery_slot']) ? trim($_GET['delivery_slot']) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $planId = isset($_POST['plan_id']) ? (int) $_POST['plan_id'] : 0;
    $slotSlug = isset($_POST['delivery_slot']) && is_string($_POST['delivery_slot']) ? trim($_POST['delivery_slot']) : '';
    $addressId = isset($_POST['customer_address_id']) ? (int) $_POST['customer_address_id'] : 0;
    $result = SubscriptionCheckoutService::beginPurchase($planId, $customerId, $slotSlug, $addressId);
    if (!$result['ok']) {
        $error = $result['message'] ?? 'Could not start subscription.';
        $selectedAddressId = $addressId;
        $selectedSlot = $slotSlug;
    } else {
        header('Location: ' . ($result['redirect'] ?? $base . '/subscriptions'), true, 302);
        exit;
    }
}

$planRow = null;
$card = null;
if ($planId > 0 && Install::isSchemaReady()) {
    $planRow = SubscriptionPlanRepository::find($planId);
    if ($planRow !== null && !empty($planRow['is_active'])) {
        $card = SubscriptionCheckoutService::publicPlanCard($planRow);
    }
}

if ($card === null) {
    layout_public_start(['pageTitle' => 'Subscribe — Veggie Tokri', 'activeNav' => 'home']);
    $emptyTitle = 'Plan not available';
    $emptyMessage = 'This subscription plan is inactive or does not exist.';
    $emptyActionHref = $base . '/subscriptions';
    $emptyActionLabel = 'All plans';
    require APNI_TOKRI_ROOT . '/includes/partials/empty-state.php';
    layout_public_end();
    exit;
}

$addresses = CustomerService::addresses();
if ($selectedAddressId <= 0 && $addresses !== []) {
    foreach ($addresses as $a) {
        if (!empty($a['is_default'])) {
            $selectedAddressId = (int) $a['id'];
            break;
        }
    }
    if ($selectedAddressId <= 0) {
        $selectedAddressId = (int) ($addresses[0]['id'] ?? 0);
    }
}

$summary = null;
$summaryError = '';
if ($selectedAddressId > 0) {
    $built = SubscriptionCheckoutService::subscribeCheckoutSummary($planId, $customerId, $selectedAddressId, $selectedSlot);
    if ($built['ok']) {
        $summary = (array) ($built['pricing'] ?? []);
    } else {
        $summaryError = (string) ($built['message'] ?? 'Could not calculate totals.');
    }
}

$skipPolicy = json_decode((string) ($planRow['skip_pause_policy_json'] ?? '{}'), true) ?: [];
$planPrice = (float) $card['price'];
$totalPayable = $summary !== null ? (float) ($summary['total_payable_inr'] ?? $planPrice) : $planPrice;

layout_public_start(['pageTitle' => 'Subscribe — ' . $card['name'] . ' — Veggie Tokri', 'activeNav' => 'home']);
?>
<div class="at-container py-8 md:py-12 max-w-xl">
    <a href="<?= Security::escape($base) ?>/subscriptions" class="text-sm font-semibold text-[var(--at-green)]">← All plans</a>
    <h1 class="at-h1 mt-4"><?= Security::escape($card['name']) ?></h1>
    <?php if ($card['description'] !== ''): ?>
        <p class="at-muted mt-2"><?= Security::escape($card['description']) ?></p>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="at-alert at-alert--error mt-4" role="alert"><?= Security::escape($error) ?></div>
    <?php endif; ?>
    <?php if ($summaryError !== ''): ?>
        <div class="at-alert at-alert--warning mt-4" role="alert"><?= Security::escape($summaryError) ?></div>
    <?php endif; ?>

    <div class="at-card mt-6">
        <div class="at-card__body grid gap-4">
            <form method="get" action="" class="grid gap-3">
                <input type="hidden" name="plan" value="<?= (int) $planId ?>">
                <div>
                    <label class="at-label" for="customer_address_id">Delivery address</label>
                    <?php if ($addresses === []): ?>
                        <p class="text-sm at-muted mt-1">Add a delivery address in your account before subscribing.</p>
                        <a href="<?= Security::escape($base) ?>/account#addresses" class="at-btn at-btn--secondary at-focusable mt-2 inline-flex">Manage addresses</a>
                    <?php else: ?>
                        <select id="customer_address_id" name="address_id" class="at-input at-focusable" required onchange="this.form.submit()">
                            <?php foreach ($addresses as $addr): ?>
                                <option value="<?= (int) $addr['id'] ?>" <?= $selectedAddressId === (int) $addr['id'] ? 'selected' : '' ?>>
                                    <?= Security::escape((string) ($addr['label'] ?? 'Address') . ' — ' . ($addr['line1'] ?? '') . ', ' . ($addr['pincode'] ?? '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="text-xs at-muted mt-1">Changing your address recalculates delivery charges on the server.</p>
                    <?php endif; ?>
                </div>
                <?php if (DeliveryConfig::slotsEnabled()): ?>
                    <?php $slots = DeliverySlotService::availableForCheckout(); ?>
                    <div>
                        <label class="at-label" for="delivery_slot">Preferred delivery slot</label>
                        <select id="delivery_slot" name="delivery_slot" class="at-input at-focusable" onchange="this.form.submit()">
                            <option value="">Choose a slot</option>
                            <?php foreach ($slots as $s): ?>
                                <option value="<?= Security::escape((string) $s['slug']) ?>" <?= $selectedSlot === (string) $s['slug'] ? 'selected' : '' ?>>
                                    <?= Security::escape((string) $s['label'] . ' · ' . ($s['time_range'] ?? $s['window'] ?? '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            </form>

            <dl class="at-summary-list">
                <div>
                    <dt>Plan price</dt>
                    <dd>
                        <?php if (!empty($card['compare_at_price'])): ?>
                            <span class="line-through at-muted text-sm"><?= Security::escape(catalogue_format_price((float) $card['compare_at_price'])) ?></span>
                            <span class="block font-extrabold"><?= Security::escape(catalogue_format_price($planPrice)) ?></span>
                            <?php if (!empty($card['compare_savings_inr'])): ?>
                                <span class="text-sm font-semibold" style="color: var(--at-green, #245c3a);">Save <?= Security::escape(catalogue_format_price((float) $card['compare_savings_inr'])) ?></span>
                            <?php endif; ?>
                        <?php else: ?>
                            <?= Security::escape(catalogue_format_price($planPrice)) ?>
                        <?php endif; ?>
                    </dd>
                </div>
                <div><dt>Scheduled deliveries</dt><dd><?= (int) $card['delivery_count'] ?> · <?= Security::escape($card['frequency_label']) ?></dd></div>
                <?php
                $policyMode = (string) ($summary['delivery_policy_mode'] ?? $card['delivery_policy_mode'] ?? 'included_in_plan');
                $netAllow = (float) ($summary['net_daily_product_allowance_inr'] ?? $card['daily_allowance_inr']);
                $grossAllow = (float) ($summary['gross_daily_allowance_inr'] ?? $card['gross_daily_allowance_inr'] ?? $netAllow);
                $deliveryTotal = (float) ($summary['delivery_charges_total_inr'] ?? 0);
                $perDelivery = (float) ($summary['per_delivery_customer_inr'] ?? 0);
                ?>
                <?php if ($summary !== null && $policyMode === 'collected_upfront'): ?>
                    <div><dt>Delivery charges</dt><dd><?= Security::escape(catalogue_format_price($deliveryTotal)) ?></dd></div>
                    <div><dt>Daily product allowance</dt><dd><?= Security::escape(catalogue_format_price($netAllow)) ?></dd></div>
                <?php elseif ($summary !== null && $policyMode === 'deduct_from_allowance'): ?>
                    <div><dt>Gross daily allowance</dt><dd><?= Security::escape(catalogue_format_price($grossAllow)) ?></dd></div>
                    <div><dt>Delivery deduction</dt><dd><?= Security::escape(catalogue_format_price($perDelivery)) ?> per delivery</dd></div>
                    <div><dt>Available product allowance</dt><dd><?= Security::escape(catalogue_format_price($netAllow)) ?> per delivery</dd></div>
                <?php elseif ($summary !== null): ?>
                    <div><dt>Delivery charges</dt><dd>Included</dd></div>
                    <div><dt>Daily product allowance</dt><dd><?= Security::escape(catalogue_format_price($netAllow)) ?></dd></div>
                <?php else: ?>
                    <div><dt>Daily product allowance</dt><dd><?= Security::escape(catalogue_format_price((float) $card['daily_allowance_inr'])) ?></dd></div>
                <?php endif; ?>
                <?php if ($summary !== null): ?>
                    <div><dt>Total payable</dt><dd class="text-xl font-extrabold"><?= Security::escape(catalogue_format_price($totalPayable)) ?></dd></div>
                <?php endif; ?>
                <div><dt>Unused allowance</dt><dd><?= Security::escape($card['unused_allowance_policy'] === 'carry_forward' ? 'Follows your purchased plan rules' : 'Does not roll over to the next delivery') ?></dd></div>
                <?php if (!empty($skipPolicy['max_skips'])): ?>
                    <div><dt>Skips allowed</dt><dd>Up to <?= (int) $skipPolicy['max_skips'] ?> (cutoff <?= (int) ($skipPolicy['skip_cutoff_hours'] ?? 18) ?>h before delivery)</dd></div>
                <?php endif; ?>
                <?php if (!empty($skipPolicy['pause_allowed'])): ?>
                    <div><dt>Pause</dt><dd>Available — extends your calendar end date</dd></div>
                <?php endif; ?>
            </dl>

            <div class="at-alert at-alert--info text-sm">
                <?= at_icon('info', 'w-5 h-5 flex-shrink-0') ?>
                <span>100% prepaid. Totals are calculated on our server. Activation happens only after successful payment verification.</span>
            </div>

            <form method="post" action="">
                <?= Csrf::field() ?>
                <input type="hidden" name="plan_id" value="<?= (int) $planId ?>">
                <input type="hidden" name="customer_address_id" value="<?= (int) $selectedAddressId ?>">
                <?php if ($selectedSlot !== ''): ?>
                    <input type="hidden" name="delivery_slot" value="<?= Security::escape($selectedSlot) ?>">
                <?php elseif (DeliveryConfig::slotsEnabled()): ?>
                    <input type="hidden" name="delivery_slot" value="">
                <?php endif; ?>
                <button type="submit" class="at-btn at-btn--primary at-btn--lg at-focusable at-btn--block mt-2"
                    <?= ($addresses === [] || $summary === null) ? 'disabled' : '' ?>>
                    <?= at_icon('lock', 'w-5 h-5') ?> Continue to payment
                </button>
            </form>
        </div>
    </div>
</div>
<?php layout_public_end(); ?>