<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

require APNI_TOKRI_ROOT . '/admin/meta/components/date_filter.php';
?>
<section class="vt-card vt-chart-card vt-animate-in" id="vt-products-chart-card" data-state="loading">
    <div class="vt-card-head">
        <div>
            <h2 class="vt-card-title">Top Viewed Products / Variants</h2>
            <p class="vt-card-sub">Enriched catalogue metadata with consented viewing sessions. Profitability remains unavailable until financial integration.</p>
        </div>
        <select class="vt-select vt-select--inline" id="vt-products-group" aria-label="Group by">
            <option value="product">Group by Product</option>
            <option value="variant">Group by Variant</option>
        </select>
    </div>
    <div class="vt-chart-stage">
        <canvas class="vt-chart-canvas" id="vt-products-chart" height="220"></canvas>
        <div class="vt-chart-tooltip" role="status"></div>
        <div class="vt-chart-state vt-chart-state--loading">Loading product chart…</div>
        <div class="vt-chart-state vt-chart-state--empty"><strong>No product activity in this period</strong></div>
        <div class="vt-chart-state vt-chart-state--unavailable"><strong>Product chart unavailable</strong></div>
    </div>
    <div class="vt-chart-legend" data-chart-legend></div>
</section>

<section class="vt-card vt-animate-in">
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Variant / Pack</th>
                    <th>Availability</th>
                    <th>Viewing Sessions</th>
                    <th>Cart Sessions</th>
                    <th>View-to-Cart Rate</th>
                    <th>Paid Orders</th>
                    <th>Paid Units</th>
                    <th>Profitability</th>
                </tr>
            </thead>
            <tbody id="vt-products-body"><tr><td colspan="9">Loading product analytics…</td></tr></tbody>
        </table>
    </div>
</section>
