<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$row = SubscriptionOperationsService::subscriber($id);
$base = url_base();

admin_layout_start(['pageTitle' => 'Subscription', 'activeAdminNav' => 'subscriptions']);
if ($row === null) {
    $pageHeading = 'Subscription not found';
    require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
    echo '<p class="at-muted">That subscription is not in the database.</p>';
    admin_layout_end();
    exit;
}
$snap = is_array($row['snapshot']) ? $row['snapshot'] : [];
$pageHeading = (string) $row['subscription_number'];
$pageDescription = (string) ($row['customer_name'] ?: $row['mobile']);
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-ops-nav.php';

$upcoming = null;
$completed = 0;
foreach ($row['days'] as $day) {
    if ((string) $day['status'] === 'delivered') {
        $completed++;
    }
    if ($upcoming === null && (string) $day['status'] === 'scheduled') {
        $upcoming = $day;
    }
}
?>
<section class="at-card mb-4"><div class="at-card__body grid sm:grid-cols-2 lg:grid-cols-3 gap-3 text-sm">
    <p><span class="at-muted">Contact</span><br><?= Security::escape((string) $row['mobile']) ?><?php if (!empty($row['email'])): ?><br><?= Security::escape((string) $row['email']) ?><?php endif; ?></p>
    <p><span class="at-muted">Purchased plan</span><br><?= Security::escape((string) ($snap['name'] ?? 'Saved plan')) ?></p>
    <p><span class="at-muted">Status</span><br><?= Security::escape((string) $row['status']) ?></p>
    <p><span class="at-muted">Purchase date</span><br><?= Security::escape((string) ($row['activated_at'] ?: $row['created_at'])) ?></p>
    <p><span class="at-muted">Amount paid</span><br><?= Security::escape(catalogue_format_price((float) $row['price_paid'])) ?></p>
    <p><span class="at-muted">Purchased delivery policy</span><br><?= Security::escape((string) ($row['purchased_policy_mode'] !== '' ? $row['purchased_policy_mode'] : 'Included in the saved plan')) ?></p>
    <p><span class="at-muted">Purchased net daily allowance</span><br><?= Security::escape(catalogue_format_price((float) $row['net_allowance'])) ?></p>
    <p><span class="at-muted">Deliveries</span><br><?= count($row['days']) ?> scheduled rows · <?= $completed ?> delivered · <?= (int) $row['deliveries_remaining'] ?> remaining</p>
    <p><span class="at-muted">Upcoming</span><br><?= $upcoming ? Security::escape((string) $upcoming['delivery_date']) : 'None scheduled' ?></p>
</section>

<h2 class="text-lg font-semibold mb-2">Schedule</h2>
<div class="at-admin-table-wrap mb-6">
    <table class="at-admin-table">
        <thead><tr><th>Date</th><th>Day</th><th>Basket</th><th>Order</th><th>Payment</th></tr></thead>
        <tbody>
        <?php foreach ($row['days'] as $day): ?>
            <tr>
                <td><?= Security::escape((string) $day['delivery_date']) ?></td>
                <td><?= Security::escape((string) $day['status']) ?></td>
                <td><?= Security::escape((string) (($day['basket_row_status'] ?? '') !== '' ? $day['basket_row_status'] . ' / ' . ($day['source_type'] ?? '') : '—')) ?></td>
                <td>
                    <?php if (!empty($day['delivery_id'])): ?>
                        <a href="<?= Security::escape($base . '/admin/deliveries/view.php?id=' . (int) $day['delivery_id']) ?>"><?= Security::escape((string) $day['order_number']) ?></a>
                    <?php else: ?>—<?php endif; ?>
                </td>
                <td><?= (string) ($day['payment_status'] ?? '') === 'paid' ? 'Prepaid order' : Security::escape((string) (($day['payment_status'] ?? '') !== '' ? $day['payment_status'] : '—')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<h2 class="text-lg font-semibold mb-2">Additional payments</h2>
<?php if ($row['allowance_payments'] === []): ?>
    <p class="at-muted text-sm mb-4">No additional product payments on this subscription.</p>
<?php else: ?>
    <ul class="text-sm mb-4">
        <?php foreach ($row['allowance_payments'] as $pay): ?>
            <li><?= Security::escape(catalogue_format_price((float) $pay['amount_inr'])) ?> · <?= Security::escape((string) $pay['status']) ?> · <?= Security::escape((string) $pay['created_at']) ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<h2 class="text-lg font-semibold mb-2">Cancellation</h2>
<?php if ($row['cancellations'] === []): ?>
    <p class="at-muted text-sm mb-4">No cancellation requests.</p>
<?php else: ?>
    <ul class="text-sm mb-4">
        <?php foreach ($row['cancellations'] as $can): ?>
            <li><?= Security::escape((string) $can['status']) ?> · requested <?= Security::escape((string) $can['requested_at']) ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<details class="at-card">
    <summary class="at-card__body cursor-pointer">Audit history</summary>
    <div class="at-card__body text-sm">
        <?php if ($row['audit'] === []): ?>
            <p class="at-muted">No audit rows.</p>
        <?php else: ?>
            <ul>
                <?php foreach ($row['audit'] as $event): ?>
                    <li><?= Security::escape((string) $event['created_at']) ?> · <?= Security::escape((string) $event['action']) ?> · <?= Security::escape((string) $event['actor_type']) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</details>
<?php admin_layout_end();