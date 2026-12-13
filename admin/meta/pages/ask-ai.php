<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div id="vt-ai-ask-banner" class="vt-alert vt-alert--info" role="status">
    <span><strong>AI Investigation &amp; Conversations:</strong> Run evidence-backed campaign investigations or ask strategic marketing questions. Every response cites real backend tool outputs and tracks actual job status.</span>
</div>

<div class="vt-grid vt-grid--2" style="align-items:start;">
    <!-- Left: Conversations -->
    <section class="vt-card vt-animate-in" aria-label="AI Conversations">
        <div class="vt-card-head">
            <div>
                <h3 class="vt-card-title">AI Conversations</h3>
                <p class="vt-card-sub">Thread follow-ups with context from up to 4 prior completed turns.</p>
            </div>
        </div>
        <div style="display:flex;gap:8px;margin-bottom:12px;">
            <input type="text" class="vt-input" id="vt-ai-conv-title" placeholder="New conversation title…" maxlength="160" aria-label="New conversation title">
            <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-ai-conv-create">New</button>
        </div>
        <div id="vt-ai-conv-list" style="display:grid;gap:6px;max-height:240px;overflow-y:auto;margin-bottom:12px;"></div>
        <div id="vt-ai-conv-messages" style="border-top:1px solid var(--vt-line);padding-top:10px;display:grid;gap:8px;max-height:360px;overflow-y:auto;">
            <p style="font-size:12.5px;color:var(--vt-muted);">Select or create a conversation to view thread history.</p>
        </div>
    </section>

    <!-- Right: Start Investigation / Ask AI -->
    <section class="vt-card vt-animate-in" aria-label="Start AI Investigation">
        <div class="vt-card-head">
            <div>
                <h3 class="vt-card-title">Start Investigation or Ask Strategist</h3>
                <p class="vt-card-sub" id="vt-ai-active-conv-label">Standalone request (or select a conversation on the left)</p>
            </div>
        </div>
        <form id="vt-ai-ask-form" style="display:grid;gap:10px;" onsubmit="return false;">
            <div class="vt-kpi-grid">
                <div class="vt-field">
                    <label class="vt-label" for="ask-type">Investigation / Mode</label>
                    <select class="vt-select" id="ask-type">
                        <option value="_general">General Marketing Analysis (Ask AI)</option>
                    </select>
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="ask-account">Meta Account (for Campaign Workflows)</label>
                    <select class="vt-select" id="ask-account"><option value="">None / Storefront Only</option></select>
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="ask-level">Scope Level</label>
                    <select class="vt-select" id="ask-level">
                        <option value="account">Account</option>
                        <option value="campaign">Campaign</option>
                        <option value="adset">Ad Set</option>
                        <option value="ad">Advertisement</option>
                    </select>
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="ask-entity-id">Entity ID (for Campaign/AdSet/Ad)</label>
                    <input type="text" class="vt-input" id="ask-entity-id" placeholder="e.g. 181001">
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="ask-from">From Date (Optional)</label>
                    <input type="date" class="vt-input" id="ask-from">
                </div>
                <div class="vt-field">
                    <label class="vt-label" for="ask-to">To Date (Optional)</label>
                    <input type="date" class="vt-input" id="ask-to">
                </div>
            </div>
            <div class="vt-field">
                <label class="vt-label" for="ask-question">Business Question</label>
                <textarea class="vt-input" id="ask-question" rows="3" maxlength="6000" placeholder="e.g. Why did website-attributed ROAS drop this week, and which Indore delivery zones or ads are driving negative contribution?"></textarea>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-ai-submit-btn">Queue Analysis</button>
                <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-ai-clear-conv-btn" hidden>Detach Conversation</button>
            </div>
        </form>
    </section>
</div>

<!-- Active Job Status & Evidence-Linked Result -->
<section class="vt-card vt-animate-in" id="vt-ai-job-panel" hidden aria-label="Investigation Job Detail">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title" id="vt-ai-job-title">Job #—</h3>
            <p class="vt-card-sub" id="vt-ai-job-meta"></p>
        </div>
        <div style="display:flex;gap:8px;align-items:center;">
            <span class="vt-badge vt-badge--neutral" id="vt-ai-job-badge">—</span>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-ai-job-refresh">Refresh</button>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-ai-job-cancel" hidden>Cancel Job</button>
        </div>
    </div>
    <div id="vt-ai-job-body"></div>
</section>

<!-- Previous Investigations / Jobs -->
<section class="vt-card vt-animate-in" aria-label="Previous Investigations">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Your Investigations &amp; Analysis Jobs</h3>
            <p class="vt-card-sub">Owner-scoped history of queued, running, completed, failed, and cancelled jobs.</p>
        </div>
        <div style="display:flex;gap:6px;">
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-ai-jobs-prev" disabled>Previous</button>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-ai-jobs-next" disabled>Next</button>
        </div>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Type / Feature</th>
                    <th>Question</th>
                    <th>Status &amp; Stage</th>
                    <th>Created (UTC)</th>
                    <th>Inspect</th>
                </tr>
            </thead>
            <tbody id="vt-ai-jobs-body"><tr><td colspan="6">Loading jobs…</td></tr></tbody>
        </table>
    </div>
</section>
