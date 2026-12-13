<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

$renderCohCard = static function (string $id, string $name, string $icon, string $tip): void {
    ?>
    <article class="vt-kpi-card vt-animate-in" data-coh-kpi="<?= Security::escape($id) ?>">
        <div class="vt-kpi-top">
            <div class="vt-kpi-label-wrap">
                <span class="vt-kpi-ico" aria-hidden="true"><?= vt_meta_mod_icon($icon) ?></span>
                <h3 class="vt-kpi-name"><?= Security::escape($name) ?></h3>
            </div>
            <span class="vt-badge vt-badge--neutral" data-kpi-badge>Loading</span>
        </div>
        <div class="vt-kpi-val-row">
            <div>
                <div class="vt-kpi-val" data-kpi-val>—</div>
                <div style="font-size:11.5px;color:var(--vt-muted);" data-kpi-prev></div>
            </div>
            <button type="button" class="vt-info-btn" title="<?= Security::escape($tip) ?>" aria-label="About <?= Security::escape($name) ?>" aria-expanded="false" data-kpi-info-toggle>i</button>
        </div>
        <p class="vt-kpi-note" hidden><?= Security::escape($tip) ?></p>
    </article>
    <?php
};
?>
<div class="vt-filter-bar" role="region" aria-label="Customer cohort filters">
    <div class="vt-filter-group">
        <label style="font-size:12.5px;color:var(--vt-muted);">Entry From</label>
        <input type="date" class="vt-input vt-input--inline" id="vt-coh-from" aria-label="Cohort entry from date">
        <label style="font-size:12.5px;color:var(--vt-muted);">Entry To</label>
        <input type="date" class="vt-input vt-input--inline" id="vt-coh-to" aria-label="Cohort entry to date">
        <select class="vt-select vt-select--inline" id="vt-coh-obs" aria-label="Observation window">
            <option value="7">7-Day Observation</option>
            <option value="14">14-Day Observation</option>
            <option value="30" selected>30-Day Observation</option>
            <option value="60">60-Day Observation</option>
            <option value="90">90-Day Observation</option>
            <option value="180">180-Day Observation</option>
        </select>
        <select class="vt-select vt-select--inline" id="vt-coh-scope" aria-label="Cohort scope">
            <option value="business">All Storefront Cohorts</option>
            <option value="meta">Meta-Attributed Cohorts</option>
        </select>
        <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-coh-apply">Apply</button>
    </div>
    <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" disabled>Analyze Customer Retention (Coming Soon)</button>
</div>

<div id="vt-coh-banner" class="vt-alert vt-alert--info" role="status" hidden></div>

<div class="vt-alert vt-alert--info" role="status">
    <span><strong>Observed History Only:</strong> Cohort revenue and contribution measure actual verified purchases within the observation window—not predicted future lifetime value. Verified CAC requires reconciled acquisition-only spend evidence; blended CAC includes all compatible spend.</span>
</div>

<!-- Cohort Sample Summary -->
<section class="vt-card vt-animate-in" aria-label="Cohort sample summary">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Cohort Sample &amp; Maturity</h3>
            <p class="vt-card-sub">Customers whose first verified storefront purchase occurred in the entry window.</p>
        </div>
    </div>
    <div id="vt-coh-sample-grid" class="vt-kpi-grid"></div>
</section>

<!-- Retention & Observed Value -->
<section aria-label="Retention and Observed Customer Value">
    <div style="margin-bottom:8px;">
        <h3 class="vt-card-title">Retention &amp; Observed Customer Contribution</h3>
        <p class="vt-card-sub">Repeat behaviour, first-order vs repeat-order contribution, and acquisition payback.</p>
    </div>
    <div class="vt-kpi-grid">
        <?php
        $renderCohCard('repeat_purchase_rate', 'Repeat Purchase Rate', 'repeat', 'Share of acquired cohort customers with at least 2 observed orders.');
        $renderCohCard('purchase_frequency', 'Purchase Frequency', 'shopping-bag', 'Average observed verified orders per cohort customer.');
        $renderCohCard('average_customer_revenue', 'Avg Customer Revenue', 'indian-rupee', 'Observed refund-adjusted revenue divided by cohort customers.');
        $renderCohCard('first_order_contribution', 'First-Order Contribution', 'indian-rupee', 'Before-ad contribution from each customer’s initial verified order.');
        $renderCohCard('repeat_order_contribution', 'Repeat-Order Contribution', 'indian-rupee', 'Before-ad contribution from subsequent verified orders in the window.');
        $renderCohCard('observed_lifetime_revenue', 'Observed Cohort Revenue', 'indian-rupee', 'Cumulative refund-adjusted revenue observed in the selected window.');
        $renderCohCard('observed_lifetime_contribution', 'Observed Cohort Contribution', 'trending-up', 'Cumulative before-ad contribution observed in the selected window.');
        $renderCohCard('blended_cac', 'Blended CAC', 'users', 'Compatible Meta spend divided by newly acquired customers in the entry period.');
        $renderCohCard('verified_cac', 'Verified Acquisition CAC', 'users', 'Reconciled acquisition-only Meta spend divided by new customers (requires verified scope).');
        $renderCohCard('blended_payback_day', 'Blended Payback Day', 'activity', 'Elapsed days from first order until cumulative contribution recovers blended spend.');
        $renderCohCard('verified_payback_day', 'Verified Payback Day', 'activity', 'Elapsed days until cumulative contribution recovers verified acquisition-only spend.');
        ?>
    </div>
</section>

<!-- Cohort Chart -->
<section class="vt-card vt-chart-card vt-animate-in" id="vt-coh-chart-card" data-state="loading">
    <div class="vt-card-head">
        <h3 class="vt-card-title">First-Order vs Repeat-Order Contribution</h3>
    </div>
    <div class="vt-chart-stage">
        <canvas class="vt-chart-canvas" id="vt-coh-chart" height="220"></canvas>
        <div class="vt-chart-tooltip" role="status"></div>
        <div class="vt-chart-state vt-chart-state--loading">Loading cohort comparison…</div>
        <div class="vt-chart-state vt-chart-state--empty"><strong>No cohort orders in selected entry period</strong></div>
        <div class="vt-chart-state vt-chart-state--unavailable"><strong>Cohort chart unavailable</strong><span>Complete historical costs and expense evidence are required.</span></div>
    </div>
    <div class="vt-chart-legend" data-chart-legend></div>
</section>
