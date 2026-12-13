<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT')) { http_response_code(403); exit('Forbidden'); }
function vt_meta_render_shell_start(array $ctx): void
{
    $pageTitle = (string) ($ctx['pageTitle'] ?? 'Marketing Intelligence');
    $activePage = (string) ($ctx['activePage'] ?? 'overview');
    $navGroups = $ctx['navGroups'] ?? [];
    $metaInfo = $ctx['metaInfo'] ?? [];
    $baseUrl = (string) ($ctx['baseUrl'] ?? '');
    $previewAssets = rtrim($baseUrl, '/') . '/admin/meta-ui-preview/assets';
    $adminUser = AdminAuth::user();
    $cssFiles = ['marketing.css', 'components.css', 'dashboard.css', 'charts.css', 'ai-intelligence.css', 'animations.css', 'responsive.css'];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= Security::escape(Csrf::token()) ?>">
    <title><?= Security::escape($pageTitle) ?> · AI Marketing Intelligence — Veggie Tokri</title>
    <?php foreach ($cssFiles as $css): ?>
        <link rel="stylesheet" href="<?= Security::escape($previewAssets . '/css/' . $css) ?>">
    <?php endforeach; ?>
</head>
<body class="meta-marketing" data-active-page="<?= Security::escape($activePage) ?>">
    <div class="vt-proto-banner" role="region" aria-label="Prototype status">
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
            <span class="vt-proto-pill">PROTOTYPE · SAMPLE DATA</span>
            <span>Isolated UI preview for Veggie Tokri AI Marketing Intelligence. No live Meta API, AI API, or database writes are active.</span>
        </div>
        <a href="<?= Security::escape(rtrim($baseUrl, '/') . '/admin/dashboard.php') ?>" style="color:#fdebc8;font-weight:600;text-decoration:underline;">← Back to Veggie Tokri Admin</a>
    </div>

    <div class="vt-shell">
        <aside class="vt-sidebar" id="vt-sidebar" aria-label="Marketing intelligence navigation">
            <div class="vt-sidebar-brand">
                <img src="<?= Security::escape(rtrim($baseUrl, '/') . '/assets/images/logo.svg') ?>" alt="Veggie Tokri">
                <div class="vt-brand-text">
                    <span class="vt-brand-title">Veggie Tokri</span>
                    <span class="vt-brand-sub">AI Marketing Intelligence</span>
                </div>
            </div>
            <nav class="vt-nav-scroll">
                <?php vt_meta_render_nav($navGroups, $activePage); ?>
            </nav>
            <div class="vt-sidebar-foot">
                <span class="vt-sidebar-foot-text"><?= Security::escape($adminUser ? (string) $adminUser['name'] : 'Administrator') ?></span>
                <span class="vt-badge vt-badge--ai" style="font-size:10px;">Preview</span>
            </div>
        </aside>

        <div class="vt-backdrop" id="vt-backdrop" aria-hidden="true"></div>

        <div class="vt-main">
            <header class="vt-topbar">
                <div class="vt-topbar-left">
                    <button type="button" class="vt-icon-btn" id="vt-sidebar-toggle" aria-label="Toggle navigation" aria-expanded="true">
                        <?= vt_meta_icon('menu') ?>
                    </button>
                    <h1 class="vt-page-title"><?= Security::escape($pageTitle) ?></h1>
                </div>
                <div class="vt-topbar-actions">
                    <span class="vt-badge vt-badge--good" title="Simulated data synchronization status">
                        <span class="vt-dot vt-dot--good"></span> <?= Security::escape((string) ($metaInfo['sync_status_label'] ?? 'Sample Sync Ready')) ?>
                    </span>
                    <button type="button"
                            class="vt-btn vt-btn--ai vt-btn--sm"
                            data-ai-trigger
                            data-ai-title="AI Executive Brief"
                            data-ai-context="Summarize current Veggie Tokri marketing performance and top next steps.">
                        <?= vt_meta_icon('sparkles') ?> Ask Marketing AI
                    </button>
                    <a href="?page=meta-connections" class="vt-btn vt-btn--secondary vt-btn--sm">Setup Wizard</a>
                </div>
            </header>

            <main class="vt-content" id="vt-main-content">
    <?php
}

function vt_meta_render_shell_end(array $ctx): void
{
    $baseUrl = (string) ($ctx['baseUrl'] ?? '');
    $previewAssets = rtrim($baseUrl, '/') . '/admin/meta-ui-preview/assets';
    $fixturesJson = json_encode($ctx['fixtures'] ?? [], JSON_HEX_TAG | JSON_HEX_AMP);
    ?>
            </main>
        </div>
    </div>

    <!-- AI Analysis Drawer -->
    <aside class="vt-ai-drawer" id="vt-ai-drawer" aria-hidden="true" aria-label="AI Intelligence Panel">
        <div class="vt-ai-drawer-head">
            <div>
                <div style="font-size:11px;opacity:.85;text-transform:uppercase;letter-spacing:.06em;">Simulated AI Intelligence</div>
                <strong id="vt-ai-drawer-title" style="font-size:15px;">AI Analysis</strong>
            </div>
            <button type="button" class="vt-icon-btn" id="vt-ai-drawer-close" aria-label="Close AI panel">
                <?= vt_meta_icon('x') ?>
            </button>
        </div>
        <div class="vt-ai-drawer-body" id="vt-ai-drawer-body">
            <div class="vt-alert vt-alert--info">
                <span><strong>Prototype Simulation:</strong> Processing stages and responses below are simulated locally. Production will stream real backend AI job status.</span>
            </div>
            <div class="vt-ai-stages" id="vt-ai-stages"></div>
            <div id="vt-ai-output"></div>
        </div>
        <div class="vt-ai-drawer-foot">
            <form id="vt-ai-followup-form" style="display:flex;gap:8px;">
                <input type="text" class="vt-input" id="vt-ai-followup-input" placeholder="Ask a follow-up question (simulated)..." aria-label="Ask a follow-up question">
                <button type="submit" class="vt-btn vt-btn--ai">Send</button>
            </form>
        </div>
    </aside>

    <!-- Chart Expand Modal -->
    <div class="vt-modal-backdrop" id="vt-chart-modal" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="vt-chart-modal-title">
        <div class="vt-modal">
            <div class="vt-modal-head">
                <h3 class="vt-card-title" id="vt-chart-modal-title">Expanded Chart</h3>
                <button type="button" class="vt-icon-btn" id="vt-chart-modal-close" aria-label="Close modal"><?= vt_meta_icon('x') ?></button>
            </div>
            <div class="vt-modal-body">
                <canvas id="vt-chart-modal-canvas" height="320" style="width:100%;height:320px;"></canvas>
            </div>
        </div>
    </div>

    <div class="vt-toast-stack" id="vt-toast-stack" aria-live="polite"></div>

    <script type="application/json" id="vt-meta-fixtures"><?= $fixturesJson ?: '{}' ?></script>
    <script src="<?= Security::escape($previewAssets . '/js/animations.js') ?>"></script>
    <script src="<?= Security::escape($previewAssets . '/js/charts.js') ?>"></script>
    <script src="<?= Security::escape($previewAssets . '/js/ai-intelligence.js') ?>"></script>
    <script src="<?= Security::escape($previewAssets . '/js/dashboard.js') ?>"></script>
    <script src="<?= Security::escape($previewAssets . '/js/marketing.js') ?>"></script>
</body>
</html>
    <?php
}
