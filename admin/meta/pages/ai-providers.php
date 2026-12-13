<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div id="vt-ai-prov-banner" class="vt-alert vt-alert--info" role="status">
    <span><strong>Dynamic AI Provider Management:</strong> Configure Anthropic Messages or OpenAI-compatible providers, models, pricing, capability verification, and feature routing. API keys are write-only, encrypted at rest, and never returned to the browser.</span>
</div>

<div id="vt-ai-prov-job-status" class="vt-alert vt-alert--info" role="status" aria-live="polite" hidden></div>

<!-- A. Global AI Master & Safety Controls -->
<section class="vt-card vt-animate-in" aria-label="Global AI Controls">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Global AI Master &amp; Safety Controls</h3>
            <p class="vt-card-sub">Master switch, default provider/model routing, and daily usage safety limits.</p>
        </div>
        <span class="vt-badge vt-badge--neutral" id="vt-ai-live-gate-badge">Checking gate…</span>
    </div>
    <form id="vt-ai-global-form" class="vt-form-grid" onsubmit="return false;">
        <div class="vt-field">
            <label class="vt-label" for="ai-glob-enabled">AI Master Switch</label>
            <select class="vt-select" id="ai-glob-enabled">
                <option value="1">Enabled</option>
                <option value="0">Disabled</option>
            </select>
            <span class="vt-help">Enable or pause all AI features globally.</span>
        </div>
        <div class="vt-field">
            <label class="vt-label" for="ai-glob-provider">Default Provider</label>
            <select class="vt-select" id="ai-glob-provider"></select>
            <span class="vt-help">Primary provider used when no override is set.</span>
        </div>
        <div class="vt-field">
            <label class="vt-label" for="ai-glob-model">Default Model</label>
            <select class="vt-select" id="ai-glob-model"></select>
            <span class="vt-help">Default model for features set to Inherit Default.</span>
        </div>
        <div class="vt-field">
            <label class="vt-label" for="ai-glob-max-req">Max Requests / Day</label>
            <input type="number" min="1" class="vt-input" id="ai-glob-max-req" value="200">
        </div>
        <div class="vt-field">
            <label class="vt-label" for="ai-glob-max-tok">Max Tokens / Day</label>
            <input type="number" min="100" class="vt-input" id="ai-glob-max-tok" value="500000">
        </div>
        <div class="vt-field">
            <label class="vt-label" for="ai-glob-max-pend">Max Pending Jobs / Admin</label>
            <input type="number" min="1" class="vt-input" id="ai-glob-max-pend" value="5">
        </div>
    </form>
    <div class="vt-form-actions">
        <button type="button" class="vt-btn vt-btn--primary" id="vt-ai-global-save">Save Global Settings</button>
    </div>
</section>

<!-- B. AI Providers Inventory -->
<section class="vt-card vt-animate-in" aria-label="AI Providers">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">AI Providers</h3>
            <p class="vt-card-sub">Supports Anthropic Messages API and OpenAI-compatible chat endpoints with encrypted API keys.</p>
        </div>
        <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-ai-prov-new-btn">+ Add Provider</button>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Provider</th>
                    <th>Protocol &amp; Base URL</th>
                    <th>Credential</th>
                    <th>Status &amp; Priority</th>
                    <th>Verification</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="vt-ai-providers-body"><tr><td colspan="6">Loading providers…</td></tr></tbody>
        </table>
    </div>
</section>

