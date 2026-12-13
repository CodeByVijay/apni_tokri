<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div class="vt-filter-bar" role="region" aria-label="Date range filter">
    <div class="vt-filter-group">
        <select class="vt-select vt-select--inline" id="vt-filter-preset" aria-label="Date range preset">
            <option value="7">Last 7 Days</option>
            <option value="14">Last 14 Days</option>
            <option value="30">Last 30 Days</option>
        </select>
        <input type="date" class="vt-input vt-input--inline" id="vt-filter-from" aria-label="From date">
        <input type="date" class="vt-input vt-input--inline" id="vt-filter-to" aria-label="To date">
        <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-filter-apply">Apply</button>
    </div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:12px;color:var(--vt-muted);">
        <span id="vt-data-freshness">Loading freshness…</span>
        <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=website-settings') ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Website Tracking Settings</a>
    </div>
</div>
<div id="vt-analytics-availability" class="vt-alert vt-alert--info" role="status" hidden></div>
