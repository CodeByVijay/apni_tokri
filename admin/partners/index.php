<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_dashboard');

$tablesReady = PartnerAdminService::tablesReady();
$stats = PartnerAdminService::dashboardStats();
$counts = $stats['counts'];
$recent = $stats['recent_applications'];

admin_layout_start(['pageTitle' => 'Partner Hub — Dashboard', 'activeAdminNav' => 'partners_dashboard']);
$pageHeading = 'Partner Hub Dashboard';
$pageDescription = 'Live overview of Partner Hub registrations, applications, and active creator accounts.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'dashboard';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';

if (!$tablesReady) {
    partner_admin_render_schema_notice();
}

$base = url_base() . '/admin/partners';
$kpis = [
    ['label' => 'Total Registered Partners', 'value' => $counts['total'], 'href' => $base . '/all.php', 'modifier' => ''],
    ['label' => 'Pending Applications', 'value' => $counts['pending'], 'href' => $base . '/applications.php?status=pending', 'modifier' => 'at-kpi--warn'],
    ['label' => 'Active Partners', 'value' => $counts['active'], 'href' => $base . '/all.php?status=active', 'modifier' => 'at-kpi--info'],
    ['label' => 'Rejected Applications', 'value' => $counts['rejected'], 'href' => $base . '/applications.php?status=rejected', 'modifier' => 'at-kpi--danger'],
    ['label' => 'Suspended Partners', 'value' => $counts['suspended'], 'href' => $base . '/all.php?status=suspended', 'modifier' => 'at-kpi--warn'],
    ['label' => 'Disabled Partners', 'value' => $counts['disabled'], 'href' => $base . '/all.php?status=disabled', 'modifier' => ''],
];
?>
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
    <?php foreach ($kpis as $kpi): ?>
        <a href="<?= Security::escape($kpi['href']) ?>" class="at-admin-card at-kpi <?= Security::escape($kpi['modifier']) ?> block hover:shadow-md transition-shadow at-focusable">
            <div class="at-admin-card__body">
                <p class="text-xs font-semibold uppercase tracking-wide at-muted"><?= Security::escape($kpi['label']) ?></p>
                <p class="text-2xl font-extrabold mt-2"><?= $tablesReady ? (int) $kpi['value'] : '—' ?></p>
            </div>
        </a>
    <?php endforeach; ?>
</div>

<div class="at-admin-card mb-6">
    <div class="at-admin-card__head flex items-center justify-between gap-3">
        <h3 class="font-bold">Recent Applications</h3>
        <?php if (Permission::can('partners.applications.view')): ?>
            <a href="<?= Security::escape($base) ?>/applications.php" class="at-btn at-btn--sm at-btn--secondary at-focusable">View all applications</a>
        <?php endif; ?>
    </div>
    <div class="at-admin-card__body p-0">
        <?php
        $rows = [];
        foreach ($recent as $r) {
            $cid = (int) ($r['id'] ?? 0);
            $viewUrl = $base . '/application-view.php?id=' . $cid;
            $rows[] = [
                'id' => '#' . $cid,
                'full_name' => (string) ($r['full_name'] ?? ''),
                'email' => (string) ($r['email'] ?? ''),
                'mobile' => (string) ($r['mobile'] ?? ''),
                'category' => PartnerAdminService::categoryLabel((string) ($r['category'] ?? '')),
                'city' => (string) ($r['city'] ?? ''),
                'registered' => PartnerAdminService::formatUtcToIst((string) ($r['created_at'] ?? '')),
                'status' => (string) ($r['status'] ?? ''),
                'actions' => '<span class="at-admin-actions"><a class="at-btn at-btn--sm at-btn--ghost at-focusable" href="' . Security::escape($viewUrl) . '">View</a></span>',
            ];
        }
        $columns = [
            ['label' => 'ID', 'key' => 'id'],
            ['label' => 'Full Name', 'key' => 'full_name', 'class' => 'at-col-primary'],
            ['label' => 'Email', 'key' => 'email'],
            ['label' => 'Mobile', 'key' => 'mobile'],
            ['label' => 'Category', 'key' => 'category'],
            ['label' => 'City', 'key' => 'city'],
            ['label' => 'Registered (IST)', 'key' => 'registered', 'class' => 'at-col-meta'],
            ['label' => 'Status', 'key' => 'status'],
            ['label' => 'Action', 'key' => 'actions', 'align' => 'actions', 'raw' => true],
        ];
        $emptyMessage = $tablesReady ? 'No partner applications recorded yet.' : 'Partner Hub tables are not installed yet.';
        require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';
        ?>
    </div>
</div>

<div class="grid grid-cols-1 md:grid-cols-3 gap-4">
    <div class="at-admin-card">
        <div class="at-admin-card__head"><h3 class="font-bold">Partner Sales Summary</h3></div>
        <div class="at-admin-card__body">
            <p class="text-sm at-muted">Pending Step B backend integration (Coupon &amp; Referral order attribution). Live metrics will appear once approved and deployed.</p>
        </div>
    </div>
    <div class="at-admin-card">
        <div class="at-admin-card__head"><h3 class="font-bold">Commissions Summary</h3></div>
        <div class="at-admin-card__body">
            <p class="text-sm at-muted">Pending Step C backend integration (Commission ledger &amp; holding rules). No figures are displayed until verified.</p>
        </div>
    </div>
    <div class="at-admin-card">
        <div class="at-admin-card__head"><h3 class="font-bold">Payouts Summary</h3></div>
        <div class="at-admin-card__body">
            <p class="text-sm at-muted">Pending Step C backend integration (Manual payout requests &amp; settlement). No figures are displayed until verified.</p>
        </div>
    </div>
</div>
<?php
admin_layout_end();
