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
$lastSentAt = !empty($stats['last_sent_at']) ? (string) $stats['last_sent_at'] : 'None recorded';

$websiteDatasetId = '1681995776719108';
$partnerDatasetId = '1881998369507184';
$websiteDatasetMatch = ($datasetId === $websiteDatasetId);
$partnerDatasetMatch = ($datasetId === $partnerDatasetId);

$websiteEnabled = class_exists('WebsiteAnalyticsSettings') && WebsiteAnalyticsSettings::enabled('analytics_enabled');
$attributionEnabled = class_exists('WebsiteAnalyticsSettings') && WebsiteAnalyticsSettings::enabled('attribution_enabled');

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
        $attrName = $c['attr'] ?? 'data-p4-kpi';
        $badgeText = $c['default_badge'] ?? 'Loading';
        $badgeClass = $c['default_badge_class'] ?? 'vt-badge--neutral';
        $valText = $c['default_val'] ?? '—';
        $subText = $c['default_sub'] ?? '';
        $isUnavailable = !empty($c['unavailable']);
        ?>
        <article class="vt-kpi-card<?= $isUnavailable ? ' vt-kpi-card--unavailable' : '' ?> vt-animate-in" <?= Security::escape($attrName) ?>="<?= Security::escape($c['id']) ?>">
            <div class="vt-kpi-top">
                <div class="vt-kpi-label-wrap">
                    <span class="vt-kpi-ico" aria-hidden="true"><?= vt_meta_mod_icon($c['icon']) ?></span>
                    <h3 class="vt-kpi-name"><?= Security::escape($c['name']) ?></h3>
                </div>
                <span class="vt-badge <?= Security::escape($badgeClass) ?>" data-kpi-badge><?= Security::escape($badgeText) ?></span>
            </div>
            <div class="vt-kpi-val-row">
                <div class="vt-kpi-val-group">
                    <div class="vt-kpi-val<?= $isUnavailable ? ' vt-kpi-val--muted' : '' ?>" data-kpi-val><?= Security::escape($valText) ?></div>
                    <div class="vt-kpi-delta" data-kpi-prev><?= Security::escape($subText) ?></div>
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

<!-- Channel View Switcher -->
<div class="vt-channel-tabs" role="tablist" aria-label="Marketing Channel Views">
    <button type="button" class="vt-channel-tab is-active" role="tab" id="vt-tab-combined" data-vt-tab="combined" aria-selected="true" aria-controls="vt-panel-combined">
        <span class="vt-channel-dot vt-channel-dot--combined" aria-hidden="true"></span>
        <span>Combined Overview</span>
    </button>
    <button type="button" class="vt-channel-tab" role="tab" id="vt-tab-website" data-vt-tab="website" aria-selected="false" aria-controls="vt-panel-website">
        <span class="vt-channel-dot vt-channel-dot--website" aria-hidden="true"></span>
        <span>Website – Customer Acquisition</span>
    </button>
    <button type="button" class="vt-channel-tab" role="tab" id="vt-tab-partner" data-vt-tab="partner" aria-selected="false" aria-controls="vt-panel-partner">
        <span class="vt-channel-dot vt-channel-dot--partner" aria-hidden="true"></span>
        <span>Partner Hub – Recruitment</span>
    </button>
</div>

<!-- Compact Onboarding -->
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

