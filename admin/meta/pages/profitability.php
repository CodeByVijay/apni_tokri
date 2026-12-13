<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

$renderFinGroup = static function (array $cards): void {
    echo '<div class="vt-kpi-grid">';
    foreach ($cards as $c) {
        ?>
        <article class="vt-kpi-card vt-animate-in" data-fin-kpi="<?= Security::escape($c['id']) ?>">
            <div class="vt-kpi-top">
                <div class="vt-kpi-label-wrap">
                    <span class="vt-kpi-ico" aria-hidden="true"><?= vt_meta_mod_icon($c['icon']) ?></span>
                    <h3 class="vt-kpi-name"><?= Security::escape($c['name']) ?></h3>
                </div>
                <span class="vt-badge vt-badge--neutral" data-kpi-badge>Loading</span>
            </div>
            <div class="vt-kpi-val-row">
                <div>
                    <div class="vt-kpi-val" data-kpi-val>—</div>
                    <div style="font-size:11.5px;color:var(--vt-muted);" data-kpi-prev></div>
                </div>
                <button type="button" class="vt-info-btn" title="<?= Security::escape($c['tip']) ?>" aria-label="About <?= Security::escape($c['name']) ?>" aria-expanded="false" data-kpi-info-toggle>i</button>
            </div>
            <p class="vt-kpi-note" hidden><?= Security::escape($c['tip']) ?></p>
        </article>
        <?php
    }
    echo '</div>';
};
?>
<div class="vt-filter-bar" role="region" aria-label="Financial reporting filters">
    <div class="vt-filter-group">
        <select class="vt-select vt-select--inline" id="vt-fin-period" aria-label="Reporting period">
            <option value="last_7_days">Last 7 Days</option>
            <option value="last_14_days">Last 14 Days</option>
            <option value="last_30_days">Last 30 Days</option>
            <option value="today">Today (Partial)</option>
            <option value="yesterday">Yesterday</option>
            <option value="current_month">Current Month</option>
            <option value="previous_month">Previous Month</option>
            <option value="custom">Custom Range</option>
        </select>
        <input type="date" class="vt-input vt-input--inline" id="vt-fin-from" aria-label="From date">
        <input type="date" class="vt-input vt-input--inline" id="vt-fin-to" aria-label="To date">
        <select class="vt-select vt-select--inline" id="vt-fin-scope" aria-label="Order scope">
            <option value="business">All Verified Storefront Orders</option>
            <option value="meta">Meta-Attributed Orders Only</option>
        </select>
        <select class="vt-select vt-select--inline" id="vt-fin-attr" aria-label="Attribution view">
            <option value="primary">Attribution: Primary</option>
            <option value="first_touch">Attribution: First Touch</option>
            <option value="last_touch">Attribution: Last Touch</option>
        </select>
        <select class="vt-select vt-select--inline" id="vt-fin-cust-type" aria-label="Customer type">
            <option value="">All Customers</option>
            <option value="new">New Customers</option>
            <option value="returning">Returning Customers</option>
        </select>
        <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-fin-apply">Apply</button>
    </div>
    <div style="display:flex;gap:6px;flex-wrap:wrap;">
        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" disabled>Explain My Profitability (Coming Soon)</button>
        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" disabled>Investigate Negative Contribution (Coming Soon)</button>
    </div>
</div>

<div id="vt-fin-scope-banner" class="vt-alert vt-alert--info" role="status" hidden></div>

<div class="vt-alert vt-alert--info" role="status">
    <span><strong>Contribution Accounting:</strong> Contribution reflects verified storefront captures minus historical product costs, reconciled courier and gateway expenses, net Partner commissions, and compatible Meta ad spend. Fixed overhead and taxes are excluded, so this is not final business net profit.</span>
</div>

