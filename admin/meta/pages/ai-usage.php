<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div class="vt-filter-bar" role="region" aria-label="Usage filters">
    <div class="vt-filter-group">
        <select class="vt-select vt-select--inline" id="vt-use-period" aria-label="Reporting period">
            <option value="last_7_days">Last 7 Days</option>
            <option value="last_14_days">Last 14 Days</option>
            <option value="last_30_days">Last 30 Days</option>
            <option value="today">Today</option>
            <option value="current_month">Current Month</option>
        </select>
        <select class="vt-select vt-select--inline" id="vt-use-scope" aria-label="Scope">
            <option value="workspace">Workspace Ledger</option>
            <option value="owner">My Requests</option>
        </select>
        <select class="vt-select vt-select--inline" id="vt-use-group" aria-label="Group by">
            <option value="provider">Group by Provider</option>
            <option value="model">Group by Model</option>
            <option value="expert">Group by Expert</option>
        </select>
        <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-use-apply">Apply</button>
    </div>
</div>

<div id="vt-use-banner" class="vt-alert vt-alert--info" role="status">
    <span><strong>AI Usage &amp; Cost Intelligence:</strong> Server-aggregated token usage, failures, and estimated costs (separated by currency). Missing prices or uncounted tokens remain unavailable rather than estimated.</span>
</div>

<!-- Summary KPIs -->
<div id="vt-use-summary-grid" class="vt-kpi-grid"></div>

<!-- Grouped Breakdown Table -->
<section class="vt-card vt-animate-in" aria-label="Grouped Usage">
    <div class="vt-card-head">
        <h3 class="vt-card-title">Usage Breakdown</h3>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Group</th>
                    <th>Requests</th>
                    <th>Input Tokens</th>
                    <th>Output Tokens</th>
                    <th>Total Tokens</th>
                    <th>Estimated Cost</th>
                </tr>
            </thead>
            <tbody id="vt-use-grouped-body"><tr><td colspan="6">Loading usage summary…</td></tr></tbody>
        </table>
    </div>
</section>

<!-- Detailed Ledger -->
<section class="vt-card vt-animate-in" aria-label="Usage Request Ledger">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Request Ledger</h3>
            <p class="vt-card-sub">Individual provider exchanges including verification, discovery, and expert stages.</p>
        </div>
        <div style="display:flex;gap:6px;">
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-use-prev" disabled>Previous</button>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-use-next" disabled>Next</button>
        </div>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Time (UTC)</th>
                    <th>Provider / Model</th>
                    <th>Feature / Expert</th>
                    <th>Tokens (In / Out)</th>
                    <th>Duration / Status</th>
                    <th>Est. Cost</th>
                </tr>
            </thead>
            <tbody id="vt-use-ledger-body"><tr><td colspan="6">Loading ledger…</td></tr></tbody>
        </table>
    </div>
</section>