<!-- ======================================================================= -->
<!-- TAB 1: COMBINED OVERVIEW                                                -->
<!-- ======================================================================= -->
<div id="vt-panel-combined" class="vt-tab-panel" role="tabpanel" aria-labelledby="vt-tab-combined">
    <section class="vt-section" aria-label="Consolidated Marketing Performance">
        <div class="vt-section-head">
            <div>
                <h3 class="vt-section-title">Consolidated Channel Performance</h3>
                <p class="vt-section-sub">Combined summary across Website Customer Acquisition (veggietokri.com) and Partner Hub Recruitment (partner.veggietokri.com).</p>
            </div>
        </div>
        <?php $renderKpiGroup([
            ['id' => 'total_spend', 'attr' => 'data-comb-kpi', 'name' => 'Total Advertising Spend', 'icon' => 'indian-rupee', 'tip' => 'Consolidated Meta ad spend. Partner recruitment ad spend is not yet separated in backend.'],
            ['id' => 'total_customers', 'attr' => 'data-comb-kpi', 'name' => 'Total Customers Acquired', 'icon' => 'users', 'tip' => 'New verified purchasing customers on veggietokri.com in the selected period.'],
            ['id' => 'total_partner_regs', 'attr' => 'data-comb-kpi', 'name' => 'Total Partner Registrations', 'icon' => 'users', 'tip' => 'Completed partner registrations on partner.veggietokri.com.'],
            ['id' => 'active_partners', 'attr' => 'data-comb-kpi', 'name' => 'Active Partners', 'icon' => 'activity', 'tip' => 'Currently active partners in the Partner Hub network.'],
            ['id' => 'total_orders', 'attr' => 'data-comb-kpi', 'name' => 'Total Orders', 'icon' => 'shopping-bag', 'tip' => 'Website-attributed paid orders plus partner-attributed storefront orders (shown separately in comparison below).'],
            ['id' => 'total_revenue', 'attr' => 'data-comb-kpi', 'name' => 'Total Revenue (Net)', 'icon' => 'indian-rupee', 'tip' => 'Refund-adjusted revenue across Website-attributed and Partner-attributed orders.'],
            ['id' => 'overall_roas', 'attr' => 'data-comb-kpi', 'name' => 'Overall ROAS', 'icon' => 'trending-up', 'tip' => 'Displayed only when reliable spend data exists for the selected period.'],
        ]); ?>
    </section>

    <!-- Website vs Partner Performance Comparison -->
    <section class="vt-section" aria-label="Website vs Partner Channel Comparison">
        <div class="vt-section-head">
            <div>
                <h3 class="vt-section-title">Website vs Partner Hub Comparison</h3>
                <p class="vt-section-sub">Direct contribution of each independent portal in the selected reporting period.</p>
            </div>
        </div>
        <div class="vt-grid vt-grid--2">
            <article class="vt-card vt-compare-card vt-animate-in">
                <div class="vt-card-head">
                    <div>
                        <span class="vt-badge vt-badge--good">Website · veggietokri.com</span>
                        <h4 class="vt-card-title" style="margin-top:6px;">Customer Acquisition</h4>
                        <p class="vt-card-sub">Dataset: Veggie Tokri – Website (<code>1681995776719108</code>)</p>
                    </div>
                    <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-vt-switch-tab="website">Open Website View</button>
                </div>
                <div class="vt-compare-rows">
                    <div class="vt-compare-stat">
                        <span class="vt-compare-stat-label">Advertising Spend</span>
                        <span class="vt-compare-stat-val" data-cmp-web="spend">—</span>
                    </div>
                    <div class="vt-compare-stat">
                        <span class="vt-compare-stat-label">Attributed Orders</span>
                        <span class="vt-compare-stat-val" data-cmp-web="orders">—</span>
                    </div>
                    <div class="vt-compare-stat">
                        <span class="vt-compare-stat-label">Customers Acquired</span>
                        <span class="vt-compare-stat-val" data-cmp-web="customers">—</span>
                    </div>
                    <div class="vt-compare-stat">
                        <span class="vt-compare-stat-label">Net Revenue (ROAS)</span>
                        <span class="vt-compare-stat-val" data-cmp-web="revenue">—</span>
                    </div>
                </div>
            </article>

            <article class="vt-card vt-compare-card vt-compare-card--partner vt-animate-in">
                <div class="vt-card-head">
                    <div>
                        <span class="vt-badge vt-badge--warn">Partner Hub · partner.veggietokri.com</span>
                        <h4 class="vt-card-title" style="margin-top:6px;">Partner Recruitment</h4>
                        <p class="vt-card-sub">Dataset: Veggie Tokri – Partner Hub (<code>1881998369507184</code>)</p>
                    </div>
                    <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-vt-switch-tab="partner">Open Partner View</button>
                </div>
                <div class="vt-compare-rows">
                    <div class="vt-compare-stat">
                        <span class="vt-compare-stat-label">Partner Registrations</span>
                        <span class="vt-compare-stat-val" data-cmp-partner="registrations">—</span>
                    </div>
                    <div class="vt-compare-stat">
                        <span class="vt-compare-stat-label">Active Partners</span>
                        <span class="vt-compare-stat-val" data-cmp-partner="active">—</span>
                    </div>
                    <div class="vt-compare-stat">
                        <span class="vt-compare-stat-label">Partner-Generated Orders</span>
                        <span class="vt-compare-stat-val" data-cmp-partner="orders">—</span>
                    </div>
                    <div class="vt-compare-stat">
                        <span class="vt-compare-stat-label">Partner-Generated Revenue</span>
                        <span class="vt-compare-stat-val" data-cmp-partner="revenue">—</span>
                    </div>
                </div>
            </article>
        </div>

        <div class="vt-card vt-animate-in">
            <div class="vt-card-head">
                <div>
                    <h4 class="vt-card-title">Channel Revenue Contribution Share</h4>
                    <p class="vt-card-sub" id="vt-split-summary">Comparing Website-attributed net revenue vs Partner-generated net revenue.</p>
                </div>
            </div>
            <div class="vt-split-bar" aria-hidden="true">
                <div class="vt-split-seg--website" id="vt-split-web-bar" style="width:0%;"></div>
                <div class="vt-split-seg--partner" id="vt-split-partner-bar" style="width:0%;"></div>
            </div>
            <div class="vt-split-legend">
                <span class="vt-legend-item"><span class="vt-legend-swatch" style="background:var(--vt-green);"></span> <span id="vt-split-web-label">Website: —</span></span>
                <span class="vt-legend-item"><span class="vt-legend-swatch" style="background:var(--vt-orange);"></span> <span id="vt-split-partner-label">Partner Hub: —</span></span>
            </div>
        </div>
    </section>
