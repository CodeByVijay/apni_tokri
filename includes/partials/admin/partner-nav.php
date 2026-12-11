<?php

declare(strict_types=1);

/** Shared Partner Management section tabs. */
$partnerTab = $partnerTab ?? '';
$base = url_base() . '/admin/partners';
?>
<div class="at-admin-tabs-wrap" data-at-partner-tabs>
<nav class="at-admin-tabs" aria-label="Partner Management sections">
    <?php if (Permission::canModule('partners_dashboard')): ?>
    <a href="<?= Security::escape($base) ?>/index.php" class="<?= $partnerTab === 'dashboard' ? 'is-active' : '' ?> at-focusable">Dashboard</a>
    <?php endif; ?>
    <?php if (Permission::canModule('partners_applications')): ?>
    <a href="<?= Security::escape($base) ?>/applications.php" class="<?= $partnerTab === 'applications' ? 'is-active' : '' ?> at-focusable">Applications</a>
    <?php endif; ?>
    <?php if (Permission::canModule('partners_accounts')): ?>
    <a href="<?= Security::escape($base) ?>/all.php" class="<?= $partnerTab === 'all' ? 'is-active' : '' ?> at-focusable">All Partners</a>
    <?php endif; ?>
    <?php if (Permission::canModule('partners_coupons')): ?>
    <a href="<?= Security::escape($base) ?>/coupons-referrals.php" class="<?= $partnerTab === 'coupons' ? 'is-active' : '' ?> at-focusable">Coupons &amp; Referrals</a>
    <a href="<?= Security::escape($base) ?>/orders.php" class="<?= $partnerTab === 'orders' ? 'is-active' : '' ?> at-focusable">Partner Orders</a>
    <a href="<?= Security::escape($base) ?>/commissions.php" class="<?= $partnerTab === 'commissions' ? 'is-active' : '' ?> at-focusable">Commissions</a>
    <a href="<?= Security::escape($base) ?>/payouts.php" class="<?= $partnerTab === 'payouts' ? 'is-active' : '' ?> at-focusable">Payouts</a>
    <?php endif; ?>
    <?php if (Permission::canModule('partners_settings')): ?>
    <a href="<?= Security::escape($base) ?>/settings.php" class="<?= $partnerTab === 'settings' ? 'is-active' : '' ?> at-focusable">Settings</a>
    <?php endif; ?>
</nav>
</div>
