<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

function vt_meta_mod_kpi_card(array $kpi): void
{
    $available = !empty($kpi['available']);
    $statusLabel = (string) ($kpi['status_label'] ?? ($available ? 'Active' : 'Coming Soon'));
    $statusClass = match ((string) ($kpi['status_type'] ?? 'neutral')) {
        'good' => 'vt-badge--good',
        'warn' => 'vt-badge--warn',
        'danger' => 'vt-badge--danger',
        'info' => 'vt-badge--info',
        default => 'vt-badge--neutral',
    };
    $tooltip = (string) ($kpi['tooltip'] ?? $kpi['description'] ?? '');
    $icon = (string) ($kpi['icon'] ?? 'activity');
    ?>
    <article class="vt-kpi-card<?= $available ? '' : ' vt-kpi-card--unavailable' ?> vt-animate-in">
        <div class="vt-kpi-top">
            <div class="vt-kpi-label-wrap">
                <span class="vt-kpi-ico" aria-hidden="true"><?= vt_meta_mod_icon($icon) ?></span>
                <h3 class="vt-kpi-name"><?= Security::escape((string) $kpi['name']) ?></h3>
            </div>
            <span class="vt-badge <?= $statusClass ?>"><?= Security::escape($statusLabel) ?></span>
        </div>
        <div class="vt-kpi-val-row">
            <?php if ($available): ?>
                <div class="vt-kpi-val"><?= Security::escape((string) $kpi['value']) ?></div>
            <?php else: ?>
                <div class="vt-kpi-val vt-kpi-val--muted">Unavailable</div>
            <?php endif; ?>
            <?php if ($tooltip !== ''): ?>
                <button type="button"
                        class="vt-info-btn"
                        title="<?= Security::escape($tooltip) ?>"
                        aria-label="More information about <?= Security::escape((string) $kpi['name']) ?>"
                        aria-expanded="false"
                        data-kpi-info-toggle>i</button>
            <?php endif; ?>
        </div>
        <?php if ($tooltip !== ''): ?>
            <p class="vt-kpi-note" hidden><?= Security::escape($tooltip) ?></p>
        <?php endif; ?>
    </article>
    <?php
}
