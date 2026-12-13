<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div class="vt-filter-bar" role="region" aria-label="Campaign filters">
    <div class="vt-filter-group">
        <select class="vt-select vt-select--inline" id="vt-meta-account-sel" aria-label="Meta Ad Account"></select>
        <input type="date" class="vt-input vt-input--inline" id="vt-meta-from" aria-label="From date">
        <input type="date" class="vt-input vt-input--inline" id="vt-meta-to" aria-label="To date">
        <input type="search" class="vt-input vt-input--inline" id="vt-meta-search" placeholder="Search campaigns…" aria-label="Search campaigns">
        <select class="vt-select vt-select--inline" id="vt-meta-status-filter" aria-label="Status">
            <option value="">All Statuses</option>
            <option value="ACTIVE">Active</option>
            <option value="PAUSED">Paused</option>
            <option value="ARCHIVED">Archived</option>
        </select>
        <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-meta-apply">Apply</button>
    </div>
    <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" disabled>Explain Campaign Performance (Coming Soon)</button>
</div>

<div id="vt-meta-report-banner" class="vt-alert vt-alert--info" role="status" hidden></div>

<div class="vt-alert vt-alert--info" role="status">
    <span><strong>Note:</strong> Meta-reported purchases come from Meta Ads Manager attribution and differ from verified website orders. Actual ad changes remain in Meta Ads Manager.</span>
</div>

<section class="vt-card vt-chart-card vt-animate-in" id="vt-meta-chart-card" data-state="loading">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Campaign Spend Comparison</h3>
            <p class="vt-card-sub">Synchronized spend across active and historical campaigns.</p>
        </div>
    </div>
    <div class="vt-chart-stage">
        <canvas class="vt-chart-canvas" id="vt-meta-chart" height="220"></canvas>
        <div class="vt-chart-tooltip" role="status"></div>
        <div class="vt-chart-state vt-chart-state--loading">Loading campaign chart…</div>
        <div class="vt-chart-state vt-chart-state--empty"><strong>No synchronized campaign insights</strong><span>Run a Meta sync or adjust your date range.</span></div>
        <div class="vt-chart-state vt-chart-state--unavailable"><strong>Chart unavailable</strong></div>
    </div>
    <div class="vt-chart-legend" data-chart-legend></div>
</section>

<section class="vt-card vt-animate-in">
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Campaign</th>
                    <th>Status</th>
                    <th>Spend</th>
                    <th>Impressions</th>
                    <th>Link Clicks (CTR)</th>
                    <th>CPC / CPM</th>
                    <th>Meta Purchases (CPA)</th>
                    <th>Meta ROAS</th>
                    <th>Website Orders / ROAS</th>
                    <th>Drill Down</th>
                </tr>
            </thead>
            <tbody id="vt-meta-rows-body"><tr><td colspan="10">Loading campaigns…</td></tr></tbody>
        </table>
    </div>
</section>
