<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
/** @var array $fixtures */
$meta = $fixtures['meta'];
$kpis = $fixtures['kpis'];
$checklist = $fixtures['setup_checklist'];
?>
<div class="vt-filter-bar" role="region" aria-label="Dashboard filters and sync status">
    <div class="vt-filter-group">
        <select class="vt-select vt-select--inline" id="vt-date-range" aria-label="Date range">
            <?php foreach ($meta['date_ranges'] as $key => $dr): ?>
                <option value="<?= Security::escape($key) ?>"><?= Security::escape($dr['label']) ?> (<?= Security::escape($dr['compare']) ?>)</option>
            <?php endforeach; ?>
        </select>
        <select class="vt-select vt-select--inline" id="vt-account-filter" aria-label="Meta Ad Account">
            <?php foreach ($meta['accounts'] as $acc): ?>
                <option value="<?= Security::escape($acc['id']) ?>"><?= Security::escape($acc['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <select class="vt-select vt-select--inline" id="vt-campaign-filter" aria-label="Campaign filter">
            <option value="all">All Campaigns (5)</option>
            <?php foreach ($fixtures['campaigns'] as $cmp): ?>
                <option value="<?= Security::escape($cmp['id']) ?>"><?= Security::escape($cmp['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="vt-status-strip">
        <span>Last updated: <strong><?= Security::escape($meta['last_synced_at']) ?></strong></span>
        <span class="vt-badge vt-badge--ai"><span class="vt-dot vt-dot--ai"></span> <?= Security::escape($meta['ai_status_label']) ?></span>
        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" id="vt-refresh-preview">Refresh Preview</button>
    </div>
</div>

<div style="display:flex;flex-direction:column;gap:18px;">
    <?php vt_meta_render_ai_brief($fixtures['ai_responses']['default']); ?>

    <section class="vt-card vt-animate-in">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">First-Time Setup Checklist</h2>
                <p class="vt-card-sub">Follow these steps to make sure your ad spend and website orders are measured accurately.</p>
            </div>
            <a href="?page=meta-connections" class="vt-btn vt-btn--primary vt-btn--sm">Open Setup Wizard</a>
        </div>
        <div class="vt-checklist">
            <?php foreach ($checklist as $step):
                $badge = match ($step['status']) {
                    'done' => ['vt-badge--good', 'Done'],
                    'warning' => ['vt-badge--warn', 'Needs Attention'],
                    default => ['vt-badge--neutral', 'Pending'],
                };
                ?>
                <a href="?page=<?= Security::escape(urlencode($step['page'])) ?>" class="vt-check-item">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                        <strong style="font-size:13px;"><?= Security::escape($step['title']) ?></strong>
                        <span class="vt-badge <?= $badge[0] ?>"><?= $badge[1] ?></span>
                    </div>
                    <span style="font-size:12px;color:var(--vt-muted);"><?= Security::escape($step['help']) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>

    <section aria-label="Key Performance Indicators">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px;flex-wrap:wrap;gap:8px;">
            <div>
                <h2 class="vt-card-title" style="font-size:16px;">Core Marketing &amp; Business KPIs (16 Metrics)</h2>
                <p class="vt-card-sub">Plain-English explanations with non-misleading trend colors. Click "Explain with AI" on any card.</p>
            </div>
        </div>
        <div class="vt-kpi-grid">
            <?php foreach ($kpis as $kpi): vt_meta_render_kpi_card($kpi); endforeach; ?>
        </div>
    </section>

    <div class="vt-grid vt-grid--2">
        <?php
        vt_meta_render_chart_card([
            'id' => 'chart-rev-spend',
            'title' => 'Attributed Revenue vs Advertisement Spend',
            'subtitle' => 'Daily sales generated compared with daily Meta ad spend',
            'type' => 'line',
            'dataset' => 'revenue_spend_trend',
            'metrics' => ['both' => 'Revenue & Spend', 'revenue' => 'Revenue Only', 'spend' => 'Spend Only'],
        ]);
        vt_meta_render_chart_card([
            'id' => 'chart-daily-orders',
            'title' => 'Website Paid Orders vs Meta Reported Purchases',
            'subtitle' => 'Helps spot attribution differences between your store and Meta',
            'type' => 'bar',
            'dataset' => 'daily_orders',
        ]);
        ?>
    </div>

    <div class="vt-grid vt-grid--2">
        <?php
        vt_meta_render_chart_card([
            'id' => 'chart-platform-perf',
            'title' => 'Platform Performance (Instagram vs Facebook)',
            'subtitle' => 'Ad spend and verified orders across Meta platforms',
            'type' => 'bar',
            'dataset' => 'platform_performance',
        ]);
        vt_meta_render_chart_card([
            'id' => 'chart-budget-util',
            'title' => 'Campaign Budget Utilization',
            'subtitle' => 'Allocated budget vs actual spend by campaign',
            'type' => 'bar',
            'dataset' => 'budget_utilization',
        ]);
        ?>
    </div>
</div>
