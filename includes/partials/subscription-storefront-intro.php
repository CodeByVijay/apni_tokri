<?php

declare(strict_types=1);

/**
 * Subscription storefront header and benefits strip.
 *
 * @var string $subIntroTitleTag 'h1' or 'h2'
 */
$subIntroTitleTag = ($subIntroTitleTag ?? 'h2') === 'h1' ? 'h1' : 'h2';
$subBenefits = [
    ['leaf', 'Freshly prepared vegetables'],
    ['truck', 'Scheduled doorstep delivery'],
    ['refresh', 'Less daily ordering'],
    ['calendar', 'Convenient kitchen planning'],
];
?>
<div class="at-sub-header">
    <p class="at-sub-header__eyebrow">Subscriptions</p>
    <<?= $subIntroTitleTag ?> class="at-sub-header__title" id="at-sub-title">Fresh sabzi. Sorted for days.</<?= $subIntroTitleTag ?>>
    <p class="at-sub-header__lead">Choose your plan and enjoy freshly prepared vegetables delivered on your schedule. Less daily planning, more time for your family.</p>
</div>
<ul class="at-sub-benefits" aria-label="Subscription benefits">
    <?php foreach ($subBenefits as [$icon, $label]): ?>
        <li><?= at_icon($icon, 'at-sub-benefits__icon') ?><span><?= Security::escape($label) ?></span></li>
    <?php endforeach; ?>
</ul>
