<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
/** @var array $fixtures */
$products = $fixtures['products'];
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <section class="vt-card">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">Product Intelligence</h2>
                <p class="vt-card-sub">Which Veggie Tokri products drive profitable orders vs which need bundling or cost updates.</p>
            </div>
            <button type="button" class="vt-btn vt-btn--ai vt-btn--sm" data-ai-trigger data-ai-title="AI Product Recommendations" data-ai-context="Recommend top Veggie Tokri products to promote and bundle.">
                <?= vt_meta_icon('sparkles') ?> AI Product Advice
            </button>
        </div>
        <div class="vt-table-wrap">
            <table class="vt-table">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Ad Spend</th>
                        <th>Orders</th>
                        <th>Revenue</th>
                        <th>Est. Margin</th>
                        <th>AI Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($products as $p):
                        $cls = match ($p['status']) {
                            'Promote' => 'vt-badge--good',
                            'Cost Missing' => 'vt-badge--danger',
                            default => 'vt-badge--warn',
                        };
                        ?>
                        <tr>
                            <td>
                                <div style="display:flex;align-items:center;gap:10px;">
                                    <img src="<?= Security::escape($p['image']) ?>" alt="" style="width:38px;height:38px;object-fit:cover;border-radius:8px;border:1px solid var(--vt-line);">
                                    <strong><?= Security::escape($p['name']) ?></strong>
                                </div>
                            </td>
                            <td>₹<?= number_format((int) $p['spend']) ?></td>
                            <td><?= (int) $p['orders'] ?></td>
                            <td>₹<?= number_format((int) $p['revenue']) ?></td>
                            <td><?= (int) $p['margin_pct'] ?>%</td>
                            <td><span class="vt-badge <?= $cls ?>"><?= Security::escape($p['status']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
