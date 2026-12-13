<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) {
    http_response_code(403);
    exit('Forbidden');
}

function vt_meta_mod_state_card(string $badgeLabel, string $badgeType, string $title, string $whatItProvides, string $whatIsRequired, string $whyUnavailable = ''): void
{
    $badgeClass = match ($badgeType) {
        'good' => 'vt-badge--good',
        'warn' => 'vt-badge--warn',
        'danger' => 'vt-badge--danger',
        'info' => 'vt-badge--info',
        default => 'vt-badge--neutral',
    };
    ?>
    <section class="vt-card vt-empty-state vt-animate-in">
        <span class="vt-badge <?= $badgeClass ?>"><?= Security::escape($badgeLabel) ?></span>
        <h2 class="vt-card-title" style="margin-top:10px;font-size:17px;"><?= Security::escape($title) ?></h2>
        <p style="max-width:640px;margin:8px auto 0;font-size:13.5px;color:var(--vt-ink-2);">
            <strong>What this will provide:</strong> <?= Security::escape($whatItProvides) ?>
        </p>
        <p style="max-width:640px;margin:6px auto 0;font-size:13px;color:var(--vt-muted);">
            <strong>Required setup / phase:</strong> <?= Security::escape($whatIsRequired) ?>
        </p>
        <?php if ($whyUnavailable !== ''): ?>
            <p style="max-width:640px;margin:6px auto 0;font-size:12.5px;color:var(--vt-muted);">
                <?= Security::escape($whyUnavailable) ?>
            </p>
        <?php endif; ?>
        <div style="margin-top:14px;display:flex;gap:8px;justify-content:center;flex-wrap:wrap;">
            <a href="<?= Security::escape(MetaAdsSettings::sectionUrl('overview')) ?>" class="vt-btn vt-btn--secondary vt-btn--sm">Overview Dashboard</a>
            <a href="<?= Security::escape(MetaAdsSettings::sectionUrl('pixel')) ?>" class="vt-btn vt-btn--primary vt-btn--sm">Configure Pixel &amp; CAPI</a>
        </div>
    </section>
    <?php
}
