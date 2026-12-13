<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

/** @var array<string, mixed> $metaStatus */
$stats = MetaCapi::stats();
$envLabel = ucfirst((string) ($metaStatus['environment'] ?? 'unknown'));
$pixelReady = !empty($metaStatus['pixel_ready']);
$pixelConfigured = !empty($metaStatus['pixel_configured']);
$capiReady = !empty($metaStatus['capi_ready']);
$capiConfigured = !empty($metaStatus['capi_configured']);
$tokenConfigured = ($metaStatus['token_state'] ?? '') === MetaAdsSettings::TOKEN_STATE_CONFIGURED;
$trackingMode = (string) ($metaStatus['tracking_mode'] ?? 'disabled');
$datasetId = (string) ($metaStatus['effective_dataset_id'] ?? 'Not configured');
$trackingActive = $pixelReady || $capiReady;
$hasAccepted = !empty($stats['table']) && (int) ($stats['sent'] ?? 0) > 0;

$websiteEnabled = class_exists('WebsiteAnalyticsSettings') && WebsiteAnalyticsSettings::enabled('analytics_enabled');
$attributionEnabled = class_exists('WebsiteAnalyticsSettings') && WebsiteAnalyticsSettings::enabled('attribution_enabled');

$healthKpis = [
    ['name' => 'Tracking Mode', 'icon' => 'sliders', 'value' => ucfirst($trackingMode) . ' (' . $envLabel . ')', 'available' => true, 'status_label' => $trackingMode === 'disabled' ? 'Disabled' : ($trackingMode === 'production' ? 'Live' : 'Test'), 'status_type' => $trackingMode === 'disabled' ? 'neutral' : ($trackingMode === 'production' ? 'good' : 'info'), 'tooltip' => 'Current Meta tracking mode and server environment.'],
    ['name' => 'Meta Pixel', 'icon' => 'activity', 'value' => $pixelReady ? 'Ready' : ($pixelConfigured ? 'Disabled' : 'Not Set'), 'available' => true, 'status_label' => $pixelReady ? 'Consent-Gated' : 'Setup Required', 'status_type' => $pixelReady ? 'good' : 'warn', 'tooltip' => 'Browser Pixel loads only after visitor marketing consent is granted.'],
    ['name' => 'Conversions API', 'icon' => 'database', 'value' => $capiReady ? 'Ready' : ($capiConfigured ? 'Disabled' : 'Not Set'), 'available' => true, 'status_label' => $capiReady ? 'Active' : 'Setup Required', 'status_type' => $capiReady ? 'good' : 'warn', 'tooltip' => 'Server-side delivery to Dataset: ' . $datasetId],
    ['name' => 'Events Accepted by Meta', 'icon' => 'shopping-bag', 'value' => !empty($stats['table']) ? (string) ((int) ($stats['sent'] ?? 0)) : 'Unavailable', 'available' => !empty($stats['table']), 'status_label' => !$trackingActive ? 'Inactive' : ($hasAccepted ? 'Receiving' : 'No Events Yet'), 'status_type' => !$trackingActive ? 'neutral' : ($hasAccepted ? 'good' : 'info'), 'tooltip' => 'Server events accepted by Meta. Acceptance confirms delivery, not ad-attributed sales.'],
];

