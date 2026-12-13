<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <div class="vt-grid vt-grid--2">
        <?php
        vt_meta_render_chart_card(['id' => 'chart-plat', 'title' => 'Platform Performance', 'subtitle' => 'Instagram vs Facebook vs Audience Network', 'type' => 'bar', 'dataset' => 'platform_performance']);
        vt_meta_render_chart_card(['id' => 'chart-place', 'title' => 'Placement Performance', 'subtitle' => 'Orders & CPO by placement (Reels, Feed, Stories)', 'type' => 'bar', 'dataset' => 'placement_performance']);
        ?>
    </div>
</div>
