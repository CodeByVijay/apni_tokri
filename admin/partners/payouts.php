<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_payouts');

admin_layout_start(['pageTitle' => 'Partner Hub — Payouts', 'activeAdminNav' => 'partners_payouts']);
$pageHeading = 'Partner Payouts';
$pageDescription = 'Partner payout requests, administrative approval, and manual settlement records.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'payouts';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';
?>
<div class="at-admin-card">
    <div class="at-admin-card__head"><h3 class="font-bold">Pending Step C Approval</h3></div>
    <div class="at-admin-card__body space-y-2 text-sm">
        <p>Payout requests and manual settlement workflows are scheduled for <strong>Step C</strong> and await owner approval of minimum payout thresholds, tax/TDS rules, and settlement procedures.</p>
        <p class="at-muted">Automatic bank transfers are out of scope for MVP.</p>
    </div>
</div>
<?php
admin_layout_end();
