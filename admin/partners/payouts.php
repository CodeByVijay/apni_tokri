<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_payouts');

$base = url_base() . '/admin/partners';
$tablesReady = PartnerStepCAdminService::tablesReady();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    if (!Permission::can('partners.payouts.manage')) {
        admin_flash_set('You do not have permission to manage partner payouts.', 'error');
    } else {
        $res = PartnerPayoutService::transitionPayout(
            (int) ($_POST['request_id'] ?? 0),
            trim((string) ($_POST['action'] ?? '')),
            (string) ($_POST['remarks'] ?? ''),
            AdminAuth::id(),
            (string) ($_POST['transaction_reference'] ?? ''),
            (string) ($_POST['paid_date'] ?? '')
        );
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
    }
    header('Location: ' . $base . '/payouts.php', true, 302);
    exit;
}

$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$listPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$listPerPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);
$filterStatus = isset($_GET['status']) ? trim((string) $_GET['status']) : '';

$queryBase = array_filter([
    'q' => $listQ !== '' ? $listQ : null,
    'status' => $filterStatus !== '' ? $filterStatus : null,
], static function ($v): bool {
    return $v !== null;
});

admin_layout_start(['pageTitle' => 'Partner Hub — Payouts', 'activeAdminNav' => 'partners_payouts']);
$pageHeading = 'Partner Payouts';
$pageDescription = 'Review withdrawal requests, approve or reject with reason, and record manual UPI / Bank settlements.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'payouts';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';
admin_flash_render();

if (!$tablesReady):
?>
    <div class="at-alert at-alert--warn mb-4">
        <strong>Partner payout tables are not configured yet.</strong>
        Apply <code>database/migrations/1.68.0_partner_hub_step_c_commissions_payouts.sql</code> after owner approval.
    </div>
<?php
else:
?>
<form method="get" class="at-admin-card mb-4">
    <div class="at-admin-card__body grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
        <div>
            <label class="at-label" for="q">Search</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Request #, partner, transaction ref">
        </div>
        <div>
            <label class="at-label" for="status">Status</label>
            <select id="status" name="status" class="at-select at-focusable">
                <option value="">All</option>
                <?php foreach (['pending', 'approved', 'paid', 'rejected'] as $st): ?>
                    <option value="<?= Security::escape($st) ?>"<?= $filterStatus === $st ? ' selected' : '' ?>><?= Security::escape(ucfirst($st)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="flex gap-2">
            <input type="hidden" name="per_page" value="<?= (int) $listPerPage ?>">
            <button type="submit" class="at-btn at-btn--primary at-btn--sm at-focusable">Filter</button>
            <a href="<?= Security::escape($base) ?>/payouts.php" class="at-btn at-btn--ghost at-btn--sm at-focusable">Reset</a>
        </div>
    </div>
</form>

<?php
    $list = PartnerStepCAdminService::searchPayouts(['q' => $listQ, 'status' => $filterStatus], $listPage, $listPerPage);
    $canManage = Permission::can('partners.payouts.manage');
    $rows = [];
    foreach ($list['rows'] as $r) {
        $reqId = (int) $r['id'];
        $st = (string) $r['status'];
        $snap = json_decode((string) ($r['payout_snapshot_json'] ?? '{}'), true);
        if (!is_array($snap)) {
            $snap = [];
        }
        $dest = ($r['payment_method'] === 'upi')
            ? ('UPI: ' . (string) ($snap['upi_id'] ?? '—'))
            : ('Bank: ' . (string) ($snap['account_number_masked'] ?? '—') . ' (' . (string) ($snap['ifsc_code'] ?? '') . ')');

        $actionHtml = '—';
        if ($canManage && $st === 'pending') {
            $actionHtml = '<form method="post" class="flex flex-wrap gap-1 items-center">'
                . Csrf::field()
                . '<input type="hidden" name="request_id" value="' . $reqId . '">'
                . '<input name="remarks" required minlength="3" maxlength="500" class="at-input text-xs py-1 px-2" style="width:140px" placeholder="Remarks / reason">'
                . '<button type="submit" name="action" value="approve" class="at-btn at-btn--primary at-btn--sm">Approve</button>'
                . '<button type="submit" name="action" value="reject" class="at-btn at-btn--danger at-btn--sm" onclick="return confirm(\'Reject request and release reserved balance?\');">Reject</button>'
                . '</form>';
        } elseif ($canManage && $st === 'approved') {
            $actionHtml = '<form method="post" class="flex flex-wrap gap-1 items-center">'
                . Csrf::field()
                . '<input type="hidden" name="request_id" value="' . $reqId . '">'
                . '<input name="transaction_reference" required maxlength="120" class="at-input text-xs py-1 px-2" style="width:120px" placeholder="UTR / Txn Ref">'
                . '<input type="date" name="paid_date" required value="' . date('Y-m-d') . '" class="at-input text-xs py-1 px-2" style="width:130px">'
                . '<input name="remarks" required minlength="3" maxlength="500" class="at-input text-xs py-1 px-2" style="width:120px" placeholder="Remarks">'
                . '<button type="submit" name="action" value="mark_paid" class="at-btn at-btn--primary at-btn--sm">Mark Paid</button>'
                . '<button type="submit" name="action" value="reject" class="at-btn at-btn--danger at-btn--sm" onclick="return confirm(\'Reject and release reserved balance?\');">Reject</button>'
                . '</form>';
        } elseif ($st === 'paid') {
            $actionHtml = '<span class="text-xs at-muted">Ref: ' . Security::escape((string) ($r['transaction_reference'] ?? '')) . ' (' . Security::escape((string) ($r['paid_date'] ?? '')) . ')</span>';
        } elseif ($st === 'rejected') {
            $actionHtml = '<span class="text-xs at-muted">' . Security::escape((string) ($r['rejection_reason'] ?? '')) . '</span>';
        }

        $rows[] = [
            'request_number' => (string) $r['request_number'],
            'partner' => '<a class="underline" href="' . Security::escape($base . '/view.php?id=' . (int) $r['creator_id']) . '">' . Security::escape((string) $r['partner_name']) . '</a>',
            'amount' => '₹' . PartnerCommissionService::paiseToInr((int) $r['amount_paise']),
            'destination' => $dest,
            'requested' => PartnerAdminService::formatUtcToIst((string) $r['requested_at']),
            'status' => $st,
            'actions' => $actionHtml,
        ];
    }

    $columns = [
        ['label' => 'Request #', 'key' => 'request_number', 'class' => 'font-mono'],
        ['label' => 'Partner', 'key' => 'partner', 'raw' => true],
        ['label' => 'Amount', 'key' => 'amount', 'align' => 'num'],
        ['label' => 'Method & Destination', 'key' => 'destination'],
        ['label' => 'Requested (IST)', 'key' => 'requested', 'class' => 'at-col-meta'],
        ['label' => 'Status', 'key' => 'status'],
        ['label' => 'Actions / Settlement', 'key' => 'actions', 'raw' => true],
    ];
    $emptyMessage = 'No payout requests yet.';
    require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';

    if ((int) $list['total_pages'] > 1) {
        admin_list_pagination((int) $list['page'], (int) $list['total'], $listPerPage, $queryBase, $base . '/payouts.php');
    }
endif;

admin_layout_end();
