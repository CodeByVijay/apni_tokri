<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_commissions');

$base = url_base() . '/admin/partners';
$orderBase = url_base() . '/admin/orders';
$tablesReady = PartnerStepCAdminService::tablesReady();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rate_override') {
    Csrf::requireValid();
    if (!Permission::can('partners.commissions.manage')) {
        admin_flash_set('You do not have permission to manage commission overrides.', 'error');
    } else {
        $res = PartnerStepCAdminService::savePartnerRateOverride(
            (int) ($_POST['creator_id'] ?? 0),
            (string) ($_POST['commission_percent'] ?? ''),
            (string) ($_POST['reason'] ?? ''),
            AdminAuth::id()
        );
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
    }
    header('Location: ' . $base . '/commissions.php', true, 302);
    exit;
}

$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$listPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$listPerPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);
$filterStatus = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
$filterFrom = isset($_GET['from']) ? trim((string) $_GET['from']) : '';
$filterTo = isset($_GET['to']) ? trim((string) $_GET['to']) : '';

$queryBase = array_filter([
    'q' => $listQ !== '' ? $listQ : null,
    'status' => $filterStatus !== '' ? $filterStatus : null,
    'from' => $filterFrom !== '' ? $filterFrom : null,
    'to' => $filterTo !== '' ? $filterTo : null,
], static function ($v): bool {
    return $v !== null;
});

admin_layout_start(['pageTitle' => 'Partner Hub — Commissions', 'activeAdminNav' => 'partners_commissions']);
$pageHeading = 'Partner Commissions';
$pageDescription = 'Auditable commission snapshots, holding periods, and refund reversals.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'commissions';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';
admin_flash_render();

if (!$tablesReady):
?>
    <div class="at-alert at-alert--warn mb-4">
        <strong>Partner commission tables are not configured yet.</strong>
        Apply <code>database/migrations/1.68.0_partner_hub_step_c_commissions_payouts.sql</code> after owner approval.
    </div>
<?php
else:
    $summary = PartnerStepCAdminService::commissionSummaryPaise();
    $cards = [
        ['label' => 'Pending (Awaiting Delivery)', 'paise' => $summary['pending']],
        ['label' => 'On Hold', 'paise' => $summary['on_hold']],
        ['label' => 'Available', 'paise' => $summary['available']],
        ['label' => 'Paid', 'paise' => $summary['paid']],
        ['label' => 'Reversed / Cancelled', 'paise' => $summary['reversed']],
    ];
?>
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4 mb-5">
    <?php foreach ($cards as $card): ?>
        <div class="at-admin-card at-kpi">
            <div class="at-admin-card__body">
                <p class="text-xs font-semibold uppercase tracking-wide at-muted"><?= Security::escape($card['label']) ?></p>
                <p class="text-xl font-extrabold mt-1">₹<?= Security::escape(PartnerCommissionService::paiseToInr($card['paise'])) ?></p>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php if (Permission::can('partners.commissions.manage')): ?>
<form method="post" class="at-admin-card mb-4">
    <div class="at-admin-card__head"><h3 class="font-bold text-sm">Partner-Wise Commission Override (Optional)</h3></div>
    <div class="at-admin-card__body grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="rate_override">
        <div>
            <label class="at-label" for="ov_creator_id">Partner ID</label>
            <input id="ov_creator_id" type="number" min="1" name="creator_id" required class="at-input at-focusable" placeholder="e.g. 12">
        </div>
        <div>
            <label class="at-label" for="ov_percent">Rate % (blank = clear)</label>
            <input id="ov_percent" type="number" step="0.01" min="0" max="100" name="commission_percent" class="at-input at-focusable" placeholder="e.g. 7.50">
        </div>
        <div>
            <label class="at-label" for="ov_reason">Reason</label>
            <input id="ov_reason" name="reason" required minlength="3" maxlength="500" class="at-input at-focusable" placeholder="Audit reason">
        </div>
        <div>
            <button type="submit" class="at-btn at-btn--secondary at-btn--sm at-focusable">Save Override</button>
        </div>
    </div>
</form>
<?php endif; ?>

