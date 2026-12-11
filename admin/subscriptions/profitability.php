<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$rows = SubscriptionOperationsService::planProfitability();
$base = url_base();

admin_layout_start(['pageTitle' => 'Plan margins', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Published plan margins';
$pageDescription = 'Estimates from Smart Subscription Pricing. Prices are not changed from this page.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-ops-nav.php';
?>
<?php if ($rows === []): ?>
    <p class="at-muted">No published plans.</p>
<?php else: ?>
    <div class="grid gap-3">
        <?php foreach ($rows as $row):
            $summary = $row['summary'];
            $inputs = $summary['inputs'] ?? [];
            $totals = $summary['totals'] ?? [];
            $below = $row['profit_known']
                && isset($totals['estimated_margin_pct'], $inputs['target_margin_pct'])
                && (float) $totals['estimated_margin_pct'] + 0.01 < (float) $inputs['target_margin_pct'];
            ?>
            <section class="at-card">
                <div class="at-card__body">
                    <div class="flex flex-wrap justify-between gap-2">
                        <h2 class="font-semibold"><?= Security::escape($row['name']) ?></h2>
                        <a href="<?= Security::escape($base . '/admin/subscriptions/plan-edit.php?id=' . (int) $row['id']) ?>">Edit plan</a>
                    </div>
                    <p class="text-sm at-muted mt-1"><?= Security::escape((string) ($summary['cost_method_label'] ?? '')) ?></p>
                    <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3 mt-3 text-sm">
                        <p>Price<br><strong><?= Security::escape(catalogue_format_price((float) ($inputs['plan_price_inr'] ?? 0))) ?></strong></p>
                        <p>Deliveries<br><strong><?= (int) ($inputs['deliveries'] ?? 0) ?></strong></p>
                        <p>Net daily allowance<br><strong><?= Security::escape(catalogue_format_price((float) ($inputs['net_daily_product_allowance_inr'] ?? 0))) ?></strong></p>
                        <p>Target margin<br><strong><?= Security::escape((string) ($inputs['target_margin_pct'] ?? '—')) ?>%</strong></p>
                        <p>Estimated product cost<br><strong><?= $row['profit_known'] ? Security::escape(catalogue_format_price((float) ($totals['total_estimated_product_cost_inr'] ?? 0))) : 'Not available' ?></strong></p>
                        <p>Estimated packaging<br><strong><?= Security::escape(catalogue_format_price((float) ($totals['total_packaging_inr'] ?? 0))) ?></strong></p>
                        <p>Estimated delivery expense<br><strong><?= Security::escape(catalogue_format_price((float) ($totals['total_delivery_expense_inr'] ?? 0))) ?></strong></p>
                        <p>Estimated gateway fee<br><strong><?= Security::escape(catalogue_format_price((float) ($totals['gateway_charges_inr'] ?? 0))) ?></strong></p>
                    </div>
                    <?php if ($row['profit_known']): ?>
                        <p class="mt-3 <?= $below ? 'font-semibold' : '' ?>">
                            Estimated profit <?= Security::escape(catalogue_format_price((float) ($totals['estimated_profit_inr'] ?? 0))) ?>
                            · estimated margin <?= Security::escape((string) ($totals['estimated_margin_pct'] ?? '—')) ?>%
                            <?= $below ? '· below the configured target' : '' ?>
                        </p>
                    <?php else: ?>
                        <p class="mt-3">Estimated profit is hidden because product cost is incomplete. Missing cost is not treated as zero.</p>
                    <?php endif; ?>
                    <?php if (!empty($summary['warnings'])): ?>
                        <ul class="text-sm mt-2">
                            <?php foreach ($summary['warnings'] as $warning): ?>
                                <li><?= Security::escape((string) $warning) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if (!empty($totals['menu_subscription_cost_note'])): ?>
                        <p class="text-sm at-muted mt-2"><?= Security::escape((string) $totals['menu_subscription_cost_note']) ?></p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php admin_layout_end();