<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

Security::sendSecurityHeaders(Security::isHttps());

$base = url_base();
$slug = isset($_GET['slug']) && is_string($_GET['slug']) ? trim($_GET['slug']) : '';
$planId = SubscriptionStorefrontService::planIdFromSlug($slug);
$found = $planId > 0 ? SubscriptionStorefrontService::publishedPlanWithPeers($planId) : null;

if ($found === null) {
    http_response_code(404);
    layout_public_start(['pageTitle' => 'Plan not available — Veggie Tokri', 'activeNav' => 'home']);
    $emptyTitle = 'Plan not available';
    $emptyMessage = 'This subscription plan is not published or does not exist.';
    $emptyActionHref = $base . '/subscriptions';
    $emptyActionLabel = 'View all plans';
    require APNI_TOKRI_ROOT . '/includes/partials/empty-state.php';
    layout_public_end();
    exit;
}

/** @var array<string, mixed> $plan */
$plan = $found['plan'];
$peers = $found['plans'];
if ($slug !== (string) $plan['slug']) {
    header('Location: ' . $plan['url'], true, 301);
    exit;
}

$fmt = static fn (float $v): string => catalogue_format_price($v);
$e = static fn (string $s): string => Security::escape($s);
$price = (float) $plan['price'];
$compare = $plan['compare_at_price'] ?? null;
$showCompare = $compare !== null && (float) $compare > $price;
$count = (int) $plan['delivery_count'];
$calDays = (int) $plan['calendar_duration_days'];
$freq = (string) ($plan['frequency_customer'] ?? $plan['frequency_label']);
$mode = (string) $plan['delivery_policy_mode'];
$allowance = (float) $plan['allowance_per_basket'];
$payable = $plan['payable_now'];
$cutoff = (int) ($plan['selection_cutoff_hours'] ?? 18);
$maxSkips = (int) ($plan['max_skips'] ?? 0);
$skipCutoff = (int) ($plan['skip_cutoff_hours'] ?? 18);
$pauseAllowed = !empty($plan['pause_allowed']);
$carry = (string) ($plan['unused_allowance_policy'] ?? 'expire') === 'carry_forward';
$sched = SubscriptionStorefrontService::schedulePreview($plan);
$termsUrl = CmsPageService::publicPageUrl('subscription-terms');
$continueUrl = $base . '/subscribe?plan=' . (int) $plan['id'];
$loggedIn = CustomerService::isLoggedIn();
$peerOthers = array_values(array_filter($peers, static fn (array $p): bool => (int) $p['id'] !== (int) $plan['id']));
$deliveryPending = $payable === null;
$payableText = $payable !== null ? $fmt((float) $payable) : $fmt($price);
$deliveryNote = $mode === SubscriptionDeliveryPolicyService::MODE_DEDUCT ? 'delivery is taken from your allowance, not added' : '+ delivery charges calculated at checkout';
$payableNote = $deliveryPending ? $deliveryNote : ($plan['delivery_total_upfront'] > 0 ? 'includes ' . $fmt((float) $plan['delivery_total_upfront']) . ' delivery' : 'one-time payment');

$benefits = [
    ['calendar', $count . ' ' . ($count === 1 ? 'delivery' : 'deliveries'), $freq . ', valid for ' . $calDays . ' days from your start date.'],
    ['leaf', 'Freshly prepared vegetables', 'Your baskets are prepared for each delivery. No daily ordering.'],
    ['wallet', $allowance > 0 ? 'Up to ' . $fmt($allowance) . ' covered per basket' : 'Vegetables billed separately', (string) $plan['veg_line'] . '.'],
    ['tag', 'What is extra', (string) $plan['extra_line'] . '.'],
    ['truck', 'Delivery charges', (string) $plan['delivery_line'] . '.'],
    ['basket', 'Automatic baskets', 'We suggest a standard selection for every delivery date.'],
    ['refresh', 'Customize if you wish', 'Change an upcoming basket up to ' . $cutoff . ' hours before delivery.'],
];