$setupSteps = [
    ['title' => 'Configure Meta Pixel', 'done' => $pixelReady, 'status' => $pixelReady ? 'Ready' : 'Setup Required', 'badge' => $pixelReady ? 'vt-badge--good' : 'vt-badge--warn', 'href' => MetaAdsSettings::sectionUrl('pixel')],
    ['title' => 'Configure Conversions API', 'done' => ($capiReady && $tokenConfigured), 'status' => ($capiReady && $tokenConfigured) ? 'Ready' : 'Setup Required', 'badge' => ($capiReady && $tokenConfigured) ? 'vt-badge--good' : 'vt-badge--warn', 'href' => MetaAdsSettings::sectionUrl('capi')],
    ['title' => 'Enable Website Measurement', 'done' => $websiteEnabled, 'status' => $websiteEnabled ? 'Enabled' : 'Disabled', 'badge' => $websiteEnabled ? 'vt-badge--good' : 'vt-badge--warn', 'href' => url_base() . '/admin/meta/index.php?page=website-settings'],
    ['title' => 'Enable Marketing Attribution', 'done' => $attributionEnabled, 'status' => $attributionEnabled ? 'Enabled' : 'Disabled', 'badge' => $attributionEnabled ? 'vt-badge--good' : 'vt-badge--neutral', 'href' => url_base() . '/admin/meta/index.php?page=website-settings'],
    ['title' => 'Verify Tracking Health', 'done' => $hasAccepted, 'status' => $hasAccepted ? 'Verified' : 'Pending', 'badge' => $hasAccepted ? 'vt-badge--good' : 'vt-badge--info', 'href' => MetaAdsSettings::sectionUrl('status')],
];
$doneCount = count(array_filter($setupSteps, static fn (array $s): bool => !empty($s['done'])));
$pct = (int) round(($doneCount / count($setupSteps)) * 100);
$nextActionUrl = !$websiteEnabled ? (url_base() . '/admin/meta/index.php?page=website-settings') : (!$pixelReady ? MetaAdsSettings::sectionUrl('pixel') : MetaAdsSettings::sectionUrl('status'));
$nextActionLabel = !$websiteEnabled ? 'Website Tracking Settings' : (!$pixelReady ? 'Configure Meta Pixel' : 'Inspect Tracking Health');

$renderKpiGroup = static function (array $cards, string $gridClass = 'vt-kpi-grid'): void {
    echo '<div class="' . Security::escape($gridClass) . '">';
    foreach ($cards as $c) {
        ?>
        <article class="vt-kpi-card vt-animate-in" data-p4-kpi="<?= Security::escape($c['id']) ?>">
            <div class="vt-kpi-top">
                <div class="vt-kpi-label-wrap">
                    <span class="vt-kpi-ico" aria-hidden="true"><?= vt_meta_mod_icon($c['icon']) ?></span>
                    <h3 class="vt-kpi-name"><?= Security::escape($c['name']) ?></h3>
                </div>
                <span class="vt-badge vt-badge--neutral" data-kpi-badge>Loading</span>
            </div>
            <div class="vt-kpi-val-row">
                <div class="vt-kpi-val-group">
                    <div class="vt-kpi-val" data-kpi-val>—</div>
                    <div class="vt-kpi-delta" data-kpi-prev></div>
                </div>
                <button type="button" class="vt-info-btn" title="<?= Security::escape($c['tip']) ?>" aria-label="About <?= Security::escape($c['name']) ?>" aria-expanded="false" data-kpi-info-toggle>i</button>
            </div>
            <p class="vt-kpi-note" hidden><?= Security::escape($c['tip']) ?></p>
        </article>
        <?php
    }
    echo '</div>';
};
?>
<!-- Period & Attribution Controls -->
<div class="vt-filter-bar" role="region" aria-label="Reporting period and attribution controls">
    <div class="vt-filter-group">
        <div class="vt-filter-field">
            <label class="vt-filter-label" for="vt-p4-period">Reporting Period</label>
            <select class="vt-select vt-select--inline" id="vt-p4-period" aria-label="Reporting period">
                <option value="last_7_days">Last 7 Days</option>
                <option value="last_14_days">Last 14 Days</option>
                <option value="last_30_days">Last 30 Days</option>
                <option value="today">Today (Partial)</option>
                <option value="yesterday">Yesterday</option>
                <option value="current_month">Current Month</option>
                <option value="previous_month">Previous Month</option>
                <option value="custom">Custom Range</option>
            </select>
        </div>
        <div class="vt-filter-field">
            <label class="vt-filter-label" for="vt-filter-from">Start Date</label>
            <input type="date" class="vt-input vt-input--inline" id="vt-filter-from" aria-label="From date">
        </div>
        <div class="vt-filter-field">
            <label class="vt-filter-label" for="vt-filter-to">End Date</label>
            <input type="date" class="vt-input vt-input--inline" id="vt-filter-to" aria-label="To date">
        </div>
        <div class="vt-filter-field">
            <label class="vt-filter-label" for="vt-p4-attr">Attribution Model</label>
            <select class="vt-select vt-select--inline" id="vt-p4-attr" aria-label="Attribution view">
                <option value="primary">Primary (Last Non-Direct)</option>
                <option value="first_touch">First Touch</option>
                <option value="last_touch">Last Touch</option>
                <option value="meta_reported">Meta-Reported Only</option>
            </select>
        </div>
        <div class="vt-filter-field vt-filter-field--action">
            <button type="button" class="vt-btn vt-btn--primary" id="vt-p4-apply">Apply</button>
        </div>
    </div>
    <div class="vt-filter-actions">
        <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=website-settings') ?>" class="vt-btn vt-btn--secondary">Website Tracking Settings</a>
    </div>
