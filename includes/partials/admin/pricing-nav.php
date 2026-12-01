<?php

declare(strict_types=1);

/** Shared Pricing Management section tabs. */
$pricingTab = $pricingTab ?? '';
$base = url_base() . '/admin/pricing';
?>
<div class="at-admin-tabs-wrap at-admin-tabs-wrap--settings" data-at-settings-tabs>
<nav class="at-admin-tabs at-admin-tabs--settings" aria-label="Pricing Management sections">
    <a href="<?= Security::escape($base) ?>/index.php" class="<?= $pricingTab === 'materials' ? 'is-active' : '' ?> at-focusable">Raw Materials</a>
    <a href="<?= Security::escape($base) ?>/cost-settings.php" class="<?= $pricingTab === 'cost' ? 'is-active' : '' ?> at-focusable">Cost Settings</a>
    <a href="<?= Security::escape($base) ?>/margins.php" class="<?= $pricingTab === 'margins' ? 'is-active' : '' ?> at-focusable">Margin Settings</a>
    <a href="<?= Security::escape($base) ?>/review.php" class="<?= $pricingTab === 'review' ? 'is-active' : '' ?> at-focusable">Review Prices</a>
</nav>
</div>
