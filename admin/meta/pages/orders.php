<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

require APNI_TOKRI_ROOT . '/admin/meta/components/date_filter.php';
?>
<div class="vt-kpi-grid">
    <article class="vt-kpi-card" data-live-kpi="ord_paid"><div class="vt-kpi-top"><h3 class="vt-kpi-name">Paid Orders</h3><span class="vt-badge vt-badge--good" data-kpi-badge>Paid</span></div><div class="vt-kpi-val" data-kpi-val>—</div></article>
    <article class="vt-kpi-card" data-live-kpi="ord_attr"><div class="vt-kpi-top"><h3 class="vt-kpi-name">Attributed Orders</h3><span class="vt-badge vt-badge--info" data-kpi-badge>Attributed</span></div><div class="vt-kpi-val" data-kpi-val>—</div></article>
    <article class="vt-kpi-card" data-live-kpi="ord_gross"><div class="vt-kpi-top"><h3 class="vt-kpi-name">Gross Paid (INR)</h3><span class="vt-badge vt-badge--good" data-kpi-badge>Gross</span></div><div class="vt-kpi-val" data-kpi-val>—</div></article>
    <article class="vt-kpi-card" data-live-kpi="ord_refund"><div class="vt-kpi-top"><h3 class="vt-kpi-name">Confirmed Refunds</h3><span class="vt-badge vt-badge--warn" data-kpi-badge>Refunds</span></div><div class="vt-kpi-val" data-kpi-val>—</div></article>
</div>

<section class="vt-card vt-animate-in">
    <form id="vt-orders-filters" class="vt-filter-group" style="margin-bottom:14px;">
        <input type="text" class="vt-input vt-input--inline" name="source" placeholder="Source (e.g. ig)" aria-label="Source">
        <input type="text" class="vt-input vt-input--inline" name="medium" placeholder="Medium" aria-label="Medium">
        <input type="text" class="vt-input vt-input--inline" name="campaign" placeholder="Campaign" aria-label="Campaign">
        <select class="vt-select vt-select--inline" name="customer_type" aria-label="Customer type">
            <option value="">All Customers</option>
            <option value="new">New</option>
            <option value="returning">Returning</option>
        </select>
        <select class="vt-select vt-select--inline" name="device_category" aria-label="Device">
            <option value="">All Devices</option>
            <option value="mobile">Mobile</option>
            <option value="desktop">Desktop</option>
            <option value="tablet">Tablet</option>
            <option value="webview">WebView</option>
        </select>
        <button type="submit" class="vt-btn vt-btn--primary vt-btn--sm">Filter Orders</button>
    </form>

    <div class="vt-table-wrap">
        <table class="vt-table">
            <thead>
                <tr>
                    <th>Order ID</th>
                    <th>Paid At (UTC)</th>
                    <th>Status</th>
                    <th>Customer</th>
                    <th>Gross Paid</th>
                    <th>Refunds</th>
                    <th>Last Touch (Source / Medium)</th>
                    <th>Campaign</th>
                    <th>Ad Set / Ad</th>
                    <th>First Touch</th>
                    <th>Device</th>
                    <th>Attribution</th>
                </tr>
            </thead>
            <tbody id="vt-orders-body"><tr><td colspan="12">Loading attributed orders…</td></tr></tbody>
        </table>
    </div>

    <div class="vt-pagination">
        <span id="vt-orders-page-label">Page 1</span>
        <div style="display:flex;gap:8px;">
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-orders-prev">Previous</button>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-orders-next">Next</button>
        </div>
    </div>
</section>
