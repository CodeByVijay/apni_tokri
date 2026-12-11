<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$rows = SubscriptionOperationsService::renewals();
$base = url_base();

admin_layout_start(['pageTitle' => 'Subscription renewals', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Nearing completion';
$pageDescription = 'Manual renewal only. Nothing here charges the customer or starts a new subscription.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-ops-nav.php';
?>
<div class="at-admin-card">
    <?php if ($rows === []): ?>
        <p class="at-muted px-5 py-4">No active subscriptions are within 3 remaining deliveries or 14 days of the calendar end.</p>
    <?php else: ?>
        <div class="at-admin-table-wrap">
            <table class="at-admin-table">
                <thead><tr><th>Customer</th><th>Plan purchased</th><th>Status</th><th>Remaining</th><th>Calendar end</th><th>Plan still published</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><?= Security::escape((string) ($row['customer_name'] ?: $row['mobile'])) ?></td>
                        <td><?= Security::escape((string) ($row['plan_name'] ?: 'Saved plan')) ?></td>
                        <td><?= Security::escape((string) $row['status']) ?></td>
                        <td><?= (int) $row['deliveries_remaining'] ?></td>
                        <td><?= Security::escape((string) ($row['calendar_end_date'] ?: '—')) ?></td>
                        <td><?= !empty($row['plan_published']) ? 'Yes — customer can renew from their account' : 'No — they must choose a published plan' ?></td>
                        <td><a href="<?= Security::escape($base . '/admin/subscriptions/subscriber.php?id=' . (int) $row['id']) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php admin_layout_end();