<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
/** @var array $fixtures */
$funnel = $fixtures['charts']['funnel'];
$diagnostics = $fixtures['funnel_diagnostics'];
$maxCount = max(1, (int) ($funnel[0]['count'] ?? 1));
?>
<div style="display:flex;flex-direction:column;gap:18px;">
    <section class="vt-card">
        <div class="vt-card-head">
            <div>
                <h2 class="vt-card-title">Customer Conversion Funnel (7 Stages)</h2>
                <p class="vt-card-sub">Follow how visitors move from clicking an ad to completing a paid order on Veggie Tokri.</p>
            </div>
            <button type="button" class="vt-btn vt-btn--ai vt-btn--sm" data-ai-trigger data-ai-title="AI Root Cause Investigation: Checkout Drop-offs" data-ai-context="Investigate why 50% of Add-to-Cart users drop before checkout and 31% exit at delivery quote.">
                <?= vt_meta_icon('sparkles') ?> Root Cause Investigation
            </button>
        </div>

        <div class="vt-funnel-list">
            <?php foreach ($funnel as $row):
                $pct = round(((int) $row['count'] / $maxCount) * 100, 1);
                ?>
                <div class="vt-funnel-row">
                    <strong><?= Security::escape($row['stage']) ?></strong>
                    <div class="vt-funnel-bar-bg">
                        <div class="vt-funnel-bar-fill" style="width:<?= $pct ?>%;"><?= number_format((int) $row['count']) ?></div>
                    </div>
                    <span style="font-weight:700;"><?= Security::escape($row['rate']) ?></span>
                    <span style="color:var(--vt-muted);font-size:12px;">Drop: <?= Security::escape($row['drop']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="vt-card vt-card--ai">
        <h3 class="vt-card-title">AI Root Cause Investigation (Observed vs Possible Explanations)</h3>
        <p class="vt-card-sub" style="margin-bottom:12px;">Distinguishes verified store telemetry from hypotheses so you don't guess blindly.</p>
        <div class="vt-grid vt-grid--2">
            <?php foreach ($diagnostics as $d):
                $badge = match ($d['severity']) {
                    'danger' => ['vt-badge--danger', 'Critical'],
                    'warn' => ['vt-badge--warn', 'Watch'],
                    'ok' => ['vt-badge--good', 'Healthy'],
                    default => ['vt-badge--info', 'Info'],
                };
                ?>
                <article class="vt-card" style="padding:12px 14px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px;">
                        <strong style="font-size:13.5px;"><?= Security::escape($d['title']) ?></strong>
                        <span class="vt-badge <?= $badge[0] ?>"><?= $badge[1] ?> · <?= Security::escape($d['metric']) ?></span>
                    </div>
                    <p style="margin:0 0 4px;font-size:12.5px;"><strong>Observed Problem:</strong> <?= Security::escape($d['observed']) ?></p>
                    <p style="margin:0;font-size:12.5px;color:var(--vt-muted);"><strong>Possible Explanation:</strong> <?= Security::escape($d['explanation']) ?></p>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
</div>
