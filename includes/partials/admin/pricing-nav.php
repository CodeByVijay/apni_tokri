<?php

declare(strict_types=1);

/** Shared Pricing Management section tabs — daily work first, setup last. */
$pricingTab = $pricingTab ?? '';
$pricingNavBase = url_to('/admin/pricing');
?>
<div class="at-admin-tabs-wrap at-admin-tabs-wrap--settings" data-at-settings-tabs>
<nav class="at-admin-tabs at-admin-tabs--settings at-pricing-nav" aria-label="Pricing Management sections">
    <a href="<?= Security::escape($pricingNavBase) ?>/index.php" class="<?= $pricingTab === 'home' ? 'is-active' : '' ?> at-focusable">Home</a>
    <a href="<?= Security::escape($pricingNavBase) ?>/rates.php" class="<?= $pricingTab === 'rates' ? 'is-active' : '' ?> at-focusable">Purchase Rates</a>
    <a href="<?= Security::escape($pricingNavBase) ?>/review.php" class="<?= $pricingTab === 'review' ? 'is-active' : '' ?> at-focusable">Review Prices</a>
    <a href="<?= Security::escape($pricingNavBase) ?>/history.php" class="<?= $pricingTab === 'history' ? 'is-active' : '' ?> at-focusable">History</a>
    <a href="<?= Security::escape($pricingNavBase) ?>/raw-materials.php" class="<?= $pricingTab === 'materials' ? 'is-active' : '' ?> at-focusable">Raw Materials</a>
    <a href="<?= Security::escape($pricingNavBase) ?>/cost-settings.php" class="<?= $pricingTab === 'cost' ? 'is-active' : '' ?> at-focusable">Cost Settings</a>
    <a href="<?= Security::escape($pricingNavBase) ?>/margins.php" class="<?= $pricingTab === 'margins' ? 'is-active' : '' ?> at-focusable">Margin Settings</a>
</nav>
</div>
