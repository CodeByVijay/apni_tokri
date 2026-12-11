<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_dashboard');

$tablesReady = PartnerAdminService::tablesReady();
$perfReady = PartnerPerformanceService::tablesReady();
$base = url_base() . '/admin/partners';

$rangeParsed = PartnerReportRange::fromRequest($_GET, 'this_month');
$rangeError = !$rangeParsed['ok'] ? (string) ($rangeParsed['message'] ?? 'Invalid date range.') : null;
$range = $rangeParsed['ok']
    ? $rangeParsed['range']
    : PartnerReportRange::fromRequest(['preset' => 'this_month'])['range'];

$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$filterStatus = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
if ($filterStatus !== '' && !array_key_exists($filterStatus, PartnerAdminService::STATUS_LABELS)) {
    $filterStatus = '';
}
$sort = AdminServerList::resolveSort((string) ($_GET['sort'] ?? 'completed_orders'), [
    'completed_orders' => 'completed_orders',
    'net_sales' => 'net_sales',
    'net_commission' => 'net_commission',
    'last_completed_at' => 'last_completed_at',
    'total_orders' => 'total_orders',
], 'completed_orders');
$dir = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
$listPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$listPerPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);

if ($perfReady && isset($_GET['export']) && $_GET['export'] === 'csv') {
    $exportData = PartnerPerformanceService::partnerComparison($range, $listQ, $filterStatus, $sort, $dir, 1, 0);
    $csvRows = [];
    foreach ($exportData['rows'] as $r) {
        $totOrd = (int) ($r['total_orders'] ?? 0);
        $compOrd = (int) ($r['completed_orders'] ?? 0);
        $compRate = $totOrd > 0 ? number_format(($compOrd / $totOrd) * 100, 1) . '%' : '0.0%';
        $rateLbl = ($r['override_percent'] !== null && $r['override_percent'] !== '')
            ? number_format((float) $r['override_percent'], 2) . '% (Override)'
            : (string) ($r['default_rate_label'] ?? 'Not set');
        $csvRows[] = [
            (string) ($r['full_name'] ?? ''),
            PartnerAdminService::formatAppRef((int) $r['id'], isset($r['application_ref']) ? (string) $r['application_ref'] : null),
            PartnerAdminService::formatUtcToIst(isset($r['approved_at']) && $r['approved_at'] !== null ? (string) $r['approved_at'] : (string) $r['created_at']),
            (string) ($r['plan_name'] ?? 'None'),
            $totOrd,
            $compOrd,
            (int) ($r['cancelled_orders'] ?? 0),
            $compRate,
            PartnerCommissionService::paiseToInr((int) ($r['net_sales_paise'] ?? 0)),
            PartnerCommissionService::paiseToInr((int) ($r['net_commission_paise'] ?? 0)),
            PartnerCommissionService::paiseToInr((int) ($r['paid_paise'] ?? 0)),
            $rateLbl,
            (string) ($r['last_completed_at'] ?? '—'),
            PartnerAdminService::statusLabel((string) ($r['status'] ?? '')),
        ];
    }
    ReportCsvExport::streamDownload(
        'partner-performance-' . ($range['preset'] ?? 'report') . '.csv',
        ['Partner Name', 'Application Ref', 'Joined / Approved (IST)', 'Membership Plan', 'Attributed Orders', 'Completed Orders', 'Cancelled Orders', 'Completion Rate', 'Net Eligible Sales (INR)', 'Net Commission (INR)', 'Commission Paid (INR)', 'Current Rate', 'Last Completed Order (IST)', 'Status'],
        $csvRows
    );
    exit;
}

$dash = $perfReady ? PartnerPerformanceService::overallDashboard($range) : [
    'kpis' => [],
    'monthly_trends' => [],
    'top_by_orders' => [],
    'top_by_sales' => [],
    'source_split' => [],
];
$kpis = $dash['kpis'] ?? [];
$comparison = $perfReady ? PartnerPerformanceService::partnerComparison($range, $listQ, $filterStatus, $sort, $dir, $listPage, $listPerPage) : ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $listPerPage, 'total_pages' => 1];
$recent = PartnerAdminService::dashboardStats()['recent_applications'];

