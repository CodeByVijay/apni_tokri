<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
/** @var array $fixtures */
$adSets = $fixtures['ad_sets'];
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <section class="vt-card">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">Ad Set Performance &amp; Audience Breakdown</h2>
                <p class="vt-card-sub">Compare targeting groups within your campaigns. Changes are made in Meta Ads Manager.</p>
            </div>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-open-meta-manager><?= vt_meta_icon('external') ?> Open in Meta Ads Manager</button>
        </div>
        <div class="vt-table-wrap">
            <table class="vt-table">
                <thead>
                    <tr>
                        <th>Ad Set Name</th>
                        <th>Campaign</th>
                        <th>Audience</th>
                        <th>Spend</th>
                        <th>Orders</th>
                        <th>CPO</th>
                        <th>ROAS</th>
                        <th>AI Recommendation</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($adSets as $as): ?>
                        <tr>
                            <td><strong><?= Security::escape($as['name']) ?></strong></td>
                            <td><?= Security::escape($as['campaign']) ?></td>
                            <td><?= Security::escape($as['audience']) ?></td>
                            <td>₹<?= number_format($as['spend']) ?></td>
                            <td><?= (int) $as['orders'] ?></td>
                            <td>₹<?= number_format($as['cpo'], 2) ?></td>
                            <td><?= number_format($as['roas'], 2) ?>x</td>
                            <td><span class="vt-badge vt-badge--ai"><?= Security::escape($as['recommendation']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
