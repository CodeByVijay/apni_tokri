<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
function vt_meta_render_kpi_card(array $kpi): void
{
    $sentiment = $kpi['sentiment'] ?? 'neutral';
    $badgeClass = match ($sentiment) {
        'good' => 'vt-badge--good',
        'warn' => 'vt-badge--warn',
        'danger' => 'vt-badge--danger',
        default => 'vt-badge--neutral',
    };
    $status = $kpi['status'] ?? 'available';
    $statusLabel = match ($status) {
        'partial' => 'Partial data',
        'unavailable' => 'Unavailable',
        default => 'Synced',
    };
    $statusClass = match ($status) {
        'partial' => 'vt-badge--warn',
        'unavailable' => 'vt-badge--danger',
        default => 'vt-badge--info',
    };
    $sparkJson = json_encode($kpi['sparkline'] ?? [], JSON_HEX_TAG | JSON_HEX_AMP);
    ?>
    <article class="vt-kpi-card vt-animate-in" data-kpi-id="<?= Security::escape($kpi['id']) ?>">
        <div class="vt-kpi-top">
            <h3 class="vt-kpi-name" title="<?= Security::escape($kpi['description']) ?>">
                <?= Security::escape($kpi['name']) ?>
            </h3>
            <span class="vt-badge <?= $statusClass ?>"><?= Security::escape($statusLabel) ?></span>
        </div>

        <div class="vt-kpi-val-row">
            <div class="vt-kpi-val"
                 data-counter-target="<?= Security::escape((string) ($kpi['raw'] ?? 0)) ?>"
                 data-counter-prefix="<?= Security::escape((string) ($kpi['prefix'] ?? '')) ?>"
                 data-counter-suffix="<?= Security::escape((string) ($kpi['suffix'] ?? '')) ?>">
                <?= Security::escape($kpi['value']) ?>
            </div>
            <span class="vt-badge <?= $badgeClass ?>"><?= Security::escape($kpi['delta']) ?></span>
        </div>

        <div class="vt-kpi-prev">Previous period: <?= Security::escape($kpi['prev']) ?></div>

        <canvas class="vt-kpi-spark" height="28" data-sparkline="<?= Security::escape($sparkJson ?: '[]') ?>" aria-hidden="true"></canvas>

        <p class="vt-kpi-desc"><?= Security::escape($kpi['description']) ?></p>

        <div class="vt-kpi-foot">
            <button type="button"
                    class="vt-btn vt-btn--ghost vt-btn--sm"
                    data-ai-trigger
                    data-ai-title="AI KPI Explanation: <?= Security::escape($kpi['name']) ?>"
                    data-ai-context="<?= Security::escape($kpi['name'] . ' is ' . $kpi['value'] . ' (' . $kpi['delta'] . ' vs previous ' . $kpi['prev'] . ').') ?>">
                <?= vt_meta_icon('sparkles') ?> Explain with AI
            </button>
            <a class="vt-btn vt-btn--ghost vt-btn--sm" href="?page=<?= Security::escape(urlencode((string) $kpi['detail_page'])) ?>">
                Details →
            </a>
        </div>
    </article>
    <?php
}
