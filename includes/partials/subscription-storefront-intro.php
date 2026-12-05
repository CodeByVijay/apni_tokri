<?php

declare(strict_types=1);

/**
 * Compact subscription storefront header.
 *
 * @var string $subIntroTitleTag  'h1' or 'h2'
 * @var int    $subIntroPlanCount number of published plans
 */
$subIntroTitleTag = ($subIntroTitleTag ?? 'h2') === 'h1' ? 'h1' : 'h2';
$subIntroPlanCount = $subIntroPlanCount ?? 1;
$heading = $subIntroPlanCount === 1
    ? 'Fresh vegetables, delivered on a schedule.'
    : 'Choose a plan that fits your kitchen.';
?>
<div class="at-sub-header">
    <p class="at-sub-header__eyebrow">Subscriptions</p>
    <<?= $subIntroTitleTag ?> class="at-sub-header__title at-h2"><?= Security::escape($heading) ?></<?= $subIntroTitleTag ?>>
    <p class="at-sub-header__lead">Subscribe once. We deliver fresh vegetables to your door — no daily ordering required.</p>
</div>