</div>

<!-- ======================================================================= -->
<!-- TAB 2: WEBSITE – CUSTOMER ACQUISITION                                 -->
<!-- ======================================================================= -->
<div id="vt-panel-website" class="vt-tab-panel" role="tabpanel" aria-labelledby="vt-tab-website" hidden>
    <div class="vt-channel-banner">
        <div>
            <strong style="color:var(--vt-green-deep);">Website – Customer Acquisition</strong>
            <div class="vt-channel-meta">
                <span>Portal: <a href="https://veggietokri.com/" target="_blank" rel="noopener">veggietokri.com</a></span>
                <span>·</span>
                <span>Dataset: <strong>Veggie Tokri – Website</strong> (<code>1681995776719108</code>)</span>
                <span>·</span>
                <span>Events: PageView, ViewContent, AddToCart, InitiateCheckout, Purchase</span>
            </div>
        </div>
        <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=funnel') ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Full Funnel Report</a>
    </div>

    <!-- Website: Customer Acquisition -->
    <section class="vt-section" aria-label="Website Customer Acquisition">
        <div class="vt-section-head">
            <div>
                <h3 class="vt-section-title">Customer Acquisition</h3>
                <p class="vt-section-sub">Consented storefront visitor and checkout funnel progression on veggietokri.com.</p>
            </div>
        </div>
        <?php $renderKpiGroup([
            ['id' => 'observed_visitors', 'name' => 'Website Visitors', 'icon' => 'users', 'tip' => 'Unique consented browser visitors on veggietokri.com.'],
            ['id' => 'product_view', 'attr' => 'data-web-funnel-kpi', 'name' => 'Product Views', 'icon' => 'package', 'tip' => 'Storefront sessions with a ViewContent / product_view event.'],
            ['id' => 'add_to_cart', 'attr' => 'data-web-funnel-kpi', 'name' => 'Add to Cart', 'icon' => 'shopping-bag', 'tip' => 'Storefront sessions reaching AddToCart in sequence.'],
            ['id' => 'checkout_started', 'attr' => 'data-web-funnel-kpi', 'name' => 'Initiate Checkout', 'icon' => 'sliders', 'tip' => 'Storefront sessions reaching InitiateCheckout in sequence.'],
            ['id' => 'strict_paid_sessions', 'name' => 'Completed Purchases', 'icon' => 'shopping-bag', 'tip' => 'Sessions completing all funnel stages through verified Purchase capture.'],
            ['id' => 'session_conversion_rate', 'name' => 'Conversion Rate', 'icon' => 'trending-up', 'tip' => 'Completed paid sessions divided by eligible website sessions × 100.'],
        ], 'vt-kpi-grid vt-kpi-grid--3'); ?>
    </section>

    <!-- Website: Revenue & Performance -->
    <section class="vt-section" aria-label="Website Revenue and Performance">
        <div class="vt-section-head">
            <div>
                <h3 class="vt-section-title">Revenue &amp; Performance</h3>
                <p class="vt-section-sub">Meta ad spend, verified storefront orders, refunds, and return on ad spend.</p>
            </div>
            <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=orders') ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Attributed Orders</a>
        </div>
        <?php $renderKpiGroup([
            ['id' => 'spend', 'name' => 'Advertising Spend', 'icon' => 'indian-rupee', 'tip' => 'Total Meta ad spend in the selected period and currency.'],
            ['id' => 'attributed_paid_orders', 'name' => 'Attributed Orders', 'icon' => 'shopping-bag', 'tip' => 'Verified live INR storefront orders matched to eligible marketing touches.'],
            ['id' => 'gross_paid_value', 'name' => 'Gross Revenue', 'icon' => 'indian-rupee', 'tip' => 'Total verified INR captured before refunds.'],
            ['id' => 'confirmed_refunds', 'name' => 'Confirmed Refunds', 'icon' => 'indian-rupee', 'tip' => 'Cumulative confirmed refunds on captured orders.'],
            ['id' => 'attributed_net_revenue', 'name' => 'Net Revenue', 'icon' => 'indian-rupee', 'tip' => 'Attributed gross captured revenue minus confirmed refunds.'],
            ['id' => 'average_order_value', 'name' => 'Average Order Value', 'icon' => 'package', 'tip' => 'Gross paid value divided by paid orders.'],
            ['id' => 'website_cpa', 'name' => 'CPA', 'icon' => 'sliders', 'tip' => 'Compatible Meta spend divided by verified attributed paid orders.'],
            ['id' => 'website_net_roas', 'name' => 'ROAS', 'icon' => 'trending-up', 'tip' => 'Refund-adjusted attributed revenue divided by compatible Meta spend.'],
        ]); ?>
    </section>

    <!-- Website: Charts -->
    <section class="vt-section" aria-label="Website Charts">
        <div class="vt-section-head">
            <div>
                <h3 class="vt-section-title">Website Trends &amp; Funnel</h3>
                <p class="vt-section-sub">Storefront conversion funnel, ad spend, revenue trend, and customer acquisition mix.</p>
            </div>
        </div>
        <div class="vt-grid vt-grid--2">
            <section class="vt-card vt-chart-card vt-animate-in" id="vt-w-funnel-card" data-state="loading">
                <div class="vt-card-head">
                    <div>
                        <h3 class="vt-card-title">Website Conversion Funnel</h3>
                        <p class="vt-card-sub">Consented storefront stage progression</p>
                    </div>
                </div>
                <div id="vt-w-funnel-bars" class="vt-funnel-list">
                    <div class="vt-chart-state vt-chart-state--loading" style="display:flex;">Loading website funnel…</div>
                </div>
            </section>

            <section class="vt-card vt-chart-card vt-animate-in" id="vt-p4-spend-chart-card" data-state="loading">
                <div class="vt-card-head">
                    <div>
                        <h3 class="vt-card-title">Advertising Spend Trend</h3>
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

            <section class="vt-card vt-chart-card vt-animate-in" id="vt-w-rev-chart-card" data-state="loading">
                <div class="vt-card-head">
                    <div>
                        <h3 class="vt-card-title">Revenue Trend</h3>
                        <p class="vt-card-sub">Daily attributed net revenue</p>
                    </div>
                </div>
                <div class="vt-chart-stage">
                    <canvas class="vt-chart-canvas" id="vt-w-rev-chart" height="230"></canvas>
                    <div class="vt-chart-tooltip" role="status"></div>
                    <div class="vt-chart-state vt-chart-state--loading">Loading revenue trend…</div>
                    <div class="vt-chart-state vt-chart-state--empty">
                        <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('indian-rupee') ?></span>
                        <strong>No daily revenue data in period</strong>
                        <span>Daily revenue series appears once attributed storefront orders sync for this range.</span>
                    </div>
                    <div class="vt-chart-state vt-chart-state--unavailable">
                        <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('indian-rupee') ?></span>
                        <strong>Daily revenue trend unavailable</strong>
                        <span>Account-level daily revenue breakdown is not available for this range.</span>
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

    <!-- Website: Advertisement Delivery (Meta-Reported) -->
    <details class="vt-setup-details vt-animate-in">
        <summary class="vt-setup-summary">
            <div class="vt-setup-summary-left">
                <strong class="vt-setup-title">Advertisement Delivery &amp; Efficiency Details (Meta-Reported)</strong>
                <span class="vt-badge vt-badge--neutral">Impressions, Reach, CTR, CPC, CPM, Meta ROAS</span>
            </div>
            <span class="vt-setup-next">Expand delivery metrics ▾</span>
        </summary>
        <div style="margin-top:16px;display:flex;flex-direction:column;gap:16px;">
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

            <div class="vt-grid vt-grid--2">
                <section class="vt-card vt-chart-card" id="vt-p4-eff-chart-card" data-state="loading">
                    <div class="vt-card-head">
                        <h3 class="vt-card-title">CTR &amp; CPC Trend</h3>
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
                        <div class="vt-chart-state vt-chart-state--empty"><strong>No synchronized delivery data</strong></div>
                        <div class="vt-chart-state vt-chart-state--unavailable"><strong>Unavailable</strong></div>
                    </div>
                    <div class="vt-chart-legend" data-chart-legend></div>
                </section>

                <section class="vt-card vt-chart-card" id="vt-p4-conv-chart-card" data-state="loading">
                    <div class="vt-card-head">
                        <h3 class="vt-card-title">Meta ROAS &amp; CPA Trend</h3>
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
                        <div class="vt-chart-state vt-chart-state--empty"><strong>No synchronized conversion data</strong></div>
                        <div class="vt-chart-state vt-chart-state--unavailable"><strong>Unavailable</strong></div>
                    </div>
                    <div class="vt-chart-legend" data-chart-legend></div>
                </section>
            </div>
        </div>
    </details>