<form method="get" class="at-admin-card mb-4">
    <div class="at-admin-card__body grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
        <div class="lg:col-span-2">
            <label class="at-label" for="q">Search</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Order #, partner name, email">
        </div>
        <div>
            <label class="at-label" for="status">Status</label>
            <select id="status" name="status" class="at-select at-focusable">
                <option value="">All statuses</option>
                <?php foreach (['pending', 'on_hold', 'available', 'reserved', 'paid', 'cancelled', 'reversed'] as $st): ?>
                    <option value="<?= Security::escape($st) ?>"<?= $filterStatus === $st ? ' selected' : '' ?>><?= Security::escape(ucwords(str_replace('_', ' ', $st))) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="at-label" for="from">From</label>
            <input id="from" type="date" name="from" class="at-input at-focusable" value="<?= Security::escape($filterFrom) ?>">
        </div>
        <div>
            <label class="at-label" for="to">To</label>
            <input id="to" type="date" name="to" class="at-input at-focusable" value="<?= Security::escape($filterTo) ?>">
        </div>
        <div class="sm:col-span-2 lg:col-span-5 flex gap-2">
            <input type="hidden" name="per_page" value="<?= (int) $listPerPage ?>">
            <button type="submit" class="at-btn at-btn--primary at-btn--sm at-focusable">Filter</button>
            <a href="<?= Security::escape($base) ?>/commissions.php" class="at-btn at-btn--ghost at-btn--sm at-focusable">Reset</a>
        </div>
    </div>
</form>

<?php
    $list = PartnerStepCAdminService::searchCommissions([
        'q' => $listQ,
        'status' => $filterStatus,
        'from' => $filterFrom,
        'to' => $filterTo,
    ], $listPage, $listPerPage);

    $rows = [];
    $canOrders = Permission::can('orders.manage');
    foreach ($list['rows'] as $r) {
        $oid = (int) $r['order_id'];
        $ordNum = (string) ($r['order_number'] ?? ('#' . $oid));
        $ordHtml = $canOrders
            ? '<a class="underline font-bold" href="' . Security::escape($orderBase . '/view.php?id=' . $oid) . '">' . Security::escape($ordNum) . '</a>'
            : Security::escape($ordNum);

        $rows[] = [
            'partner' => '<a class="underline" href="' . Security::escape($base . '/view.php?id=' . (int) $r['creator_id']) . '">' . Security::escape((string) $r['partner_name']) . '</a>',
            'order_number' => $ordHtml,
            'eligible' => '₹' . PartnerCommissionService::paiseToInr((int) $r['eligible_amount_paise']),
            'rate' => number_format((float) $r['rate_percent'], 2) . '%',
            'commission' => '₹' . PartnerCommissionService::paiseToInr((int) $r['commission_paise']),
            'reversed' => '₹' . PartnerCommissionService::paiseToInr((int) $r['reversed_paise']),
            'status' => (string) $r['status'],
            'holding_ends' => PartnerAdminService::formatUtcToIst(isset($r['holding_ends_at']) ? (string) $r['holding_ends_at'] : null),
        ];
    }
    $columns = [
        ['label' => 'Partner', 'key' => 'partner', 'raw' => true],
        ['label' => 'Order #', 'key' => 'order_number', 'raw' => true],
        ['label' => 'Eligible Amount', 'key' => 'eligible', 'align' => 'num'],
        ['label' => 'Rate', 'key' => 'rate', 'align' => 'num'],
        ['label' => 'Commission', 'key' => 'commission', 'align' => 'num'],
        ['label' => 'Reversed', 'key' => 'reversed', 'align' => 'num'],
        ['label' => 'Status', 'key' => 'status'],
        ['label' => 'Holding Ends (IST)', 'key' => 'holding_ends', 'class' => 'at-col-meta'],
    ];
    $emptyMessage = 'No commissions recorded yet.';
    require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';

    if ((int) $list['total_pages'] > 1) {
        admin_list_pagination((int) $list['page'], (int) $list['total'], $listPerPage, $queryBase, $base . '/commissions.php');
    }
endif;

admin_layout_end();
