<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/list-pagination.php';

AdminDemoPerms::denyIfCannot('pricing');

$useDb = Install::isSchemaReady() && AdminAuth::check();
$self = url_base() . '/admin/pricing/index.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $useDb) {
    Csrf::requireValid();
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $result = ['ok' => false, 'message' => 'Unknown action.'];
    if ($action === 'activate' && $id > 0) {
        $result = RawMaterialRepository::setActive($id, true);
    } elseif ($action === 'deactivate' && $id > 0) {
        $result = RawMaterialRepository::setActive($id, false);
    }
    admin_flash_set(
        (string) ($result['message'] ?? 'Done.'),
        !empty($result['ok']) ? 'success' : 'error'
    );
    header('Location: ' . $self, true, 302);
    exit;
}

$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$listStatus = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
if (!in_array($listStatus, ['active', 'inactive'], true)) {
    $listStatus = '';
}
$listPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$listPerPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);
$sort = AdminServerList::resolveSort((string) ($_GET['sort'] ?? 'name'), [
    'name' => 'name', 'code' => 'code', 'purchase_rate' => 'purchase_rate',
    'updated_at' => 'updated_at', 'is_active' => 'is_active',
], 'name');
$dir = (string) ($_GET['dir'] ?? 'asc');
$queryBase = array_filter([
    'q' => $listQ !== '' ? $listQ : null,
    'status' => $listStatus !== '' ? $listStatus : null,
]);

admin_layout_start(['pageTitle' => 'Raw materials', 'activeAdminNav' => 'pricing']);
$pageHeading = 'Raw materials';
$pageDescription = 'Purchase rates for ingredients and items used to make products. Updating a rate here does not change any product selling price.';
$breadcrumbs = [
    ['label' => 'Catalogue'],
    ['label' => 'Pricing management'],
    ['label' => 'Raw materials'],
];
$pageActionsHtml = '<a href="' . Security::escape(url_base()) . '/admin/pricing/edit.php" class="at-btn at-btn--primary at-btn--sm at-focusable">Add raw material</a>';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

if ($useDb): ?>
<form method="get" class="at-admin-card mb-4">
    <div class="at-admin-card__body flex flex-wrap gap-3 items-end">
        <div class="flex-1 min-w-[10rem]">
            <label class="at-label" for="q">Search</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Name or code">
        </div>
        <div>
            <label class="at-label" for="status">Status</label>
            <select id="status" name="status" class="at-select at-focusable">
                <option value="">All</option>
                <option value="active"<?= $listStatus === 'active' ? ' selected' : '' ?>>Active</option>
                <option value="inactive"<?= $listStatus === 'inactive' ? ' selected' : '' ?>>Inactive</option>
            </select>
        </div>
        <input type="hidden" name="per_page" value="<?= (int) $listPerPage ?>">
        <button type="submit" class="at-btn at-btn--secondary at-focusable">Search</button>
    </div>
</form>
<?php endif;

$pricingTab = 'materials';
require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-nav.php';

$columns = [
    ['label' => 'Name', 'label_html' => AdminServerList::sortHeaderLink('name', 'Name', $sort, $dir, $self, $queryBase), 'key' => 'name'],
    ['label' => 'Code', 'key' => 'code'],
    ['label' => 'Unit', 'key' => 'unit'],
    ['label' => 'Purchase rate', 'label_html' => AdminServerList::sortHeaderLink('purchase_rate', 'Purchase rate', $sort, $dir, $self, $queryBase), 'key' => 'rate', 'align' => 'num'],
    ['label' => 'Last updated', 'label_html' => AdminServerList::sortHeaderLink('updated_at', 'Last updated', $sort, $dir, $self, $queryBase), 'key' => 'updated'],
    ['label' => 'Status', 'key' => 'status'],
    ['label' => 'Actions', 'key' => 'actions', 'align' => 'actions', 'raw' => true],
];
$rows = [];
$total = 0;
$totalPages = 1;
if ($useDb) {
    $list = RawMaterialRepository::searchForAdmin($listQ, $listStatus !== '' ? $listStatus : null, $listPage, $listPerPage, $sort, $dir);
    $total = (int) $list['total'];
    $totalPages = (int) $list['total_pages'];
    $listPage = (int) $list['page'];
    foreach ($list['rows'] as $rm) {
        $rid = (int) $rm['id'];
        $isActive = (int) ($rm['is_active'] ?? 0) === 1;
        $toggleLabel = $isActive ? 'Deactivate' : 'Activate';
        $actions = '<span class="at-admin-actions">'
            . admin_action_edit_link(url_base() . '/admin/pricing/edit.php?id=' . $rid, 'Edit')
            . '<form method="post" class="at-admin-actions__form" onsubmit="return confirm('
            . json_encode($toggleLabel . ' “' . str_replace(['"', "\r", "\n"], '', (string) $rm['name']) . '”?', JSON_UNESCAPED_UNICODE)
            . ');">'
            . Csrf::field()
            . '<input type="hidden" name="id" value="' . $rid . '">'
            . '<button type="submit" name="action" value="' . ($isActive ? 'deactivate' : 'activate') . '" class="at-btn at-btn--sm ' . ($isActive ? 'at-btn--ghost' : 'at-btn--secondary') . ' at-focusable">'
            . $toggleLabel . '</button></form></span>';
        $rows[] = [
            'name' => (string) $rm['name'],
            'code' => (string) $rm['code'],
            'unit' => RawMaterialRepository::unitLabel((string) $rm['purchase_unit']),
            'rate' => '₹' . number_format((float) $rm['purchase_rate'], 2),
            'updated' => admin_format_audit_datetime((string) ($rm['updated_at'] ?? '')),
            'status' => $isActive ? 'active' : 'inactive',
            'actions' => $actions,
        ];
    }
}
$emptyMessage = 'No raw materials yet. Add your first raw material to start tracking purchase rates.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';
if ($useDb && $total > 0) {
    admin_list_pagination($listPage, $total, $listPerPage, $queryBase, $self, AdminServerList::PER_PAGE_OPTIONS, $total === 1 ? 'raw material' : 'raw materials', true, true);
}

admin_layout_end();
