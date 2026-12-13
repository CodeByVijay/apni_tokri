<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div class="vt-card vt-ask-hero vt-animate-in">
    <div>
        <h2 class="vt-ask-hero-title">Ask AI &amp; Investigations</h2>
        <p class="vt-ask-hero-sub">Run evidence-backed marketing investigations and ask strategic business questions.</p>
    </div>
    <span class="vt-badge vt-badge--ai">Evidence-Backed Workspace</span>
</div>

<div id="vt-ai-ask-banner" class="vt-alert vt-alert--info" role="status">
    <span><strong>AI Investigation &amp; Conversations:</strong> Every response cites real backend tool outputs and tracks live job status.</span>
</div>

<div class="vt-ask-workspace">
    <!-- Left (35%): AI Conversations -->
    <section class="vt-card vt-ask-conv-card vt-animate-in" aria-label="AI Conversations">
        <div class="vt-card-head">
            <div>
                <h3 class="vt-card-title">AI Conversations</h3>
                <p class="vt-card-sub">Thread follow-ups with context from up to 4 prior completed turns.</p>
            </div>
        </div>

        <div class="vt-ask-conv-create">
            <input type="text" class="vt-input" id="vt-ai-conv-title" placeholder="New conversation title…" maxlength="160" aria-label="New conversation title">
            <button type="button" class="vt-btn vt-btn--primary" id="vt-ai-conv-create">New</button>
        </div>

        <div id="vt-ai-conv-list" class="vt-ask-conv-list" aria-label="Conversation threads"></div>

        <div class="vt-ask-thread-wrap">
            <div class="vt-ask-thread-head">Thread History</div>
            <div id="vt-ai-conv-messages" class="vt-ask-conv-messages">
                <div class="vt-ask-empty">Select or create a conversation to view thread history.</div>
            </div>
        </div>
    </section>

    <!-- Right (65%): Start Investigation / Ask Strategist -->
    <section class="vt-card vt-ask-form-card vt-animate-in" aria-label="Start AI Investigation">
        <div class="vt-card-head">
            <div>
                <h3 class="vt-card-title">Start Investigation or Ask Strategist</h3>
                <p class="vt-card-sub" id="vt-ai-active-conv-label">Standalone request (or select a conversation on the left)</p>
            </div>
        </div>

        <form id="vt-ai-ask-form" class="vt-ask-form" onsubmit="return false;">
            <!-- Group 1: Investigation Details -->
            <div class="vt-ask-group">
                <h4 class="vt-ask-group-title">Investigation Details</h4>
                <div class="vt-form-grid vt-form-grid--2">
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
                </div>
            </div>

            <!-- Group 2: Reporting Period -->
            <div class="vt-ask-group">
                <h4 class="vt-ask-group-title">Reporting Period</h4>
                <div class="vt-form-grid vt-form-grid--2">
                    <div class="vt-field">
                        <label class="vt-label" for="ask-from">From Date (Optional)</label>
                        <input type="date" class="vt-input" id="ask-from">
                    </div>
                    <div class="vt-field">
                        <label class="vt-label" for="ask-to">To Date (Optional)</label>
                        <input type="date" class="vt-input" id="ask-to">
                    </div>
                </div>
            </div>

            <!-- Group 3: Business Question -->
            <div class="vt-ask-group">
                <h4 class="vt-ask-group-title">Business Question</h4>
                <div class="vt-field" style="margin-bottom:0;">
                    <label class="vt-label" for="ask-question">Question or Investigation Prompt</label>
                    <textarea class="vt-input vt-ask-textarea" id="ask-question" rows="4" maxlength="6000" placeholder="e.g. Why did website-attributed ROAS drop this week, and which Indore delivery zones or ads are driving negative contribution?"></textarea>
                </div>
            </div>

            <!-- Actions -->
            <div class="vt-ask-actions">
                <button type="button" class="vt-btn vt-btn--primary" id="vt-ai-submit-btn">Queue Analysis</button>
                <button type="button" class="vt-btn vt-btn--secondary" id="vt-ai-clear-conv-btn" hidden>Detach Conversation</button>
            </div>
        </form>
    </section>
</div>

<!-- Active Job Status & Evidence-Linked Result -->
<section class="vt-card vt-editor-card vt-animate-in" id="vt-ai-job-panel" hidden aria-label="Investigation Job Detail">
    <div class="vt-card-head">
        <div>
            <span class="vt-editor-badge">Investigation Detail</span>
            <h3 class="vt-card-title" id="vt-ai-job-title">Job #—</h3>
            <p class="vt-card-sub" id="vt-ai-job-meta"></p>
        </div>
        <div class="vt-table-actions">
            <span class="vt-badge vt-badge--neutral" id="vt-ai-job-badge">—</span>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-ai-job-refresh">Refresh</button>
            <button type="button" class="vt-btn vt-btn--danger vt-btn--sm" id="vt-ai-job-cancel" hidden>Cancel Job</button>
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
        <div class="vt-table-actions">
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-ai-jobs-prev" disabled>Previous</button>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-ai-jobs-next" disabled>Next</button>
        </div>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table vt-ask-jobs-table">
            <thead>
                <tr>
                    <th>Job ID</th>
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
