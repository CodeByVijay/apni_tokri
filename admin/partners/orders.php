<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_orders');

$base = url_base() . '/admin/partners';
$orderBase = url_base() . '/admin/orders';
$tablesReady = PartnerStepBAdminService::tablesReady();

$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$listPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$listPerPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);
$filterCreatorId = isset($_GET['creator_id']) ? (int) $_GET['creator_id'] : 0;
$filterSource = isset($_GET['source']) ? trim((string) $_GET['source']) : '';
if (!in_array($filterSource, ['coupon', 'referral'], true)) {
    $filterSource = '';
}
$filterPayStatus = isset($_GET['payment_status']) ? trim((string) $_GET['payment_status']) : '';
$filterOrdStatus = isset($_GET['order_status']) ? trim((string) $_GET['order_status']) : '';
$filterFrom = isset($_GET['from']) ? trim((string) $_GET['from']) : '';
$filterTo = isset($_GET['to']) ? trim((string) $_GET['to']) : '';

$queryBase = array_filter([
    'q' => $listQ !== '' ? $listQ : null,
    'creator_id' => $filterCreatorId > 0 ? (string) $filterCreatorId : null,
    'source' => $filterSource !== '' ? $filterSource : null,
    'payment_status' => $filterPayStatus !== '' ? $filterPayStatus : null,
    'order_status' => $filterOrdStatus !== '' ? $filterOrdStatus : null,
    'from' => $filterFrom !== '' ? $filterFrom : null,
    'to' => $filterTo !== '' ? $filterTo : null,
], static function ($v): bool {
    return $v !== null;
});

admin_layout_start(['pageTitle' => 'Partner Hub — Partner Orders', 'activeAdminNav' => 'partners_orders']);
$pageHeading = 'Partner Orders';
$pageDescription = 'Immutable order attributions recorded at checkout along with payment and order status.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'orders';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';

if (!$tablesReady):
?>
    <div class="at-alert at-alert--warn mb-4">
        <strong>Partner attribution tables are not configured yet.</strong>
        Apply <code>database/migrations/1.67.0_partner_hub_step_b_coupons_referrals.sql</code> after owner approval.
    </div>
<?php
else:
?>
<form method="get" class="at-admin-card mb-4">
    <div class="at-admin-card__body grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
        <div class="lg:col-span-2">
            <label class="at-label" for="q">Search</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Order #, partner name, coupon, referral code">
        </div>
        <div>
            <label class="at-label" for="source">Source</label>
            <select id="source" name="source" class="at-select at-focusable">
                <option value="">All sources</option>
                <option value="coupon"<?= $filterSource === 'coupon' ? ' selected' : '' ?>>Coupon</option>
                <option value="referral"<?= $filterSource === 'referral' ? ' selected' : '' ?>>Referral</option>
            </select>
        </div>
        <div>
            <label class="at-label" for="payment_status">Payment Status</label>
            <select id="payment_status" name="payment_status" class="at-select at-focusable">
                <option value="">All</option>
                <?php foreach (['pending', 'paid', 'failed', 'refunded'] as $ps): ?>
                    <option value="<?= Security::escape($ps) ?>"<?= $filterPayStatus === $ps ? ' selected' : '' ?>><?= Security::escape(ucfirst($ps)) ?></option>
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
        <div class="sm:col-span-2 lg:col-span-6 flex flex-wrap gap-2">
            <input type="hidden" name="per_page" value="<?= (int) $listPerPage ?>">
            <button type="submit" class="at-btn at-btn--primary at-btn--sm at-focusable">Filter</button>
            <a href="<?= Security::escape($base) ?>/orders.php" class="at-btn at-btn--ghost at-btn--sm at-focusable">Reset</a>
        </div>
    </div>
</form>

<?php
    $list = PartnerStepBAdminService::searchAttributedOrders([
        'q' => $listQ,
        'creator_id' => $filterCreatorId,
        'source' => $filterSource,
        'payment_status' => $filterPayStatus,
        'order_status' => $filterOrdStatus,
        'date_from' => $filterFrom,
        'date_to' => $filterTo,
    ], $listPage, $listPerPage);

    $rows = [];
    $canViewOrders = Permission::can('orders.manage');
    foreach ($list['rows'] as $row) {
        $oid = (int) $row['order_id'];
        $ordNum = (string) ($row['order_number'] ?? ('#' . $oid));
        $orderLink = $canViewOrders
            ? '<a class="underline font-bold" href="' . Security::escape($orderBase . '/view.php?id=' . $oid) . '">' . Security::escape($ordNum) . '</a>'
            : Security::escape($ordNum);
        $identifier = (string) ($row['attribution_source'] === 'coupon'
            ? ($row['coupon_code_snapshot'] ?? '—')
            : ($row['referral_code_snapshot'] ?? '—'));
        $refundSt = trim((string) ($row['refund_status'] ?? ''));

        $rows[] = [
            'order_number' => $orderLink,
            'placed_at' => (string) ($row['placed_at'] ?? '—'),
            'partner' => '<a class="underline" href="' . Security::escape($base . '/view.php?id=' . (int) $row['creator_id']) . '">' . Security::escape((string) $row['partner_name']) . '</a>',
            'source' => ucfirst((string) $row['attribution_source']),
            'identifier' => $identifier,
            'net_sales' => '₹' . number_format(((int) ($row['net_product_sales_paise'] ?? 0)) / 100, 2),
            'amount' => '₹' . number_format((float) ($row['grand_total'] ?? 0), 2),
            'payment_status' => (string) ($row['payment_status'] ?? ''),
            'status' => (string) ($row['order_status'] ?? ''),
            'refund' => $refundSt !== '' ? $refundSt : 'None',
        ];
    }

    $columns = [
        ['label' => 'Order #', 'key' => 'order_number', 'raw' => true],
        ['label' => 'Order Date', 'key' => 'placed_at', 'class' => 'at-col-meta'],
        ['label' => 'Partner', 'key' => 'partner', 'raw' => true],
        ['label' => 'Source', 'key' => 'source'],
        ['label' => 'Coupon / Referral', 'key' => 'identifier', 'class' => 'font-mono'],
        ['label' => 'Net Product Sales', 'key' => 'net_sales', 'align' => 'num'],
        ['label' => 'Customer Paid', 'key' => 'amount', 'align' => 'num'],
        ['label' => 'Payment', 'key' => 'payment_status'],
        ['label' => 'Order Status', 'key' => 'status'],
        ['label' => 'Refund Status', 'key' => 'refund'],
    ];
    $emptyMessage = 'No attributed partner orders found.';
    require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';

    if ((int) $list['total_pages'] > 1) {
        admin_list_pagination((int) $list['page'], (int) $list['total'], $listPerPage, $queryBase, $base . '/orders.php');
    }
endif;

admin_layout_end();
