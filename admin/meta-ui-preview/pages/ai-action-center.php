<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
/** @var array $fixtures */
$actions = $fixtures['action_center'];
?>
<div style="display:flex;flex-direction:column;gap:16px;">
    <?php vt_meta_render_state_banner('info', 'Temporary Prototype State', 'Accepting, postponing, rejecting, or completing actions updates only your current browser session. Nothing is written to the database.'); ?>

    <div class="vt-tabs" data-action-filter-tabs>
        <button type="button" class="vt-tab is-active" data-action-filter="all">All Actions</button>
        <button type="button" class="vt-tab" data-action-filter="today">Today's Recommended</button>
        <button type="button" class="vt-tab" data-action-filter="issues">High-Priority Issues</button>
        <button type="button" class="vt-tab" data-action-filter="opportunities">Opportunities</button>
        <button type="button" class="vt-tab" data-action-filter="completed">Completed</button>
        <button type="button" class="vt-tab" data-action-filter="postponed">Postponed</button>
        <button type="button" class="vt-tab" data-action-filter="rejected">Rejected</button>
    </div>

    <div class="vt-grid vt-grid--2" id="vt-action-list">
        <?php foreach ($actions as $act):
            $prioCls = match ($act['priority']) {
                'High' => 'vt-badge--danger',
                'Medium' => 'vt-badge--warn',
                default => 'vt-badge--neutral',
            };
            ?>
            <article class="vt-card vt-action-card" data-bucket="<?= Security::escape($act['bucket']) ?>" data-status="<?= Security::escape($act['status']) ?>">
                <div class="vt-card-head">
                    <div>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:6px;">
                            <span class="vt-badge <?= $prioCls ?>"><?= Security::escape($act['priority']) ?> Priority</span>
                            <span class="vt-badge vt-badge--info"><?= Security::escape($act['category']) ?></span>
                            <span class="vt-badge vt-badge--neutral" data-action-status-badge><?= Security::escape(ucfirst($act['status'])) ?></span>
                        </div>
                        <h3 class="vt-card-title"><?= Security::escape($act['title']) ?></h3>
                    </div>
                </div>
                <p style="margin:0 0 8px;font-size:13px;"><?= Security::escape($act['summary']) ?></p>
                <p style="margin:0 0 12px;font-size:12px;color:var(--vt-green);font-weight:600;">Expected Impact: <?= Security::escape($act['impact']) ?></p>
                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                    <button type="button" class="vt-btn vt-btn--primary vt-btn--sm" data-action-set="accepted">Accept</button>
                    <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-action-set="completed">Complete</button>
                    <button type="button" class="vt-btn vt-btn--secondary vt-btn--sm" data-action-set="postponed">Postpone</button>
                    <button type="button" class="vt-btn vt-btn--ghost vt-btn--sm" data-action-set="rejected">Reject</button>
                    <button type="button" class="vt-btn vt-btn--ghost vt-btn--sm" data-action-result>Add Result</button>
                    <button type="button" class="vt-btn vt-btn--ai vt-btn--sm" data-ai-trigger data-ai-title="Investigate: <?= Security::escape($act['title']) ?>" data-ai-context="<?= Security::escape($act['summary']) ?>">Investigate Further</button>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</div>