$faqs = [
    ['Do I need to order vegetables every day?', 'No. We prepare a basket for each delivery automatically. Open Customize in your subscription only when you want a different selection.'],
    ['When do deliveries start and which days are included?', 'Deliveries run ' . strtolower($freq) . ', with ' . $count . ' deliveries within ' . $calDays . ' days of your start date. The dates above are illustrative; your confirmed dates are set after payment and address verification. We do not promise a same-day start.'],
    ['Can I customize my basket?', 'Yes. You can change the vegetables in any upcoming basket until ' . $cutoff . ' hours before delivery. If you do nothing, we prepare the standard selection.'],
    ['What if a vegetable is unavailable?', 'If an item cannot be supplied, we propose an alternative for you to review. We never swap items silently, and nothing is charged without your knowledge.'],
    ['What if I add more than my allowance?', $allowance > 0
        ? 'Items above ' . $fmt($allowance) . ' per basket are paid separately' . (!empty($plan['over_allowance_requires_approval']) ? ' and need your approval first' : '') . '. The additional amount is shown to you before you pay it.'
        : 'Vegetables are charged separately for each basket. The amount is shown to you before you pay it.'],
    ['What happens to unused allowance?', $allowance <= 0 ? 'This plan has no vegetable allowance, so there is nothing to carry over.' : ($carry
        ? 'Unused allowance follows the plan rules you purchased. It is never paid out as cash.'
        : 'Each basket has its own ' . $fmt($allowance) . ' allowance. Anything unused does not roll over to the next delivery and is not paid out as cash.')],
    ['Can I skip or pause deliveries?', ($maxSkips > 0
        ? 'You can skip up to ' . $maxSkips . ' ' . ($maxSkips === 1 ? 'delivery' : 'deliveries') . ', at least ' . $skipCutoff . ' hours before the scheduled delivery.'
        : 'Skipping is not available on this plan.') . ' ' . ($pauseAllowed ? 'You can also pause the subscription; remaining deliveries resume when you unpause.' : 'Pausing is not available on this plan.')],
    ['What if a delivery is missed?', 'Delivery credits and refund status for affected deliveries appear on your subscription page. Outcomes follow the subscription terms.'],
    ['Can I change my delivery address?', 'You choose your delivery address when you subscribe, and delivery charges are calculated for it. For changes after purchase, please contact the store.'],
    ['Can I cancel, and how do refunds work?', 'You can request cancellation from your subscription page. The team reviews it before your subscription ends, and any refund goes back to your original payment based on unused deliveries' . ($termsUrl !== null ? ' — see the <a href="' . $e($termsUrl) . '">subscription terms</a>.' : '. Contact the store for details.')],
    ['Will I be charged again automatically?', 'No. This is a one-time prepaid payment. Renewal is optional and starts only when you choose it.'],
];

