<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
?>
<div class="vt-grid vt-grid--3">
    <section class="vt-card">
        <span class="vt-badge vt-badge--good">Weekly Brief</span>
        <h3 class="vt-card-title" style="margin-top:8px;">Weekly Marketing Intelligence Report</h3>
        <p style="font-size:13px;color:var(--vt-muted);">07 Dec – 13 Dec 2026 · 312 Orders · 3.67x ROAS</p>
        <button type="button" class="vt-btn vt-btn--ai vt-btn--sm" data-ai-trigger data-ai-title="Weekly Intelligence Report" data-ai-context="Open full weekly executive report.">Open Report</button>
    </section>
    <section class="vt-card">
        <span class="vt-badge vt-badge--info">Profitability</span>
        <h3 class="vt-card-title" style="margin-top:8px;">Monthly Margin &amp; CAC Audit</h3>
        <p style="font-size:13px;color:var(--vt-muted);">Break-even CAC ₹318.40 vs Actual ₹245.71</p>
        <a href="?page=profitability" class="vt-btn vt-btn--secondary vt-btn--sm">View Profitability</a>
    </section>
    <section class="vt-card">
        <span class="vt-badge vt-badge--warn">Funnel Audit</span>
        <h3 class="vt-card-title" style="margin-top:8px;">Checkout Drop-Off Diagnostics</h3>
        <p style="font-size:13px;color:var(--vt-muted);">Delivery quote &amp; serviceability breakdown</p>
        <a href="?page=funnel" class="vt-btn vt-btn--secondary vt-btn--sm">View Funnel</a>
    </section>
</div>
