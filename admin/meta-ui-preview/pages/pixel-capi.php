<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php vt_meta_render_state_banner('good', 'Pixel & CAPI Status (Sample)', 'Browser Pixel + Server-side Conversions API deduplication are shown in verified state for prototype demonstration.'); ?>

    <section class="vt-card">
        <h2 class="vt-card-title" style="margin-bottom:12px;">Pixel &amp; Conversions API Configuration</h2>
        <form data-proto-form style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px;">
            <div><label class="vt-label">Pixel ID</label><input type="text" class="vt-input" value="142938475610293" required></div>
            <div><label class="vt-label">Dataset ID</label><input type="text" class="vt-input" value="142938475610293"></div>
            <div><label class="vt-label">CAPI Access Token</label><input type="password" class="vt-input" value="EAA••••••••••••••CAPI"></div>
            <div><label class="vt-label">Test Event Code</label><input type="text" class="vt-input" value="TEST48291"></div>
            <div style="display:flex;align-items:flex-end;">
                <button type="submit" class="vt-btn vt-btn--primary">Save Preview Settings</button>
            </div>
        </form>
    </section>
</div>
