<?php

declare(strict_types=1);

/** @var array<string, mixed> $result */
/** @var bool $useDb */
/** @var string $base */
/** @var array<string, mixed> $queryBase */
$kpis = $result['kpis'] ?? [];
$rows = $result['rows'] ?? [];
$total = (int) ($result['total'] ?? 0);
$page = (int) ($result['page'] ?? 1);
$perPage = (int) ($result['per_page'] ?? 25);
$totalPages = (int) ($result['total_pages'] ?? 1);
$recoveryOn = CartRecoverySettings::enabled();
?>
<div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-4">
    <p class="at-card at-card__body text-sm m-0"><strong><?= (int) ($kpis['abandoned_count'] ?? 0) ?></strong><br><span class="at-muted">Abandoned carts</span></p>
    <p class="at-card at-card__body text-sm m-0"><strong><?= Security::escape(MarketingSettings::formatInr((float) ($kpis['potential_merchandise_inr'] ?? 0))) ?></strong><br><span class="at-muted">Potential merchandise</span></p>
    <p class="at-card at-card__body text-sm m-0"><strong><?= (int) ($kpis['contacted_customers'] ?? 0) ?></strong><br><span class="at-muted">Contacted</span></p>
    <p class="at-card at-card__body text-sm m-0"><strong><?= (int) ($kpis['attributed_carts'] ?? 0) ?></strong><br><span class="at-muted">Attributed recoveries</span></p>
    <p class="at-card at-card__body text-sm m-0 col-span-2 lg:col-span-1"><strong><?= Security::escape(MarketingSettings::formatInr((float) ($kpis['attributed_revenue_inr'] ?? 0))) ?></strong><br><span class="at-muted">Attributed merchandise (estimate)</span></p>
</div>
<p class="text-xs at-muted mb-3">Attributed revenue is an estimate when a paid order matches a sent reminder — not proof the message caused the purchase.</p>
<p class="mb-3 flex flex-wrap gap-2">
    <a href="<?= Security::escape($base) ?>/templates.php" class="at-btn at-btn--secondary at-btn--sm at-focusable">Recovery templates</a>
</p>
<?php if (!$useDb): ?>
    <p class="at-muted">Install migration 1.55 to use abandoned cart recovery.</p>
    <?php return; ?>
