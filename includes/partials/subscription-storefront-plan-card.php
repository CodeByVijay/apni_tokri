<?php

declare(strict_types=1);

/**
 * Premium subscription plan card (homepage and listing page).
 *
 * @var array<string, mixed> $plan from SubscriptionStorefrontService::publishedPlans()
 */
$planId   = (int) ($plan['id'] ?? 0);
$price    = (float) ($plan['price'] ?? 0);
$compare  = $plan['compare_at_price'] ?? null;
$count    = (int) ($plan['delivery_count'] ?? 0);
$calDays  = (int) ($plan['calendar_duration_days'] ?? 0);
$showCompare = $compare !== null && (float) $compare > $price;
$freq     = (string) ($plan['frequency_customer'] ?? $plan['frequency_label'] ?? 'Daily');
$badge    = $plan['badge'] ?? null;
$rows = [
    ['calendar', $count . ' ' . ($count === 1 ? 'delivery' : 'deliveries') . ' · ' . $freq],
    ['clock', 'Valid for ' . $calDays . ' days from your start date'],
    ['leaf', (string) $plan['veg_line']],
    ['wallet', (string) $plan['extra_line']],
    ['truck', (string) $plan['delivery_line']],
    ['basket', 'We prepare each basket for you automatically'],
    ['refresh', 'Customize upcoming baskets before the ' . (int) ($plan['selection_cutoff_hours'] ?? 18) . '-hour cutoff'],
];
?>
<article class="at-sub-card<?= $badge ? ' at-sub-card--featured' : '' ?>" id="at-sub-card-<?= $planId ?>" aria-labelledby="at-sub-card-name-<?= $planId ?>">
    <?php if ($badge): ?>
        <p class="at-sub-card__badge"><?= at_icon('sparkle', 'w-4 h-4') ?><span><?= Security::escape((string) $badge) ?></span></p>
    <?php endif; ?>
    <header class="at-sub-card__head">
        <p class="at-sub-card__count"><?= $count ?> <?= $count === 1 ? 'delivery' : 'deliveries' ?></p>
        <h3 class="at-sub-card__name" id="at-sub-card-name-<?= $planId ?>"><?= Security::escape((string) $plan['name']) ?></h3>
        <p class="at-sub-card__tagline"><?= Security::escape((string) $plan['tagline']) ?></p>
    </header>

    <div class="at-sub-card__pricing">
        <div class="at-sub-card__price-row">
            <span class="at-sub-card__price"><?= Security::escape(catalogue_format_price($price)) ?></span>
            <?php if ($showCompare): ?>
                <s class="at-sub-card__compare"><span class="sr-only">Regular price </span><?= Security::escape(catalogue_format_price((float) $compare)) ?></s>
                <?php if (!empty($plan['compare_savings_inr'])): ?>
                    <span class="at-sub-card__save">Save <?= Security::escape(catalogue_format_price((float) $plan['compare_savings_inr'])) ?></span>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <p class="at-sub-card__ppd"><strong><?= Security::escape(catalogue_format_price((float) $plan['price_per_delivery'])) ?></strong> plan price per delivery</p>
        <p class="at-sub-card__payment"><?= Security::escape((string) $plan['payment_line']) ?></p>
        <?php if (!empty($plan['delivery_total_upfront']) || (string) $plan['delivery_short'] === 'Delivery added at checkout'): ?>
            <p class="at-sub-card__payable">
                <?php if ($plan['payable_now'] !== null): ?>
                    Total payable today: <strong><?= Security::escape(catalogue_format_price((float) $plan['payable_now'])) ?></strong> including delivery
                <?php else: ?>
                    Delivery charges are added to this at checkout
                <?php endif; ?>
            </p>
        <?php endif; ?>
    </div>

    <ul class="at-sub-card__rows">
        <?php foreach ($rows as [$icon, $text]): ?>
            <li><?= at_icon($icon, 'at-sub-card__icon') ?><span><?= Security::escape($text) ?></span></li>
        <?php endforeach; ?>
    </ul>

    <div class="at-sub-card__action">
        <a href="<?= Security::escape((string) $plan['url']) ?>" class="at-btn at-btn--primary at-btn--lg at-btn--block at-focusable at-sub-card__cta" aria-describedby="at-sub-card-name-<?= $planId ?>">Subscribe now</a>
        <p class="at-sub-card__reassure">Review your plan before payment.</p>
    </div>
</article>
