<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/list-pagination.php';

AdminDemoPerms::denyIfCannot('offers');
$useDb = Install::isSchemaReady() && AdminAuth::check();
$base = url_base() . '/admin/offers';

$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$listPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$listPerPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);
$sort = AdminServerList::resolveSort((string) ($_GET['sort'] ?? 'priority'), [
    'name' => 'name',
    'priority' => 'priority',
    'id' => 'id',
], 'priority');
$dir = (string) ($_GET['dir'] ?? 'desc');
$scopeFilter = isset($_GET['scope']) && is_string($_GET['scope']) ? trim($_GET['scope']) : '';
$statusFilter = isset($_GET['status']) && is_string($_GET['status']) ? trim($_GET['status']) : '';
$allowedScopes = ['store', 'category', 'product', 'variant', 'first_order'];
$allowedStatuses = ['active', 'inactive', 'scheduled', 'expired'];
if (!in_array($scopeFilter, $allowedScopes, true)) {
    $scopeFilter = '';
}
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

if ($useDb) {
    admin_process_list_delete('offers', $base . '/index.php');
}

$counts = $useDb ? OfferAdminService::countByStatus() : [
    'total' => 0, 'active' => 0, 'scheduled' => 0, 'inactive' => 0, 'expired' => 0,
];

admin_layout_start(['pageTitle' => 'Offers', 'activeAdminNav' => 'offers']);
$pageHeading = 'Automatic offers';
$pageDescription = 'One best offer applies per cart. Customers do not enter a code — the largest eligible discount wins.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
?>
<p class="mb-4">
    <a href="<?= Security::escape($base) ?>/edit.php" class="at-btn at-btn--primary at-focusable">Create offer</a>
</p>
<?php if ($useDb): ?>
<div class="at-offer-stats mb-4" aria-label="Offer counts">
    <div class="at-offer-stats__grid">
        <div class="at-offer-stats__cell"><span class="at-offer-stats__n"><?= (int) $counts['total'] ?></span><span class="at-offer-stats__l">Total</span></div>
        <div class="at-offer-stats__cell is-active"><span class="at-offer-stats__n"><?= (int) $counts['active'] ?></span><span class="at-offer-stats__l">Active</span></div>
        <div class="at-offer-stats__cell"><span class="at-offer-stats__n"><?= (int) $counts['scheduled'] ?></span><span class="at-offer-stats__l">Scheduled</span></div>
        <div class="at-offer-stats__cell"><span class="at-offer-stats__n"><?= (int) $counts['inactive'] ?></span><span class="at-offer-stats__l">Inactive</span></div>
        <div class="at-offer-stats__cell"><span class="at-offer-stats__n"><?= (int) $counts['expired'] ?></span><span class="at-offer-stats__l">Expired</span></div>
    </div>
</div>
<form method="get" class="at-admin-card mb-4">
    <div class="at-admin-card__body at-offer-list-filters">
        <div class="at-offer-list-filters__q">
            <label class="at-label" for="q">Search by name</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Offer name">
        </div>
        <div>
            <label class="at-label" for="status">Status</label>
            <select id="status" name="status" class="at-select at-focusable">
                <option value="">All statuses</option>
                <?php foreach ($allowedStatuses as $st): ?>
                    <option value="<?= Security::escape($st) ?>"<?= $statusFilter === $st ? ' selected' : '' ?>><?= Security::escape(OfferAdminService::statusLabel($st)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="at-label" for="scope">Scope</label>
            <select id="scope" name="scope" class="at-select at-focusable">
                <option value="">All scopes</option>
                <?php foreach ($allowedScopes as $sc): ?>
                    <option value="<?= Security::escape($sc) ?>"<?= $scopeFilter === $sc ? ' selected' : '' ?>><?= Security::escape(ucwords(str_replace('_', ' ', $sc))) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <input type="hidden" name="sort" value="<?= Security::escape($sort) ?>">
        <input type="hidden" name="dir" value="<?= Security::escape($dir) ?>">
        <input type="hidden" name="per_page" value="<?= (int) $listPerPage ?>">
        <button type="submit" class="at-btn at-btn--secondary at-focusable">Apply</button>
    </div>
</form>
<?php endif;

$queryBase = array_filter([
    'q' => $listQ !== '' ? $listQ : null,
    'status' => $statusFilter !== '' ? $statusFilter : null,
    'scope' => $scopeFilter !== '' ? $scopeFilter : null,
    'sort' => $sort !== 'priority' ? $sort : null,
    'dir' => strtolower($dir) !== 'desc' ? $dir : null,
]);

$rows = [];
$total = 0;
$totalPages = 1;
if ($useDb) {
    $list = OfferRepository::searchForAdmin(
        $listQ,
        null,
        $listPage,
        $listPerPage,
        $sort,
        $dir,
        $scopeFilter !== '' ? $scopeFilter : null,
        $statusFilter !== '' ? $statusFilter : null
    );
    $total = (int) $list['total'];
    $totalPages = (int) $list['total_pages'];
    $listPage = (int) $list['page'];
    $formatDt = static function (?string $mysql): string {
        if ($mysql === null || trim($mysql) === '') {
            return '—';
        }
        $ts = strtotime($mysql);

        return $ts ? date('d M Y, g:i A', $ts) : '—';
    };
    foreach ($list['rows'] as $o) {
        $oid = (int) $o['id'];
        $name = (string) $o['name'];
        $status = OfferAdminService::rowStatus($o);
        $target = OfferAdminService::targetSummary($o);
        $applies = Security::escape($target['label']);
        if (!$target['ok'] && $target['warning'] !== null) {
            $applies .= ' <span class="at-offer-warn" title="' . Security::escape($target['warning']) . '">⚠</span>';
        }
        $disc = ($o['discount_type'] ?? '') === 'percent'
            ? rtrim(rtrim(number_format((float) $o['discount_value'], 2, '.', ''), '0'), '.') . '%'
            : catalogue_format_price((float) $o['discount_value']);
        $minCart = $o['min_cart_value'] !== null ? catalogue_format_price((float) $o['min_cart_value']) : '—';
        $starts = $formatDt(isset($o['starts_at']) ? (string) $o['starts_at'] : null);
        $ends = $formatDt(isset($o['ends_at']) ? (string) $o['ends_at'] : null);
        $validity = $starts . ' → ' . $ends;
        $rows[] = [
            'name' => $name,
            'disc' => $disc,
            'applies' => $applies,
            'min' => $minCart,
            'validity' => $validity,
            'status' => OfferAdminService::statusLabel($status),
            'actions' => admin_table_actions($base . '/edit.php?id=' . $oid, 'Edit', 'offer', $oid, $name, $listPage, $listPerPage, $listQ),
        ];
    }
}
$columns = [
    [
        'label' => 'Name',
        'label_html' => AdminServerList::sortHeaderLink('name', 'Name', $sort, $dir, $base . '/index.php', $queryBase),
        'key' => 'name',
    ],
    ['label' => 'Discount', 'key' => 'disc', 'align' => 'num'],
    ['label' => 'Applies to', 'key' => 'applies', 'raw' => true],
    ['label' => 'Min cart', 'key' => 'min', 'align' => 'num'],
    ['label' => 'Validity', 'key' => 'validity', 'class' => 'at-offer-col-validity'],
    ['label' => 'Status', 'key' => 'status'],
    ['label' => 'Actions', 'key' => 'actions', 'align' => 'actions', 'raw' => true],
];
require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';
if ($useDb && $totalPages > 1) {
    admin_list_pagination($listPage, $total, $listPerPage, $queryBase, $base . '/index.php');
}
admin_layout_end();