<!-- 1. Revenue Performance -->
<section aria-label="Revenue Performance">
    <div style="margin-bottom:8px;">
        <h3 class="vt-card-title">Revenue Performance</h3>
        <p class="vt-card-sub">Verified INR storefront captures, recorded discounts, and confirmed refunds.</p>
    </div>
    <?php $renderFinGroup([
        ['id' => 'gross_product_sales', 'name' => 'Gross Product Sales', 'icon' => 'indian-rupee', 'tip' => 'Recorded product subtotal before order discounts and delivery.'],
        ['id' => 'discounts', 'name' => 'Recorded Discounts', 'icon' => 'sliders', 'tip' => 'Total coupon and offer discounts deducted at checkout.'],
        ['id' => 'net_product_sales', 'name' => 'Net Product Sales', 'icon' => 'indian-rupee', 'tip' => 'Discounted product sales minus allocated product refunds.'],
        ['id' => 'confirmed_refunds', 'name' => 'Confirmed Refunds', 'icon' => 'repeat', 'tip' => 'Cumulative confirmed refunds on verified captures.'],
        ['id' => 'refund_adjusted_revenue', 'name' => 'Refund-Adjusted Revenue', 'icon' => 'indian-rupee', 'tip' => 'Verified captured revenue (including delivery) minus confirmed refunds.'],
    ]); ?>
</section>

<!-- 2. Product Economics -->
<section aria-label="Product Economics">
    <div style="margin-bottom:8px;">
        <h3 class="vt-card-title">Product Economics</h3>
        <p class="vt-card-sub">Immutable historical order-item cost snapshots and gross product profit.</p>
    </div>
    <?php $renderFinGroup([
        ['id' => 'historical_product_cost', 'name' => 'Historical Product Cost', 'icon' => 'package', 'tip' => 'Full historical item cost from immutable order-item snapshots.'],
        ['id' => 'raw_material_cost', 'name' => 'Raw Material Cost', 'icon' => 'package', 'tip' => 'Historical raw material cost component across costed lines.'],
        ['id' => 'processing_labour_cost', 'name' => 'Processing & Labour', 'icon' => 'sliders', 'tip' => 'Historical processing and labour cost component.'],
        ['id' => 'packaging_cost', 'name' => 'Packaging Cost', 'icon' => 'package', 'tip' => 'Historical packaging cost component.'],
        ['id' => 'preparation_cost', 'name' => 'Preparation Cost', 'icon' => 'sliders', 'tip' => 'Historical preparation cost component.'],
        ['id' => 'gross_product_profit', 'name' => 'Gross Product Profit', 'icon' => 'trending-up', 'tip' => 'Net product sales minus full historical product cost.'],
        ['id' => 'gross_product_margin', 'name' => 'Gross Product Margin', 'icon' => 'trending-up', 'tip' => 'Gross product profit divided by positive net product sales × 100.'],
    ]); ?>
</section>

<!-- 3. Operating Expenses -->
<section aria-label="Operating Expenses">
    <div style="margin-bottom:8px;">
        <h3 class="vt-card-title">Operating Expenses</h3>
        <p class="vt-card-sub">Delivery charges vs reconciled courier costs, gateway fees, Partner commissions, and ad spend.</p>
    </div>
    <?php $renderFinGroup([
        ['id' => 'delivery_charged', 'name' => 'Customer-Paid Delivery', 'icon' => 'indian-rupee', 'tip' => 'Delivery fees paid by customers on verified orders.'],
        ['id' => 'delivery_expense', 'name' => 'Actual Courier Expense', 'icon' => 'package', 'tip' => 'Reconciled merchant delivery cost across attempts.'],
        ['id' => 'net_delivery_subsidy', 'name' => 'Net Delivery Subsidy', 'icon' => 'sliders', 'tip' => 'Actual courier expense minus retained customer delivery charges.'],
        ['id' => 'gateway_charges', 'name' => 'Gateway Charges', 'icon' => 'indian-rupee', 'tip' => 'Reconciled net payment gateway settlement fees.'],
        ['id' => 'partner_commissions', 'name' => 'Partner Commissions (Net)', 'icon' => 'users', 'tip' => 'Recorded Partner commissions minus posted ledger reversals.'],
        ['id' => 'ad_spend', 'name' => 'Advertisement Spend', 'icon' => 'megaphone', 'tip' => 'Compatible Meta ad spend for the selected scope and closed dates.'],
    ]); ?>
