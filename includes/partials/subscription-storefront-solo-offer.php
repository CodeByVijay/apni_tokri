<?php

declare(strict_types=1);

/**
 * Single-plan feature layout: story column + plan card.
 *
 * @var array<string, mixed> $plan
 */
$count = (int) ($plan['delivery_count'] ?? 0);
$freq = (string) ($plan['frequency_customer'] ?? $plan['frequency_label'] ?? 'Daily');
$points = [
    ['basket', 'Baskets prepared for you', 'We put together a fresh basket for every delivery, so there is no daily ordering.'],
    ['truck', 'Delivered on your schedule', $count . ' ' . ($count === 1 ? 'delivery' : 'deliveries') . ', ' . strtolower($freq) . ', to your doorstep.'],
    ['refresh', 'Customize when you wish', 'Happy with the standard basket? Do nothing. Want a change? Edit it before the cutoff.'],
    ['calendar', 'Easier kitchen planning', 'Know your vegetables are sorted for the next ' . (int) $plan['calendar_duration_days'] . ' days.'],
];
?>
<div class="at-sub-offer">
    <div class="at-sub-offer__story">
        <p class="at-sub-offer__kicker"><?= at_icon('sparkle', 'w-4 h-4') ?> <?= Security::escape((string) ($plan['badge'] ?? 'Subscription plan')) ?></p>
        <h3 class="at-sub-offer__title"><?= Security::escape((string) $plan['name']) ?></h3>
        <p class="at-sub-offer__lead">Cook without the daily ordering. Pick your plan once and we prepare your vegetable baskets for every delivery.</p>
        <ul class="at-sub-offer__points">
            <?php foreach ($points as [$icon, $title, $text]): ?>
                <li>
                    <span class="at-sub-offer__tile"><?= at_icon($icon, 'w-5 h-5') ?></span>
                    <span><strong><?= Security::escape($title) ?></strong><small><?= Security::escape($text) ?></small></span>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
    <div class="at-sub-offer__card">
        <?php require APNI_TOKRI_ROOT . '/includes/partials/subscription-storefront-plan-card.php'; ?>
    </div>
</div>
