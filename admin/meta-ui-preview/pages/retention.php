<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php
    vt_meta_render_chart_card([
        'id' => 'chart-acq-ret',
        'title' => 'New Customer Acquisition vs Repeat Customers',
        'subtitle' => 'Weekly trend of first-time buyers vs returning buyers',
        'type' => 'line',
        'dataset' => 'acquisition_retention',
    ]);
    ?>
</div>
