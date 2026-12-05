<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$today = SubscriptionOperationsService::todayYmd();
$tomorrow = SubscriptionOperationsService::tomorrowYmd();
$date = isset($_GET['date']) && is_string($_GET['date']) ? $_GET['date'] : $today;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $date = $today;
}
$board = SubscriptionOperationsService::daily($date);
$base = url_base();
$counts = $board['counts'];

admin_layout_start(['pageTitle' => 'Daily subscription board', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Daily board';
$pageDescription = 'Asia/Kolkata. Counts use stored delivery, basket and order statuses.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-ops-nav.php';
?>
<div class="flex flex-wrap gap-2 mb-4">
    <a class="at-btn at-btn--secondary at-btn--sm at-focusable" href="?date=<?= Security::escape($today) ?>">Today</a>
    <a class="at-btn at-btn--secondary at-btn--sm at-focusable" href="?date=<?= Security::escape($tomorrow) ?>">Tomorrow</a>
    <form method="get" class="flex gap-2 items-end">
        <label class="at-label" for="date">Date</label>
        <input id="date" type="date" name="date" class="at-input at-focusable" value="<?= Security::escape($date) ?>">
        <button class="at-btn at-btn--secondary at-btn--sm at-focusable" type="submit">Show</button>
    </form>
</div>
<div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
    <?php
    $tiles = [
        'Scheduled' => $counts['scheduled'],
        'Awaiting confirmation' => $counts['awaiting_confirmation'],
        'Confirmed baskets' => $counts['confirmed_baskets'],
        'Customized' => $counts['customized'],
        'Substitution pending' => $counts['awaiting_substitution'],
        'Blocked fulfilment' => $counts['fulfilment_blocked'],
        'Orders confirmed' => $counts['orders_confirmed'],
        'Preparing' => $counts['orders_preparing'],
        'Ready' => $counts['orders_ready'],
        'Out for delivery' => $counts['orders_out'],
        'Delivered' => $counts['orders_delivered'],
        'Failed or cancelled orders' => $counts['orders_exception'],
    ];
    foreach ($tiles as $label => $n): ?>
        <div class="at-card"><div class="at-card__body">
            <p class="text-xs at-muted"><?= Security::escape($label) ?></p>
            <p class="text-xl font-semibold"><?= (int) $n ?></p>
        </div></div>
    <?php endforeach; ?>
</div>
<p class="text-sm at-muted mb-3">Stock shortages that already created a substitution stay in Substitution pending. Replacements still wait for the customer decision recorded by the current substitution service. Do not mark those deliveries delivered from this board.</p>
<div class="at-admin-card">
    <?php if ($board['rows'] === []): ?>
        <p class="at-muted px-5 py-4">No eligible subscription deliveries on this date.</p>
    <?php else: ?>
        <div class="at-admin-table-wrap">
            <table class="at-admin-table">
                <thead>
                <tr>
                    <th>Customer</th>
                    <th>Subscription</th>
                    <th>Basket</th>
                    <th>Fulfilment</th>
                    <th>Order</th>
                    <th>Payment</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($board['rows'] as $row): ?>
                    <tr>
                        <td><?= Security::escape((string) ($row['customer_name'] ?: $row['mobile'])) ?></td>
                        <td><a href="<?= Security::escape($base . '/admin/subscriptions/subscriber.php?id=' . (int) $row['subscription_id']) ?>"><?= Security::escape((string) $row['subscription_number']) ?></a></td>
                        <td><?= Security::escape((string) (($row['basket_row_status'] ?? '') !== '' ? $row['basket_row_status'] : 'none')) ?></td>
                        <td><?= Security::escape((string) ($row['fulfilment_status'] ?? 'none')) ?></td>
                        <td>
                            <?php if (!empty($row['delivery_id'])): ?>
                                <a href="<?= Security::escape($base . '/admin/deliveries/view.php?id=' . (int) $row['delivery_id']) ?>"><?= Security::escape((string) $row['order_number']) ?></a>
                            <?php elseif (!empty($row['order_number'])): ?>
                                <?= Security::escape((string) $row['order_number']) ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td>
                            <?php if ((string) ($row['payment_status'] ?? '') === 'paid' && (float) ($row['delivery_fee'] ?? 0) == 0.0): ?>
                                Prepaid — do not collect again
                            <?php else: ?>
                                <?= Security::escape((string) (($row['payment_status'] ?? '') !== '' ? $row['payment_status'] : '—')) ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ((string) ($row['fulfilment_status'] ?? '') === 'awaiting_substitution'): ?>
                                <a href="<?= Security::escape($base . '/admin/subscriptions/stalled-substitutions.php') ?>">Review substitution</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php admin_layout_end();