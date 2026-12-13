<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
function vt_meta_render_ai_brief(array $brief): void
{
    ?>
    <section class="vt-card vt-card--ai vt-animate-in">
        <div class="vt-card-head">
            <div>
                <span class="vt-badge vt-badge--ai"><?= vt_meta_icon('sparkles') ?> AI Executive Brief · Simulated</span>
                <h2 class="vt-card-title" style="margin-top:6px;"><?= Security::escape($brief['title'] ?? 'Executive Summary') ?></h2>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="button" class="vt-btn vt-btn--ai vt-btn--sm" data-ai-trigger data-ai-title="Deep Investigation: Overall Performance" data-ai-context="Run full multi-stage marketing intelligence analysis.">
                    Deep Investigation
                </button>
                <a href="?page=ask-ai" class="vt-btn vt-btn--secondary vt-btn--sm">Ask Follow-up</a>
            </div>
        </div>
        <p style="margin:0 0 10px;font-size:13.5px;"><?= Security::escape($brief['summary'] ?? '') ?></p>
        <div class="vt-grid vt-grid--3">
            <div class="vt-ai-block">
                <h4>Top Findings</h4>
                <ul>
                    <?php foreach (($brief['findings'] ?? []) as $item): ?>
                        <li><?= Security::escape($item) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <div class="vt-ai-block">
                <h4>Recommended Actions</h4>
                <ul>
                    <?php foreach (($brief['recommendations'] ?? []) as $item): ?>
                        <li><?= Security::escape($item) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <div class="vt-ai-block">
                <h4>Watchouts &amp; Success Criteria</h4>
                <p style="margin:0 0 6px;font-size:12.5px;"><strong>Risk:</strong> <?= Security::escape($brief['risks'] ?? '') ?></p>
                <p style="margin:0;font-size:12.5px;"><strong>Target:</strong> <?= Security::escape($brief['success_criteria'] ?? '') ?></p>
            </div>
        </div>
    </section>
    <?php
}

function vt_meta_render_recommendation_card(array $rec): void
{
    $action = (string) ($rec['recommendation'] ?? 'Continue');
    $badgeClass = match ($action) {
        'Consider scaling', 'Continue' => 'vt-badge--good',
        'Reduce budget', 'Replace creative', 'Improve landing page', 'Review audience', 'Retest' => 'vt-badge--warn',
        'Consider pausing' => 'vt-badge--danger',
        default => 'vt-badge--info',
    };
    ?>
    <article class="vt-card vt-animate-in">
        <div class="vt-card-head">
            <div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <span class="vt-badge <?= $badgeClass ?>"><?= Security::escape($action) ?></span>
                    <span class="vt-badge vt-badge--neutral">Confidence: <?= Security::escape((string) ($rec['confidence'] ?? 'Medium')) ?></span>
                </div>
                <h3 class="vt-card-title" style="margin-top:6px;"><?= Security::escape((string) ($rec['name'] ?? '')) ?></h3>
            </div>
            <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-open-meta-manager>
                <?= vt_meta_icon('external') ?> Open in Meta Ads Manager
            </button>
        </div>

        <p style="margin:0 0 10px;font-size:13px;"><strong>Why:</strong> <?= Security::escape((string) ($rec['why'] ?? '')) ?></p>

        <div class="vt-grid vt-grid--2" style="gap:12px;">
            <div class="vt-ai-block">
                <h4>Supporting Evidence</h4>
                <ul>
                    <?php foreach (($rec['evidence'] ?? []) as $ev): ?>
                        <li><?= Security::escape($ev) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <div class="vt-ai-block">
                <h4>Step-by-Step Execution</h4>
                <ul>
                    <?php foreach (($rec['steps'] ?? []) as $step): ?>
                        <li><?= Security::escape($step) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>

        <div style="margin-top:10px;display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;font-size:12.5px;color:var(--vt-muted);">
            <span><strong>Risks:</strong> <?= Security::escape((string) ($rec['risks'] ?? '')) ?></span>
            <span><strong>Success Criteria:</strong> <?= Security::escape((string) ($rec['success_criteria'] ?? '')) ?></span>
        </div>
    </article>
    <?php
}

function vt_meta_render_state_banner(string $type, string $title, string $message, string $actionLabel = '', string $actionHref = ''): void
{
    $cls = match ($type) {
        'warn' => 'vt-alert--warn',
        'danger' => 'vt-alert--danger',
        'good' => 'vt-alert--good',
        default => 'vt-alert--info',
    };
    ?>
    <div class="vt-alert <?= $cls ?>" role="status">
        <div>
            <strong><?= Security::escape($title) ?>:</strong>
            <span><?= Security::escape($message) ?></span>
        </div>
        <?php if ($actionLabel !== '' && $actionHref !== ''): ?>
            <a href="<?= Security::escape($actionHref) ?>" class="vt-btn vt-btn--secondary vt-btn--sm"><?= Security::escape($actionLabel) ?></a>
        <?php endif; ?>
    </div>
    <?php
}