</div>

<div id="vt-kpi-scope-banner" class="vt-alert vt-alert--info" role="status" hidden></div>

<!-- Compact Onboarding (Collapsed when setup is underway/complete) -->
<details class="vt-setup-details vt-animate-in">
    <summary class="vt-setup-summary">
        <div class="vt-setup-summary-left">
            <strong class="vt-setup-title">Getting Started</strong>
            <span class="vt-badge vt-badge--info"><?= $doneCount ?> of <?= count($setupSteps) ?> active</span>
            <div class="vt-setup-bar" aria-hidden="true"><span style="width:<?= $pct ?>%;"></span></div>
        </div>
        <span class="vt-setup-next">Next: <?= Security::escape($nextActionLabel) ?> ▾</span>
    </summary>
    <div class="vt-setup-list">
        <?php foreach ($setupSteps as $step): ?>
            <a href="<?= Security::escape($step['href']) ?>" class="vt-setup-row">
                <span><?= Security::escape($step['title']) ?></span>
                <span class="vt-badge <?= $step['badge'] ?>"><?= Security::escape($step['status']) ?></span>
            </a>
        <?php endforeach; ?>
    </div>
</details>

<!-- 1. Marketing Performance -->
<section class="vt-section" aria-label="Marketing Performance">
    <div class="vt-section-head">
        <div>
            <h3 class="vt-section-title">Marketing Performance</h3>
            <p class="vt-section-sub">Cross-source spend, verified website-attributed orders, and return on ad spend.</p>
        </div>
    </div>
    <?php $renderKpiGroup([
        ['id' => 'spend', 'name' => 'Advertisement Spend', 'icon' => 'indian-rupee', 'tip' => 'Total Meta ad spend in the selected period and currency.'],
        ['id' => 'attributed_paid_orders', 'name' => 'Website-Attributed Orders', 'icon' => 'shopping-bag', 'tip' => 'Verified live INR storefront orders matched to eligible marketing touches.'],
        ['id' => 'attributed_net_revenue', 'name' => 'Refund-Adjusted Revenue', 'icon' => 'indian-rupee', 'tip' => 'Attributed gross captured revenue minus confirmed refunds.'],
        ['id' => 'website_cpa', 'name' => 'Website-Attributed CPA', 'icon' => 'sliders', 'tip' => 'Compatible Meta spend divided by verified attributed paid orders.'],
        ['id' => 'blended_cac', 'name' => 'Blended CAC', 'icon' => 'users', 'tip' => 'Compatible Meta spend divided by newly acquired attributed customers.'],
        ['id' => 'website_net_roas', 'name' => 'Website-Attributed ROAS (Net)', 'icon' => 'trending-up', 'tip' => 'Refund-adjusted attributed revenue divided by compatible Meta spend.'],
    ], 'vt-kpi-grid vt-kpi-grid--3'); ?>
</section>