layout_public_start([
    'pageTitle' => (string) $plan['name'] . ' — Subscription — Veggie Tokri',
    'metaDescription' => (string) $plan['tagline'] . ' ' . $count . ' deliveries, ' . $payableText . ' one-time payment.',
    'activeNav' => 'home',
]);
?>
<link rel="stylesheet" href="<?= $e(asset_url('assets/css/subscription-storefront.css')) ?>">
<div class="at-sp">
    <div class="at-container">
        <nav class="at-breadcrumb at-sp__crumbs" aria-label="Breadcrumb">
            <a href="<?= $e($base) ?>/">Home</a><span class="sep">/</span>
            <a href="<?= $e($base) ?>/subscriptions">Subscriptions</a><span class="sep">/</span>
            <span aria-current="page"><?= $e((string) $plan['name']) ?></span>
        </nav>

        <div class="at-sp__layout">
            <!-- A. Hero -->
            <header class="at-sp__hero">
                <?php if (!empty($plan['badge'])): ?>
                    <p class="at-sub-card__badge"><?= at_icon('sparkle', 'w-4 h-4') ?><span><?= $e((string) $plan['badge']) ?></span></p>
                <?php endif; ?>
                <p class="at-sp__eyebrow"><?= $count ?> <?= $count === 1 ? 'delivery' : 'deliveries' ?> · <?= $e($freq) ?></p>
                <h1 class="at-sp__title"><?= $e((string) $plan['name']) ?></h1>
                <p class="at-sp__headline"><?= $e((string) $plan['tagline']) ?></p>
                <?php if ((string) $plan['description'] !== ''): ?>
                    <p class="at-sp__desc"><?= $e((string) $plan['description']) ?></p>
                <?php endif; ?>
                <div class="at-sp__price-line">
                    <span class="at-sub-card__price"><?= $e($fmt($price)) ?></span>
                    <?php if ($showCompare): ?>
                        <s class="at-sub-card__compare"><span class="sr-only">Regular price </span><?= $e($fmt((float) $compare)) ?></s>
                        <?php if (!empty($plan['compare_savings_inr'])): ?>
                            <span class="at-sub-card__save">Save <?= $e($fmt((float) $plan['compare_savings_inr'])) ?></span>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
                <p class="at-sub-card__ppd"><strong><?= $e($fmt((float) $plan['price_per_delivery'])) ?></strong> plan price per delivery · <?= $e((string) $plan['payment_line']) ?></p>
                <ul class="at-sp__hero-points">
                    <li><?= at_icon('check', 'w-4 h-4') ?><?= $e((string) $plan['veg_line']) ?></li>
                    <li><?= at_icon('check', 'w-4 h-4') ?><?= $e((string) $plan['extra_line']) ?></li>
                    <li><?= at_icon('check', 'w-4 h-4') ?><?= $e((string) $plan['delivery_line']) ?></li>
                </ul>
                <?php if ($peerOthers !== []): ?>
                    <p class="at-sp__switch"><a href="#compare">Compare with other plans</a></p>
                <?php endif; ?>
            </header>

            <!-- Purchase summary (sticky on desktop) -->
            <aside class="at-sp__summary" aria-label="Purchase summary">
                <div class="at-sp__summary-card">
                    <p class="at-sp__summary-plan"><?= $e((string) $plan['name']) ?></p>
                    <p class="at-sp__summary-meta"><?= $count ?> <?= $count === 1 ? 'delivery' : 'deliveries' ?> · <?= $e($freq) ?></p>
                    <p class="at-sp__summary-label"><?= $deliveryPending ? 'Plan price' : 'Total payable now' ?></p>
                    <p class="at-sp__summary-amount"><?= $e($payableText) ?></p>
                    <p class="at-sp__summary-note"><?= $e($payableNote) ?></p>
                    <ul class="at-sp__summary-list">
                        <li><?= at_icon('wallet', 'w-4 h-4') ?><span><?= $e((string) $plan['extra_line']) ?></span></li>
                        <li><?= at_icon('truck', 'w-4 h-4') ?><span><?= $e((string) $plan['delivery_short']) ?></span></li>
                    </ul>
                    <a href="<?= $e($continueUrl) ?>" class="at-btn at-btn--primary at-btn--lg at-btn--block at-focusable" data-sub-continue>Continue to subscribe</a>
                    <p class="at-sub-card__reassure">Review your plan before payment.<?= $loggedIn ? '' : ' You will log in and choose your address next.' ?></p>
                </div>
            </aside>

            <!-- B. What you get -->
            <section class="at-sp__section" aria-labelledby="sp-get">
                <h2 class="at-sp__h2" id="sp-get">What you get</h2>
                <ul class="at-sp__cards">
                    <?php foreach ($benefits as [$icon, $title, $text]): ?>
                        <li class="at-sp__benefit">
                            <span class="at-sub-offer__tile"><?= at_icon($icon, 'w-5 h-5') ?></span>
                            <span><strong><?= $e($title) ?></strong><small><?= $e($text) ?></small></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>

            <!-- C. How it works -->
            <section class="at-sp__section" aria-labelledby="sp-how">
                <h2 class="at-sp__h2" id="sp-how">How it works</h2>
                <ol class="at-sp__steps">
                    <li><span class="at-sp__step-n">1</span><span><strong>Choose your plan</strong><small>Review everything here, then continue.</small></span></li>
                    <li><span class="at-sp__step-n">2</span><span><strong>Confirm your address</strong><small>Log in, pick your delivery address<?= DeliveryConfig::slotsEnabled() ? ' and slot' : '' ?>, and check your total.</small></span></li>
                    <li><span class="at-sp__step-n">3</span><span><strong>Receive your baskets</strong><small>Pay once. We prepare and deliver on your schedule.</small></span></li>
                </ol>
            </section>

            <!-- D. Delivery schedule -->
            <section class="at-sp__section" aria-labelledby="sp-sched">
                <h2 class="at-sp__h2" id="sp-sched">Your delivery schedule</h2>
                <dl class="at-sp__facts">
                    <div><dt>Frequency</dt><dd><?= $e($freq) ?></dd></div>
                    <div><dt>Deliveries</dt><dd><?= $count ?></dd></div>
                    <div><dt>Plan validity</dt><dd><?= $calDays ?> days</dd></div>
                    <?php if ($sched['start'] !== null): ?>
                        <div><dt>Expected start</dt><dd><?= $e((string) $sched['start']) ?></dd></div>
                        <div><dt>Expected final delivery</dt><dd><?= $e((string) $sched['end']) ?></dd></div>
                    <?php endif; ?>
                </dl>
                <?php if ($sched['first'] !== []): ?>
                    <ol class="at-sp__timeline">
                        <?php foreach ($sched['first'] as $i => $d): ?>
                            <li><span class="at-sp__tl-n"><?= $i + 1 ?></span><?= $e((string) $d['label']) ?></li>
                        <?php endforeach; ?>
                        <?php if (count($sched['all']) > count($sched['first'])): ?>
                            <li class="at-sp__tl-more">+ <?= count($sched['all']) - count($sched['first']) ?> more</li>
                        <?php endif; ?>
                    </ol>
                    <?php if (count($sched['all']) > count($sched['first'])): ?>
                        <details class="at-sp__more">
                            <summary>View complete delivery schedule</summary>
                            <ol class="at-sp__alldates">
                                <?php foreach ($sched['all'] as $i => $d): ?>
                                    <li><span class="at-sp__tl-n"><?= $i + 1 ?></span><?= $e((string) $d['label']) ?></li>
                                <?php endforeach; ?>
                            </ol>
                        </details>
                    <?php endif; ?>
                    <p class="at-sp__note"><?= at_icon('info', 'w-4 h-4') ?><span>These dates are illustrative, based on starting tomorrow. Your confirmed dates are set after payment and address verification.</span></p>
                <?php endif; ?>
            </section>

            <!-- E. Basket contents and flexibility -->
            <section class="at-sp__section" aria-labelledby="sp-flex">
                <h2 class="at-sp__h2" id="sp-flex">Basket contents and flexibility</h2>
                <ul class="at-sp__flex">
                    <li><strong>How baskets are prepared.</strong> We prepare a standard selection for every delivery date, so you do not have to order daily.</li>
                    <li><strong>Customization.</strong> Change what is in an upcoming basket until <?= $cutoff ?> hours before delivery. Up to <?= (int) ($plan['max_line_items'] ?? 10) ?> items per basket.</li>
                    <li><strong>If a product is unavailable.</strong> We propose an alternative for you to review. Items are never swapped silently.</li>
                    <li><strong>Additional products.</strong> <?= $allowance > 0 ? 'You can add items beyond ' . $e($fmt($allowance)) . '. The extra amount is paid separately' . (!empty($plan['over_allowance_requires_approval']) ? ' and needs your approval.' : '.') : 'Vegetables are paid separately for each basket.' ?></li>
                    <li><strong>Unused allowance.</strong> <?= $allowance <= 0 ? 'This plan has no vegetable allowance.' : ($carry ? 'It follows the plan rules you purchased and is never paid out as cash.' : 'It does not roll over to the next delivery and is not paid out as cash.') ?></li>
                </ul>
            </section>

            <!-- F. Pricing breakdown -->
            <section class="at-sp__section" aria-labelledby="sp-price">
                <h2 class="at-sp__h2" id="sp-price">Transparent pricing</h2>
                <dl class="at-sp__breakdown">
                    <div><dt>Plan fee</dt><dd><?= $e($fmt($price)) ?></dd></div>
                    <div><dt>Vegetables covered by the plan fee</dt><dd><?= $allowance > 0 ? 'Up to ' . $e($fmt($allowance)) . ' per basket' : 'None' ?></dd></div>
                    <div><dt>Additional vegetables</dt><dd><?= $allowance > 0 ? 'Only above ' . $e($fmt($allowance)) . ' per basket, paid separately' : 'Paid separately for each basket' ?></dd></div>
                    <div><dt>Delivery charges</dt><dd><?= $e((string) $plan['delivery_line']) ?></dd></div>
                    <div class="at-sp__breakdown-total"><dt><?= $deliveryPending ? 'Plan fee payable now' : 'Total payable now' ?></dt><dd><?= $e($payableText) ?><?= $deliveryPending ? '<small>' . $e($deliveryNote) . '</small>' : '' ?></dd></div>
                    <div><dt>Future payments</dt><dd>No recurring charge. Only additional vegetables you choose to add<?= $allowance > 0 ? ' above your allowance' : '' ?>.</dd></div>
                </dl>
                <p class="at-sp__note"><?= at_icon('info', 'w-4 h-4') ?><span>The vegetable allowance is the value of vegetables covered in each basket. It is not cash and does not add up to a total saving. The final total is confirmed on the next step.</span></p>
            </section>
        </div>
    </div>

    <!-- G. Comparison -->
    <?php if ($peerOthers !== []): ?>
        <section class="at-sp__band" id="compare" aria-labelledby="sp-compare">
            <div class="at-container">
                <h2 class="at-sp__h2" id="sp-compare">Compare plans</h2>
                <div class="at-sp__compare" role="table" aria-label="Plan comparison">
                    <div class="at-sp__compare-head" role="row">
                        <span role="columnheader">Plan</span><span role="columnheader">Price</span><span role="columnheader">Per delivery</span>
                        <span role="columnheader">Deliveries</span><span role="columnheader">Validity</span><span role="columnheader">Allowance</span>
                        <span role="columnheader">Extra vegetables</span><span role="columnheader">Delivery</span><span role="columnheader"><span class="sr-only">Action</span></span>
                    </div>
                    <?php foreach ($peers as $p):
                        $isThis = (int) $p['id'] === (int) $plan['id'];
                        $pa = (float) $p['allowance_per_basket'];
                        ?>
                        <div class="at-sp__compare-row<?= $isThis ? ' is-current' : '' ?>" role="row">
                            <span role="cell" data-label="Plan"><strong><?= $e((string) $p['name']) ?></strong><?php if (!empty($p['badge'])): ?><em><?= $e((string) $p['badge']) ?></em><?php endif; ?></span>
                            <span role="cell" data-label="Price"><?= $e($fmt((float) $p['price'])) ?></span>
                            <span role="cell" data-label="Per delivery"><?= $e($fmt((float) $p['price_per_delivery'])) ?></span>
                            <span role="cell" data-label="Deliveries"><?= (int) $p['delivery_count'] ?> · <?= $e((string) $p['frequency_customer']) ?></span>
                            <span role="cell" data-label="Validity"><?= (int) $p['calendar_duration_days'] ?> days</span>
                            <span role="cell" data-label="Allowance"><?= $pa > 0 ? 'Up to ' . $e($fmt($pa)) . ' per basket' : 'None' ?></span>
                            <span role="cell" data-label="Extra vegetables"><?= $pa > 0 ? 'Above allowance' : 'All paid separately' ?></span>
                            <span role="cell" data-label="Delivery"><?= $e((string) $p['delivery_short']) ?></span>
                            <span role="cell" class="at-sp__compare-act"><?php if ($isThis): ?><span class="at-sp__current">Viewing</span><?php else: ?><a class="at-btn at-btn--secondary at-focusable" href="<?= $e((string) $p['url']) ?>">View plan<span class="sr-only">: <?= $e((string) $p['name']) ?></span></a><?php endif; ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <!-- H. FAQ -->
    <section class="at-sp__band at-sp__band--plain" aria-labelledby="sp-faq">
        <div class="at-container at-sp__faq-wrap">
            <h2 class="at-sp__h2" id="sp-faq">Frequently asked questions</h2>
            <div class="at-sp__faq">
                <?php foreach ($faqs as [$q, $a]): ?>
                    <details>
                        <summary><?= $e($q) ?></summary>
                        <p><?= str_contains($a, '<a ') ? $a : $e($a) ?></p>
                    </details>
                <?php endforeach; ?>
            </div>
            <?php if ($termsUrl !== null): ?>
                <p class="at-sp__note"><a href="<?= $e($termsUrl) ?>">Read subscription terms</a></p>
            <?php endif; ?>
        </div>
    </section>

    <!-- I. Final CTA -->
    <section class="at-sp__band at-sp__final" id="sp-final" aria-labelledby="sp-final-h">
        <div class="at-container at-sp__final-in">
            <div>
                <h2 class="at-sp__h2" id="sp-final-h"><?= $e((string) $plan['name']) ?></h2>
                <p class="at-sp__final-meta"><?= $count ?> <?= $count === 1 ? 'delivery' : 'deliveries' ?> · <?= $e($freq) ?> · <?= $e($payableText) ?> <?= $e($payableNote) ?></p>
                <p class="at-sp__final-meta"><?= $e((string) $plan['extra_line']) ?></p>
            </div>
            <div>
                <a href="<?= $e($continueUrl) ?>" class="at-btn at-btn--primary at-btn--lg at-btn--block at-focusable" data-sub-continue>Continue to subscribe</a>
                <p class="at-sub-card__reassure">Review your plan before payment.</p>
            </div>
        </div>
    </section>
