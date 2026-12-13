<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div id="vt-ai-ask-banner" class="vt-alert vt-alert--info" role="status" hidden></div>

<div class="vt-ask-workspace">
    <!-- Left Column: AI Conversations -->
    <aside class="vt-card vt-ask-conv-card vt-animate-in" aria-label="AI Conversations">
        <div class="vt-ask-card-head">
            <div>
                <h3 class="vt-card-title">AI Conversations</h3>
                <p class="vt-card-sub">Follow-up threads with up to 4 prior turns of context.</p>
            </div>
        </div>

        <div class="vt-ask-conv-create">
            <input type="text" class="vt-input" id="vt-ai-conv-title" placeholder="New conversation title…" maxlength="160" aria-label="New conversation title">
            <button type="button" class="vt-btn vt-btn--primary" id="vt-ai-conv-create">New</button>
        </div>

        <div id="vt-ai-conv-list" class="vt-ask-conv-list" aria-label="Conversation threads"></div>

        <div class="vt-ask-thread-wrap">
            <div class="vt-ask-thread-head">Conversation History</div>
            <div id="vt-ai-conv-messages" class="vt-ask-conv-messages">
                <div class="vt-ask-empty">
                    <span class="vt-ask-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('message-square') ?></span>
                    <strong>No thread selected</strong>
                    <span>Select a conversation above or create a new one to view history.</span>
                </div>
            </div>
        </div>
    </aside>

    <!-- Right Column: Start Investigation -->
    <section class="vt-card vt-ask-form-card vt-animate-in" aria-label="Start AI Investigation">
        <div class="vt-ask-card-head">
            <div>
                <h3 class="vt-card-title">Start Investigation</h3>
                <p class="vt-card-sub" id="vt-ai-active-conv-label">Standalone request (or select a conversation on the left)</p>
            </div>
            <span class="vt-badge vt-badge--ai">Evidence-Backed</span>
        </div>

        <form id="vt-ai-ask-form" class="vt-ask-form" onsubmit="return false;">
            <div class="vt-ask-section">
                <div class="vt-form-grid vt-form-grid--2">
                    <div class="vt-field">
                        <label class="vt-label" for="ask-type">Investigation Type</label>
                        <select class="vt-select" id="ask-type">
                            <option value="_general">General Marketing Analysis (Ask AI)</option>
                        </select>
                    </div>
                    <div class="vt-field">
                        <label class="vt-label" for="ask-account">Meta Account</label>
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
                        <label class="vt-label" for="ask-entity-id">Entity ID</label>
                        <input type="text" class="vt-input" id="ask-entity-id" placeholder="Optional (Campaign / AdSet / Ad ID)">
                    </div>
                    <div class="vt-field">
                        <label class="vt-label" for="ask-from">From Date</label>
                        <input type="date" class="vt-input" id="ask-from">
                    </div>
                    <div class="vt-field">
                        <label class="vt-label" for="ask-to">To Date</label>
                        <input type="date" class="vt-input" id="ask-to">
                    </div>
                </div>
            </div>

            <div class="vt-ask-section vt-ask-section--question">
                <div class="vt-field" style="margin-bottom:0;">
                    <label class="vt-label" for="ask-question">Business Question</label>
                    <textarea class="vt-input vt-ask-textarea" id="ask-question" rows="4" maxlength="6000" placeholder="e.g. Why did website-attributed ROAS drop this week, and which delivery zones or ads are driving negative contribution?"></textarea>
                </div>
            </div>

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

<!-- Investigation History -->
<section class="vt-card vt-animate-in" aria-label="Investigation History">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Investigation History</h3>
            <p class="vt-card-sub">Queued, running, completed, failed, and cancelled analysis jobs.</p>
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