<!-- 2. Advertisement Delivery -->
<section class="vt-section" aria-label="Advertisement Delivery">
    <div class="vt-section-head">
        <div>
            <h3 class="vt-section-title">Advertisement Delivery (Meta-Reported)</h3>
            <p class="vt-section-sub">Delivery and Meta-attributed conversion metrics. Multi-day aggregate reach is unavailable because daily reach cannot be summed.</p>
        </div>
    </div>
    <?php $renderKpiGroup([
        ['id' => 'impressions', 'name' => 'Impressions', 'icon' => 'megaphone', 'tip' => 'Total times your Meta ads were displayed.'],
        ['id' => 'reach', 'name' => 'Reach (Single-Day Only)', 'icon' => 'users', 'tip' => 'Unique people reached on a single closed day. Multi-day aggregate reach is unavailable.'],
        ['id' => 'frequency', 'name' => 'Frequency', 'icon' => 'repeat', 'tip' => 'Average impressions per person reached (single-day scope).'],
        ['id' => 'link_clicks', 'name' => 'Link Clicks', 'icon' => 'link', 'tip' => 'Clicks on ad links leading toward your store.'],
        ['id' => 'link_ctr', 'name' => 'Link CTR', 'icon' => 'trending-up', 'tip' => 'Link clicks divided by impressions × 100.'],
        ['id' => 'link_cpc', 'name' => 'Link CPC', 'icon' => 'indian-rupee', 'tip' => 'Spend divided by link clicks.'],
        ['id' => 'cpm', 'name' => 'CPM', 'icon' => 'indian-rupee', 'tip' => 'Spend per 1,000 impressions.'],
        ['id' => 'landing_page_views', 'name' => 'Landing Page Views', 'icon' => 'globe', 'tip' => 'Meta-reported landing page loads after link click.'],
        ['id' => 'meta_purchases', 'name' => 'Meta-Reported Purchases', 'icon' => 'shopping-bag', 'tip' => 'Purchases attributed inside Meta Ads Manager.'],
        ['id' => 'meta_cost_per_purchase', 'name' => 'Meta-Reported CPA', 'icon' => 'sliders', 'tip' => 'Spend divided by Meta-reported purchases.'],
        ['id' => 'meta_roas', 'name' => 'Meta-Reported ROAS', 'icon' => 'trending-up', 'tip' => 'Meta-reported purchase value divided by spend.'],
    ]); ?>
</section>

<!-- 3. Website Conversion -->
<section class="vt-section" aria-label="Website Conversion">
    <div class="vt-section-head">
        <div>
            <h3 class="vt-section-title">Website Conversion</h3>
            <p class="vt-section-sub">Consented storefront visit cohort and checkout funnel completion.</p>
        </div>
        <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=funnel') ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Funnel Details</a>
    </div>
    <?php $renderKpiGroup([
        ['id' => 'observed_visitors', 'name' => 'Observed Visitors', 'icon' => 'users', 'tip' => 'Unique consented browser visitors.'],
        ['id' => 'website_sessions', 'name' => 'Website Sessions', 'icon' => 'globe', 'tip' => 'Eligible storefront visits started in range.'],
        ['id' => 'strict_paid_sessions', 'name' => 'Strict Paid Sessions', 'icon' => 'shopping-bag', 'tip' => 'Sessions completing all 7 funnel stages in order.'],
        ['id' => 'session_conversion_rate', 'name' => 'Website Conversion Rate', 'icon' => 'trending-up', 'tip' => 'Strict paid sessions divided by website sessions × 100.'],
    ]); ?>
</section>

<!-- 4. Customer Acquisition & Revenue -->
<section class="vt-section" aria-label="Customer Acquisition and Revenue">
    <div class="vt-section-head">
        <div>
            <h3 class="vt-section-title">Customer Acquisition &amp; Revenue</h3>
            <p class="vt-section-sub">Verified storefront captures, customer mix, and confirmed refunds.</p>
        </div>
        <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=orders') ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Attributed Orders</a>
    </div>
    <?php $renderKpiGroup([
        ['id' => 'purchasing_customers', 'name' => 'Purchasing Customers', 'icon' => 'users', 'tip' => 'Distinct customers with a verified capture.'],
        ['id' => 'new_purchasing_customers', 'name' => 'New Customers', 'icon' => 'users', 'tip' => 'Customers making their first verified storefront purchase.'],
        ['id' => 'returning_purchasing_customers', 'name' => 'Returning Customers', 'icon' => 'repeat', 'tip' => 'Customers with a prior verified purchase.'],
        ['id' => 'gross_paid_value', 'name' => 'Gross Paid Revenue', 'icon' => 'indian-rupee', 'tip' => 'Total verified INR captured before refunds.'],
        ['id' => 'confirmed_refunds', 'name' => 'Confirmed Refunds', 'icon' => 'indian-rupee', 'tip' => 'Cumulative confirmed refunds on captured orders.'],
        ['id' => 'average_order_value', 'name' => 'Average Order Value', 'icon' => 'package', 'tip' => 'Gross paid value divided by paid orders.'],
    ], 'vt-kpi-grid vt-kpi-grid--3'); ?>