$queryBase = array_filter([
    'preset' => $range['preset'] ?? 'this_month',
    'from' => ($range['preset'] ?? '') === 'custom' ? ($range['from'] ?? '') : null,
    'to' => ($range['preset'] ?? '') === 'custom' ? ($range['to'] ?? '') : null,
    'q' => $listQ !== '' ? $listQ : null,
    'status' => $filterStatus !== '' ? $filterStatus : null,
    'sort' => $sort !== 'completed_orders' ? $sort : null,
    'dir' => $dir !== 'desc' ? $dir : null,
], static function ($v): bool {
    return $v !== null && $v !== '';
});

admin_layout_start(['pageTitle' => 'Partner Hub — Performance Dashboard', 'activeAdminNav' => 'partners_dashboard']);
$pageHeading = 'Partner Performance Dashboard';
$pageDescription = 'Live partner growth, attributed orders, net eligible sales, commissions, and payout liabilities.';
$exportQs = http_build_query(array_merge($queryBase, ['export' => 'csv']));
$pageActionsHtml = $perfReady
    ? '<a href="' . Security::escape($base . '/index.php?' . $exportQs) . '" class="at-btn at-btn--secondary at-btn--sm at-focusable">Export CSV</a>'
    : '';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'dashboard';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';

if (!$tablesReady) {
    partner_admin_render_schema_notice();
}
if ($rangeError !== null) {
    echo '<div class="at-alert at-alert--error mb-4">' . Security::escape($rangeError) . '</div>';
}
if (!empty($kpis['missing_completion_ts_count'])) {
    echo '<div class="at-alert at-alert--warn mb-4">' . (int) $kpis['missing_completion_ts_count'] . ' delivered order(s) lack a recorded delivery timestamp in status history/deliveries and are excluded from date-bounded completion metrics.</div>';
}
?>

<form method="get" class="at-admin-card mb-5">
    <div class="at-admin-card__body flex flex-wrap gap-3 items-end">
        <div>
            <label class="at-label" for="preset">Date Range (IST)</label>
            <select id="preset" name="preset" class="at-select at-focusable">
                <?php foreach (PartnerReportRange::PRESET_LABELS as $pk => $pl): ?>
                    <option value="<?= Security::escape($pk) ?>"<?= ($range['preset'] ?? '') === $pk ? ' selected' : '' ?>><?= Security::escape($pl) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="at-label" for="from">From</label>
            <input id="from" type="date" name="from" class="at-input at-focusable" value="<?= Security::escape((string) ($range['from'] ?? '')) ?>">
        </div>
        <div>
            <label class="at-label" for="to">To</label>
            <input id="to" type="date" name="to" class="at-input at-focusable" value="<?= Security::escape((string) ($range['to'] ?? '')) ?>">
        </div>
        <div class="flex-1 min-w-[10rem]">
            <label class="at-label" for="q">Partner Search</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Name, email, application ref">
        </div>
        <div>
            <label class="at-label" for="status">Partner Status</label>
            <select id="status" name="status" class="at-select at-focusable">
                <option value="">All</option>
                <?php foreach (PartnerAdminService::STATUS_LABELS as $sk => $sl): ?>
                    <option value="<?= Security::escape($sk) ?>"<?= $filterStatus === $sk ? ' selected' : '' ?>><?= Security::escape($sl) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="at-btn at-btn--primary at-btn--sm at-focusable">Apply</button>
        <a href="<?= Security::escape($base) ?>/index.php" class="at-btn at-btn--ghost at-btn--sm at-focusable">Reset</a>
    </div>
</form>

