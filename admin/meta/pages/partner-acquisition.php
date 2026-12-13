<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<div class="vt-filter-bar" role="region" aria-label="Partner acquisition filters">
    <div class="vt-filter-group">
        <select class="vt-select vt-select--inline" id="vt-pa-period" aria-label="Registration period">
            <option value="last_7_days">Last 7 Days</option>
            <option value="last_14_days">Last 14 Days</option>
            <option value="last_30_days" selected>Last 30 Days</option>
            <option value="current_month">Current Month</option>
            <option value="previous_month">Previous Month</option>
        </select>
        <select class="vt-select vt-select--inline" id="vt-pa-obs" aria-label="Observation window">
            <option value="7">7-Day Observation</option>
            <option value="14">14-Day Observation</option>
            <option value="30" selected>30-Day Observation</option>
            <option value="60">60-Day Observation</option>
            <option value="90">90-Day Observation</option>
        </select>
        <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" id="vt-pa-apply">Apply</button>
    </div>
    <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=ask-ai&question=' . rawurlencode('Evaluate our Partner Acquisition funnel and partner-generated contribution.')) ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Ask AI About Partners</a>
</div>

<div id="vt-pa-banner" class="vt-alert vt-alert--info" role="status">
    <span><strong>Partner Acquisition Objective (<code>partner.veggietokri.com</code>):</strong> Separate recruitment cohort and partner-generated storefront order economics. Storefront Customer Acquisition metrics are never mixed into Partner Recruitment counts.</span>
</div>

<!-- 7-Stage Partner Recruitment Funnel -->
<section class="vt-card vt-animate-in" aria-label="Partner Recruitment Funnel">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Partner Recruitment &amp; Activation Funnel</h3>
            <p class="vt-card-sub">Cohort by registration date. Portal visits and registration-start tracking remain Pending until Hub visit attribution is wired.</p>
        </div>
    </div>
    <div id="vt-pa-funnel-grid" class="vt-kpi-grid"></div>
</section>

<!-- Recruitment Cost & Attribution (Explicitly Pending/Unavailable) -->
<section class="vt-card vt-animate-in" aria-label="Partner Recruitment Attribution">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Recruitment Cost &amp; Attribution Status</h3>
            <p class="vt-card-sub">Objective-specific recruitment ad spend and cost per approved/active partner.</p>
        </div>
    </div>
    <div id="vt-pa-attr-grid" class="vt-kpi-grid"></div>
</section>

<!-- Partner-Generated Order Economics (Capture-Date Scoped) -->
<section class="vt-card vt-animate-in" aria-label="Partner-Generated Orders">
    <div class="vt-card-head">
        <div>
            <h3 class="vt-card-title">Partner-Generated Storefront Orders &amp; Contribution</h3>
            <p class="vt-card-sub">Verified INR storefront captures attributed via Partner referral/coupon codes in the selected period.</p>
        </div>
    </div>
    <div id="vt-pa-orders-grid" class="vt-kpi-grid"></div>
</section>
