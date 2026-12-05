<?php

declare(strict_types=1);

/**
 * Single-plan homepage offer: benefits column + pricing card.
 *
 * @var array<string, mixed> $plan from SubscriptionCheckoutService::storefrontPlanDetail()
 * @var string $base
 */
$price = (float) ($plan['price'] ?? 0);
$count = (int) ($plan['delivery_count'] ?? 0);
$net = (float) ($plan['daily_allowance_inr'] ?? 0);
$potential = (float) ($plan['potential_product_allowance_inr'] ?? 0);
$freq = Security::escape((string) ($plan['frequency_customer'] ?? $plan['frequency_label'] ?? 'Daily'));
?>
<div class="at-sub-offer">
    <div class="at-sub-offer__story">
        <p class="at-sub-offer__kicker">What you get</p>
        <ul class="at-sub-offer__benefits">
            <li>
                <strong>One payment of <?= Security::escape(catalogue_format_price($price)) ?></strong>
                for <?= $count ?> prepaid deliveries — not a recurring card charge.
            </li>
            <li>
                <strong><?= $count ?> deliveries</strong> on your schedule (<?= $freq ?>).
            </li>
            <li>
                <strong><?= Security::escape(catalogue_format_price($net)) ?> vegetable budget</strong> per basket
                (up to <?= Security::escape(catalogue_format_price($potential)) ?> across the plan).
            </li>
            <li>We prepare each basket automatically — customization is optional, not required.</li>
            <li>Delivery charges and skip or pause rules are shown in full plan details before you pay.</li>
        </ul>
    </div>
    <div class="at-sub-offer__card">
        <?php require APNI_TOKRI_ROOT . '/includes/partials/subscription-storefront-plan-card.php'; ?>
    </div>
</div>