<?php
$kpiCards = [
    ['label' => 'Total Partners', 'val' => $perfReady ? (string) (int) ($kpis['total_partners'] ?? 0) : '—', 'sub' => 'Registered accounts'],
    ['label' => 'Active Partners', 'val' => $perfReady ? (string) (int) ($kpis['active_partners'] ?? 0) : '—', 'sub' => 'Approved creators'],
    ['label' => 'Generating Orders', 'val' => $perfReady ? (string) (int) ($kpis['partners_with_orders'] ?? 0) : '—', 'sub' => $range['label'] ?? ''],
    ['label' => 'Attributed Orders', 'val' => $perfReady ? (string) (int) ($kpis['attributed_orders'] ?? 0) : '—', 'sub' => 'Placed in period'],
    ['label' => 'Paid Orders', 'val' => $perfReady ? (string) (int) ($kpis['paid_orders'] ?? 0) : '—', 'sub' => 'Verified paid'],
    ['label' => 'Completed Orders', 'val' => $perfReady ? (string) (int) ($kpis['completed_orders'] ?? 0) : '—', 'sub' => 'Delivered in period'],
    ['label' => 'Cancelled Orders', 'val' => $perfReady ? (string) (int) ($kpis['cancelled_orders'] ?? 0) : '—', 'sub' => 'Excluded from sales'],
    ['label' => 'Gross Product Sales', 'val' => $perfReady ? '₹' . PartnerCommissionService::paiseToInr((int) ($kpis['gross_product_paise'] ?? 0)) : '—', 'sub' => 'Completed orders'],
    ['label' => 'Net Eligible Sales', 'val' => $perfReady ? '₹' . PartnerCommissionService::paiseToInr((int) ($kpis['net_eligible_paise'] ?? 0)) : '—', 'sub' => 'After discounts & refunds'],
    ['label' => 'Net Commission Earned', 'val' => $perfReady ? '₹' . PartnerCommissionService::paiseToInr((int) ($kpis['net_commission_paise'] ?? 0)) : '—', 'sub' => $range['label'] ?? ''],
    ['label' => 'Commission Paid', 'val' => $perfReady ? '₹' . PartnerCommissionService::paiseToInr((int) ($kpis['paid_commission_paise'] ?? 0)) : '—', 'sub' => 'Settled payouts'],
    ['label' => 'Outstanding Liability', 'val' => $perfReady ? '₹' . PartnerCommissionService::paiseToInr((int) ($kpis['outstanding_liability_paise'] ?? 0)) : '—', 'sub' => 'Current unpaid balance'],
    ['label' => 'Pending Withdrawals', 'val' => $perfReady ? ((int) ($kpis['pending_withdrawals_count'] ?? 0) . ' · ₹' . PartnerCommissionService::paiseToInr((int) ($kpis['pending_withdrawals_paise'] ?? 0))) : '—', 'sub' => 'Awaiting settlement'],
    ['label' => 'Refund Reviews', 'val' => $perfReady ? (string) (int) ($kpis['refund_reviews_count'] ?? 0) : '—', 'sub' => 'Requires manual review'],
];
?>
<div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 xl:grid-cols-7 gap-3 mb-6">
    <?php foreach ($kpiCards as $kc): ?>
        <div class="at-admin-card at-kpi">
            <div class="at-admin-card__body p-3">
                <p class="text-xs font-semibold uppercase tracking-wide at-muted"><?= Security::escape($kc['label']) ?></p>
                <p class="text-lg font-extrabold mt-1"><?= Security::escape($kc['val']) ?></p>
                <p class="text-xs at-muted mt-0.5"><?= Security::escape($kc['sub']) ?></p>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-6">
    <div class="at-admin-card">
        <div class="at-admin-card__head"><h3 class="font-bold text-sm">Monthly Trends</h3></div>
        <div class="at-admin-card__body p-0">
            <?php
            $tRows = [];
            foreach ($dash['monthly_trends'] as $mt) {
                $tRows[] = [
                    'ym' => (string) $mt['ym'],
                    'comp' => (string) (int) $mt['completed_orders'],
                    'sales' => '₹' . PartnerCommissionService::paiseToInr((int) $mt['net_sales_paise']),
                    'comm' => '₹' . PartnerCommissionService::paiseToInr((int) $mt['net_commission_paise']),
                ];
            }
            $columns = [
                ['label' => 'Month', 'key' => 'ym'],
                ['label' => 'Completed', 'key' => 'comp', 'align' => 'num'],
                ['label' => 'Net Sales', 'key' => 'sales', 'align' => 'num'],
                ['label' => 'Commission', 'key' => 'comm', 'align' => 'num'],
            ];
            $rows = $tRows;
            $emptyMessage = 'No monthly data in selected range.';
            require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';
            ?>
        </div>
    </div>

    <div class="at-admin-card">
        <div class="at-admin-card__head"><h3 class="font-bold text-sm">Top Partners (Completed Orders &amp; Sales)</h3></div>
        <div class="at-admin-card__body p-0">
            <?php
            $topRows = [];
            foreach ($dash['top_by_orders'] as $tp) {
                $topRows[] = [
                    'name' => '<a class="underline font-semibold" href="' . Security::escape($base . '/view.php?id=' . (int) $tp['id']) . '">' . Security::escape((string) $tp['full_name']) . '</a>',
                    'orders' => (string) (int) $tp['completed_orders'],
                    'sales' => '₹' . PartnerCommissionService::paiseToInr((int) $tp['net_sales_paise']),
                ];
            }
            $columns = [
                ['label' => 'Partner', 'key' => 'name', 'raw' => true],
                ['label' => 'Completed', 'key' => 'orders', 'align' => 'num'],
                ['label' => 'Net Sales', 'key' => 'sales', 'align' => 'num'],
            ];
            $rows = $topRows;
            $emptyMessage = 'No completed partner orders yet.';
            require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';
            ?>
        </div>
    </div>

    <div class="at-admin-card">
        <div class="at-admin-card__head"><h3 class="font-bold text-sm">Coupon vs. Referral Performance</h3></div>
        <div class="at-admin-card__body p-0">
            <?php
            $sRows = [];
            foreach ($dash['source_split'] as $sp) {
                $sRows[] = [
                    'source' => ucfirst((string) $sp['attribution_source']),
                    'placed' => (string) (int) $sp['orders_count'],
                    'comp' => (string) (int) $sp['completed_count'],
                    'sales' => '₹' . PartnerCommissionService::paiseToInr((int) $sp['net_sales_paise']),
                ];
            }
            $columns = [
                ['label' => 'Source', 'key' => 'source'],
                ['label' => 'Placed', 'key' => 'placed', 'align' => 'num'],
                ['label' => 'Completed', 'key' => 'comp', 'align' => 'num'],
                ['label' => 'Net Sales', 'key' => 'sales', 'align' => 'num'],
            ];
            $rows = $sRows;
            $emptyMessage = 'No attributed orders in selected range.';
            require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';
            ?>
        </div>
    </div>
