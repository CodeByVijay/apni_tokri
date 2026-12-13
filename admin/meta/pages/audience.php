<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

require APNI_TOKRI_ROOT . '/admin/meta/components/date_filter.php';
?>
<div class="vt-kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr));">
    <article class="vt-kpi-card" data-live-kpi="acq_new"><div class="vt-kpi-top"><h3 class="vt-kpi-name">New Purchasing Customers</h3><span class="vt-badge vt-badge--good" data-kpi-badge>New</span></div><div class="vt-kpi-val" data-kpi-val>—</div></article>
    <article class="vt-kpi-card" data-live-kpi="acq_ret"><div class="vt-kpi-top"><h3 class="vt-kpi-name">Returning Purchasing Customers</h3><span class="vt-badge vt-badge--info" data-kpi-badge>Returning</span></div><div class="vt-kpi-val" data-kpi-val>—</div></article>
    <article class="vt-kpi-card" data-live-kpi="acq_guest"><div class="vt-kpi-top"><h3 class="vt-kpi-name">Orders Without Customer ID</h3><span class="vt-badge vt-badge--neutral" data-kpi-badge>Guest</span></div><div class="vt-kpi-val" data-kpi-val>—</div></article>
</div>

<section class="vt-card vt-animate-in">
    <div class="vt-card-head">
        <div>
            <h2 class="vt-card-title">Top Landing Pages</h2>
            <p class="vt-card-sub">Consented storefront entry paths ranked by eligible sessions. Geographic &amp; demographic profiles remain unavailable.</p>
        </div>
    </div>
        <div class="vt-table-wrap">
        <table class="vt-table">
            <thead><tr><th>Landing Path</th><th>Eligible Sessions</th><th>Unique Visitors</th></tr></thead>
            <tbody id="vt-landings-body"><tr><td colspan="3">Loading landing pages…</td></tr></tbody>
        </table>
    </div>
</section>

<!-- Clearly Separated Meta Aggregated Demographic & Delivery Breakdowns -->
<section class="vt-card vt-animate-in">
    <div class="vt-card-head">
        <div>
            <h2 class="vt-card-title">Meta Aggregated Audience Breakdowns</h2>
            <p class="vt-card-sub">Aggregated delivery metrics from Meta Ads Manager. Kept separate from first-party website customer records; never infers individual identity.</p>
        </div>
        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" disabled>Analyze Audience (Coming Soon)</button>
    </div>

    <div class="vt-grid vt-grid--2" style="margin-bottom:14px;">
        <div>
            <h3 class="vt-card-title" style="margin-bottom:8px;">Age &amp; Gender</h3>
            <div class="vt-table-wrap">
                <table class="vt-table">
                    <thead><tr><th>Age / Gender</th><th>Spend</th><th>Impressions</th><th>Link Clicks</th></tr></thead>
                    <tbody id="vt-meta-aud-body"><tr><td colspan="4">Loading…</td></tr></tbody>
                </table>
            </div>
        </div>
        <div>
            <h3 class="vt-card-title" style="margin-bottom:8px;">Device Platform</h3>
            <div class="vt-table-wrap">
                <table class="vt-table">
                    <thead><tr><th>Device</th><th>Spend</th><th>Impressions</th></tr></thead>
                    <tbody id="vt-meta-dev-body"><tr><td colspan="3">Loading…</td></tr></tbody>
                </table>
            </div>
        </div>
    </div>

    <h3 class="vt-card-title" style="margin-bottom:8px;">Geographic Regions</h3>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead><tr><th>Region</th><th>Spend</th><th>Impressions</th></tr></thead>
            <tbody id="vt-meta-reg-body"><tr><td colspan="3">Loading…</td></tr></tbody>
        </table>
    </div>
</section>
