<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/report-filters.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$parsed = ReportDateRange::fromRequest($_GET);
if (empty($parsed['ok'])) {
    admin_flash_set($parsed['message'] ?? 'Invalid filters.', 'error');
    header('Location: ' . url_base() . '/admin/subscriptions/finance.php', true, 302);
    exit;
}
/** @var ReportDateRange $range */
$range = $parsed['range'];
$finance = SubscriptionOperationsService::finance($range);

admin_layout_start(['pageTitle' => 'Subscription cash', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Subscription cash and delivery reporting';
$pageDescription = 'Cash collected is separate from a management allocation of prepaid deliveries. This is not a tax invoice or statutory revenue report.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-ops-nav.php';
admin_report_filters([
    'preset' => $range->preset(),
    'from' => $_GET['from'] ?? $range->customFrom(),
    'to' => $_GET['to'] ?? $range->customTo(),
    'form_action' => url_base() . '/admin/subscriptions/finance.php',
]);
?>
<h2 class="text-lg font-semibold mt-4 mb-2">Cash collection</h2>
<div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
    <?php
    $cash = [
        'Captured subscription payments' => $finance['captured_subscription_inr'],
        'Captured additional products' => $finance['captured_additional_inr'],
        'Completed refunds' => $finance['completed_refunds_inr'],
        'Net cash' => $finance['net_cash_inr'],
    ];
    foreach ($cash as $label => $amount): ?>
        <div class="at-card"><div class="at-card__body">
            <p class="text-xs at-muted"><?= Security::escape($label) ?></p>
            <p class="text-xl font-semibold"><?= Security::escape(catalogue_format_price((float) $amount)) ?></p>
        </div></div>
    <?php endforeach; ?>
</div>
<p class="text-sm at-muted mb-6"><?= Security::escape((string) $finance['note']) ?> Pending payments are excluded. Pending refund rows: <?= (int) $finance['pending_refund_count'] ?>.</p>

<h2 class="text-lg font-semibold mb-2">Management reporting</h2>
<div class="at-card mb-4"><div class="at-card__body text-sm">
    <p>Delivered schedule rows in this range: <strong><?= (int) $finance['completed_deliveries'] ?></strong></p>
    <p class="mt-2">A per-delivery share of the prepaid price is a management view only. It is not statutory revenue recognition, and it is not shown here as profit.</p>
    <p class="mt-2">Actual product, packaging and delivery costs are not stored against each subscription delivery. Estimated plan margins are on the plan margins page and stay labelled as estimates.</p>
    <p class="mt-3"><a href="<?= Security::escape(url_base() . '/admin/reports/subscriptions.php') ?>">Open the existing subscription report</a></p>
</div></div>
<?php admin_layout_end();