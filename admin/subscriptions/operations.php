<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$dash = SubscriptionOperationsService::dashboard();
$base = url_base();
$today = SubscriptionOperationsService::todayYmd();
$tomorrow = SubscriptionOperationsService::tomorrowYmd();

admin_layout_start(['pageTitle' => 'Subscription operations', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Subscription operations';
$pageDescription = 'Today’s work first. Figures link to the existing queues.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-ops-nav.php';

$cards = [
    ['Active subscriptions', (string) $dash['active'], $base . '/admin/subscriptions/subscribers.php?status=active'],
    ['New today', (string) $dash['new_today'], $base . '/admin/subscriptions/subscribers.php?status=active'],
    ['Paused', (string) $dash['paused'], $base . '/admin/subscriptions/subscribers.php?status=paused'],
    ['Today’s deliveries', (string) $dash['today_deliveries'], $base . '/admin/subscriptions/daily.php?date=' . $today],
    ['Tomorrow', (string) $dash['tomorrow_deliveries'], $base . '/admin/subscriptions/daily.php?date=' . $tomorrow],
    ['Needs attention today', (string) $dash['attention'], $base . '/admin/subscriptions/daily.php?date=' . $today],
    ['Pending extra payments', (string) $dash['pending_additional'], $base . '/admin/subscriptions/allowance-payments.php?status=pending'],
    ['Cancellation requests', (string) $dash['pending_cancellations'], $base . '/admin/subscriptions/cancellation-requests.php?status=requested'],
    ['Pending refunds', (string) $dash['pending_refunds'], $base . '/admin/refunds/index.php'],
    ['Nearing completion', (string) $dash['upcoming_renewals'], $base . '/admin/subscriptions/renewals.php'],
    ['Captured subscription cash', $dash['captured_cash_inr'] === null ? '—' : catalogue_format_price((float) $dash['captured_cash_inr']), $base . '/admin/subscriptions/finance.php'],
    ['Estimated plan margins', 'Review', $base . '/admin/subscriptions/profitability.php'],
    ['Background jobs', 'Cron health', $base . '/admin/subscriptions/cron-health.php'],
];
?>
<div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
    <?php foreach ($cards as [$label, $value, $href]): ?>
        <a class="at-card at-focusable" href="<?= Security::escape($href) ?>">
            <div class="at-card__body">
                <p class="text-xs at-muted"><?= Security::escape($label) ?></p>
                <p class="text-xl font-semibold mt-1"><?= Security::escape($value) ?></p>
            </div>
        </a>
    <?php endforeach; ?>
</div>
<p class="text-sm at-muted mt-4">Captured cash is subscription payments already collected. It is not today’s profit, and prepaid delivery orders are not counted again.</p>
<?php admin_layout_end();