</div>

<div class="at-admin-card mb-6">
    <div class="at-admin-card__head flex items-center justify-between gap-2">
        <h3 class="font-bold">Partner Performance Comparison</h3>
        <span class="text-xs at-muted"><?= (int) $comparison['total'] ?> partner(s)</span>
    </div>
    <div class="at-admin-card__body p-0">
        <?php
        $compRows = [];
        foreach ($comparison['rows'] as $r) {
            $cid = (int) $r['id'];
            $totOrd = (int) ($r['total_orders'] ?? 0);
            $compOrd = (int) ($r['completed_orders'] ?? 0);
            $compRate = $totOrd > 0 ? number_format(($compOrd / $totOrd) * 100, 1) . '%' : '0.0%';
            $rateLbl = ($r['override_percent'] !== null && $r['override_percent'] !== '')
                ? number_format((float) $r['override_percent'], 2) . '% (Override)'
                : (string) ($r['default_rate_label'] ?? 'Not set');
            $compRows[] = [
                'partner' => (string) ($r['full_name'] ?? ''),
                'app_ref' => PartnerAdminService::formatAppRef($cid, isset($r['application_ref']) ? (string) $r['application_ref'] : null),
                'joined' => PartnerAdminService::formatUtcToIst(isset($r['approved_at']) && $r['approved_at'] !== null ? (string) $r['approved_at'] : (string) $r['created_at']),
                'plan' => (string) ($r['plan_name'] ?? 'None'),
                'total_orders' => (string) $totOrd,
                'completed_orders' => (string) $compOrd,
                'cancelled_orders' => (string) (int) ($r['cancelled_orders'] ?? 0),
                'rate_comp' => $compRate,
                'net_sales' => '₹' . PartnerCommissionService::paiseToInr((int) ($r['net_sales_paise'] ?? 0)),
                'net_comm' => '₹' . PartnerCommissionService::paiseToInr((int) ($r['net_commission_paise'] ?? 0)),
                'paid_comm' => '₹' . PartnerCommissionService::paiseToInr((int) ($r['paid_paise'] ?? 0)),
                'comm_rate' => $rateLbl,
                'last_comp' => (string) ($r['last_completed_at'] ?? '—'),
                'status' => (string) ($r['status'] ?? ''),
                'actions' => '<a class="at-btn at-btn--sm at-btn--ghost at-focusable" href="' . Security::escape($base . '/view.php?id=' . $cid) . '">Details</a>',
            ];
        }
        $columns = [
            ['label' => 'Partner', 'key' => 'partner', 'class' => 'at-col-primary'],
            ['label' => 'App Ref', 'key' => 'app_ref', 'class' => 'font-mono text-xs'],
            ['label' => 'Joined / Approved', 'key' => 'joined', 'class' => 'at-col-meta'],
            ['label' => 'Plan', 'key' => 'plan'],
            ['label' => 'Orders', 'label_html' => AdminServerList::sortHeaderLink('total_orders', 'Orders', $sort, $dir, $base . '/index.php', $queryBase), 'key' => 'total_orders', 'align' => 'num'],
            ['label' => 'Completed', 'label_html' => AdminServerList::sortHeaderLink('completed_orders', 'Completed', $sort, $dir, $base . '/index.php', $queryBase), 'key' => 'completed_orders', 'align' => 'num'],
            ['label' => 'Cancelled', 'key' => 'cancelled_orders', 'align' => 'num'],
            ['label' => 'Comp %', 'key' => 'rate_comp', 'align' => 'num'],
            ['label' => 'Net Sales', 'label_html' => AdminServerList::sortHeaderLink('net_sales', 'Net Sales', $sort, $dir, $base . '/index.php', $queryBase), 'key' => 'net_sales', 'align' => 'num'],
            ['label' => 'Commission', 'label_html' => AdminServerList::sortHeaderLink('net_commission', 'Commission', $sort, $dir, $base . '/index.php', $queryBase), 'key' => 'net_comm', 'align' => 'num'],
            ['label' => 'Paid', 'key' => 'paid_comm', 'align' => 'num'],
            ['label' => 'Rate', 'key' => 'comm_rate'],
            ['label' => 'Last Completed', 'label_html' => AdminServerList::sortHeaderLink('last_completed_at', 'Last Completed', $sort, $dir, $base . '/index.php', $queryBase), 'key' => 'last_comp', 'class' => 'at-col-meta'],
            ['label' => 'Status', 'key' => 'status'],
            ['label' => 'Action', 'key' => 'actions', 'align' => 'actions', 'raw' => true],
        ];
        $rows = $compRows;
        $emptyMessage = $perfReady ? 'No partners match the current filters.' : 'Partner tables are not installed yet.';
        require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';

        if ((int) $comparison['total_pages'] > 1) {
            admin_list_pagination((int) $comparison['page'], (int) $comparison['total'], $listPerPage, $queryBase, $base . '/index.php');
        }
        ?>
    </div>
</div>

<div class="at-admin-card">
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
            $rows[] = [
                'id' => '#' . $cid,
                'full_name' => (string) ($r['full_name'] ?? ''),
                'email' => (string) ($r['email'] ?? ''),
                'category' => PartnerAdminService::categoryLabel((string) ($r['category'] ?? '')),
                'city' => (string) ($r['city'] ?? ''),
                'registered' => PartnerAdminService::formatUtcToIst((string) ($r['created_at'] ?? '')),
                'status' => (string) ($r['status'] ?? ''),
                'actions' => '<a class="at-btn at-btn--sm at-btn--ghost at-focusable" href="' . Security::escape($base . '/application-view.php?id=' . $cid) . '">View</a>',
            ];
        }
        $columns = [
            ['label' => 'ID', 'key' => 'id'],
            ['label' => 'Full Name', 'key' => 'full_name', 'class' => 'at-col-primary'],
            ['label' => 'Email', 'key' => 'email'],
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
<?php
admin_layout_end();
