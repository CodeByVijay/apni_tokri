<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
function vt_meta_render_chart_card(array $opts): void
{
    $id = $opts['id'] ?? 'chart-' . uniqid();
    $title = $opts['title'] ?? 'Chart';
    $subtitle = $opts['subtitle'] ?? '';
    $type = $opts['type'] ?? 'line';
    $datasetKey = $opts['dataset'] ?? '';
    $metrics = $opts['metrics'] ?? [];
    $state = $opts['state'] ?? 'ready'; // ready | loading | empty | unavailable
    ?>
    <section class="vt-card vt-chart-card vt-animate-in" data-chart-id="<?= Security::escape($id) ?>" data-chart-type="<?= Security::escape($type) ?>" data-chart-dataset="<?= Security::escape($datasetKey) ?>" data-state="<?= Security::escape($state) ?>">
        <div class="vt-card-head">
            <div>
                <h3 class="vt-card-title"><?= Security::escape($title) ?></h3>
                <?php if ($subtitle !== ''): ?>
                    <p class="vt-card-sub"><?= Security::escape($subtitle) ?></p>
                <?php endif; ?>
            </div>
            <div class="vt-chart-toolbar">
                <?php if ($metrics !== []): ?>
                    <select class="vt-select vt-select--inline" data-chart-metric aria-label="Select chart metric">
                        <?php foreach ($metrics as $mKey => $mLabel): ?>
                            <option value="<?= Security::escape((string) $mKey) ?>"><?= Security::escape((string) $mLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <button type="button" class="vt-btn vt-btn--ghost vt-btn--sm" data-chart-state-cycle title="Preview loading/empty/unavailable states">States</button>
                <button type="button" class="vt-btn vt-btn--ghost vt-btn--sm" data-chart-export title="Export CSV preview">Export</button>
                <button type="button" class="vt-btn vt-btn--ghost vt-btn--sm" data-chart-expand title="Expand chart">Expand</button>
                <button type="button"
                        class="vt-btn vt-btn--ai vt-btn--sm"
                        data-ai-trigger
                        data-ai-title="AI Chart Analysis: <?= Security::escape($title) ?>"
                        data-ai-context="Analyze trends and anomalies in <?= Security::escape($title) ?>.">
                    <?= vt_meta_icon('sparkles') ?> Explain
                </button>
            </div>
        </div>

        <div class="vt-chart-stage">
            <canvas class="vt-chart-canvas" id="<?= Security::escape($id) ?>" height="240"></canvas>
            <div class="vt-chart-tooltip" role="status" aria-live="polite"></div>

            <div class="vt-chart-state vt-chart-state--loading">
                <div class="vt-skeleton" style="width:45%"></div>
                <div class="vt-skeleton" style="width:75%"></div>
                <span>Loading chart metrics…</span>
            </div>
            <div class="vt-chart-state vt-chart-state--empty">
                <strong>No activity in selected date range</strong>
                <span>Try widening the date range or clearing campaign filters.</span>
            </div>
            <div class="vt-chart-state vt-chart-state--unavailable">
                <strong>Data temporarily unavailable</strong>
                <span>This breakdown requires verified Meta sync or product cost data.</span>
            </div>
        </div>

        <div class="vt-chart-legend" data-chart-legend></div>
    </section>
    <?php
}
