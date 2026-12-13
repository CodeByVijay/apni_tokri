<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
/** @var array $fixtures */
$campaigns = $fixtures['campaigns'];
$selectedId = isset($_GET['detail']) && is_string($_GET['detail']) ? $_GET['detail'] : $campaigns[0]['id'];
$selected = $campaigns[0];
foreach ($campaigns as $c) {
    if ($c['id'] === $selectedId) {
        $selected = $c;
        break;
    }
}
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <div class="vt-filter-bar">
        <div class="vt-filter-group">
            <input type="search" class="vt-input vt-input--inline" data-table-search="vt-campaigns-table" placeholder="Search campaigns..." aria-label="Search campaigns">
            <select class="vt-select vt-select--inline" data-table-status="vt-campaigns-table" aria-label="Filter by status">
                <option value="all">All Statuses</option>
                <option value="Active">Active</option>
                <option value="Learning Limited">Learning Limited</option>
            </select>
        </div>
        <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-open-meta-manager>
            <?= vt_meta_icon('external') ?> Open in Meta Ads Manager
        </button>
    </div>

    <section class="vt-card">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">All Meta Campaigns</h2>
                <p class="vt-card-sub">Click any campaign to inspect its detail view &amp; AI recommendation below.</p>
            </div>
        </div>
        <div class="vt-table-wrap">
            <table class="vt-table" id="vt-campaigns-table">
                <thead>
                    <tr>
                        <th>Campaign</th>
                        <th>Status</th>
                        <th>Ad Spend</th>
                        <th>Orders</th>
                        <th>Revenue</th>
                        <th>CPO</th>
                        <th>CAC</th>
                        <th>Profitability</th>
                        <th>AI Recommendation</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($campaigns as $c):
                        $contribCls = $c['contribution'] >= 0 ? 'vt-badge--good' : 'vt-badge--danger';
                        ?>
                        <tr data-status="<?= Security::escape($c['status']) ?>">
                            <td>
                                <strong><?= Security::escape($c['name']) ?></strong><br>
                                <small style="color:var(--vt-muted);"><?= Security::escape($c['objective']) ?></small>
                            </td>
                            <td><span class="vt-badge vt-badge--info"><?= Security::escape($c['status']) ?></span></td>
                            <td>₹<?= number_format($c['spend']) ?></td>
                            <td><?= (int) $c['orders'] ?></td>
                            <td>₹<?= number_format($c['revenue']) ?></td>
                            <td>₹<?= number_format($c['cpo'], 2) ?></td>
                            <td>₹<?= number_format($c['cac'], 2) ?></td>
                            <td><span class="vt-badge <?= $contribCls ?>">₹<?= number_format($c['contribution']) ?></span></td>
                            <td><span class="vt-badge vt-badge--ai"><?= Security::escape($c['recommendation']) ?></span></td>
                            <td><a href="?page=campaigns&detail=<?= Security::escape(urlencode($c['id'])) ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Inspect</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="vt-card vt-card--soft">
        <div class="vt-card-head">
            <div>
                <span class="vt-badge vt-badge--neutral">Campaign Detail</span>
                <h2 class="vt-card-title" style="margin-top:6px;"><?= Security::escape($selected['name']) ?></h2>
                <p class="vt-card-sub">Objective: <?= Security::escape($selected['objective']) ?> · ROAS: <?= Security::escape((string) $selected['roas']) ?>x · CTR: <?= Security::escape((string) $selected['ctr']) ?>%</p>
            </div>
            <button type="button" class="vt-btn vt-btn--ai vt-btn--sm" data-ai-trigger data-ai-title="Campaign Deep Dive: <?= Security::escape($selected['name']) ?>" data-ai-context="<?= Security::escape($selected['why']) ?>">
                <?= vt_meta_icon('sparkles') ?> AI Campaign Analysis
            </button>
        </div>
        <?php vt_meta_render_recommendation_card($selected); ?>
    </section>
</div>