</section>

<!-- 4. Marketing Contribution & Break-Even Intelligence -->
<section aria-label="Marketing Contribution and Break-even">
    <div style="margin-bottom:8px;display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap;">
        <div>
            <h3 class="vt-card-title">Marketing Contribution &amp; Break-Even Intelligence</h3>
            <p class="vt-card-sub">Variable contribution and ad recovery thresholds computed from verified unit economics.</p>
        </div>
        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" disabled>Investigate High Delivery Cost (Coming Soon)</button>
    </div>
    <?php $renderFinGroup([
        ['id' => 'contribution_before_ads', 'name' => 'Contribution Before Ads', 'icon' => 'indian-rupee', 'tip' => 'Refund-adjusted revenue minus historical product, courier, gateway, and net Partner costs.'],
        ['id' => 'contribution_after_ads', 'name' => 'Contribution After Ads', 'icon' => 'indian-rupee', 'tip' => 'Contribution before ads minus compatible Meta advertisement spend.'],
        ['id' => 'contribution_margin', 'name' => 'Contribution Margin', 'icon' => 'trending-up', 'tip' => 'Contribution after ads divided by positive refund-adjusted revenue × 100.'],
        ['id' => 'break_even_cpa', 'name' => 'Break-Even CPA', 'icon' => 'sliders', 'tip' => 'Maximum ad cost per paid order before contribution turns negative.'],
        ['id' => 'break_even_cac', 'name' => 'Break-Even CAC', 'icon' => 'users', 'tip' => 'First-order contribution per new customer (or 0 if unit economics are negative).'],
        ['id' => 'break_even_roas', 'name' => 'Break-Even ROAS', 'icon' => 'trending-up', 'tip' => 'Minimum return on ad spend needed to recover ad spend from variable contribution.'],
        ['id' => 'max_affordable_ad_spend', 'name' => 'Max Affordable Ad Spend', 'icon' => 'indian-rupee', 'tip' => 'Maximum ad budget supported by observed contribution before ads.'],
        ['id' => 'required_orders', 'name' => 'Orders to Recover Spend', 'icon' => 'shopping-bag', 'tip' => 'Whole paid orders required at observed unit contribution to recover ad spend.'],
        ['id' => 'required_revenue', 'name' => 'Revenue to Recover Spend', 'icon' => 'indian-rupee', 'tip' => 'Refund-adjusted revenue required at observed margin to recover ad spend.'],
    ]); ?>
</section>

<!-- 5. Financial Charts -->
<div class="vt-grid vt-grid--2">
    <section class="vt-card vt-chart-card vt-animate-in" id="vt-fin-mix-chart-card" data-state="loading">
        <div class="vt-card-head"><h3 class="vt-card-title">Revenue, Expenses &amp; Contribution</h3></div>
        <div class="vt-chart-stage">
            <canvas class="vt-chart-canvas" id="vt-fin-mix-chart" height="220"></canvas>
            <div class="vt-chart-tooltip" role="status"></div>
            <div class="vt-chart-state vt-chart-state--loading">Loading financial breakdown…</div>
            <div class="vt-chart-state vt-chart-state--empty"><strong>No financial records in period</strong></div>
            <div class="vt-chart-state vt-chart-state--unavailable"><strong>Financial breakdown unavailable</strong></div>
        </div>
        <div class="vt-chart-legend" data-chart-legend></div>
    </section>

    <section class="vt-card vt-chart-card vt-animate-in" id="vt-fin-trend-chart-card" data-state="loading">
        <div class="vt-card-head">
            <h3 class="vt-card-title">Daily Financial Trend</h3>
            <select class="vt-select vt-select--inline" id="vt-fin-trend-metric" aria-label="Trend metric">
                <option value="contribution_before_ads">Contribution Before Ads</option>
                <option value="refund_adjusted_revenue">Refund-Adjusted Revenue</option>
                <option value="gross_product_profit">Gross Product Profit</option>
                <option value="delivery_expense">Actual Courier Expense</option>
            </select>
        </div>
        <div class="vt-chart-stage">
            <canvas class="vt-chart-canvas" id="vt-fin-trend-chart" height="220"></canvas>
            <div class="vt-chart-tooltip" role="status"></div>
            <div class="vt-chart-state vt-chart-state--loading">Loading daily trend…</div>
            <div class="vt-chart-state vt-chart-state--empty"><strong>No daily financial data</strong></div>
            <div class="vt-chart-state vt-chart-state--unavailable"><strong>Trend unavailable</strong></div>
        </div>
        <div class="vt-chart-legend" data-chart-legend></div>
    </section>
