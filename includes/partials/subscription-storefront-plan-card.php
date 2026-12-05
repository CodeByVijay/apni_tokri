<?php

declare(strict_types=1);

/**
 * Compact subscription plan card for homepage and listing page.
 *
 * @var array<string, mixed> $plan  — from SubscriptionCheckoutService::storefrontPlanDetail()
 * @var string $base                — url_base()
 */
$price     = (float) ($plan['price'] ?? 0);
$compare   = $plan['compare_at_price'] ?? null;
$mode      = (string) ($plan['delivery_policy_mode'] ?? 'included_in_plan');
$net       = (float) ($plan['daily_allowance_inr'] ?? 0);
$gross     = (float) ($plan['gross_daily_allowance_inr'] ?? 0);
$potential = (float) ($plan['potential_product_allowance_inr'] ?? 0);
$count     = (int) ($plan['delivery_count'] ?? 0);
$showCompare = $compare !== null && (float) $compare > $price;
$planId    = (int) ($plan['id'] ?? 0);

$freqCustomer = Security::escape((string) ($plan['frequency_customer'] ?? $plan['frequency_label'] ?? 'Daily'));

$deliveryCharge = $plan['delivery_charge_per_delivery'] ?? null;
$zoneBasedCharge = !empty($plan['delivery_charge_is_zone_based']);

if ($mode === 'included_in_plan') {
    $deliveryCopy = 'No extra delivery charges.';
} elseif ($mode === 'collected_upfront') {
    if ($deliveryCharge !== null && $deliveryCharge > 0) {
        $deliveryCopy = Security::escape(catalogue_format_price($deliveryCharge)) . ' delivery charge per basket, added at checkout.';
    } elseif ($zoneBasedCharge) {
        $deliveryCopy = 'Delivery charges calculated at checkout based on your address.';
    } else {
        $deliveryCopy = 'No extra delivery charges.';
    }
} else {
    if ($deliveryCharge !== null && $deliveryCharge > 0) {
        $deliveryCopy = Security::escape(catalogue_format_price($deliveryCharge)) . ' delivery charge deducted from your ' . Security::escape(catalogue_format_price($gross)) . ' daily budget.';
    } else {
        $deliveryCopy = 'Delivery charge deducted from your daily vegetable budget.';
    }
}
?>
<article class="at-sub-card" id="at-sub-card-<?= $planId ?>">
    <h3 class="at-sub-card__name"><?= Security::escape((string) $plan['name']) ?></h3>

    <div class="at-sub-card__price-row">
        <span class="at-sub-card__price"><?= Security::escape(catalogue_format_price($price)) ?></span>
        <?php if ($showCompare): ?>
            <span class="at-sub-card__compare"><?= Security::escape(catalogue_format_price((float) $compare)) ?></span>
            <?php if (!empty($plan['compare_savings_inr'])): ?>
                <span class="at-sub-card__save">Save <?= Security::escape(catalogue_format_price((float) $plan['compare_savings_inr'])) ?></span>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <p class="at-sub-card__payment">One-time payment for <?= $count ?> deliveries</p>

    <dl class="at-sub-card__facts">
        <div>
            <dt><?= at_icon('calendar') ?> Deliveries</dt>
            <dd><?= $count ?> deliveries · <?= $freqCustomer ?></dd>
        </div>
        <div>
            <dt><?= at_icon('leaf') ?> Vegetable budget</dt>
            <dd><?= Security::escape(catalogue_format_price($net)) ?> per basket</dd>
        </div>
        <div>
            <dt><?= at_icon('tag') ?> Total budget</dt>
            <dd>Up to <?= Security::escape(catalogue_format_price($potential)) ?> across <?= $count ?> deliveries</dd>
        </div>
    </dl>

    <ul class="at-sub-card__bullets">
        <li><?= $deliveryCopy ?></li>
        <li>We prepare your basket automatically. No daily ordering required.</li>
    </ul>

    <a href="<?= Security::escape($base) ?>/subscribe?plan=<?= $planId ?>" class="at-btn at-btn--primary at-btn--block at-sub-card__cta">Subscribe now</a>

    <button type="button" class="at-sub-card__detail-btn" data-at-plan-modal="#at-plan-detail-<?= $planId ?>">
        View complete plan details
    </button>
</article>
