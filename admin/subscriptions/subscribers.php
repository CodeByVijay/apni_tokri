<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$status = isset($_GET['status']) ? (string) $_GET['status'] : '';
$q = isset($_GET['q']) ? (string) $_GET['q'] : '';
$rows = SubscriptionOperationsService::subscribers($status, $q);
$base = url_base();

admin_layout_start(['pageTitle' => 'Subscription customers', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Subscription customers';
$pageDescription = 'Purchased subscriptions. Current plan settings are not applied backwards.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-ops-nav.php';
?>
<form method="get" class="at-admin-card mb-4">
    <div class="at-admin-card__body flex flex-wrap gap-3 items-end">
        <div>
            <label class="at-label" for="status">Status</label>
            <select id="status" name="status" class="at-input at-focusable">
                <option value="">All</option>
                <?php foreach (['active', 'paused', 'pending_payment', 'completed', 'cancelled'] as $opt): ?>
                    <option value="<?= Security::escape($opt) ?>"<?= $status === $opt ? ' selected' : '' ?>><?= Security::escape($opt) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="flex-1 min-w-[12rem]">
            <label class="at-label" for="q">Search</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($q) ?>" placeholder="Name, mobile, subscription number">
        </div>
        <button class="at-btn at-btn--secondary at-focusable" type="submit">Filter</button>
    </div>
</form>
<div class="at-admin-card">
    <?php if ($rows === []): ?>
        <p class="at-muted px-5 py-4">No subscriptions match this filter.</p>
    <?php else: ?>
        <div class="at-admin-table-wrap">
            <table class="at-admin-table">
                <thead><tr><th>Customer</th><th>Subscription</th><th>Status</th><th>Remaining</th><th>Paid</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><?= Security::escape((string) ($row['customer_name'] ?: $row['mobile'])) ?><br><span class="text-xs at-muted"><?= Security::escape((string) $row['mobile']) ?></span></td>
                        <td><?= Security::escape((string) $row['subscription_number']) ?></td>
                        <td><?= Security::escape((string) $row['status']) ?></td>
                        <td><?= (int) $row['deliveries_remaining'] ?></td>
                        <td><?= Security::escape(catalogue_format_price((float) $row['price_paid'])) ?></td>
                        <td><a href="<?= Security::escape($base . '/admin/subscriptions/subscriber.php?id=' . (int) $row['id']) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php
admin_layout_end();