<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
/** @var array $fixtures */
$ads = $fixtures['ads'];
$topAd = $ads[0];
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php vt_meta_render_state_banner('info', 'Local Media Only', 'Creative previews below use approved local Veggie Tokri product images. No external image generation APIs are called.'); ?>

    <div class="vt-grid vt-grid--2">
        <section class="vt-card">
            <h2 class="vt-card-title" style="margin-bottom:10px;">Creative Preview &amp; Scorecard</h2>
            <div style="display:flex;gap:14px;flex-wrap:wrap;margin-bottom:14px;">
                <img src="<?= Security::escape($topAd['image']) ?>" alt="<?= Security::escape($topAd['name']) ?>" style="width:150px;height:150px;object-fit:cover;border-radius:12px;border:1px solid var(--vt-line);">
                <div style="flex:1;min-width:200px;">
                    <span class="vt-badge vt-badge--good"><?= Security::escape($topAd['format']) ?></span>
                    <h3 class="vt-card-title" style="margin-top:6px;"><?= Security::escape($topAd['headline']) ?></h3>
                    <p style="font-size:13px;color:var(--vt-ink-2);margin:6px 0;"><?= Security::escape($topAd['caption']) ?></p>
                    <span class="vt-badge vt-badge--neutral">CTA: <?= Security::escape($topAd['cta']) ?></span>
                </div>
            </div>
            <div class="vt-grid vt-grid--2" style="gap:10px;">
                <?php foreach ($topAd['scores'] as $k => $score): ?>
                    <div>
                        <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:3px;">
                            <span><?= Security::escape(ucwords(str_replace('_', ' ', $k))) ?></span>
                            <strong><?= (int) $score ?>/100</strong>
                        </div>
                        <div class="vt-progress"><span style="width:<?= (int) $score ?>%;"></span></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="vt-card vt-card--ai">
            <h2 class="vt-card-title" style="margin-bottom:10px;">AI Creative Recommendations (Prototype)</h2>
            <div style="display:flex;flex-direction:column;gap:10px;font-size:13px;">
                <div class="vt-ai-block"><h4>Improved Captions &amp; Headlines</h4><p style="margin:0;">"Skip soggy supermarket veggies — 6 AM farm harvest at your door by 8 AM. Free delivery ₹499+."</p></div>
                <div class="vt-ai-block"><h4>15s Reel Script &amp; Storyboard</h4><p style="margin:0;">0–3s: Crate unboxing close-up · 3–8s: Crisp greens water rinse · 8–12s: Family kitchen prep · 12–15s: "Order by 10 PM for 8 AM delivery".</p></div>
                <div class="vt-ai-block"><h4>Recommended Experiments</h4><p style="margin:0;">Test price-anchoring headline ("Save ₹320/mo on Weekly Sabzi") vs freshness headline on Instagram Reels.</p></div>
            </div>
        </section>
    </div>
</div>
