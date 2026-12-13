<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php
    vt_meta_render_chart_card([
        'id' => 'chart-experiments',
        'title' => 'Experiment Comparison (Control vs Variant CPO)',
        'subtitle' => 'Lower Cost Per Order indicates winning variant',
        'type' => 'bar',
        'dataset' => 'experiments',
    ]);
    ?>
</div>
