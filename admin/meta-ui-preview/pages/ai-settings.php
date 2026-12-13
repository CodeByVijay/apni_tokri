<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
?>
<section class="vt-card">
    <h2 class="vt-card-title" style="margin-bottom:12px;">AI &amp; Business Guardrail Settings (Prototype)</h2>
    <form data-proto-form style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px;">
        <div><label class="vt-label">Target Cost Per Order (₹)</label><input type="number" class="vt-input" value="175" required></div>
        <div><label class="vt-label">Target Return on Ad Spend (ROAS)</label><input type="number" step="0.1" class="vt-input" value="3.5" required></div>
        <div><label class="vt-label">Default Experience Mode</label><select class="vt-select"><option>Beginner-Friendly Explanations</option><option>Standard Analyst</option></select></div>
        <div style="display:flex;align-items:flex-end;"><button type="submit" class="vt-btn vt-btn--primary">Save Guardrails (Simulated)</button></div>
    </form>
</section>