</div>

<!-- Mobile / tablet sticky purchase bar -->
<div class="at-sp__bar" id="sp-bar" aria-label="Purchase bar">
    <div class="at-sp__bar-in">
        <div class="at-sp__bar-total">
            <span class="at-sp__bar-label"><?= $deliveryPending ? 'Plan price' : 'Total payable' ?></span>
            <strong><?= $e($payableText) ?></strong>
            <?php if ($deliveryPending && $mode !== SubscriptionDeliveryPolicyService::MODE_DEDUCT): ?><small>+ delivery</small><?php endif; ?>
        </div>
        <a href="<?= $e($continueUrl) ?>" class="at-btn at-btn--primary at-focusable" data-sub-continue>Continue</a>
    </div>
</div>
<script <?= Security::cspNonceAttr() ?>>
(function () {
  var links = document.querySelectorAll('[data-sub-continue]');
  var label = new WeakMap();
  function reset() {
    links.forEach(function (a) {
      a.classList.remove('is-loading');
      a.removeAttribute('aria-busy');
      if (label.has(a)) { a.textContent = label.get(a); }
    });
  }
  links.forEach(function (a) {
    a.addEventListener('click', function (ev) {
      if (a.classList.contains('is-loading')) { ev.preventDefault(); return; }
      links.forEach(function (b) {
        label.set(b, b.textContent);
        b.classList.add('is-loading');
        b.setAttribute('aria-busy', 'true');
        b.textContent = 'Please wait…';
      });
    });
  });
  window.addEventListener('pageshow', function (ev) { if (ev.persisted) { reset(); } });
  var bar = document.getElementById('sp-bar'), seen = new Set();
  var targets = [document.getElementById('sp-final'), document.querySelector('footer')].filter(Boolean);
  if (bar && targets.length && 'IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) { en.isIntersecting ? seen.add(en.target) : seen.delete(en.target); });
      bar.classList.toggle('is-hidden', seen.size > 0);
    });
    targets.forEach(function (t) { io.observe(t); });
  }
})();
</script>
<?php layout_public_end(); ?>
