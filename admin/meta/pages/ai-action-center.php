<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div class="vt-filter-bar" role="region" aria-label="Recommendation filters">
    <div class="vt-filter-group">
        <select class="vt-select vt-select--inline" id="vt-rec-period" aria-label="Reporting period">
            <option value="last_7_days">Last 7 Days</option>
            <option value="last_14_days">Last 14 Days</option>
            <option value="last_30_days" selected>Last 30 Days</option>
            <option value="current_month">Current Month</option>
            <option value="previous_month">Previous Month</option>
        </select>
        <select class="vt-select vt-select--inline" id="vt-rec-status" aria-label="Recommendation status">
            <option value="">All Statuses</option>
            <option value="pending_review">Pending Review</option>
            <option value="accepted">Accepted</option>
            <option value="completed">Completed</option>
            <option value="rejected">Rejected</option>
        </select>
        <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-rec-apply">Apply</button>
    </div>
    <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=ask-ai') ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Run New Investigation</a>
</div>

<div id="vt-rec-banner" class="vt-alert vt-alert--info" role="status">
    <span><strong>Advisory Action Center:</strong> Review evidence-linked recommendations from completed AI investigations. Approving or completing an item records your business decision and audit trail—it never modifies live Meta campaigns or budgets automatically.</span>
</div>

<div id="vt-rec-list" style="display:grid;gap:12px;">
    <section class="vt-card"><p>Loading recommendations…</p></section>
</div>

<div style="display:flex;justify-content:space-between;align-items:center;margin-top:12px;">
    <span style="font-size:12.5px;color:var(--vt-muted);" id="vt-rec-page-info">Page 1</span>
    <div style="display:flex;gap:6px;">
        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-rec-prev" disabled>Previous</button>
        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-rec-next" disabled>Next</button>
    </div>
</div>
