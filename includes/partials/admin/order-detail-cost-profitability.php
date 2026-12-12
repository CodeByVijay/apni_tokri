<?php

declare(strict_types=1);

/** @var array<string, mixed> $order */
$cp = is_array($order['cost_profitability'] ?? null) ? $order['cost_profitability'] : null;
if ($cp === null) {
    return;
}

$availability = (string) ($cp['availability'] ?? 'unavailable');
$badgeClass = $availability === 'complete'
    ? 'at-status--ok'
    : ($availability === 'partial' ? 'at-status--warn' : 'at-status--muted');

$fmtCost = static function (?float $val): string {
    return $val !== null ? catalogue_format_price($val) : '—';
};
?>
<section class="at-card" aria-labelledby="at-admin-od-cost-title">
    <div class="at-card__body">
        <div class="at-admin-od-items-head">
            <h2 id="at-admin-od-cost-title" class="at-admin-od-section-title">Product cost &amp; profitability</h2>
            <span class="at-status <?= Security::escape($badgeClass) ?>">
                <?= Security::escape((string) ($cp['availability_label'] ?? 'Unavailable')) ?>
            </span>
        </div>

        <dl class="at-order-totals mt-3">
            <div>
                <dt>Product sales amount</dt>
                <dd><?= Security::escape(catalogue_format_price((float) ($cp['product_sales_amount'] ?? 0.0))) ?></dd>
            </div>
            <div>
                <dt>Applicable product discounts</dt>
                <dd>−<?= Security::escape(catalogue_format_price((float) ($cp['applicable_product_discounts'] ?? 0.0))) ?></dd>
            </div>
            <?php if ((float) ($cp['product_refunds_allocated'] ?? 0.0) > 0.0): ?>
            <div>
                <dt>Product refunds (item-allocated)</dt>
                <dd>−<?= Security::escape(catalogue_format_price((float) $cp['product_refunds_allocated'])) ?></dd>
            </div>
            <?php endif; ?>
            <div>
                <dt>Net product sales <span class="text-xs at-muted">(excl. delivery &amp; fees)</span></dt>
                <dd><?= Security::escape(catalogue_format_price((float) ($cp['net_product_sales'] ?? 0.0))) ?></dd>
            </div>
            <div>
                <dt>Recorded production cost</dt>
                <dd><?= Security::escape($fmtCost($cp['recorded_production_cost'] ?? null)) ?></dd>
            </div>
            <div>
                <dt>Gross profit after product discounts</dt>
                <dd><?= Security::escape($fmtCost($cp['gross_profit'] ?? null)) ?></dd>
            </div>
            <div>
                <dt>Gross margin</dt>
                <dd>
                    <?php if (($cp['gross_margin_pct'] ?? null) !== null): ?>
                        <?= number_format((float) $cp['gross_margin_pct'], 2) ?>%
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </dd>
            </div>
        </dl>

        <?php if (!empty($cp['limitations'])): ?>
            <div class="mt-3 space-y-1 text-xs at-muted">
                <?php foreach ($cp['limitations'] as $lim): ?>
                    <p class="m-0"><?= Security::escape((string) $lim) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <p class="text-xs at-muted mt-3 mb-0">
            Admin only. Uses configured production cost snapshot captured at order placement (not actual batch-level cost).
            Gross profit after product discounts is not final net business profit — payment gateway fees, partner commissions and other operational expenses may apply.
        </p>

        <?php if (!empty($cp['items']) && $availability !== 'legacy'): ?>
            <details class="mt-3">
                <summary class="text-xs font-semibold cursor-pointer">Item cost snapshot breakdown (<?= (int) count($cp['items']) ?>)</summary>
                <div class="at-admin-table-wrap mt-2">
                    <table class="at-admin-table at-admin-table--dense text-xs">
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th class="is-num">Qty</th>
                                <th class="is-num">Raw mat.</th>
                                <th class="is-num">Proc.</th>
                                <th class="is-num">Pack.</th>
                                <th class="is-num">Prep/Other</th>
                                <th class="is-num">Cost/pack</th>
                                <th class="is-num">Total cost</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($cp['items'] as $it):
                            $snap = is_array($it['snapshot'] ?? null) ? $it['snapshot'] : null;
                            $isOk = ($it['cost_status'] ?? '') === 'available' && $snap !== null;
                            $prepOther = $snap !== null
                                ? (float) ($snap['prep_cost_per_pack'] ?? 0) + (float) ($snap['other_cost_per_pack'] ?? 0)
                                : 0.0;
                        ?>
                            <tr>
                                <td>
                                    <?= Security::escape((string) ($it['name'] ?? '')) ?>
                                    <?php if (($it['variant'] ?? '') !== ''): ?>
                                        <span class="at-muted">· <?= Security::escape((string) $it['variant']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="is-num"><?= (int) ($it['qty'] ?? 0) ?></td>
                                <td class="is-num"><?= $isOk ? '₹' . number_format((float) $snap['raw_material_cost_per_pack'], 2) : '—' ?></td>
                                <td class="is-num"><?= $isOk ? '₹' . number_format((float) $snap['processing_cost_per_pack'], 2) : '—' ?></td>
                                <td class="is-num"><?= $isOk ? '₹' . number_format((float) $snap['packaging_cost_per_pack'], 2) : '—' ?></td>
                                <td class="is-num"><?= $isOk ? '₹' . number_format($prepOther, 2) : '—' ?></td>
                                <td class="is-num"><?= $isOk ? '₹' . number_format((float) $snap['total_cost_per_pack'], 2) : '—' ?></td>
                                <td class="is-num font-semibold"><?= $isOk ? '₹' . number_format((float) $snap['total_cost'], 2) : '—' ?></td>
                                <td>
                                    <?php if ($isOk): ?>
                                        <span class="at-status at-status--ok">Recorded</span>
                                    <?php else: ?>
                                        <span class="at-status at-status--muted" title="<?= Security::escape((string) ($it['unavailable_reason'] ?? '')) ?>">
                                            <?= Security::escape((string) ($it['unavailable_reason'] ?? 'Unavailable')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
        <?php endif; ?>
    </div>
</section>