</section>

<!-- 5. Charts and Trends -->
<section class="vt-section" aria-label="Charts and Trends">
    <div class="vt-section-head">
        <div>
            <h3 class="vt-section-title">Performance Trends</h3>
            <p class="vt-section-sub">Daily synchronized ad spend, efficiency, conversion return, and customer acquisition mix.</p>
        </div>
    </div>
    <div class="vt-grid vt-grid--2">
        <section class="vt-card vt-chart-card vt-animate-in" id="vt-p4-spend-chart-card" data-state="loading">
            <div class="vt-card-head">
                <div>
                    <h3 class="vt-card-title">Advertisement Spend Trend</h3>
                    <p class="vt-card-sub">Daily Meta ad spend</p>
                </div>
            </div>
            <div class="vt-chart-stage">
                <canvas class="vt-chart-canvas" id="vt-p4-spend-chart" height="230"></canvas>
                <div class="vt-chart-tooltip" role="status"></div>
                <div class="vt-chart-state vt-chart-state--loading">Loading spend trend…</div>
                <div class="vt-chart-state vt-chart-state--empty">
                    <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('trending-up') ?></span>
                    <strong>No synchronized spend data in period</strong>
                    <span>Adjust the reporting period or verify Meta Ads sync to populate daily spend.</span>
                </div>
                <div class="vt-chart-state vt-chart-state--unavailable">
                    <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('trending-up') ?></span>
                    <strong>Spend trend unavailable</strong>
                    <span>Meta Ads account connection or daily sync data is required.</span>
                </div>
            </div>
            <div class="vt-chart-legend" data-chart-legend></div>
        </section>

        <section class="vt-card vt-chart-card vt-animate-in" id="vt-p4-eff-chart-card" data-state="loading">
            <div class="vt-card-head">
                <div>
                    <h3 class="vt-card-title">CTR &amp; CPC Trend</h3>
                    <p class="vt-card-sub">Daily click efficiency &amp; cost</p>
                </div>
                <select class="vt-select vt-select--inline" id="vt-p4-eff-metric" aria-label="Select efficiency metric">
                    <option value="link_ctr">Link CTR (%)</option>
                    <option value="link_cpc">Link CPC</option>
                    <option value="cpm">CPM</option>
                </select>
            </div>
            <div class="vt-chart-stage">
                <canvas class="vt-chart-canvas" id="vt-p4-eff-chart" height="230"></canvas>
                <div class="vt-chart-tooltip" role="status"></div>
                <div class="vt-chart-state vt-chart-state--loading">Loading efficiency trend…</div>
                <div class="vt-chart-state vt-chart-state--empty">
                    <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('activity') ?></span>
                    <strong>No synchronized delivery data</strong>
                    <span>No daily CTR, CPC, or CPM records found for the selected range.</span>
                </div>
                <div class="vt-chart-state vt-chart-state--unavailable">
                    <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('activity') ?></span>
                    <strong>Efficiency trend unavailable</strong>
                    <span>Delivery metrics are unavailable for this period.</span>
                </div>
            </div>
            <div class="vt-chart-legend" data-chart-legend></div>
        </section>

        <section class="vt-card vt-chart-card vt-animate-in" id="vt-p4-conv-chart-card" data-state="loading">
            <div class="vt-card-head">
                <div>
                    <h3 class="vt-card-title">Meta ROAS &amp; CPA Trend</h3>
                    <p class="vt-card-sub">Daily Meta-reported return</p>
                </div>
                <select class="vt-select vt-select--inline" id="vt-p4-conv-metric" aria-label="Select conversion metric">
                    <option value="meta_roas">Meta ROAS (x)</option>
                    <option value="meta_cost_per_purchase">Meta CPA</option>
                    <option value="meta_purchases">Meta Purchases</option>
                </select>
            </div>
            <div class="vt-chart-stage">
                <canvas class="vt-chart-canvas" id="vt-p4-conv-chart" height="230"></canvas>
                <div class="vt-chart-tooltip" role="status"></div>
                <div class="vt-chart-state vt-chart-state--loading">Loading conversion trend…</div>
                <div class="vt-chart-state vt-chart-state--empty">
                    <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('shopping-bag') ?></span>
                    <strong>No synchronized conversion data</strong>
                    <span>No Meta-reported purchase or ROAS records found in this range.</span>
                </div>
                <div class="vt-chart-state vt-chart-state--unavailable">
                    <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('shopping-bag') ?></span>
                    <strong>Conversion trend unavailable</strong>
                    <span>Meta conversion metrics are unavailable for this period.</span>
                </div>
            </div>
            <div class="vt-chart-legend" data-chart-legend></div>
        </section>

        <section class="vt-card vt-chart-card vt-animate-in" id="vt-p4-cust-chart-card" data-state="loading">
            <div class="vt-card-head">
                <div>
                    <h3 class="vt-card-title">New vs Returning Customers</h3>
                    <p class="vt-card-sub">Verified customer purchase split</p>
                </div>
            </div>
            <div class="vt-chart-stage">
                <canvas class="vt-chart-canvas" id="vt-p4-cust-chart" height="230"></canvas>
                <div class="vt-chart-tooltip" role="status"></div>
                <div class="vt-chart-state vt-chart-state--loading">Loading customer mix…</div>
                <div class="vt-chart-state vt-chart-state--empty">
                    <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('users') ?></span>
                    <strong>No purchasing customers in period</strong>
                    <span>No verified new or returning customer orders recorded in this range.</span>
                </div>
                <div class="vt-chart-state vt-chart-state--unavailable">
                    <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('users') ?></span>
                    <strong>Customer mix unavailable</strong>
                    <span>Customer acquisition breakdown could not be loaded.</span>
                </div>
            </div>
            <div class="vt-chart-legend" data-chart-legend></div>
        </section>
    </div>