</div>

<!-- 6. Breakdowns Table (Order, Product, Variant, Delivery Zone, Distance, Basket) -->
<section class="vt-card vt-animate-in" aria-label="Financial Breakdowns">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Financial Breakdowns &amp; Delivery Economics</h3>
            <p class="vt-card-sub">Inspect economics by date, order, product, variant, customer type, delivery zone, distance, or basket size. Ad spend is shown only where defensibly attributable.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <select class="vt-select vt-select--inline" id="vt-fin-group-by" aria-label="Group by">
                <option value="date">By Date</option>
                <option value="order">By Order</option>
                <option value="product">By Product</option>
                <option value="variant">By Variant</option>
                <option value="customer_type">By Customer Type</option>
                <option value="zone">By Delivery Zone</option>
                <option value="distance">By Delivery Distance</option>
                <option value="delivery_charge">By Delivery Charge</option>
                <option value="basket">By Basket Value</option>
                <option value="basket_size">By Basket Units</option>
            </select>
            <input type="search" class="vt-input vt-input--inline" id="vt-fin-search" placeholder="Filter visible rows…" aria-label="Filter visible rows">
        </div>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Group / Item</th>
                    <th>Orders</th>
                    <th>Net Revenue</th>
                    <th>Product Cost</th>
                    <th>Delivery (Cust / Actual)</th>
                    <th>Gateway &amp; Partner</th>
                    <th>Contribution Before Ads</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody id="vt-fin-groups-body"><tr><td colspan="8">Loading financial breakdowns…</td></tr></tbody>
        </table>
    </div>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-top:12px;gap:10px;flex-wrap:wrap;">
        <span style="font-size:12.5px;color:var(--vt-muted);" id="vt-fin-page-info">Page 1</span>
        <div style="display:flex;gap:6px;">
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-fin-prev" disabled>Previous</button>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-fin-next" disabled>Next</button>
        </div>
    </div>
</section>

<!-- 7. Financial Data Health & Expense Evidence Workflow -->
<section class="vt-card vt-animate-in" aria-label="Financial Data Health">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Financial Data Health &amp; Expense Evidence</h3>
            <p class="vt-card-sub">Completeness of historical product cost snapshots, reconciled courier/gateway expense evidence, and Partner commission records.</p>
        </div>
        <span class="vt-badge vt-badge--neutral" id="vt-fin-evidence-fresh">Checking…</span>
    </div>
    <div id="vt-fin-health-grid" class="vt-kpi-grid" style="margin-bottom:12px;"></div>
    <div id="vt-fin-missing-list" class="vt-alert vt-alert--warn" hidden></div>
    <div class="vt-alert vt-alert--info" style="margin-top:10px;">
        <div>
            <strong>Expense Evidence Workflow:</strong> Actual courier expenses and payment gateway charges are reconciled from private settlement files via the authorized CLI importer (<code>php scripts/import-marketing-expense-evidence.php &lt;file.json&gt; [--apply]</code>). Browser-based file import is not exposed yet to prevent unverified financial writes.
        </div>
    </div>
</section>

<!-- Order Economics Modal -->
<div class="vt-modal-backdrop" id="vt-fin-order-modal" aria-hidden="true">
    <div class="vt-modal" role="dialog" aria-modal="true" aria-labelledby="vt-fin-order-title">
        <div class="vt-modal-head">
            <h3 class="vt-card-title" id="vt-fin-order-title">Order Financial Breakdown</h3>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-fin-order-close">Close</button>
        </div>
        <div id="vt-fin-order-body"></div>
    </div>
</div>