<!-- Provider Editor Card (hidden until Add/Edit) -->
<section class="vt-card vt-editor-card vt-animate-in" id="vt-ai-prov-editor" hidden aria-label="Provider Editor">
    <div class="vt-card-head">
        <div>
            <span class="vt-editor-badge">Provider Configuration</span>
            <h3 class="vt-card-title" id="vt-ai-prov-editor-title">Add Provider</h3>
            <p class="vt-card-sub">Configure connection details, authentication, and fallback priority.</p>
        </div>
        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-ai-prov-cancel">Cancel</button>
    </div>
    <form id="vt-ai-prov-form" class="vt-form-grid" onsubmit="return false;">
        <input type="hidden" id="prov-id" value="">
        <div class="vt-field"><label class="vt-label" for="prov-name">Provider Name *</label><input type="text" class="vt-input" id="prov-name" placeholder="e.g. Anthropic Claude" required></div>
        <div class="vt-field"><label class="vt-label" for="prov-protocol">API Protocol *</label><select class="vt-select" id="prov-protocol"><option value="anthropic_messages">Anthropic Messages (anthropic_messages)</option><option value="openai_chat">OpenAI Compatible (openai_chat)</option></select></div>
        <div class="vt-field"><label class="vt-label" for="prov-base-url">API Base URL *</label><input type="url" class="vt-input" id="prov-base-url" data-provider-config="base_url" placeholder="https://api.anthropic.com" required></div>
        <div class="vt-field"><label class="vt-label" for="prov-endpoint">Messages / Chat Endpoint *</label><input type="text" class="vt-input" id="prov-endpoint" data-provider-config="endpoint" value="/v1/messages" required></div>
        <div class="vt-field"><label class="vt-label" for="prov-api-version">API Version (Anthropic date)</label><input type="text" class="vt-input" id="prov-api-version" data-provider-config="api_version" value="2023-06-01"></div>
        <div class="vt-field"><label class="vt-label" for="prov-auth-style">Auth Style</label><select class="vt-select" id="prov-auth-style" data-provider-config="auth_style"><option value="key">API Key Header (key)</option><option value="bearer">Bearer Token</option></select></div>
        <div class="vt-field"><label class="vt-label" for="prov-api-key">API Key</label><input type="password" class="vt-input" id="prov-api-key" autocomplete="new-password" placeholder="Enter new API key"><span class="vt-help">Write-only; leave blank to keep existing key.</span></div>
        <div class="vt-field"><label class="vt-label" for="prov-active">Active Status</label><select class="vt-select" id="prov-active"><option value="1">Active</option><option value="0">Inactive</option></select></div>
        <div class="vt-field"><label class="vt-label" for="prov-biz-data">Allow Business Data</label><select class="vt-select" id="prov-biz-data" data-provider-config="allow_business_data"><option value="1">Allowed</option><option value="0">Blocked</option></select></div>
        <div class="vt-field"><label class="vt-label" for="prov-priority">Fallback Priority</label><input type="number" min="0" max="10000" class="vt-input" id="prov-priority" data-provider-config="fallback_priority" value="10" required><span class="vt-help">Lower number runs first during fallback.</span></div>
        <details class="vt-advanced-details">
            <summary>Advanced Provider Settings</summary>
            <div class="vt-form-grid">
                <div class="vt-field"><label class="vt-label" for="prov-type">Provider Type</label><input type="text" class="vt-input" id="prov-type" data-provider-config="type" maxlength="80"></div>
                <div class="vt-field"><label class="vt-label" for="prov-models-endpoint">Models Endpoint</label><input type="text" class="vt-input" id="prov-models-endpoint" data-provider-config="models_endpoint" placeholder="/models"></div>
                <div class="vt-field"><label class="vt-label" for="prov-tokens-endpoint">Token Count Endpoint</label><input type="text" class="vt-input" id="prov-tokens-endpoint" data-provider-config="tokens_endpoint"></div>
                <div class="vt-field"><label class="vt-label" for="prov-connect-timeout">Connection Timeout (seconds)</label><input type="number" min="1" max="30" class="vt-input" id="prov-connect-timeout" data-provider-config="connect_timeout" value="5" required></div>
                <div class="vt-field"><label class="vt-label" for="prov-timeout">Request Timeout (seconds)</label><input type="number" min="1" max="120" class="vt-input" id="prov-timeout" data-provider-config="timeout" value="40" required></div>
                <div class="vt-field"><label class="vt-label" for="prov-retries">Retries</label><input type="number" min="0" max="5" class="vt-input" id="prov-retries" data-provider-config="retries" value="2" required></div>
                <div class="vt-field"><label class="vt-label" for="prov-retry-delay">Retry Delay (seconds)</label><input type="number" min="15" max="1800" class="vt-input" id="prov-retry-delay" data-provider-config="retry_delay" value="60" required></div>
                <div class="vt-field"><label class="vt-label" for="prov-max-requests">Daily Request Limit</label><input type="number" min="1" class="vt-input" id="prov-max-requests" data-provider-config="max_requests_daily" placeholder="Unlimited"></div>
                <div class="vt-field"><label class="vt-label" for="prov-max-tokens">Daily Token Limit</label><input type="number" min="1" class="vt-input" id="prov-max-tokens" data-provider-config="max_tokens_daily" placeholder="Unlimited"></div>
                <fieldset class="vt-field vt-form-span-full" style="border:0;padding:0;margin:0;">
                    <legend class="vt-label">Configured Capabilities</legend>
                    <div class="vt-cap-list">
                        <label class="vt-cap-item"><input type="checkbox" data-provider-capability="tools"> Tool calling</label>
                        <label class="vt-cap-item"><input type="checkbox" data-provider-capability="vision"> Vision</label>
                        <label class="vt-cap-item"><input type="checkbox" data-provider-capability="structured"> Structured output</label>
                        <label class="vt-cap-item"><input type="checkbox" data-provider-capability="reasoning"> Reasoning</label>
                    </div>
                </fieldset>
            </div>
        </details>
    </form>
    <div class="vt-form-actions">
        <button type="button" class="vt-btn vt-btn--secondary" id="vt-ai-prov-cancel-footer">Cancel</button>
        <button type="button" class="vt-btn vt-btn--primary" id="vt-ai-prov-save">Save Provider</button>
    </div>
