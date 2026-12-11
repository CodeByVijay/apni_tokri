<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_accounts');

$tablesReady = PartnerAdminService::tablesReady();
$base = url_base() . '/admin/partners';

$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$listPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$listPerPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);

$filterStatus = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
if ($filterStatus !== '' && !array_key_exists($filterStatus, PartnerAdminService::STATUS_LABELS)) {
    $filterStatus = '';
}

$filterCategory = isset($_GET['category']) ? trim((string) $_GET['category']) : '';
if ($filterCategory !== '' && !array_key_exists($filterCategory, PartnerAdminService::CATEGORY_LABELS)) {
    $filterCategory = '';
}

$filterFrom = isset($_GET['from']) ? trim((string) $_GET['from']) : '';
if ($filterFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterFrom) !== 1) {
    $filterFrom = '';
}

$filterTo = isset($_GET['to']) ? trim((string) $_GET['to']) : '';
if ($filterTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterTo) !== 1) {
    $filterTo = '';
}

$queryBase = array_filter([
    'q' => $listQ !== '' ? $listQ : null,
    'status' => $filterStatus !== '' ? $filterStatus : null,
    'category' => $filterCategory !== '' ? $filterCategory : null,
    'from' => $filterFrom !== '' ? $filterFrom : null,
    'to' => $filterTo !== '' ? $filterTo : null,
], static function ($v): bool {
    return $v !== null;
});

admin_layout_start(['pageTitle' => 'Partner Hub — All Partners', 'activeAdminNav' => 'partners_accounts']);
$pageHeading = 'All Partners';
$pageDescription = 'Manage partner accounts, Basic membership status, and account lifecycle transitions.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'all';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';
admin_flash_render();

if (!$tablesReady) {
    partner_admin_render_schema_notice();
}
?>
<form method="get" class="at-admin-card mb-4">
    <div class="at-admin-card__body grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
        <div class="lg:col-span-2">
            <label class="at-label" for="q">Search</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="ID, name, email, mobile, city">
        </div>
        <div>
            <label class="at-label" for="status">Status</label>
            <select id="status" name="status" class="at-select at-focusable">
                <option value="">All statuses</option>
                <?php foreach (PartnerAdminService::STATUS_LABELS as $stKey => $stLabel): ?>
                    <option value="<?= Security::escape($stKey) ?>"<?= $filterStatus === $stKey ? ' selected' : '' ?>><?= Security::escape($stLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="at-label" for="category">Category</label>
            <select id="category" name="category" class="at-select at-focusable">
                <option value="">All categories</option>
                <?php foreach (PartnerAdminService::CATEGORY_LABELS as $catKey => $catLabel): ?>
                    <option value="<?= Security::escape($catKey) ?>"<?= $filterCategory === $catKey ? ' selected' : '' ?>><?= Security::escape($catLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="at-label" for="from">From (IST)</label>
            <input id="from" type="date" name="from" class="at-input at-focusable" value="<?= Security::escape($filterFrom) ?>">
        </div>
        <div>
            <label class="at-label" for="to">To (IST)</label>
            <input id="to" type="date" name="to" class="at-input at-focusable" value="<?= Security::escape($filterTo) ?>">
        </div>
        <div class="sm:col-span-2 lg:col-span-6 flex flex-wrap gap-2">
            <input type="hidden" name="per_page" value="<?= (int) $listPerPage ?>">
            <button type="submit" class="at-btn at-btn--primary at-btn--sm at-focusable">Apply filters</button>
            <a href="<?= Security::escape($base) ?>/all.php" class="at-btn at-btn--ghost at-btn--sm at-focusable">Reset</a>
        </div>
    </div>
</form>

<?php
$list = PartnerAdminService::searchCreators([
    'q' => $listQ,
    'status' => $filterStatus,
    'category' => $filterCategory,
    'date_from' => $filterFrom,
    'date_to' => $filterTo,
], $listPage, $listPerPage);

$rows = [];
foreach ($list['rows'] as $row) {
    $cid = (int) ($row['id'] ?? 0);
    $viewHref = $base . '/view.php?id=' . $cid;
    $planName = !empty($row['plan_name']) ? (string) $row['plan_name'] : 'None';
    $rows[] = [
        'id' => '#' . $cid . ' (' . PartnerAdminService::formatAppRef($cid, isset($row['application_ref']) ? (string) $row['application_ref'] : null) . ')',
        'full_name' => (string) ($row['full_name'] ?? ''),
        'email' => (string) ($row['email'] ?? ''),
        'mobile' => (string) ($row['mobile'] ?? ''),
        'category' => PartnerAdminService::categoryLabel((string) ($row['category'] ?? '')),
        'city' => (string) ($row['city'] ?? ''),
        'membership' => $planName,
        'registered' => PartnerAdminService::formatUtcToIst((string) ($row['created_at'] ?? '')),
        'status' => (string) ($row['status'] ?? ''),
        'actions' => '<span class="at-admin-actions"><a class="at-btn at-btn--sm at-btn--ghost at-focusable" href="' . Security::escape($viewHref) . '">Manage</a></span>',
    ];
}

$columns = [
    ['label' => 'Partner ID', 'key' => 'id'],
    ['label' => 'Full Name', 'key' => 'full_name', 'class' => 'at-col-primary'],
    ['label' => 'Email', 'key' => 'email'],
    ['label' => 'Mobile', 'key' => 'mobile'],
    ['label' => 'Category', 'key' => 'category'],
    ['label' => 'City', 'key' => 'city'],
    ['label' => 'Membership', 'key' => 'membership'],
    ['label' => 'Registered (IST)', 'key' => 'registered', 'class' => 'at-col-meta'],
    ['label' => 'Status', 'key' => 'status'],
    ['label' => 'Action', 'key' => 'actions', 'align' => 'actions', 'raw' => true],
];

$emptyMessage = $tablesReady ? 'No partners match the current filters.' : 'Partner Hub tables are not installed yet.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';

if ((int) $list['total_pages'] > 1) {
    admin_list_pagination((int) $list['page'], (int) $list['total'], $listPerPage, $queryBase, $base . '/all.php');
}

admin_layout_end();
