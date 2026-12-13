<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
/** @var array $fixtures */
$prof = $fixtures['profitability'];
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php vt_meta_render_state_banner('warn', 'Missing Cost Warning (' . $prof['missing_cost_items'] . ' SKUs)', '4 seasonal produce items do not have historical purchase cost recorded. Production profitability calculations will come from the verified Codex backend.', 'Review Catalogue', '?page=catalogue-sync'); ?>

    <div class="vt-grid vt-grid--4">
        <div class="vt-card">
            <span class="vt-card-sub">Break-even CAC</span>
            <div style="font-size:22px;font-weight:800;margin-top:4px;">₹<?= number_format($prof['break_even_cac'], 2) ?></div>
            <span class="vt-badge vt-badge--good" style="margin-top:6px;">Current CAC ₹245.71 (Safe)</span>
        </div>
        <div class="vt-card">
            <span class="vt-card-sub">Contribution Margin</span>
            <div style="font-size:22px;font-weight:800;margin-top:4px;"><?= number_format($prof['contribution_margin_pct'], 2) ?>%</div>
            <span class="vt-badge vt-badge--info" style="margin-top:6px;">After all marketing &amp; delivery costs</span>
        </div>
        <div class="vt-card">
            <span class="vt-card-sub">Marketing Return</span>
            <div style="font-size:22px;font-weight:800;margin-top:4px;"><?= number_format($prof['marketing_return_pct'], 1) ?>%</div>
            <span class="vt-badge vt-badge--good" style="margin-top:6px;">Net profit / Ad spend</span>
        </div>
        <div class="vt-card">
            <span class="vt-card-sub">Recorded Contribution</span>
            <div style="font-size:22px;font-weight:800;margin-top:4px;color:var(--vt-green);">₹<?= number_format($prof['recorded_contribution']) ?></div>
            <span class="vt-badge vt-badge--neutral" style="margin-top:6px;">Sample period estimate</span>
        </div>
    </div>

    <div class="vt-grid vt-grid--2">
        <section class="vt-card">
            <h2 class="vt-card-title" style="margin-bottom:12px;">Marketing Profitability Breakdown</h2>
            <div class="vt-table-wrap">
                <table class="vt-table">
                    <tbody>
                        <tr><td>Gross Product Sales</td><td style="text-align:right;font-weight:700;">₹<?= number_format($prof['gross_sales']) ?></td></tr>
                        <tr><td>Discounts</td><td style="text-align:right;color:var(--vt-danger);">-₹<?= number_format(abs($prof['discounts'])) ?></td></tr>
                        <tr><td>Refunds</td><td style="text-align:right;color:var(--vt-danger);">-₹<?= number_format(abs($prof['refunds'])) ?></td></tr>
                        <tr><td><strong>Net Product Sales</strong></td><td style="text-align:right;font-weight:800;">₹<?= number_format($prof['net_sales']) ?></td></tr>
                        <tr><td>Historical Product Cost</td><td style="text-align:right;color:var(--vt-danger);">-₹<?= number_format(abs($prof['product_cost'])) ?></td></tr>
                        <tr><td><strong>Gross Product Profit</strong></td><td style="text-align:right;font-weight:800;">₹<?= number_format($prof['gross_profit']) ?></td></tr>
                        <tr><td>Advertisement Spend</td><td style="text-align:right;color:var(--vt-danger);">-₹<?= number_format(abs($prof['ad_spend'])) ?></td></tr>
                        <tr><td>Payment Gateway Fees</td><td style="text-align:right;color:var(--vt-danger);">-₹<?= number_format(abs($prof['gateway_fees'])) ?></td></tr>
                        <tr><td>Delivery Subsidy</td><td style="text-align:right;color:var(--vt-danger);">-₹<?= number_format(abs($prof['delivery_subsidy'])) ?></td></tr>
                        <tr><td>Partner Commission</td><td style="text-align:right;color:var(--vt-danger);">-₹<?= number_format(abs($prof['partner_commission'])) ?></td></tr>
                        <tr style="background:var(--vt-green-50);"><td><strong>Recorded Contribution</strong></td><td style="text-align:right;font-weight:800;color:var(--vt-green);">₹<?= number_format($prof['recorded_contribution']) ?></td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="vt-card vt-card--soft">
            <h2 class="vt-card-title">Interactive Budget Simulator (Prototype)</h2>
            <p class="vt-card-sub" style="margin-bottom:14px;">Slide your monthly ad budget to preview estimated orders and contribution. Actual production math will use verified Codex backend formulas.</p>
            <label class="vt-label" for="vt-sim-budget">Monthly Ad Budget: <strong id="vt-sim-budget-val">₹50,000</strong></label>
            <input type="range" id="vt-sim-budget" min="15000" max="150000" step="5000" value="50000" style="width:100%;margin-bottom:16px;">
            <div class="vt-grid vt-grid--2">
                <div class="vt-card" style="padding:12px;">
                    <span class="vt-card-sub">Est. Orders</span>
                    <div id="vt-sim-orders" style="font-size:20px;font-weight:800;">321</div>
                </div>
                <div class="vt-card" style="padding:12px;">
                    <span class="vt-card-sub">Est. Contribution</span>
                    <div id="vt-sim-contrib" style="font-size:20px;font-weight:800;color:var(--vt-green);">₹24,850</div>
                </div>
            </div>
        </section>
    </div>
</div>
