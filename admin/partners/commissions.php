<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_commissions');

admin_layout_start(['pageTitle' => 'Partner Hub — Commissions', 'activeAdminNav' => 'partners_commissions']);
$pageHeading = 'Partner Commissions';
$pageDescription = 'Auditable commission ledger, holding periods, and refund adjustments.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'commissions';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';
?>
<div class="at-admin-card">
    <div class="at-admin-card__head"><h3 class="font-bold">Pending Step C Approval</h3></div>
    <div class="at-admin-card__body space-y-2 text-sm">
        <p>Commission calculation and ledger management are scheduled for <strong>Step C</strong> and await owner approval of commission rates, holding periods, and refund reversal rules.</p>
        <p class="at-muted">No commission figures are fabricated prior to Step C backend integration.</p>
    </div>
</div>
<?php
admin_layout_end();
