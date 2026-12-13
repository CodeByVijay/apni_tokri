<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
?>
<div class="vt-grid vt-grid--2">
    <section class="vt-card vt-card--ai">
        <div class="vt-card-head">
            <div>
                <span class="vt-badge vt-badge--ai">Simulated AI Workspace</span>
                <h2 class="vt-card-title" style="margin-top:6px;">Ask Marketing AI Anything</h2>
                <p class="vt-card-sub">Ask in plain English. No technical marketing jargon required.</p>
            </div>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;">
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-ai-trigger data-ai-title="Why did Exotic Salad lose money?" data-ai-context="Explain why Exotic Salad & Hydroponic Greens has negative contribution.">Why did Exotic Salad lose money?</button>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-ai-trigger data-ai-title="Which campaign should I scale?" data-ai-context="Compare campaigns and recommend safest scaling option.">Which campaign should I scale?</button>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-ai-trigger data-ai-title="Why are customers dropping at delivery quote?" data-ai-context="Investigate delivery fee and serviceability drop-offs.">Why are customers dropping at checkout?</button>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-ai-trigger data-ai-title="Expert AI Review of Weekly Performance" data-ai-context="Perform an expert review of Veggie Tokri Meta ads.">Run Expert AI Review</button>
        </div>
        <form id="vt-ask-ai-page-form" style="display:flex;flex-direction:column;gap:10px;">
            <label class="vt-label" for="vt-ask-ai-textarea">Your question</label>
            <textarea id="vt-ask-ai-textarea" class="vt-textarea" rows="3" placeholder="e.g., Which vegetable basket should I promote this weekend with a ₹5,000 budget?"></textarea>
            <div>
                <button type="submit" class="vt-btn vt-btn--ai"><?= vt_meta_icon('sparkles') ?> Run Simulated Analysis</button>
            </div>
        </form>
    </section>

    <section class="vt-card">
        <h3 class="vt-card-title">How Structured AI Analysis Works</h3>
        <p class="vt-card-sub" style="margin-bottom:12px;">In production, every AI answer follows a transparent 6-stage pipeline:</p>
        <ol style="margin:0;padding-left:18px;font-size:13px;display:flex;flex-direction:column;gap:6px;">
            <li><strong>Collecting Data</strong> — Reads verified Meta spend &amp; Veggie Tokri order logs.</li>
            <li><strong>Analyzing Performance</strong> — Checks CPO, CAC, ROAS, and statistical confidence.</li>
            <li><strong>Reviewing Customer Behaviour</strong> — Inspects funnel drop-offs and delivery quotes.</li>
            <li><strong>Checking Profitability</strong> — Deducts product cost, gateway fees &amp; subsidies.</li>
            <li><strong>Expert Review</strong> — Evaluates risks and alternative explanations.</li>
            <li><strong>Preparing Recommendations</strong> — Produces clear step-by-step actions.</li>
        </ol>
    </section>
</div>
