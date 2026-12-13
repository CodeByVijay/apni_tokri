<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div id="vt-ai-set-banner" class="vt-alert vt-alert--info" role="status">
    <span><strong>AI Experts &amp; Business Strategy:</strong> Configure backend marketing experts and your business knowledge profile. Strategy allocations saved here are planning assumptions for AI analysis only—no live Meta campaigns or budgets are modified.</span>
</div>

<!-- Business Profile & Planned Strategy Configuration -->
<section class="vt-card vt-animate-in" aria-label="Business Strategy Configuration">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Business Profile &amp; Planned Marketing Strategy</h3>
            <p class="vt-card-sub">Editable business goals, delivery context, and planned budget splits for AI evaluation (future use only).</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-ai-apply-planned-preset">Load Planned Split Preset</button>
            <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-ai-know-save">Save Business Strategy</button>
        </div>
    </div>

    <div class="vt-alert vt-alert--warn" style="margin-bottom:14px;">
        <div>
            <strong>Planning Assumptions Only:</strong> Initial testing plan (Partner Recruitment 60% / Customer Acquisition 40%, ₹500/day × 7 days = ₹3,500 total) and subsequent plan (Customer Acquisition 70% / Partner Recruitment 30%) are stored in your AI knowledge profile for strategic evaluation. AI must evaluate actual results before recommending any budget change, and no live Meta ads or budgets are ever changed automatically.
        </div>
    </div>

    <form id="vt-ai-know-form" class="vt-kpi-grid" onsubmit="return false;">
        <div class="vt-field"><label class="vt-label" for="know-name">Business Name</label><input type="text" class="vt-input" id="know-name"></div>
        <div class="vt-field"><label class="vt-label" for="know-city">Target City</label><input type="text" class="vt-input" id="know-city"></div>
        <div class="vt-field"><label class="vt-label" for="know-service-area">Serviceable Delivery Area</label><input type="text" class="vt-input" id="know-service-area"></div>
        <div class="vt-field"><label class="vt-label" for="know-localities">Priority Localities</label><input type="text" class="vt-input" id="know-localities"></div>
        <div class="vt-field"><label class="vt-label" for="know-segments">Target Customer Segments</label><input type="text" class="vt-input" id="know-segments"></div>
        <div class="vt-field"><label class="vt-label" for="know-languages">Preferred Languages</label><input type="text" class="vt-input" id="know-languages"></div>
        <div class="vt-field"><label class="vt-label" for="know-budget">Planned Test / Monthly Budget (INR)</label><input type="number" step="0.01" min="0" class="vt-input" id="know-budget" placeholder="e.g. 3500"></div>
        <div class="vt-field"><label class="vt-label" for="know-cac">Target CAC (INR)</label><input type="number" step="0.01" min="0" class="vt-input" id="know-cac" placeholder="e.g. 150"></div>
        <div class="vt-field"><label class="vt-label" for="know-profit">Target Profitability (%)</label><input type="number" step="0.01" min="0" class="vt-input" id="know-profit" placeholder="e.g. 15"></div>
        <div class="vt-field" style="grid-column:1/-1;"><label class="vt-label" for="know-goals">Planned Allocation &amp; Goals</label><textarea class="vt-input" id="know-goals" rows="3"></textarea></div>
        <div class="vt-field" style="grid-column:1/-1;"><label class="vt-label" for="know-instructions">Additional Strategist Instructions</label><textarea class="vt-input" id="know-instructions" rows="2"></textarea></div>
    </form>
</section>

<!-- AI Expert Management -->
<section class="vt-card vt-animate-in" aria-label="AI Experts">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">AI Expert Registry</h3>
            <p class="vt-card-sub">Backend marketing experts, assigned models, instructions, and status. (The final strategist runs as a fixed synthesis stage.)</p>
        </div>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Expert</th>
                    <th>Enabled</th>
                    <th>Assigned Model</th>
                    <th>Custom Instructions</th>
                    <th>Save</th>
                </tr>
            </thead>
            <tbody id="vt-ai-experts-body"><tr><td colspan="5">Loading experts…</td></tr></tbody>
        </table>
    </div>
</section>

<!-- Registered Read-Only AI Tools -->
<section class="vt-card vt-animate-in" aria-label="AI Tool Registry">
    <details>
        <summary style="cursor:pointer;font-weight:600;font-size:14px;">Registered Backend Analysis Tools (<span id="vt-ai-tools-count">0</span>)</summary>
        <div id="vt-ai-tools-list" style="margin-top:12px;display:grid;gap:8px;"></div>
    </details>
</section>
