<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div id="vt-meta-report-banner" class="vt-alert vt-alert--info" role="status" hidden></div>

<div class="vt-alert vt-alert--info" role="status">
    <span><strong>Breakdown Scope:</strong> Platform and placement metrics are kept separate from base totals. Do not sum non-additive reach across placements.</span>
</div>

<section class="vt-card vt-chart-card vt-animate-in" id="vt-plat-chart-card" data-state="loading">
    <div class="vt-card-head"><h3 class="vt-card-title">Platform Spend Comparison (Facebook vs Instagram)</h3></div>
    <div class="vt-chart-stage">
        <canvas class="vt-chart-canvas" id="vt-plat-chart" height="220"></canvas>
        <div class="vt-chart-tooltip" role="status"></div>
        <div class="vt-chart-state vt-chart-state--loading">Loading platform chart…</div>
        <div class="vt-chart-state vt-chart-state--empty"><strong>No synchronized platform breakdowns</strong></div>
        <div class="vt-chart-state vt-chart-state--unavailable"><strong>Chart unavailable</strong></div>
    </div>
    <div class="vt-chart-legend" data-chart-legend></div>
</section>

<div class="vt-grid vt-grid--2">
    <section class="vt-card vt-animate-in">
        <h3 class="vt-card-title" style="margin-bottom:8px;">Publisher Platforms</h3>
        <div class="vt-table-wrap">
            <table class="vt-table">
                <thead><tr><th>Platform</th><th>Spend</th><th>Impressions</th><th>Link Clicks</th></tr></thead>
                <tbody id="vt-plat-body"><tr><td colspan="4">Loading…</td></tr></tbody>
            </table>
        </div>
    </section>

    <section class="vt-card vt-animate-in">
        <h3 class="vt-card-title" style="margin-bottom:8px;">Placements (Feed, Stories, Reels)</h3>
        <div class="vt-table-wrap">
            <table class="vt-table">
                <thead><tr><th>Platform · Position</th><th>Spend</th><th>Impressions</th><th>Link Clicks</th></tr></thead>
                <tbody id="vt-place-body"><tr><td colspan="4">Loading…</td></tr></tbody>
            </table>
        </div>
    </section>
</div>
