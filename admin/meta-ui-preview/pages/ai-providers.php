<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
/** @var array $fixtures */
$providers = $fixtures['ai_providers'];
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php vt_meta_render_state_banner('info', 'No Hardcoded Keys or Live Calls', 'This prototype demonstrates administrator-controlled dynamic AI provider management. No real API keys are stored and no live AI API requests are sent.'); ?>

    <section class="vt-card">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">Master AI Controls &amp; Feature Routing</h2>
                <p class="vt-card-sub">Enable or disable AI globally and choose which configured provider powers each intelligence feature.</p>
            </div>
            <label style="display:inline-flex;align-items:center;gap:8px;font-size:13px;font-weight:700;">
                <input type="checkbox" checked> AI Intelligence Master Enabled
            </label>
        </div>
        <div class="vt-grid vt-grid--3">
            <div><label class="vt-label">Executive Brief &amp; KPI Explain</label><select class="vt-select"><option>Google Gemini (Primary) · gemini-2.5-pro</option><option>OpenAI GPT (Fallback) · gpt-4.1-mini</option></select></div>
            <div><label class="vt-label">Root Cause &amp; Strategy Planner</label><select class="vt-select"><option>Google Gemini (Primary) · gemini-2.5-pro</option><option>OpenAI GPT (Fallback) · gpt-4.1-mini</option></select></div>
            <div><label class="vt-label">Creative &amp; Vision Review</label><select class="vt-select"><option>Google Gemini (Primary) · gemini-2.5-pro</option><option>OpenAI GPT (Fallback) · gpt-4.1-mini</option></select></div>
        </div>
    </section>

    <section class="vt-card">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">Configured AI Providers</h2>
                <p class="vt-card-sub">Add, edit, activate/deactivate, test capabilities, and manage fallback order.</p>
            </div>
            <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" data-proto-toast="Add Provider modal is simulated in prototype">+ Add Provider</button>
        </div>

        <div class="vt-grid vt-grid--2">
            <?php foreach ($providers as $p): ?>
                <article class="vt-card vt-card--soft">
                    <div class="vt-card-head">
                        <div>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:4px;">
                                <?php if ($p['is_default']): ?><span class="vt-badge vt-badge--good">Default Provider</span><?php endif; ?>
                                <?php if ($p['is_fallback']): ?><span class="vt-badge vt-badge--info">Fallback</span><?php endif; ?>
                                <span class="vt-badge <?= $p['active'] ? 'vt-badge--good' : 'vt-badge--neutral' ?>"><?= $p['active'] ? 'Active' : 'Inactive' ?></span>
                            </div>
                            <h3 class="vt-card-title"><?= Security::escape($p['name']) ?></h3>
                            <p class="vt-card-sub"><?= Security::escape($p['protocol']) ?> · Model: <code><?= Security::escape($p['model']) ?></code></p>
                        </div>
                    </div>

                    <div style="font-size:12.5px;display:grid;grid-template-columns:1fr 1fr;gap:6px;margin-bottom:10px;">
                        <div><strong>Base URL:</strong> <?= Security::escape($p['base_url']) ?></div>
                        <div><strong>Endpoint:</strong> <?= Security::escape($p['endpoint']) ?> (<?= Security::escape($p['api_version']) ?>)</div>
                        <div><strong>API Key:</strong> <code><?= Security::escape($p['masked_key']) ?></code></div>
                        <div><strong>Tokens / Temp:</strong> <?= (int) $p['max_tokens'] ?> / <?= (float) $p['temperature'] ?></div>
                        <div><strong>Timeout / Retries:</strong> <?= (int) $p['timeout'] ?>s / <?= (int) $p['retries'] ?>x</div>
                        <div><strong>Reasoning:</strong> <?= Security::escape($p['reasoning']) ?></div>
                    </div>

                    <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px;">
                        <?php foreach ($p['capabilities'] as $cap => $ok): ?>
                            <span class="vt-badge <?= $ok ? 'vt-badge--good' : 'vt-badge--neutral' ?>"><?= Security::escape(ucwords(str_replace('_', ' ', $cap))) ?>: <?= $ok ? 'Pass' : 'N/A' ?></span>
                        <?php endforeach; ?>
                    </div>

                    <div style="font-size:12px;color:var(--vt-muted);margin-bottom:10px;">
                        Usage (30d sample): <strong><?= number_format((int) $p['usage']['requests']) ?> reqs</strong> · In: <?= Security::escape($p['usage']['input_tokens']) ?> · Out: <?= Security::escape($p['usage']['output_tokens']) ?> · Avg: <?= (int) $p['usage']['avg_ms'] ?>ms · Failed: <?= (int) $p['usage']['failed'] ?>
                    </div>

                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-proto-toast="Simulated connectivity &amp; capability test passed for <?= Security::escape($p['name']) ?>">Test Capabilities</button>
                        <button type="button" class="vt-btn vt-btn--ghost vt-btn--sm" data-proto-toast="Replace API Key dialog (simulated)">Replace Key</button>
                        <button type="button" class="vt-btn vt-btn--ghost vt-btn--sm" data-proto-toast="Provider edit mode (simulated)">Edit</button>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
</div>
