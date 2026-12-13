<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div id="vt-auto-banner" class="vt-alert vt-alert--info" role="status">
    <span><strong>AI Automation &amp; Triggers:</strong> Opt-in rules queue AI investigations automatically when thresholds or schedules fire. Rule configuration is separate from actual execution history below.</span>
</div>

<!-- Decision Policy Thresholds -->
<section class="vt-card vt-animate-in" aria-label="Decision Policy Thresholds">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Evidence &amp; Decision Policy Thresholds</h3>
            <p class="vt-card-sub">Minimum sample and freshness rules before AI may recommend budget or status changes.</p>
        </div>
        <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-pol-save">Save Policy</button>
    </div>
    <form id="vt-pol-form" class="vt-kpi-grid" onsubmit="return false;">
        <div class="vt-field"><label class="vt-label" for="pol-days">Min Closed Days</label><input type="number" min="1" class="vt-input" id="pol-days"></div>
        <div class="vt-field"><label class="vt-label" for="pol-clicks">Min Clicks</label><input type="number" min="0" class="vt-input" id="pol-clicks"></div>
        <div class="vt-field"><label class="vt-label" for="pol-conv">Min Conversions</label><input type="number" min="0" class="vt-input" id="pol-conv"></div>
        <div class="vt-field"><label class="vt-label" for="pol-spend">Min Spend (INR)</label><input type="number" min="0" step="0.01" class="vt-input" id="pol-spend"></div>
        <div class="vt-field"><label class="vt-label" for="pol-age">Min Entity Age (Days)</label><input type="number" min="0" class="vt-input" id="pol-age"></div>
        <div class="vt-field"><label class="vt-label" for="pol-sync">Max Sync Age (Hours)</label><input type="number" min="1" class="vt-input" id="pol-sync"></div>
    </form>
</section>

<!-- 9 Phase 7 Triggers -->
<section class="vt-card vt-animate-in" aria-label="Automation Triggers">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Configured Triggers (9 Rules)</h3>
            <p class="vt-card-sub">Enable rules explicitly. Clock rules require local HH:MM; threshold rules require threshold &amp; minimum observations.</p>
        </div>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Trigger</th>
                    <th>Enabled</th>
                    <th>Account / Lookback</th>
                    <th>Cooldown / Schedule</th>
                    <th>Threshold / Min Obs</th>
                    <th>Save</th>
                </tr>
            </thead>
            <tbody id="vt-trig-config-body"><tr><td colspan="6">Loading triggers…</td></tr></tbody>
        </table>
    </div>
</section>

<!-- Actual Trigger Execution History -->
<section class="vt-card vt-animate-in" aria-label="Trigger Execution History">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Actual Trigger Execution History</h3>
            <p class="vt-card-sub">Real queued jobs and pre-queue evaluation failures (never inferred from saved config).</p>
        </div>
        <div class="vt-filter-group">
            <select class="vt-select vt-select--inline" id="vt-trig-hist-period" aria-label="History period">
                <option value="last_7_days">Last 7 Days</option>
                <option value="last_30_days">Last 30 Days</option>
                <option value="today">Today</option>
            </select>
            <select class="vt-select vt-select--inline" id="vt-trig-hist-scope" aria-label="History scope">
                <option value="owner">My Jobs</option>
                <option value="workspace">Workspace (Settings)</option>
            </select>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-trig-hist-refresh">Refresh</button>
        </div>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Trigger</th>
                    <th>Investigation</th>
                    <th>Status &amp; Stage</th>
                    <th>Reference / Job</th>
                    <th>Created (UTC)</th>
                </tr>
            </thead>
            <tbody id="vt-trig-history-body"><tr><td colspan="5">Loading execution history…</td></tr></tbody>
        </table>
    </div>
</section>
