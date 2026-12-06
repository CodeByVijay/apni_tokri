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
    $selectedAddressId = isset($_POST['customer_address_id']) ? (int) $_POST['customer_address_id'] : 0;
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
$plan = null;
if ($planId > 0 && Install::isSchemaReady()) {
    $planRow = SubscriptionPlanRepository::find($planId);
    if ($planRow !== null && !empty($planRow['is_active'])) {
        $card = SubscriptionCheckoutService::publicPlanCard($planRow);
        $found = SubscriptionStorefrontService::publishedPlanWithPeers($planId);
        $plan = $found['plan'] ?? null;
    }
}

if ($card === null || $plan === null) {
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
$selectedAddress = null;
foreach ($addresses as $a) {
    if ((int) $a['id'] === $selectedAddressId) {
        $selectedAddress = $a;
        break;
    }
}
if ($selectedAddress === null && $addresses !== []) {
    foreach ($addresses as $a) {
        if (!empty($a['is_default'])) {
            $selectedAddress = $a;
            break;
        }
    }
    $selectedAddress = $selectedAddress ?? $addresses[0];
}
$selectedAddressId = $selectedAddress !== null ? (int) $selectedAddress['id'] : 0;

$slotsOn = DeliveryConfig::slotsEnabled();
$slotOptions = [];
$slotAttempted = $selectedSlot !== '';
$slotError = '';
$slotOk = !$slotsOn;
$selectedOption = null;
$addressError = '';
$summary = null;
$summaryError = '';

if ($selectedAddressId > 0) {
    $addrCheck = SubscriptionDeliveryPolicyService::validateCustomerAddress($customerId, $selectedAddressId);
    if (!$addrCheck['ok']) {
        $addressError = (string) ($addrCheck['message'] ?? 'This address cannot be used for delivery.');
    } elseif ($slotsOn) {
        $slotOptions = SubscriptionSlotService::optionsForPlan($planRow, (array) $addrCheck['address']);
        if ($slotAttempted) {
            $check = SubscriptionSlotService::validateSelection($planRow, (array) $addrCheck['address'], $selectedSlot);
            if ($check['ok']) {
                $slotOk = true;
                $selectedOption = $check['option'] ?? null;
            } else {
                $slotError = (string) ($check['message'] ?? 'This delivery time is not available.');
                $selectedSlot = '';
            }
        }
    }
    if ($addressError === '') {
        $built = SubscriptionCheckoutService::subscribeCheckoutSummary($planId, $customerId, $selectedAddressId, $slotOk ? $selectedSlot : '');
        if ($built['ok']) {
            $summary = (array) ($built['pricing'] ?? []);
        } else {
            $summaryError = (string) ($built['message'] ?? 'Could not calculate totals.');
        }
    }
}

$scheduleDates = SubscriptionSlotService::scheduleDates($planRow);
$fmtDate = static fn (string $ymd, string $f = 'D, j M Y'): string => (new DateTimeImmutable($ymd, new DateTimeZone(SubscriptionScheduleGenerator::TZ)))->format($f);
$canContinue = $summary !== null && $addressError === '' && $summaryError === '' && $slotOk && ($slotsOn ? $selectedSlot !== '' : true) && $scheduleDates !== [];
$planPrice = (float) $card['price'];
$totalPayable = $summary !== null ? (float) ($summary['total_payable_inr'] ?? $planPrice) : $planPrice;
$policyMode = (string) ($summary['delivery_policy_mode'] ?? $card['delivery_policy_mode'] ?? 'included_in_plan');
$freq = (string) ($plan['frequency_customer'] ?? $plan['frequency_label']);
$fmtP = static fn (float $v): string => catalogue_format_price($v);
$e = static fn (string $v): string => Security::escape($v);
$csrfField = Csrf::field();

layout_public_start(['pageTitle' => 'Subscribe — ' . $card['name'] . ' — Veggie Tokri', 'activeNav' => 'home']);
?>
<link rel="stylesheet" href="<?= $e(asset_url('assets/css/subscription-checkout.css')) ?>">
<div class="at-container sc">
    <nav class="at-breadcrumb sc__crumbs" aria-label="Breadcrumb">
        <a href="<?= $e($base) ?>/subscriptions">Subscriptions</a><span class="sep">/</span>
        <a href="<?= $e((string) $plan['url']) ?>"><?= $e((string) $card['name']) ?></a><span class="sep">/</span>
        <span aria-current="page">Checkout</span>
    </nav>
    <h1 class="sc__title">Confirm your subscription</h1>
    <p class="sc__sub">Choose where and when we deliver, then review your total. You pay on the next step.</p>

    <div id="sc-root" data-sc-root>
        <?php if ($error !== '' && $slotError === ''): ?>
            <div class="at-alert at-alert--error sc__alert" role="alert"><?= $e($error) ?></div>
        <?php endif; ?>

        <div class="sc__grid">
            <form method="get" action="<?= $e($base) ?>/subscribe" id="sc-form" class="sc__main" data-sc-form>
                <input type="hidden" name="plan" value="<?= (int) $planId ?>">
                <?php if ($isRenewFlow): ?>
                    <input type="hidden" name="renew" value="1">
                    <input type="hidden" name="nonce" value="<?= $e((string) ($_GET['nonce'] ?? '')) ?>">
                <?php endif; ?>

                <section class="sc__step" aria-labelledby="sc-addr-h">
                    <h2 class="sc__h2" id="sc-addr-h"><span class="sc__n">1</span> Delivery address</h2>
                    <?php if ($addresses === []): ?>
                        <p class="sc__muted">Add a delivery address in your account before subscribing.</p>
                        <a href="<?= $e($base) ?>/account#addresses" class="at-btn at-btn--secondary at-focusable">Manage addresses</a>
                    <?php else: ?>
                        <div class="sc__cards" role="radiogroup" aria-labelledby="sc-addr-h">
                            <?php foreach ($addresses as $addr):
                                $aid = (int) $addr['id'];
                                $sel = $aid === $selectedAddressId; ?>
                                <label class="sc__card">
                                    <input type="radio" name="address_id" value="<?= $aid ?>" <?= $sel ? 'checked' : '' ?> data-sc-auto>
                                    <span class="sc__card-body">
                                        <span class="sc__card-title"><?= at_icon('pin', 'w-4 h-4') ?> <?= $e((string) ($addr['label'] ?? 'Address')) ?><?= !empty($addr['is_default']) ? ' <em>Default</em>' : '' ?></span>
                                        <span class="sc__card-text"><?= $e(trim(implode(', ', array_filter([(string) ($addr['line1'] ?? ''), (string) ($addr['line2'] ?? ''), (string) ($addr['city'] ?? '')])) . ' ' . (string) ($addr['pincode'] ?? ''))) ?></span>
                                        <?php if ($sel && $addressError !== ''): ?>
                                            <span class="sc__card-note sc__card-note--bad"><?= $e($addressError) ?></span>
                                        <?php endif; ?>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="sc__muted"><a href="<?= $e($base) ?>/account#addresses">Manage addresses</a> · Delivery charges are recalculated on our server when you change address.</p>
                    <?php endif; ?>
                </section>

                <?php if ($slotsOn): ?>
                    <section class="sc__step" aria-labelledby="sc-slot-h">
                        <h2 class="sc__h2" id="sc-slot-h"><span class="sc__n">2</span> Preferred delivery time</h2>
                        <p class="sc__muted">We aim to deliver in this time window on every scheduled delivery day. It applies to all <?= (int) $card['delivery_count'] ?> deliveries.</p>
                        <?php if ($slotError !== ''): ?>
                            <div class="at-alert at-alert--error sc__alert" role="alert"><?= $e($slotError) ?></div>
                        <?php endif; ?>
                        <?php if ($slotOptions === []): ?>
                            <p class="sc__muted"><?= $selectedAddressId > 0 && $addressError === '' ? 'No delivery time windows are configured right now.' : 'Select a serviceable delivery address to see delivery times.' ?></p>
                        <?php else: ?>
                            <div class="sc__cards sc__cards--slots" role="radiogroup" aria-labelledby="sc-slot-h">
                                <?php foreach ($slotOptions as $o):
                                    $isSel = $selectedSlot === $o['slug'] && $o['available']; ?>
                                    <label class="sc__card<?= $o['available'] ? '' : ' is-disabled' ?>">
                                        <input type="radio" name="delivery_slot" value="<?= $e((string) $o['slug']) ?>" <?= $isSel ? 'checked' : '' ?> <?= $o['available'] ? '' : 'disabled' ?> data-sc-auto aria-describedby="sc-slot-n-<?= (int) $o['id'] ?>">
                                        <span class="sc__card-body">
                                            <span class="sc__card-title"><?= at_icon('clock', 'w-4 h-4') ?> <?= $e((string) $o['time_range']) ?></span>
                                            <span class="sc__card-text"><?= $e((string) $o['name']) ?></span>
                                            <span class="sc__card-note<?= $o['available'] ? ($o['limited'] ? ' sc__card-note--warn' : ' sc__card-note--ok') : ' sc__card-note--bad' ?>" id="sc-slot-n-<?= (int) $o['id'] ?>"><?= $e($o['available'] ? ($o['limited'] ? 'Limited availability' : 'Available') : 'Unavailable — ' . (string) $o['reason']) ?></span>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <section class="sc__step" aria-labelledby="sc-sched-h">
                    <h2 class="sc__h2" id="sc-sched-h"><span class="sc__n"><?= $slotsOn ? '3' : '2' ?></span> Your delivery schedule</h2>
                    <?php if ($scheduleDates === []): ?>
                        <p class="sc__muted">The schedule could not be calculated for this plan. Please contact support.</p>
                    <?php else: ?>
                        <dl class="sc__facts">
                            <div><dt>First delivery</dt><dd><?= $e($fmtDate($scheduleDates[0])) ?></dd></div>
                            <div><dt>Preferred time (every delivery)</dt><dd><?= $selectedOption ? $e((string) $selectedOption['time_range']) . '<small>' . $e((string) $selectedOption['name']) . '</small>' : ($slotsOn ? '<span class="sc__muted">Choose a time above</span>' : 'Estimated on each delivery day') ?></dd></div>
                            <div><dt>Frequency</dt><dd><?= $e($freq) ?></dd></div>
                            <div><dt>Deliveries</dt><dd><?= (int) $card['delivery_count'] ?>, last on <?= $e($fmtDate($scheduleDates[count($scheduleDates) - 1], 'D, j M')) ?></dd></div>
                        </dl>
                        <details class="sc__more">
                            <summary>View all delivery dates</summary>
                            <ol class="sc__dates">
                                <?php foreach ($scheduleDates as $i => $d): ?>
                                    <li><span class="sc__dn"><?= $i + 1 ?></span><?= $e($fmtDate($d)) ?></li>
                                <?php endforeach; ?>
                            </ol>
                        </details>
                        <p class="sc__muted">Dates start tomorrow and are confirmed after payment and address verification.</p>
                    <?php endif; ?>
                </section>
                <noscript><button type="submit" class="at-btn at-btn--secondary">Update</button></noscript>
            </form>

            <aside class="sc__summary" aria-label="Order summary">
                <div class="sc__summary-card">
                    <h2 class="sc__summary-name"><?= $e((string) $card['name']) ?></h2>
                    <ul class="sc__benefits">
                        <li><?= at_icon('calendar', 'w-4 h-4') ?><span><?= (int) $card['delivery_count'] ?> deliveries · <?= $e($freq) ?></span></li>
                        <li><?= at_icon('leaf', 'w-4 h-4') ?><span><?= $e((string) $plan['veg_line']) ?></span></li>
                        <li><?= at_icon('wallet', 'w-4 h-4') ?><span><?= $e((string) $plan['extra_line']) ?></span></li>
                        <li><?= at_icon('basket', 'w-4 h-4') ?><span>We prepare each basket for you. Customize before the <?= (int) ($plan['selection_cutoff_hours'] ?? 18) ?>-hour cutoff.</span></li>
                    </ul>

                    <?php if ($summaryError !== '' && $addressError === ''): ?>
                        <div class="at-alert at-alert--warning sc__alert" role="alert"><?= $e($summaryError) ?></div>
                    <?php endif; ?>

                    <dl class="sc__pay">
                        <div>
                            <dt>Plan fee</dt>
                            <dd>
                                <?php if (!empty($card['compare_at_price'])): ?><s class="sc__muted"><?= $e($fmtP((float) $card['compare_at_price'])) ?></s> <?php endif; ?>
                                <?= $e($fmtP($planPrice)) ?>
                                <?php if (!empty($card['compare_savings_inr'])): ?><small class="sc__save">You save <?= $e($fmtP((float) $card['compare_savings_inr'])) ?></small><?php endif; ?>
                            </dd>
                        </div>
                        <?php if ($summary !== null): ?>
                            <?php if ($policyMode === 'collected_upfront'): ?>
                                <div><dt>Delivery charges</dt><dd><?= $e($fmtP((float) $summary['delivery_charges_total_inr'])) ?><small><?= (int) $summary['delivery_count'] ?> × <?= $e($fmtP((float) $summary['per_delivery_customer_inr'])) ?></small></dd></div>
                            <?php elseif ($policyMode === 'deduct_from_allowance'): ?>
                                <div><dt>Delivery charges</dt><dd>From your allowance<small><?= $e($fmtP((float) $summary['per_delivery_customer_inr'])) ?> per delivery; <?= $e($fmtP((float) $summary['net_daily_product_allowance_inr'])) ?> left for vegetables</small></dd></div>
                            <?php else: ?>
                                <div><dt>Delivery charges</dt><dd>Included</dd></div>
                            <?php endif; ?>
                        <?php endif; ?>
                        <div class="sc__total"><dt>Total payable now</dt><dd><?= $summary !== null ? $e($fmtP($totalPayable)) : '—' ?></dd></div>
                    </dl>
                    <p class="sc__muted">One-time prepaid payment. Vegetables above your allowance are paid separately. Totals are calculated on our server and activation happens only after payment is verified.</p>

                    <form method="post" action="<?= $e($base) ?>/subscribe" data-sc-pay>
                        <?= $csrfField ?>
                        <input type="hidden" name="plan_id" value="<?= (int) $planId ?>">
                        <input type="hidden" name="customer_address_id" value="<?= (int) $selectedAddressId ?>">
                        <input type="hidden" name="delivery_slot" value="<?= $e($slotsOn ? $selectedSlot : '') ?>">
                        <button type="submit" class="at-btn at-btn--primary at-btn--lg at-btn--block at-focusable" <?= $canContinue ? '' : 'disabled aria-disabled="true"' ?>><?= at_icon('lock', 'w-5 h-5') ?> Continue to payment</button>
                        <?php if (!$canContinue && $addressError === '' && $slotsOn && $selectedSlot === '' && $slotError === ''): ?>
                            <p class="sc__hint">Choose your preferred delivery time to continue.</p>
                        <?php endif; ?>
                    </form>
                </div>
            </aside>
        </div>
    </div>
</div>
<script <?= Security::cspNonceAttr() ?>>
(function () {
  var root = document.getElementById('sc-root');
  if (!root || !window.fetch) { return; }
  var busy = false;
  function swap(url, push) {
    busy = true;
    root.classList.add('is-loading');
    root.setAttribute('aria-busy', 'true');
    fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
      var doc = new DOMParser().parseFromString(html, 'text/html');
      var next = doc.getElementById('sc-root');
      if (!next) { window.location.href = url; return; }
      root.innerHTML = next.innerHTML;
      if (push) { history.replaceState(null, '', url); }
    }).catch(function () { window.location.href = url; }).then(function () {
      busy = false;
      root.classList.remove('is-loading');
      root.removeAttribute('aria-busy');
    });
  }
  root.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!t.matches || !t.matches('[data-sc-auto]') || busy) { return; }
    var form = t.form, p = new URLSearchParams(new FormData(form));
    if (t.name === 'address_id') { p.delete('delivery_slot'); }
    swap(form.getAttribute('action') + '?' + p.toString(), true);
  });
  root.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f.matches || !f.matches('[data-sc-pay]')) { return; }
    if (busy || f.getAttribute('data-submitting')) { ev.preventDefault(); return; }
    f.setAttribute('data-submitting', '1');
    var b = f.querySelector('button[type=submit]');
    if (b) { b.disabled = true; b.setAttribute('aria-busy', 'true'); b.textContent = 'Starting secure payment…'; }
  });
  window.addEventListener('pageshow', function (ev) { if (ev.persisted) { window.location.reload(); } });
})();
</script>
<?php layout_public_end(); ?>