</div>

<!-- ======================================================================= -->
<!-- TAB 3: PARTNER HUB – RECRUITMENT                                        -->
<!-- ======================================================================= -->
<div id="vt-panel-partner" class="vt-tab-panel" role="tabpanel" aria-labelledby="vt-tab-partner" hidden>
    <div class="vt-channel-banner vt-channel-banner--partner">
        <div>
            <strong style="color:var(--vt-green-deep);">Partner Hub – Partner Recruitment</strong>
            <div class="vt-channel-meta">
                <span>Portal: <a href="https://partner.veggietokri.com/" target="_blank" rel="noopener">partner.veggietokri.com</a></span>
                <span>·</span>
                <span>Dataset: <strong>Veggie Tokri – Partner Hub</strong> (<code>1881998369507184</code>)</span>
                <span>·</span>
                <span>Events: Partner Registration, Registration Completed, Partner Approval, Partner Activation</span>
            </div>
        </div>
        <a href="<?= Security::escape(url_base() . '/admin/meta/index.php?page=partner-acquisition') ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Full Partner Report</a>
    </div>

    <!-- Partner Recruitment Funnel -->
    <section class="vt-section" aria-label="Partner Recruitment Funnel">
        <div class="vt-section-head">
            <div>
                <h3 class="vt-section-title">Partner Recruitment Funnel</h3>
                <p class="vt-section-sub">Delivery &amp; business partner onboarding lifecycle on partner.veggietokri.com.</p>
            </div>
        </div>
        <?php $renderKpiGroup([
            ['id' => 'portal_visitors', 'attr' => 'data-partner-kpi', 'name' => 'Partner Portal Visitors', 'icon' => 'globe', 'unavailable' => true, 'default_badge' => 'Not Connected', 'default_val' => 'Not Connected', 'default_sub' => 'Hub visit telemetry not instrumented', 'tip' => 'Unique visitors to partner.veggietokri.com. Requires Partner Hub visit instrumentation.'],
            ['id' => 'registration_started', 'attr' => 'data-partner-kpi', 'name' => 'Registration Started', 'icon' => 'users', 'unavailable' => true, 'default_badge' => 'Not Connected', 'default_val' => 'Not Connected', 'default_sub' => 'Step telemetry not instrumented', 'tip' => 'Partner Registration start events. Requires Partner Hub step instrumentation.'],
            ['id' => 'registrations', 'attr' => 'data-partner-kpi', 'name' => 'Registration Completed', 'icon' => 'users', 'tip' => 'Completed partner registrations in the selected cohort period.'],
            ['id' => 'approvals', 'attr' => 'data-partner-kpi', 'name' => 'Partner Approval', 'icon' => 'activity', 'tip' => 'Partners approved within the observation window.'],
            ['id' => 'currently_active', 'attr' => 'data-partner-kpi', 'name' => 'Active Partners', 'icon' => 'trending-up', 'tip' => 'Currently active partners in the Partner Hub network.'],
        ], 'vt-kpi-grid vt-kpi-grid--5'); ?>
    </section>

    <!-- Partner Performance -->
    <section class="vt-section" aria-label="Partner Performance">
        <div class="vt-section-head">
            <div>
                <h3 class="vt-section-title">Partner Performance</h3>
                <p class="vt-section-sub">Recruitment cost efficiency and partner-generated storefront orders &amp; revenue.</p>
            </div>
        </div>
        <?php $renderKpiGroup([
            ['id' => 'recruitment_spend', 'attr' => 'data-partner-kpi', 'name' => 'Advertising Spend', 'icon' => 'indian-rupee', 'unavailable' => true, 'default_badge' => 'Not Connected', 'default_val' => 'Not Connected', 'default_sub' => 'Recruitment campaign spend not separated', 'tip' => 'Meta ad spend dedicated to Partner Hub recruitment campaigns.'],
            ['id' => 'cost_per_registration', 'attr' => 'data-partner-kpi', 'name' => 'Cost Per Registration', 'icon' => 'sliders', 'unavailable' => true, 'default_badge' => 'Not Connected', 'default_val' => 'Not Connected', 'default_sub' => 'Requires recruitment ad spend', 'tip' => 'Recruitment ad spend divided by completed partner registrations.'],
            ['id' => 'cost_per_approved', 'attr' => 'data-partner-kpi', 'name' => 'Cost Per Approved Partner', 'icon' => 'sliders', 'unavailable' => true, 'default_badge' => 'Not Connected', 'default_val' => 'Not Connected', 'default_sub' => 'Requires recruitment ad spend', 'tip' => 'Recruitment ad spend divided by approved partners.'],
            ['id' => 'active_rate', 'attr' => 'data-partner-kpi', 'name' => 'Active Partner Rate', 'icon' => 'trending-up', 'tip' => 'Percentage of registered partners who activated in the observation window.'],
            ['id' => 'partner_orders', 'attr' => 'data-partner-kpi', 'name' => 'Partner-Generated Orders', 'icon' => 'shopping-bag', 'tip' => 'Verified storefront orders credited via Partner referral or coupon codes.'],
            ['id' => 'partner_revenue', 'attr' => 'data-partner-kpi', 'name' => 'Partner-Generated Revenue', 'icon' => 'indian-rupee', 'tip' => 'Refund-adjusted storefront revenue generated through the partner network.'],
        ], 'vt-kpi-grid vt-kpi-grid--3'); ?>
    </section>

    <!-- Partner Charts -->
    <section class="vt-section" aria-label="Partner Recruitment Charts">
        <div class="vt-section-head">
            <div>
                <h3 class="vt-section-title">Partner Recruitment Trends &amp; Mix</h3>
                <p class="vt-section-sub">Recruitment funnel progression, approval mix, and backend time-series availability.</p>
            </div>
        </div>
        <div class="vt-grid vt-grid--2">
            <section class="vt-card vt-chart-card vt-animate-in" id="vt-p-funnel-card">
                <div class="vt-card-head">
                    <div>
                        <h3 class="vt-card-title">Partner Registration Funnel</h3>
                        <p class="vt-card-sub">Registration → Approval → Activation → First Order</p>
                    </div>
                </div>
                <div id="vt-p-funnel-bars" class="vt-funnel-list">
                    <div class="vt-chart-state vt-chart-state--loading" style="display:flex;">Loading partner funnel…</div>
                </div>
            </section>

            <section class="vt-card vt-chart-card vt-animate-in" id="vt-p-mix-chart-card" data-state="loading">
                <div class="vt-card-head">
                    <div>
                        <h3 class="vt-card-title">Approved vs Pending Partners</h3>
                        <p class="vt-card-sub">Cohort approval breakdown</p>
                    </div>
                </div>
                <div class="vt-chart-stage">
                    <canvas class="vt-chart-canvas" id="vt-p-mix-chart" height="230"></canvas>
                    <div class="vt-chart-tooltip" role="status"></div>
                    <div class="vt-chart-state vt-chart-state--loading">Loading partner mix…</div>
                    <div class="vt-chart-state vt-chart-state--empty">
                        <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('users') ?></span>
                        <strong>No partner registrations in period</strong>
                        <span>No partner applications were recorded in the selected date range.</span>
                    </div>
                    <div class="vt-chart-state vt-chart-state--unavailable">
                        <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('users') ?></span>
                        <strong>Partner mix unavailable</strong>
                        <span>Partner Hub reporting data could not be loaded.</span>
                    </div>
                </div>
                <div class="vt-chart-legend" data-chart-legend></div>
            </section>

            <section class="vt-card vt-chart-card vt-animate-in" data-state="unavailable">
                <div class="vt-card-head">
                    <div>
                        <h3 class="vt-card-title">Daily Partner Registrations</h3>
                        <p class="vt-card-sub">Daily registration trend</p>
                    </div>
                </div>
                <div class="vt-chart-stage">
                    <div class="vt-chart-state vt-chart-state--unavailable" style="display:flex;">
                        <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('users') ?></span>
                        <strong>Data Not Available</strong>
                        <span>Daily partner registration time-series is not yet exposed by the Partner Acquisition endpoint.</span>
                    </div>
                </div>
            </section>

            <section class="vt-card vt-chart-card vt-animate-in" data-state="unavailable">
                <div class="vt-card-head">
                    <div>
                        <h3 class="vt-card-title">Partner Activation Trend</h3>
                        <p class="vt-card-sub">Daily partner activations</p>
                    </div>
                </div>
                <div class="vt-chart-stage">
                    <div class="vt-chart-state vt-chart-state--unavailable" style="display:flex;">
                        <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('activity') ?></span>
                        <strong>Data Not Available</strong>
                        <span>Daily partner activation time-series is not yet exposed by the backend.</span>
                    </div>
                </div>
            </section>

            <section class="vt-card vt-chart-card vt-animate-in" data-state="unavailable">
                <div class="vt-card-head">
                    <div>
                        <h3 class="vt-card-title">Partner-Generated Orders &amp; Revenue</h3>
                        <p class="vt-card-sub">Daily partner order &amp; revenue trend</p>
                    </div>
                </div>
                <div class="vt-chart-stage">
                    <div class="vt-chart-state vt-chart-state--unavailable" style="display:flex;">
                        <span class="vt-chart-empty-ico" aria-hidden="true"><?= vt_meta_mod_icon('indian-rupee') ?></span>
                        <strong>Data Not Available</strong>
                        <span>Daily partner-generated order time-series is not yet exposed; period totals are shown above.</span>
                    </div>
                </div>
            </section>
        </div>
    </section>
