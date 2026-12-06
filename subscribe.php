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
$selectedStart = isset($_GET['start_date']) && is_string($_GET['start_date']) ? trim($_GET['start_date']) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $planId = isset($_POST['plan_id']) ? (int) $_POST['plan_id'] : 0;
    $slotSlug = isset($_POST['delivery_slot']) && is_string($_POST['delivery_slot']) ? trim($_POST['delivery_slot']) : '';
    $selectedAddressId = isset($_POST['customer_address_id']) ? (int) $_POST['customer_address_id'] : 0;
    $addressId = isset($_POST['customer_address_id']) ? (int) $_POST['customer_address_id'] : 0;
    $startPost = isset($_POST['start_date']) && is_string($_POST['start_date']) ? trim($_POST['start_date']) : '';
    $result = SubscriptionCheckoutService::beginPurchase($planId, $customerId, $slotSlug, $addressId, $startPost);
    if (!$result['ok']) {
        $error = $result['message'] ?? 'Could not start subscription.';
        $selectedAddressId = $addressId;
        $selectedSlot = $slotSlug;
        $selectedStart = $startPost;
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
$candidates = [];
$slotOptions = [];
$startError = '';
$slotError = '';
$addressError = '';
$summary = null;
$summaryError = '';
$slotOk = !$slotsOn;
$selectedOption = null;
$effectiveStart = null;
$scheduleDates = [];

if ($selectedAddressId > 0) {
    $addrCheck = SubscriptionDeliveryPolicyService::validateCustomerAddress($customerId, $selectedAddressId);
    if (!$addrCheck['ok']) {
        $addressError = (string) ($addrCheck['message'] ?? 'This address cannot be used for delivery.');
    } else {
        $addrRow = (array) $addrCheck['address'];
        $candidates = SubscriptionStartDateService::candidates($planRow, $addrRow);
        $earliest = SubscriptionStartDateService::earliest($candidates);
        if ($selectedStart !== '') {
            $chk = SubscriptionStartDateService::resolve($planRow, $addrRow, $selectedStart);
            if ($chk['ok']) {
                $effectiveStart = $selectedStart;
            } else {
                $startError = (string) ($chk['message'] ?? 'Choose a valid start date.');
            }
        }
        $effectiveStart = $effectiveStart ?? $earliest;
        if ($effectiveStart !== null) {
            $scheduleDates = SubscriptionSlotService::scheduleDates($planRow, $effectiveStart);
            if ($slotsOn) {
                $slotOptions = SubscriptionSlotService::optionsForPlan($planRow, $addrRow, $scheduleDates);
                if ($selectedSlot !== '') {
                    $check = SubscriptionSlotService::validateSelection($planRow, $addrRow, $selectedSlot, $scheduleDates);
                    if ($check['ok']) {
                        $slotOk = true;
                        $selectedOption = $check['option'] ?? null;
                        $selectedSlot = (string) ($selectedOption['slug'] ?? $selectedSlot);
                    } else {
                        $slotError = (string) ($check['message'] ?? 'This delivery time is not available.');
                        $selectedSlot = '';
                    }
                }
            }
            $built = SubscriptionCheckoutService::subscribeCheckoutSummary($planId, $customerId, $selectedAddressId, $slotOk ? $selectedSlot : '', $effectiveStart);
            if ($built['ok']) {
                $summary = (array) ($built['pricing'] ?? []);
            } else {
                $summaryError = (string) ($built['message'] ?? 'Could not calculate totals.');
            }
        } else {
            $startError = $startError !== '' ? $startError : 'No start date is available in the next ' . SubscriptionStartDateService::windowDays() . ' days.';
        }
    }
}

$fmtDate = static fn (string $ymd, string $f = 'D, j M Y'): string => (new DateTimeImmutable($ymd, new DateTimeZone(SubscriptionScheduleGenerator::TZ)))->format($f);
$canContinue = $summary !== null && $addressError === '' && $summaryError === '' && $effectiveStart !== null && $scheduleDates !== []
    && $slotOk && (!$slotsOn || $selectedSlot !== '');
$planPrice = (float) $card['price'];
$totalPayable = $summary !== null ? (float) ($summary['total_payable_inr'] ?? $planPrice) : $planPrice;
$policyMode = (string) ($summary['delivery_policy_mode'] ?? $card['delivery_policy_mode'] ?? 'included_in_plan');
$freq = (string) ($plan['frequency_customer'] ?? $plan['frequency_label']);
$fmtP = static fn (float $v): string => catalogue_format_price($v);
$e = static fn (string $v): string => Security::escape($v);
$csrfField = Csrf::field();
$stepN = 0;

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
        <?php if ($error !== '' && $slotError === '' && $startError === ''): ?>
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
                    <h2 class="sc__h2" id="sc-addr-h"><span class="sc__n"><?= ++$stepN ?></span> Delivery address</h2>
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

                <section class="sc__step" aria-labelledby="sc-start-h">
                    <h2 class="sc__h2" id="sc-start-h"><span class="sc__n"><?= ++$stepN ?></span> Subscription start date</h2>
                    <?php if ($startError !== ''): ?>
                        <div class="at-alert at-alert--warning sc__alert" role="alert"><?= $e($startError) ?></div>
                    <?php endif; ?>
                    <?php if ($candidates === []): ?>
                        <p class="sc__muted"><?= $selectedAddressId > 0 && $addressError === '' ? 'No start dates are available right now.' : 'Select a serviceable delivery address to see start dates.' ?></p>
                    <?php else: ?>
                        <p class="sc__muted">Pick the day your first delivery should arrive. Your full schedule updates automatically.</p>
                        <div class="sc__dates-pick" role="radiogroup" aria-labelledby="sc-start-h">
                            <?php foreach ($candidates as $c):
                                $isSel = $effectiveStart === $c['ymd']; ?>
                                <label class="sc__date<?= $c['eligible'] ? '' : ' is-disabled' ?>">
                                    <input type="radio" name="start_date" value="<?= $e((string) $c['ymd']) ?>" <?= $isSel ? 'checked' : '' ?> <?= $c['eligible'] ? '' : 'disabled' ?> data-sc-auto aria-describedby="sc-d-<?= $e((string) $c['ymd']) ?>">
                                    <span class="sc__date-body">
                                        <span class="sc__date-wd"><?= $e((string) $c['weekday']) ?></span>
                                        <span class="sc__date-d"><?= $e((string) $c['day']) ?></span>
                                        <span class="sc__date-note" id="sc-d-<?= $e((string) $c['ymd']) ?>"><?= $e($c['eligible'] ? ($isSel ? 'Selected' : 'Available') : (string) $c['reason']) ?></span>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <?php if ($slotsOn): ?>
                    <section class="sc__step" aria-labelledby="sc-slot-h">
                        <h2 class="sc__h2" id="sc-slot-h"><span class="sc__n"><?= ++$stepN ?></span> Preferred delivery time</h2>
                        <p class="sc__muted">Choose your preferred delivery time once. We'll use this time for all your scheduled deliveries.</p>
                        <?php if ($slotError !== ''): ?>
                            <div class="at-alert at-alert--error sc__alert" role="alert"><?= $e($slotError) ?></div>
                        <?php endif; ?>
                        <?php if ($slotOptions === []): ?>
                            <p class="sc__muted"><?= $effectiveStart !== null && $addressError === '' ? 'No delivery time windows are configured right now.' : 'Choose an address and start date to see delivery times.' ?></p>
                        <?php else: ?>
                            <div class="sc__cards sc__cards--slots" role="radiogroup" aria-labelledby="sc-slot-h">
                                <?php foreach ($slotOptions as $o):
                                    $isSel = $selectedSlot !== '' && in_array($selectedSlot, (array) $o['members'], true) && $o['available']; ?>
                                    <label class="sc__card<?= $o['available'] ? '' : ' is-disabled' ?>">
                                        <input type="radio" name="delivery_slot" value="<?= $e((string) $o['slug']) ?>" <?= $isSel ? 'checked' : '' ?> <?= $o['available'] ? '' : 'disabled' ?> data-sc-auto aria-describedby="sc-slot-n-<?= (int) $o['id'] ?>">
                                        <span class="sc__card-body">
                                            <span class="sc__card-title"><?= at_icon('clock', 'w-4 h-4') ?> <?= $e((string) $o['name']) ?></span>
                                            <span class="sc__card-range"><?= $e((string) $o['time_range']) ?></span>
                                            <span class="sc__card-note<?= $o['available'] ? ($o['limited'] ? ' sc__card-note--warn' : ' sc__card-note--ok') : ' sc__card-note--bad' ?>" id="sc-slot-n-<?= (int) $o['id'] ?>"><?= $e($o['available'] ? ($o['limited'] ? 'Limited availability' : 'Available') : 'Unavailable — ' . (string) $o['reason']) ?></span>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <section class="sc__step" aria-labelledby="sc-sched-h">
                    <h2 class="sc__h2" id="sc-sched-h"><span class="sc__n"><?= ++$stepN ?></span> Your delivery schedule</h2>
                    <?php if ($scheduleDates === []): ?>
                        <p class="sc__muted">Choose an address and start date to see your schedule.</p>
                    <?php else: ?>
                        <dl class="sc__facts">
                            <div><dt>First delivery</dt><dd><?= $e($fmtDate($scheduleDates[0])) ?></dd></div>
                            <div><dt>Final delivery</dt><dd><?= $e($fmtDate($scheduleDates[count($scheduleDates) - 1])) ?></dd></div>
                            <div><dt>Total deliveries</dt><dd><?= count($scheduleDates) ?></dd></div>
                            <div><dt>Frequency</dt><dd><?= $e($freq) ?></dd></div>
                            <div class="sc__facts-wide"><dt>Preferred delivery time (every delivery)</dt><dd><?= $selectedOption ? $e((string) $selectedOption['name']) . ', ' . $e((string) $selectedOption['time_range']) : ($slotsOn ? '<span class="sc__muted">Choose a time above</span>' : 'Estimated on each delivery day') ?></dd></div>
                        </dl>
                        <details class="sc__more">
                            <summary>View all delivery dates</summary>
                            <ol class="sc__dates">
                                <?php foreach ($scheduleDates as $i => $d): ?>
                                    <li><span class="sc__dn"><?= $i + 1 ?></span><?= $e($fmtDate($d)) ?></li>
                                <?php endforeach; ?>
                            </ol>
                        </details>
                        <p class="sc__muted">Dates are generated from your start date and the plan's schedule, and confirmed after payment.</p>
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
                        <input type="hidden" name="start_date" value="<?= $e((string) ($effectiveStart ?? '')) ?>">
                        <input type="hidden" name="delivery_slot" value="<?= $e($slotsOn ? $selectedSlot : '') ?>">
                        <button type="submit" class="at-btn at-btn--primary at-btn--lg at-btn--block at-focusable" <?= $canContinue ? '' : 'disabled aria-disabled="true"' ?>><?= at_icon('lock', 'w-5 h-5') ?> Continue to payment</button>
                        <?php if (!$canContinue && $addressError === '' && $slotsOn && $selectedSlot === '' && $slotError === '' && $effectiveStart !== null): ?>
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
  var seq = 0, ctrl = null;
  function pending(on) {
    root.classList.toggle('is-loading', on);
    if (on) { root.setAttribute('aria-busy', 'true'); } else { root.removeAttribute('aria-busy'); }
    var b = root.querySelector('[data-sc-pay] button[type=submit]');
    if (b && on) { b.disabled = true; b.setAttribute('aria-disabled', 'true'); }
  }
  function swap(url) {
    var mine = ++seq;
    if (ctrl) { ctrl.abort(); }
    ctrl = window.AbortController ? new AbortController() : null;
    pending(true);
    fetch(url, { credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined }).then(function (r) { return r.text(); }).then(function (html) {
      if (mine !== seq) { return; }
      var doc = new DOMParser().parseFromString(html, 'text/html');
      var next = doc.getElementById('sc-root');
      if (!next) { window.location.href = url; return; }
      root.innerHTML = next.innerHTML;
      history.replaceState(null, '', url);
      pending(false);
    }).catch(function (err) {
      if (mine !== seq || (err && err.name === 'AbortError')) { return; }
      window.location.href = url;
    });
  }
  root.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!t.matches || !t.matches('[data-sc-auto]')) { return; }
    var form = t.form, p = new URLSearchParams(new FormData(form));
    swap(form.getAttribute('action') + '?' + p.toString());
  });
  root.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f.matches || !f.matches('[data-sc-pay]')) { return; }
    if (root.classList.contains('is-loading') || f.getAttribute('data-submitting')) { ev.preventDefault(); return; }
    f.setAttribute('data-submitting', '1');
    var b = f.querySelector('button[type=submit]');
    if (b) { b.disabled = true; b.setAttribute('aria-busy', 'true'); b.textContent = 'Starting secure payment…'; }
  });
  window.addEventListener('pageshow', function (ev) { if (ev.persisted) { window.location.reload(); } });
})();
</script>
<?php layout_public_end(); ?>
