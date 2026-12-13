<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php vt_meta_render_state_banner('warn', 'Demographic & Attribution Notice', 'Age and gender breakdowns come from Meta aggregated insights and may exclude privacy-restricted iOS users. Never treat partial demographic segments as exact store customer records.'); ?>

    <div class="vt-grid vt-grid--2">
        <?php
        vt_meta_render_chart_card(['id' => 'chart-age', 'title' => 'Age Group Distribution', 'subtitle' => 'Orders & Cost Per Order by age bracket', 'type' => 'bar', 'dataset' => 'age_distribution']);
        vt_meta_render_chart_card(['id' => 'chart-gender', 'title' => 'Gender Distribution', 'subtitle' => 'Share of ad-attributed orders', 'type' => 'doughnut', 'dataset' => 'gender_distribution']);
        vt_meta_render_chart_card(['id' => 'chart-device', 'title' => 'Device Distribution', 'subtitle' => 'Android Mobile vs iOS vs Desktop', 'type' => 'doughnut', 'dataset' => 'device_distribution']);
        vt_meta_render_chart_card(['id' => 'chart-daytime', 'title' => 'Day & Time Performance', 'subtitle' => 'Orders by time-of-day window', 'type' => 'bar', 'dataset' => 'day_time_performance']);
        ?>
    </div>

    <section class="vt-card vt-card--ai">
        <h3 class="vt-card-title">AI Customer Psychology Summary (Simulated)</h3>
        <p style="font-size:13px;margin:6px 0 0;">Primary buyers (25–44, 72% Android Mobile) respond strongly to <strong>morning freshness proof</strong> (6 AM harvest, zero-plastic sorting) and <strong>predictable weekly savings</strong>. Evening peak orders (6–9 PM) are mostly next-morning kitchen restocks.</p>
    </section>
</div>