<?php endif; ?>
<form method="get" class="at-card mb-4"><div class="at-card__body flex flex-wrap gap-3 items-end">
    <div class="flex-1 min-w-[10rem]">
        <label class="at-label" for="acr-q">Search</label>
        <input id="acr-q" name="q" class="at-input at-focusable" value="<?= Security::escape($listQ ?? '') ?>" placeholder="Name, email, mobile">
    </div>
    <div>
        <label class="at-label" for="acr-kind">Status</label>
        <select id="acr-kind" name="kind" class="at-select at-focusable">
            <?php
            $kinds = [
                'all' => 'All',
                AbandonedCartEligibilityService::KIND_MERCHANDISE_ABANDONED => 'Merchandise abandoned',
                AbandonedCartEligibilityService::KIND_ACTIVE_CART => 'Active / below threshold',
                AbandonedCartEligibilityService::KIND_ORDER_UNPAID => 'Unpaid order',
                AbandonedCartEligibilityService::KIND_PAYMENT_RETRYABLE => 'Failed payment',
                AbandonedCartEligibilityService::KIND_CONTACTED => 'Recently contacted',
            ];
            foreach ($kinds as $val => $label): ?>
                <option value="<?= Security::escape($val) ?>"<?= ($filterKind ?? 'all') === $val ? ' selected' : '' ?>><?= Security::escape($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <button type="submit" class="at-btn at-btn--primary at-focusable">Filter</button>
</div></form>
<div class="at-admin-table--cards at-admin-table overflow-x-auto">
<table class="at-admin-table__table w-full text-sm">
<thead class="hidden md:table-header-group"><tr>
    <th>Customer</th><th>Cart</th><th>Activity</th><th>Reminders</th><th>Actions</th>
</tr></thead>
<tbody>
<?php if ($rows === []): ?>
<tr><td colspan="5" class="p-4 at-muted">No matching carts.</td></tr>
<?php endif;
foreach ($rows as $row):
    $cid = (int) ($row['customer_id'] ?? 0);
    $eligible = !empty($row['eligible_for_send']) && $recoveryOn;
    $kind = (string) ($row['eligibility_kind'] ?? '');
    ?>
<tr class="at-admin-table__card" data-customer-id="<?= $cid ?>"
    data-cart-id="<?= (int) ($row['cart_id'] ?? 0) ?>"
    data-order-id="<?= (int) ($row['open_order_id'] ?? 0) ?>"
    data-recovery-kind="<?= Security::escape((string) ($row['recovery_kind'] ?? 'merchandise_cart')) ?>"
    data-customer-label="<?= Security::escape((string) ($row['customer_name'] ?? '')) ?>">
    <td data-label="Customer">
        <a class="font-semibold underline at-focusable" href="<?= Security::escape(url_base()) ?>/admin/customers/view.php?id=<?= $cid ?>"><?= Security::escape((string) ($row['customer_name'] ?? '')) ?></a>
        <div class="text-xs at-muted"><?= Security::escape((string) ($row['mobile'] ?? '')) ?> · <?= Security::escape((string) ($row['email'] ?? '')) ?></div>
        <span class="text-xs"><?= Security::escape($kind) ?></span>
    </td>
    <td data-label="Cart">
        <div><?= Security::escape(MarketingSettings::formatInr((float) ($row['purchasable_merchandise_inr'] ?? 0))) ?> merchandise</div>
        <?php if ((float) ($row['savings_inr'] ?? 0) > 0): ?>
            <div class="text-xs text-green-800">Savings <?= Security::escape(MarketingSettings::formatInr((float) $row['savings_inr'])) ?></div>
        <?php endif; ?>
        <ul class="list-none p-0 m-0 text-xs">
        <?php foreach (($row['lines_preview'] ?? []) as $line): ?>
            <li class="flex gap-2 items-center mt-1">
                <img src="<?= Security::escape((string) ($line['image_url'] ?? '')) ?>" alt="" width="32" height="32" class="rounded object-cover" loading="lazy">
                <?= Security::escape((string) ($line['product_name'] ?? '')) ?> ×<?= (int) ($line['quantity'] ?? 0) ?>
            </li>
        <?php endforeach; ?>
        </ul>
        <div class="text-xs at-muted mt-1"><?= Security::escape((string) ($row['order_payment_label'] ?? '—')) ?></div>
    </td>
    <td data-label="Activity">
        <div><?= Security::escape((string) ($row['last_activity_at'] ?? '—')) ?></div>
    </td>
    <td data-label="Reminders">
        <?= (int) ($row['reminder_count'] ?? 0) ?> successful<br>
        <span class="text-xs at-muted" title="Last successful reminder"><?= Security::escape((string) ($row['last_successful_reminder_at'] ?? ($row['last_reminder_at'] ?? '—'))) ?></span>
    </td>
    <td data-label="Actions">
        <div class="flex flex-col gap-1">
            <button type="button" class="at-btn at-btn--primary at-btn--sm at-focusable js-acr-open"<?= $eligible ? '' : ' disabled title="Not eligible or recovery disabled"' ?>>Recover cart</button>
            <a class="text-xs underline at-focusable" href="<?= Security::escape(url_base()) ?>/admin/customers/view.php?id=<?= $cid ?>#customer-cart">View cart details</a>
        </div>
    </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php
admin_list_pagination($base . '/index.php', $page, $totalPages, $perPage, $total, $queryBase);
?>
<?php require APNI_TOKRI_ROOT . '/includes/partials/admin/abandoned-cart-recovery-drawer.php'; ?>
<input type="hidden" id="acr-csrf" value="<?= Security::escape(Csrf::token()) ?>">
<input type="hidden" id="acr-ajax" value="<?= Security::escape(url_base()) ?>/admin/ajax/cart-recovery.php">