</section>

<!-- C. Configured Models & Verification -->
<section class="vt-card vt-animate-in" aria-label="AI Models">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Configured Models &amp; Verification</h3>
            <p class="vt-card-sub">Discovered models start inactive and unverified. Configure token limits and pricing before running verification.</p>
        </div>
        <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-ai-model-new-btn">+ Add Model</button>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Model Name</th>
                    <th>Provider</th>
                    <th>Tokens (Ctx / Out)</th>
                    <th>Pricing (In / Out per 1M)</th>
                    <th>Verification</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="vt-ai-models-body"><tr><td colspan="7">Loading models…</td></tr></tbody>
        </table>
    </div>
</section>

<!-- D. Configure Model Form -->
<section class="vt-card vt-editor-card vt-animate-in" id="vt-ai-model-editor" hidden aria-label="Model Editor">
    <div class="vt-card-head">
        <div>
            <span class="vt-editor-badge">Model Configuration</span>
            <h3 class="vt-card-title" id="vt-ai-model-editor-title">Add Model</h3>
            <p class="vt-card-sub">Set token limits, pricing per 1M tokens, and active status for routing.</p>
        </div>
        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-ai-model-cancel">Cancel</button>
    </div>
    <form id="vt-ai-model-form" class="vt-form-grid" onsubmit="return false;">
        <input type="hidden" id="mod-id" value="">
        <div class="vt-field"><label class="vt-label" for="mod-provider">Provider *</label><select class="vt-select" id="mod-provider"></select></div>
        <div class="vt-field"><label class="vt-label" for="mod-identifier">Model Identifier *</label><input type="text" class="vt-input" id="mod-identifier" placeholder="e.g. claude-3-7-sonnet-20250219" required></div>
        <div class="vt-field"><label class="vt-label" for="mod-name">Display Name *</label><input type="text" class="vt-input" id="mod-name" placeholder="e.g. Claude Sonnet" required></div>
        <div class="vt-field"><label class="vt-label" for="mod-ctx">Context Window</label><input type="number" min="256" max="10000000" class="vt-input" id="mod-ctx" value="200000" required><span class="vt-help">Maximum total tokens supported.</span></div>
        <div class="vt-field"><label class="vt-label" for="mod-max-in">Max Input Tokens</label><input type="number" min="128" max="9000000" class="vt-input" id="mod-max-in" value="150000" required><span class="vt-help">Prompt token cap per request.</span></div>
        <div class="vt-field"><label class="vt-label" for="mod-max-out">Max Output Tokens</label><input type="number" min="64" max="1000000" class="vt-input" id="mod-max-out" value="8192" required><span class="vt-help">Maximum completion tokens per reply.</span></div>
        <div class="vt-field"><label class="vt-label" for="mod-in-price">Input Price / 1M</label><input type="number" step="any" min="0" class="vt-input" id="mod-in-price" placeholder="e.g. 3.00"></div>
        <div class="vt-field"><label class="vt-label" for="mod-out-price">Output Price / 1M</label><input type="number" step="any" min="0" class="vt-input" id="mod-out-price" placeholder="e.g. 15.00"></div>
        <div class="vt-field"><label class="vt-label" for="mod-currency">Price Currency</label><input type="text" class="vt-input" id="mod-currency" value="USD" maxlength="8"></div>
        <div class="vt-field"><label class="vt-label" for="mod-active">Active Status</label><select class="vt-select" id="mod-active"><option value="1">Active</option><option value="0">Inactive</option></select></div>
    </form>
    <div class="vt-form-actions">
        <button type="button" class="vt-btn vt-btn--secondary" id="vt-ai-model-cancel-footer">Cancel</button>
        <button type="button" class="vt-btn vt-btn--primary" id="vt-ai-model-save">Save Model</button>
    </div>
</section>

<!-- E. Feature-wise Model Routing -->
<section class="vt-card vt-animate-in" aria-label="Feature Model Routing">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Feature-Wise Routing &amp; Fallbacks</h3>
            <p class="vt-card-sub">Choose which AI model powers each marketing workspace feature, whether fallback providers are allowed, and the analysis depth.</p>
        </div>
    </div>
    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Feature</th>
                    <th>Status</th>
                    <th>Primary Model</th>
                    <th>Fallback Opt-In</th>
                    <th>Mode</th>
                    <th>Save</th>
                </tr>
            </thead>
            <tbody id="vt-ai-features-body"><tr><td colspan="6">Loading features…</td></tr></tbody>
        </table>
    </div>
</section>
