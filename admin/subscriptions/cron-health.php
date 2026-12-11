<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$rows = SubscriptionOperationsService::cronHealth();

admin_layout_start(['pageTitle' => 'Subscription background jobs', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Background jobs';
$pageDescription = 'Times come from the subscription recovery log. A blank time means that job has not recorded a run yet.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-ops-nav.php';
?>
<div class="at-admin-card mb-4">
    <div class="at-admin-table-wrap">
        <table class="at-admin-table">
            <thead><tr><th>Process</th><th>Last attempt</th><th>Last success</th><th>Last status</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><?= Security::escape((string) $row['label']) ?></td>
                    <td><?= Security::escape((string) ($row['last_attempt'] ?: 'Not recorded')) ?></td>
                    <td><?= Security::escape((string) ($row['last_success'] ?: 'Not recorded')) ?></td>
                    <td><?= Security::escape((string) ($row['last_status'] ?: '—')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<p class="text-sm at-muted">Customer notifications use the existing notification queue. That queue does not write these subscription job rows, so its last run is not shown here. Jobs: auto-confirm baskets, generate delivery orders, recover reservations.</p>
<?php admin_layout_end();