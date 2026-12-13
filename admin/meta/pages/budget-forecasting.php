<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div class="vt-alert vt-alert--info" role="status">
    <span><strong>Stateless Scenario Simulator:</strong> Enter your own business assumptions below to model conservative, expected, and optimistic outcomes. All math is computed by the backend calculator and nothing is saved. Simulated outputs are conditional on your assumptions, not guaranteed outcomes.</span>
</div>

<section class="vt-card vt-animate-in" aria-label="Simulator assumptions">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Scenario Assumptions (Expected Baseline)</h3>
            <p class="vt-card-sub">Conservative (−20% volume / +10% cost stress) and Optimistic (+20% volume / −5% cost) variants are derived around your baseline or can be customized.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" disabled>Suggest Budget Improvements (Coming Soon)</button>
            <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-sim-run">Run Simulation</button>
        </div>
    </div>

    <form id="vt-sim-form" class="vt-kpi-grid" onsubmit="return false;">
        <div class="vt-field">
            <label class="vt-label" for="sim-ad-budget">Ad Budget (INR)</label>
            <input type="number" step="0.01" min="0" class="vt-input" id="sim-ad-budget" value="5000" required>
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-sessions">Expected Sessions</label>
            <input type="number" step="1" min="0" class="vt-input" id="sim-sessions" value="2500">
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-conv-rate">Conversion Rate (%)</label>
            <input type="number" step="0.01" min="0" max="100" class="vt-input" id="sim-conv-rate" value="2.5">
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-orders">Explicit Expected Orders (Optional)</label>
            <input type="number" step="1" min="0" class="vt-input" id="sim-orders" placeholder="Leave blank to use sessions × CVR">
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-aov">Gross Product AOV (INR)</label>
            <input type="number" step="0.01" min="0" class="vt-input" id="sim-aov" value="450" required>
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-margin">Product Margin (%)</label>
            <input type="number" step="0.1" min="0" max="100" class="vt-input" id="sim-margin" value="35" required>
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-delivery-exp">Actual Courier Expense / Order (INR)</label>
            <input type="number" step="0.01" min="0" class="vt-input" id="sim-delivery-exp" value="45" required>
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-delivery-chg">Customer Delivery Fee / Order (INR)</label>
            <input type="number" step="0.01" min="0" class="vt-input" id="sim-delivery-chg" value="20">
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-discount">Discount / Order (INR)</label>
            <input type="number" step="0.01" min="0" class="vt-input" id="sim-discount" value="25" required>
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-gateway">Gateway Fee / Order (INR)</label>
            <input type="number" step="0.01" min="0" class="vt-input" id="sim-gateway" value="9" required>
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-partner">Partner Commission / Order (INR)</label>
            <input type="number" step="0.01" min="0" class="vt-input" id="sim-partner" value="0">
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-new-cust">Assumed New Customers (Optional)</label>
            <input type="number" step="1" min="0" class="vt-input" id="sim-new-cust" value="30">
        </div>
        <div class="vt-field">
            <label class="vt-label" for="sim-target-margin">Target Contribution Margin % (Optional)</label>
            <input type="number" step="0.1" min="0" max="100" class="vt-input" id="sim-target-margin" placeholder="e.g. 10">
        </div>
    </form>
</section>

<div id="vt-sim-error" class="vt-alert vt-alert--danger" role="alert" hidden></div>

<!-- Scenario Comparison Cards -->
<section aria-label="Simulated scenario outcomes">
    <div style="margin-bottom:8px;">
        <h3 class="vt-card-title">Simulated Outcomes (Conservative / Expected / Optimistic)</h3>
        <p class="vt-card-sub">Conditional projections calculated by the Phase 5 simulator.</p>
    </div>
    <div class="vt-grid vt-grid--3" id="vt-sim-cards"></div>
</section>

<!-- Scenario Chart -->
<section class="vt-card vt-chart-card vt-animate-in" id="vt-sim-chart-card" data-state="loading">
    <div class="vt-card-head">
        <h3 class="vt-card-title">Contribution After Ads by Scenario</h3>
    </div>
    <div class="vt-chart-stage">
        <canvas class="vt-chart-canvas" id="vt-sim-chart" height="220"></canvas>
        <div class="vt-chart-tooltip" role="status"></div>
        <div class="vt-chart-state vt-chart-state--loading">Calculating scenarios…</div>
        <div class="vt-chart-state vt-chart-state--empty"><strong>Run simulation to view scenario comparison</strong></div>
        <div class="vt-chart-state vt-chart-state--unavailable"><strong>Simulation unavailable</strong></div>
    </div>
    <div class="vt-chart-legend" data-chart-legend></div>
</section>
