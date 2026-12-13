<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php vt_meta_render_state_banner('info', 'Prototype Strategy Examples', 'All generated strategy sections below are simulated prototype examples. No live AI API is called.'); ?>

    <div class="vt-grid vt-grid--2">
        <section class="vt-card">
            <h2 class="vt-card-title" style="margin-bottom:12px;">Strategy Input Brief</h2>
            <form id="vt-strategy-form" style="display:flex;flex-direction:column;gap:12px;">
                <div>
                    <label class="vt-label" for="st-obj">Business Objective</label>
                    <select id="st-obj" class="vt-select">
                        <option>Acquire New Weekly Basket Subscribers</option>
                        <option>Increase Weekend Fresh Produce Orders</option>
                        <option>Clear Seasonal Fruit Surplus</option>
                    </select>
                </div>
                <div class="vt-grid vt-grid--2">
                    <div>
                        <label class="vt-label" for="st-budget">Available Budget (INR)</label>
                        <input id="st-budget" type="number" class="vt-input" value="25000">
                    </div>
                    <div>
                        <label class="vt-label" for="st-duration">Campaign Duration</label>
                        <select id="st-duration" class="vt-select"><option>14 Days</option><option>30 Days</option><option>7 Days</option></select>
                    </div>
                </div>
                <div class="vt-grid vt-grid--2">
                    <div>
                        <label class="vt-label" for="st-loc">Target Location</label>
                        <input id="st-loc" type="text" class="vt-input" value="Pune West (Baner, Wakad, Kothrud)">
                    </div>
                    <div>
                        <label class="vt-label" for="st-lang">Language</label>
                        <select id="st-lang" class="vt-select"><option>English + Hinglish</option><option>English</option><option>Marathi + English</option></select>
                    </div>
                </div>
                <div>
                    <label class="vt-label" for="st-seg">Preferred Customer Segments</label>
                    <input id="st-seg" type="text" class="vt-input" value="Working families 25–42, health-conscious home cooks">
                </div>
                <div>
                    <label class="vt-label" for="st-prod">Products to Promote</label>
                    <input id="st-prod" type="text" class="vt-input" value="Morning Family Veggie Tokri (5kg), Desi Tomatoes, Pickle Combo">
                </div>
                <div class="vt-grid vt-grid--2">
                    <div>
                        <label class="vt-label" for="st-depth">Analysis Depth</label>
                        <select id="st-depth" class="vt-select"><option>Deep Strategy + Creative Pack</option><option>Quick Launch Plan</option></select>
                    </div>
                    <div>
                        <label class="vt-label" for="st-notes">Additional Business Instructions</label>
                        <input id="st-notes" type="text" class="vt-input" value="Emphasize ₹499 free morning delivery">
                    </div>
                </div>
                <button type="submit" class="vt-btn vt-btn--ai"><?= vt_meta_icon('sparkles') ?> Generate Prototype Strategy</button>
            </form>
        </section>

        <section class="vt-card vt-card--ai" id="vt-strategy-output">
            <span class="vt-badge vt-badge--ai">Prototype Strategy Output · Sample</span>
            <h2 class="vt-card-title" style="margin-top:8px;">Recommended Campaign Objective: Sales (Website Conversions)</h2>
            <div style="display:flex;flex-direction:column;gap:10px;margin-top:10px;font-size:13px;">
                <div class="vt-ai-block"><h4>Audience &amp; Location Strategy</h4><p style="margin:0;">Focus 70% budget on 6km radius around Baner, Wakad &amp; Kothrud (serviceable 8 AM slots) + 30% on 14-day website visitor retargeting.</p></div>
                <div class="vt-ai-block"><h4>Budget Allocation &amp; Schedule</h4><p style="margin:0;">₹1,250/day prospecting · ₹535/day retargeting. Peak bid delivery 6–9 AM and 6–10 PM.</p></div>
                <div class="vt-ai-block"><h4>Creative Concepts, Captions &amp; Headlines</h4><p style="margin:0;"><strong>Headline:</strong> Farm-Fresh Morning Tokri by 8 AM · <strong>Caption:</strong> Zero-plastic crate, sorted fresh at 6 AM. Free delivery above ₹499.</p></div>
                <div class="vt-ai-block"><h4>Landing Page &amp; Tracking Instructions</h4><p style="margin:0;">Send cold traffic to the 5kg Family Tokri bundle page; verify ViewContent + AddToCart + CAPI Purchase deduplication.</p></div>
                <div class="vt-ai-block"><h4>Step-by-Step Meta Setup, Scenarios &amp; Stop Conditions</h4><p style="margin:0;">Expected: 150–185 orders at ₹135–₹165 CPO. <strong>Stop condition:</strong> Pause any ad set spending ₹1,500+ with 0 orders or CPO &gt; ₹220.</p></div>
            </div>
        </section>
    </div>
</div>
