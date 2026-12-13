<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
/** @var array $fixtures */
$ads = $fixtures['ads'];
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <div class="vt-grid vt-grid--2">
        <?php foreach ($ads as $ad): ?>
            <article class="vt-card vt-animate-in">
                <div style="display:flex;gap:14px;align-items:flex-start;flex-wrap:wrap;">
                    <img src="<?= Security::escape($ad['image']) ?>" alt="<?= Security::escape($ad['name']) ?>" style="width:110px;height:110px;object-fit:cover;border-radius:10px;border:1px solid var(--vt-line);flex-shrink:0;">
                    <div style="flex:1;min-width:200px;">
                        <div style="display:flex;justify-content:space-between;gap:8px;align-items:center;flex-wrap:wrap;">
                            <span class="vt-badge vt-badge--neutral"><?= Security::escape($ad['format']) ?></span>
                            <span class="vt-badge vt-badge--ai"><?= Security::escape($ad['recommendation']) ?></span>
                        </div>
                        <h3 class="vt-card-title" style="margin-top:6px;"><?= Security::escape($ad['name']) ?></h3>
                        <p class="vt-card-sub" style="margin-bottom:8px;"><?= Security::escape($ad['ad_set']) ?></p>
                        <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:8px;font-size:12.5px;">
                            <div><span style="color:var(--vt-muted);">Spend</span><br><strong>₹<?= number_format($ad['spend']) ?></strong></div>
                            <div><span style="color:var(--vt-muted);">Orders</span><br><strong><?= (int) $ad['orders'] ?></strong></div>
                            <div><span style="color:var(--vt-muted);">ROAS</span><br><strong><?= number_format($ad['roas'], 2) ?>x</strong></div>
                        </div>
                    </div>
                </div>
                <div style="margin-top:12px;padding-top:10px;border-top:1px solid var(--vt-line);display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;">
                    <button type="button" class="vt-btn vt-btn--ai vt-btn--sm" data-ai-trigger data-ai-title="Ad Creative Review: <?= Security::escape($ad['name']) ?>" data-ai-context="CTR is <?= $ad['ctr'] ?>% and CPO is ₹<?= $ad['cpo'] ?>.">Explain with AI</button>
                    <a href="?page=creative-intelligence" class="vt-btn vt-btn--secondary vt-btn--sm">Open Creative Intelligence</a>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</div>