</section>

<!-- 6. AI Command Center -->
<section class="vt-card vt-card--ai vt-animate-in" id="vt-ai-command-center" aria-label="AI Command Center">
    <div class="vt-card-head">
        <div class="vt-cc-title-block">
            <div class="vt-cc-title-row">
                <h3 class="vt-card-title">AI Command Center</h3>
                <span class="vt-badge vt-badge--info" id="vt-cc-ai-status">Checking AI…</span>
            </div>
            <p class="vt-card-sub">Live provider health, investigation activity, pending recommendations, token usage, and Partner Acquisition snapshot.</p>
        </div>
        <div class="vt-cc-primary-actions">
            <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=ai-action-center') ?>" class="vt-btn vt-btn--primary vt-btn--sm">Action Center</a>
            <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=ask-ai') ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Ask AI &amp; Investigate</a>
            <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=partner-acquisition') ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Partner Acquisition</a>
        </div>
    </div>
    <div id="vt-cc-grid" class="vt-kpi-grid vt-kpi-grid--5"></div>
    <div class="vt-cc-prompts">
        <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=ask-ai&question=' . rawurlencode('Why did our campaign performance or website ROAS change this week?')) ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Explain Campaign Performance</a>
        <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=ask-ai&question=' . rawurlencode('Where are customers abandoning checkout and which products attract buyers?')) ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Investigate Funnel &amp; Products</a>
        <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=ask-ai&question=' . rawurlencode('Which campaigns are generating positive contribution and what budget adjustments should we consider?')) ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Evaluate Profitability &amp; Budget</a>
    </div>
</section>

<!-- 7. Tracking & Data Health -->
<section class="vt-section" aria-label="Tracking & Data Health">
    <div class="vt-section-head">
        <div>
            <h3 class="vt-section-title">Tracking &amp; Data Health</h3>
            <p class="vt-section-sub">Live integration readiness for Meta Pixel, Conversions API, and server-side event delivery.</p>
        </div>
        <a href="<?= Security::escape(MetaAdsSettings::sectionUrl('status')) ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Inspect Diagnostics</a>
    </div>
    <div class="vt-kpi-grid">
        <?php foreach ($healthKpis as $kpi): vt_meta_mod_kpi_card($kpi); endforeach; ?>
    </div>
</section>
