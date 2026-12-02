<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/list-pagination.php';

AdminDemoPerms::denyIfCannot('pricing');

$useDb = Install::isSchemaReady() && AdminAuth::check();
$self = url_base() . '/admin/pricing/raw-materials.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $useDb) {
    Csrf::requireValid();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'activate' || $action === 'deactivate') {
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
}
$bulkErrors = [];
$bulkValues = ['name' => [], 'purchase_unit' => [], 'purchase_rate' => []];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $useDb && (string) ($_POST['action'] ?? '') === 'bulk_add') {
    Csrf::requireValid();
    $names = (array) ($_POST['bulk_name'] ?? []);
    $units = (array) ($_POST['bulk_unit'] ?? []);
    $rates = (array) ($_POST['bulk_rate'] ?? []);
    $rows = [];
    foreach ($names as $i => $n) {
        $rows[] = [
            'name' => (string) $n,
            'purchase_unit' => (string) ($units[$i] ?? ''),
            'purchase_rate' => (string) ($rates[$i] ?? ''),
        ];
    }
    $bulkValues = ['name' => array_map('strval', $names), 'purchase_unit' => array_map('strval', $units), 'purchase_rate' => array_map('strval', $rates)];
    $res = RawMaterialRepository::saveBulk($rows);
    if (!empty($res['ok'])) {
        admin_flash_set((int) $res['created'] . ' ingredient' . ((int) $res['created'] === 1 ? '' : 's') . ' added. You can update their rates any time in Purchase Rates.', 'success');
        header('Location: ' . $self, true, 302);
        exit;
    }
    $bulkErrors = (array) ($res['errors'] ?? []);
    if ($bulkErrors === [] && isset($res['message'])) {
        $bulkErrors = ['form' => (string) $res['message']];
    }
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

$pricingTab = 'materials';
require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-nav.php';

if ($useDb): ?>
<form method="get" class="at-admin-card at-pricing-filters" aria-label="Search raw materials">
    <div class="at-pricing-filters__row at-pricing-filters__row--wrap">
        <div class="at-pricing-field at-pricing-filters__search">
            <label class="at-label" for="q">Search</label>
            <input id="q" name="q" type="search" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Name or code">
        </div>
        <div class="at-pricing-field at-pricing-field--select">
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

$bulkRows = max(1, count((array) $bulkValues['name']));
if ($bulkErrors !== [] && $bulkRows === 0) {
    $bulkRows = 1;
}
$units = RawMaterialRepository::units();
?>
<details class="at-admin-card at-pricing-section at-pricing-fold" <?= $bulkErrors !== [] ? 'open' : '' ?>>
    <summary class="at-pricing-section__head at-pricing-fold__summary">
        <span>
            <span class="at-pricing-fold__title">Add many ingredients at once</span>
            <span class="at-pricing-fold__desc">Faster first-time setup — add all your vegetables in one go. You can still add them one at a time with Add raw material.</span>
        </span>
    </summary>
    <form method="post">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="bulk_add">
        <div class="at-pricing-section__body">
        <?php if ($bulkErrors !== []): ?>
            <div class="at-alert at-alert--error">Nothing was saved — fix the rows below and save again.<br><?= Security::escape(implode(' ', array_map('strval', $bulkErrors))) ?></div>
        <?php endif; ?>
            <div class="at-pricing-tablewrap">
            <table class="at-admin-table at-admin-table--cards at-admin-table--entry">
                <thead><tr>
                    <th>Ingredient name</th><th>Purchase unit</th><th>Purchase rate (₹)</th><th class="at-pricing-cell--actions"><span class="sr-only">Remove</span></th>
                </tr></thead>
                <tbody id="at-bulk-rows">
                <?php for ($i = 0; $i < $bulkRows; $i++): ?>
                    <tr data-at-bulk-row>
                        <td data-label="Ingredient name">
                            <input name="bulk_name[]" type="text" maxlength="191" class="at-input at-focusable" aria-label="Ingredient name"
                                   value="<?= Security::escape((string) ($bulkValues['name'][$i] ?? '')) ?>" placeholder="e.g. Tomato">
                        </td>
                        <td data-label="Purchase unit">
                            <select name="bulk_unit[]" class="at-select at-focusable" aria-label="Purchase unit">
                                <option value="">Choose…</option>
                                <?php foreach ($units as $u): ?>
                                    <option value="<?= Security::escape($u) ?>"<?= (string) ($bulkValues['purchase_unit'][$i] ?? '') === $u ? ' selected' : '' ?>><?= Security::escape(RawMaterialRepository::unitLabel($u)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td data-label="Purchase rate (₹)">
                            <input name="bulk_rate[]" type="number" step="0.01" min="0" inputmode="decimal" class="at-input at-focusable" aria-label="Purchase rate in rupees"
                                   value="<?= Security::escape((string) ($bulkValues['purchase_rate'][$i] ?? '')) ?>" placeholder="e.g. 40">
                        </td>
                        <td data-label="" class="at-pricing-cell--actions">
                            <button type="button" class="at-btn at-btn--sm at-btn--ghost at-focusable" data-at-bulk-remove>Remove</button>
                        </td>
                    </tr>
                <?php endfor; ?>
                </tbody>
            </table>
            </div>
            <div class="at-pricing-inline">
                <button type="button" id="at-bulk-add-row" class="at-btn at-btn--secondary at-btn--sm at-focusable">+ Add another ingredient</button>
                <p class="at-pricing-hint">The rate is per purchase unit — for example ₹40 per kg. Blank rows are ignored. If any row has an error, nothing is saved.</p>
            </div>
        </div>
        <footer class="at-pricing-section__foot">
            <p>Saves every filled row together.</p>
            <button type="submit" class="at-btn at-btn--primary at-focusable">Save ingredients</button>
        </footer>
    </form>
</details>
<script>
(function () {
    var tbody = document.getElementById('at-bulk-rows');
    var addBtn = document.getElementById('at-bulk-add-row');
    if (!tbody || !addBtn) return;
    addBtn.addEventListener('click', function () {
        var row = tbody.querySelector('[data-at-bulk-row]');
        var clone = row.cloneNode(true);
        clone.querySelectorAll('input').forEach(function (inp) { inp.value = ''; });
        clone.querySelectorAll('select').forEach(function (sel) { sel.selectedIndex = 0; });
        tbody.appendChild(clone);
    });
    tbody.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-at-bulk-remove]');
        if (!btn) return;
        var rows = tbody.querySelectorAll('[data-at-bulk-row]');
        if (rows.length <= 1) {
            var row = btn.closest('[data-at-bulk-row]');
            row.querySelectorAll('input').forEach(function (inp) { inp.value = ''; });
            row.querySelectorAll('select').forEach(function (sel) { sel.selectedIndex = 0; });
            return;
        }
        btn.closest('[data-at-bulk-row]').remove();
    });
})();
</script>
<?php
$tableClass = 'at-admin-table at-admin-table--compact';
$columns = [
    ['label' => 'Name', 'label_html' => AdminServerList::sortHeaderLink('name', 'Name', $sort, $dir, $self, $queryBase), 'key' => 'name', 'class' => 'is-grow'],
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
