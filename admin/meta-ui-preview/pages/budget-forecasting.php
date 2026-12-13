<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php
    vt_meta_render_chart_card([
        'id' => 'chart-budget-page',
        'title' => 'Budget Utilization & Pacing',
        'subtitle' => 'Allocated budget vs actual spend across active campaigns',
        'type' => 'bar',
        'dataset' => 'budget_utilization',
    ]);
    ?>
</div>
