<?php

declare(strict_types=1);

/**
 * Plan collection that adapts to the number of published plans.
 *
 * @var list<array<string, mixed>> $plans
 * @var bool $subIsListing true on /subscriptions (shows every plan, no swipe)
 * @var int  $subHomeMax   max plans shown on the homepage
 */
$subIsListing = !empty($subIsListing);
$subHomeMax = (int) ($subHomeMax ?? 6);
$total = count($plans);
$shown = $subIsListing ? $plans : array_slice($plans, 0, $subHomeMax);
$n = count($shown);
if ($n === 1) {
    $plan = $shown[0];
    require APNI_TOKRI_ROOT . '/includes/partials/subscription-storefront-solo-offer.php';
} else {
    $cls = 'at-sub-grid at-sub-grid--' . ($n === 2 ? '2' : ($n === 3 ? '3' : 'many'));
    if (!$subIsListing && $n >= 3) {
        $cls .= ' at-sub-grid--swipe';
    }
    ?>
    <div class="<?= Security::escape($cls) ?>"<?= (!$subIsListing && $n >= 3) ? ' role="region" aria-label="Subscription plans" tabindex="0"' : '' ?>>
        <?php foreach ($shown as $plan):
            require APNI_TOKRI_ROOT . '/includes/partials/subscription-storefront-plan-card.php';
        endforeach; ?>
    </div>
    <?php
}
if (!$subIsListing && $total >= 4): ?>
    <p class="at-sub-viewall"><a href="<?= Security::escape(url_base()) ?>/subscriptions" class="at-btn at-btn--secondary at-focusable">View all plans<?= $total > $n ? ' (' . $total . ')' : '' ?></a></p>
<?php endif; ?>
