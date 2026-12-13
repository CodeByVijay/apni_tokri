<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <section class="vt-card">
        <h2 class="vt-card-title" style="margin-bottom:10px;">Diagnostics &amp; Sync Logs (Simulated)</h2>
        <div class="vt-table-wrap">
            <table class="vt-table">
                <thead><tr><th>Timestamp</th><th>Subsystem</th><th>Status</th><th>Detail</th></tr></thead>
                <tbody>
                    <tr><td>13 Dec, 01:15 PM</td><td>Prototype Fixture Loader</td><td><span class="vt-badge vt-badge--good">OK</span></td><td>Loaded 16 KPIs, 5 campaigns, 10 funnel diagnostics</td></tr>
                    <tr><td>13 Dec, 01:10 PM</td><td>CAPI Deduplication Check (Sample)</td><td><span class="vt-badge vt-badge--good">Verified</span></td><td>event_id match rate 98.4%</td></tr>
                    <tr><td>13 Dec, 12:45 PM</td><td>Product Cost Audit (Sample)</td><td><span class="vt-badge vt-badge--warn">Warning</span></td><td>4 seasonal SKUs missing cost price</td></tr>
                </tbody>
            </table>
        </div>
    </section>
</div>