</div>

<!-- ======================================================================= -->
<!-- AI COMMAND CENTER (Preserved Across Views)                              -->
<!-- ======================================================================= -->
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

<!-- ======================================================================= -->
<!-- DATASET & TRACKING HEALTH (Dual Independent Channels)                   -->
<!-- ======================================================================= -->
<section class="vt-section" aria-label="Dataset and Tracking Health">
    <div class="vt-section-head">
        <div>
            <h3 class="vt-section-title">Dataset &amp; Tracking Health</h3>
            <p class="vt-section-sub">Independent Pixel &amp; Conversions API status for Website (Customer Acquisition) and Partner Hub (Recruitment).</p>
        </div>
        <a href="<?= Security::escape(MetaAdsSettings::sectionUrl('status')) ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Inspect Diagnostics</a>
    </div>
    <div class="vt-grid vt-grid--2">
        <!-- Card 1: Website Tracking -->
        <article class="vt-card vt-health-card vt-animate-in">
            <div class="vt-card-head">
                <div>
                    <span class="vt-badge <?= ($websiteDatasetMatch && $trackingActive) ? 'vt-badge--good' : 'vt-badge--warn' ?>">
                        <?= ($websiteDatasetMatch && $trackingActive) ? 'Connected (' . Security::escape(ucfirst($trackingMode)) . ' · ' . Security::escape($envLabel) . ')' : 'Not Connected / Setup Required' ?>
                    </span>
                    <h4 class="vt-card-title" style="margin-top:6px;">Website Tracking</h4>
                    <p class="vt-card-sub">Portal: veggietokri.com</p>
                </div>
                <a href="<?= Security::escape(MetaAdsSettings::sectionUrl('pixel')) ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Configure</a>
            </div>
            <div class="vt-health-grid">
                <div class="vt-health-item">
                    <span class="vt-health-label">Dataset Name</span>
                    <span class="vt-health-value">Veggie Tokri – Website</span>
                </div>
                <div class="vt-health-item">
                    <span class="vt-health-label">Dataset ID</span>
                    <span class="vt-health-value"><code><?= Security::escape($websiteDatasetId) ?></code></span>
                </div>
                <div class="vt-health-item">
                    <span class="vt-health-label">Pixel Status</span>
                    <span class="vt-health-value">
                        <?php if ($websiteDatasetMatch && $pixelReady): ?>
                            <span class="vt-badge vt-badge--good">Ready (Consent-Gated)</span>
                        <?php elseif ($websiteDatasetMatch && $pixelConfigured): ?>
                            <span class="vt-badge vt-badge--warn">Disabled</span>
                        <?php else: ?>
                            <span class="vt-badge vt-badge--neutral">Not Connected</span>
                        <?php endif; ?>
                    </span>
                </div>
                <div class="vt-health-item">
                    <span class="vt-health-label">Conversions API Status</span>
                    <span class="vt-health-value">
                        <?php if ($websiteDatasetMatch && $capiReady): ?>
                            <span class="vt-badge vt-badge--good">Active</span>
                        <?php elseif ($websiteDatasetMatch && $capiConfigured): ?>
                            <span class="vt-badge vt-badge--warn">Disabled</span>
                        <?php else: ?>
                            <span class="vt-badge vt-badge--neutral">Not Connected</span>
                        <?php endif; ?>
                    </span>
                </div>
                <div class="vt-health-item">
                    <span class="vt-health-label">Last Event Received</span>
                    <span class="vt-health-value"><?= Security::escape($websiteDatasetMatch ? $lastSentAt : 'Not Connected') ?></span>
                </div>
                <div class="vt-health-item">
                    <span class="vt-health-label">Events Accepted by Meta</span>
                    <span class="vt-health-value"><?= $websiteDatasetMatch && !empty($stats['table']) ? Security::escape((string) ((int) ($stats['sent'] ?? 0))) : 'Unavailable' ?></span>
                </div>
            </div>
        </article>

        <!-- Card 2: Partner Hub Tracking -->
        <article class="vt-card vt-health-card vt-health-card--partner vt-animate-in">
            <div class="vt-card-head">
                <div>
                    <span class="vt-badge <?= ($partnerDatasetMatch && $trackingActive) ? 'vt-badge--good' : 'vt-badge--neutral' ?>">
                        <?= ($partnerDatasetMatch && $trackingActive) ? 'Connected (' . Security::escape(ucfirst($trackingMode)) . ' · ' . Security::escape($envLabel) . ')' : 'Not Connected' ?>
                    </span>
                    <h4 class="vt-card-title" style="margin-top:6px;">Partner Hub Tracking</h4>
                    <p class="vt-card-sub">Portal: partner.veggietokri.com</p>
                </div>
            </div>
            <div class="vt-health-grid">
                <div class="vt-health-item">
                    <span class="vt-health-label">Dataset Name</span>
                    <span class="vt-health-value">Veggie Tokri – Partner Hub</span>
                </div>
                <div class="vt-health-item">
                    <span class="vt-health-label">Dataset ID</span>
                    <span class="vt-health-value"><code><?= Security::escape($partnerDatasetId) ?></code></span>
                </div>
                <div class="vt-health-item">
                    <span class="vt-health-label">Pixel Status</span>
                    <span class="vt-health-value">
                        <?php if ($partnerDatasetMatch && $pixelReady): ?>
                            <span class="vt-badge vt-badge--good">Ready</span>
                        <?php else: ?>
                            <span class="vt-badge vt-badge--neutral">Not Connected</span>
                        <?php endif; ?>
                    </span>
                </div>
                <div class="vt-health-item">
                    <span class="vt-health-label">Conversions API Status</span>
                    <span class="vt-health-value">
                        <?php if ($partnerDatasetMatch && $capiReady): ?>
                            <span class="vt-badge vt-badge--good">Active</span>
                        <?php else: ?>
                            <span class="vt-badge vt-badge--neutral">Not Connected</span>
                        <?php endif; ?>
                    </span>
                </div>
                <div class="vt-health-item">
                    <span class="vt-health-label">Last Event Received</span>
                    <span class="vt-health-value"><?= Security::escape($partnerDatasetMatch ? $lastSentAt : 'Not Connected') ?></span>
                </div>
                <div class="vt-health-item">
                    <span class="vt-health-label">Events Accepted by Meta</span>
                    <span class="vt-health-value"><?= $partnerDatasetMatch && !empty($stats['table']) ? Security::escape((string) ((int) ($stats['sent'] ?? 0))) : 'Not Connected' ?></span>
                </div>
            </div>
        </article>
    </div>
</section>
