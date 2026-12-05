<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/list-pagination.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$listPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$listPerPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);
$base = url_base() . '/admin/subscriptions/stalled-substitutions.php';

admin_layout_start(['pageTitle' => 'Stalled substitutions', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Stalled subscription substitutions';
$pageDescription = 'The current substitution service waits for a customer decision before it changes the basket. An admin-only replacement without that decision is not available, so this queue is unchanged.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

$list = ['rows' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1];
if (Install::isSchemaReady()) {
    $list = SubscriptionFulfilmentService::searchStalledSubstitutionsForAdmin($listQ, $listPage, $listPerPage);
}
$rows = $list['rows'];
?>
<?php if (Install::isSchemaReady()): ?>
<form method="get" class="at-admin-card mb-4">
    <div class="at-admin-card__body flex flex-wrap gap-3 items-end">
        <div class="flex-1 min-w-[10rem]">
            <label class="at-label" for="q">Search</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Subscription #, customer">
        </div>
        <button type="submit" class="at-btn at-btn--secondary at-focusable">Search</button>
    </div>
</form>
<?php endif; ?>
<div class="at-admin-card">
    <?php if ($rows === []): ?>
        <p class="at-muted px-5 py-4">No stalled substitution requests.</p>
    <?php else: ?>
        <div class="at-admin-table-wrap">
            <table class="at-admin-table">
                <thead>
                <tr>
                    <th>Delivery date</th>
                    <th>Customer</th>
                    <th>Subscription</th>
                    <th>Waiting since</th>
                    <th>Price diff</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><?= Security::escape((string) $r['delivery_date']) ?></td>
                        <td><?= Security::escape((string) ($r['customer_name'] ?: $r['mobile'])) ?></td>
                        <td><?= Security::escape((string) $r['subscription_number']) ?></td>
                        <td><?= Security::escape((string) ($r['stalled_since'] ?? '')) ?></td>
                        <td class="is-num">₹<?= number_format((float) ($r['price_difference_inr'] ?? 0), 2) ?></td>
                        <td>
                            <a class="at-btn at-btn--secondary at-btn--sm at-focusable"
                               href="<?= Security::escape(url_base() . '/admin/subscriptions/substitution-edit.php?id=' . (int) $r['substitution_id']) ?>">
                                Resolve
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php admin_render_list_pagination($base, $list, array_filter(['q' => $listQ !== '' ? $listQ : null])); ?>
    <?php endif; ?>
</div>
<?php admin_layout_end(); ?>