<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div class="vt-filter-bar" role="region" aria-label="Advertisement filters">
    <div class="vt-filter-group">
        <select class="vt-select vt-select--inline" id="vt-meta-account-sel" aria-label="Meta Ad Account"></select>
        <input type="date" class="vt-input vt-input--inline" id="vt-meta-from" aria-label="From date">
        <input type="date" class="vt-input vt-input--inline" id="vt-meta-to" aria-label="To date">
        <input type="search" class="vt-input vt-input--inline" id="vt-meta-search" placeholder="Search advertisements…" aria-label="Search advertisements">
        <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-meta-apply">Apply</button>
    </div>
    <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" disabled>Compare Advertisements (Coming Soon)</button>
</div>

<div id="vt-meta-report-banner" class="vt-alert vt-alert--info" role="status" hidden></div>

<section class="vt-card vt-chart-card vt-animate-in" id="vt-meta-chart-card" data-state="loading">
    <div class="vt-card-head"><h3 class="vt-card-title">Advertisement Spend Comparison</h3></div>
    <div class="vt-chart-stage">
        <canvas class="vt-chart-canvas" id="vt-meta-chart" height="220"></canvas>
        <div class="vt-chart-tooltip" role="status"></div>
        <div class="vt-chart-state vt-chart-state--loading">Loading advertisement chart…</div>
        <div class="vt-chart-state vt-chart-state--empty"><strong>No synchronized advertisement insights</strong></div>
        <div class="vt-chart-state vt-chart-state--unavailable"><strong>Chart unavailable</strong></div>
    </div>
    <div class="vt-chart-legend" data-chart-legend></div>
</section>

<section class="vt-card vt-animate-in">
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr><th>Advertisement</th><th>Status</th><th>Spend</th><th>Impressions</th><th>Link Clicks (CTR)</th><th>CPC / CPM</th><th>Meta Purchases (CPA)</th><th>Meta ROAS</th><th>Website Orders / ROAS</th><th>Creative</th></tr>
            </thead>
            <tbody id="vt-meta-rows-body"><tr><td colspan="10">Loading advertisements…</td></tr></tbody>
        </table>
    </div>
</section>

<div class="vt-modal-backdrop" id="vt-creative-modal" role="dialog" aria-modal="true" aria-labelledby="vt-creative-modal-title">
    <div class="vt-modal">
        <div class="vt-modal-head">
            <h3 class="vt-card-title" id="vt-creative-modal-title">Creative Metadata</h3>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" onclick="document.getElementById('vt-creative-modal').classList.remove('is-open')">Close</button>
        </div>
        <div class="vt-modal-body" id="vt-creative-modal-body"></div>
    </div>
</div>
