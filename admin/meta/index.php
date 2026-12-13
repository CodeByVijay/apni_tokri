<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('meta');
$useDb = AdminPersistence::isAvailable();
$metaSectionRaw = $_POST['section'] ?? $_GET['section'] ?? 'overview';
$metaSection = MetaAdsSettings::normalizeSection(is_string($metaSectionRaw) ? $metaSectionRaw : 'overview');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $action = isset($_POST['meta_action']) && is_string($_POST['meta_action'])
        ? $_POST['meta_action']
        : '';
    $channel = $_POST['channel'] ?? null;
    if ($action === 'reveal_channel_token') {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        if (!$useDb) {
            http_response_code(503);
            echo json_encode(['ok' => false, 'message' => 'Database persistence is unavailable.']);
            exit;
        }
        if (!in_array($channel, [MetaAdsSettings::WEBSITE, MetaAdsSettings::PARTNER], true)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'message' => 'Invalid channel.']);
            exit;
        }
        $cred = MetaAdsSettings::credential($channel);
        if ($cred['state'] !== MetaAdsSettings::TOKEN_STATE_CONFIGURED || !is_string($cred['value']) || $cred['value'] === '') {
            http_response_code(404);
            echo json_encode(['ok' => false, 'message' => 'No saved token is available for this channel.']);
            exit;
        }
        echo json_encode(['ok' => true, 'token' => $cred['value']]);
        exit;
    }
    $channelAction = in_array($action, ['save_channel', 'test_connection', 'remove_channel_token'], true);
    $redirectTo = $channelAction ? url_base() . '/admin/meta/index.php?page=pixel-capi' : MetaAdsSettings::sectionUrl($metaSection);

    if (!$useDb) {
        admin_flash_persistence_blocked('Meta Ads settings saved (demo).');
        header('Location: ' . $redirectTo, true, 302);
        exit;
    }

    $pdo = Database::pdo();
    try {
        if (!MetaCapi::dispatchLock($pdo, true, 6)) {
            $result = ['ok' => false, 'message' => 'A worker is sending an event. Try saving again shortly.'];
        } else {
            try {
                AppSettings::resetCache();
                $result = $channelAction && !in_array($channel, [MetaAdsSettings::WEBSITE, MetaAdsSettings::PARTNER], true)
                    ? ['ok' => false, 'message' => 'Choose a valid tracking portal.'] : match ($action) {
                    'save_channel' => MetaAdsSettings::saveChannel($channel, $_POST),
                    'test_connection' => MetaAdsSettings::testConnection($channel, $_POST),
                    'remove_channel_token' => MetaAdsSettings::removeChannelToken($channel, $_POST),
                    'save_pixel' => MetaAdsSettings::savePixelFromPost($_POST),
                    'save_capi' => MetaAdsSettings::saveCapiFromPost($_POST),
                    'clear_token' => MetaAdsSettings::clearAccessToken($_POST),
                    'disable_tracking' => MetaAdsSettings::disableTracking(),
                    default => ['ok' => false, 'message' => 'Unknown Meta settings action.'],
                };
            } finally {
                MetaCapi::dispatchLock($pdo, false);
            }
        }
    } catch (Throwable $e) {
        $result = ['ok' => false, 'message' => 'Settings could not be saved. Check the database and encryption configuration.'];
    }

    if (!empty($result['ok'])) {
        if (!empty($result['changed']) && is_array($result['changed'])) {
            AuditLog::write('meta.settings.save', 'settings', null, [
                'action' => $action,
                'keys' => implode(',', $result['changed']),
            ]);
        }
        admin_flash_set((string) ($result['message'] ?? 'Saved.'));
    } else {
        admin_flash_set((string) ($result['message'] ?? 'Could not save Meta Ads settings.'), 'error');
        $_SESSION['meta_form_errors'] = is_array($result['errors'] ?? null) ? $result['errors'] : [];
        $_SESSION['meta_form_channel'] = $channelAction && is_string($channel) ? $channel : MetaAdsSettings::WEBSITE;
        $fields = ['tracking_mode', 'pixel_enabled', 'capi_enabled'];
        $_SESSION['meta_form_post'] = [];
        foreach ($fields as $field) {
            if (isset($_POST[$field]) && is_string($_POST[$field])) {
                $_SESSION['meta_form_post'][$field] = substr(trim($_POST[$field]), 0, 40);
            }
        }
    }
    header('Location: ' . $redirectTo, true, 302);
    exit;
}

$metaErrors = is_array($_SESSION['meta_form_errors'] ?? null) ? $_SESSION['meta_form_errors'] : [];
$metaPosted = is_array($_SESSION['meta_form_post'] ?? null) ? $_SESSION['meta_form_post'] : [];
$metaErrorChannel = $_SESSION['meta_form_channel'] ?? MetaAdsSettings::WEBSITE;
unset($_SESSION['meta_form_errors'], $_SESSION['meta_form_post'], $_SESSION['meta_form_channel']);

$metaForm = MetaAdsSettings::adminFormState();
if ($metaPosted !== [] && $metaErrorChannel === MetaAdsSettings::WEBSITE) {
    $metaForm = array_merge($metaForm, array_intersect_key($metaPosted, $metaForm));
}
$metaStatus = MetaAdsSettings::statusSummary();

admin_layout_start(['pageTitle' => 'Marketing Intelligence', 'activeAdminNav' => 'meta']);
AdminPersistence::renderUnavailableAlert();

require_once APNI_TOKRI_ROOT . '/admin/meta/components/nav.php';
require_once APNI_TOKRI_ROOT . '/admin/meta/components/state_card.php';
require_once APNI_TOKRI_ROOT . '/admin/meta/components/kpi_card.php';

$navGroups = vt_meta_mod_navigation();
$validPages = [];
$pageTitles = [];
foreach ($navGroups as $grp) {
    foreach ($grp['items'] as $it) {
        $validPages[] = $it['slug'];
        $pageTitles[$it['slug']] = $it['label'];
    }
}

$requestedPage = isset($_GET['page']) && is_string($_GET['page']) ? trim($_GET['page']) : '';
if ($requestedPage !== '' && in_array($requestedPage, $validPages, true)) {
    $activePage = $requestedPage;
} else {
    $activePage = match ($metaSection) {
        'pixel', 'capi' => 'pixel-capi',
        'status' => 'diagnostics',
        default => 'overview',
    };
}
$activeTitle = $pageTitles[$activePage] ?? 'Overview Dashboard';
$metaCssBase = url_base() . '/assets/css/meta';
$metaJsBase = url_base() . '/assets/js/meta';
foreach (['marketing.css', 'components.css', 'dashboard.css', 'charts.css', 'animations.css', 'responsive.css'] as $cssFile): ?>
    <link rel="stylesheet" href="<?= Security::escape($metaCssBase . '/' . $cssFile) ?>">
<?php endforeach; ?>

<?php
$brandName = class_exists('AppSettings') ? (string) AppSettings::get('site.name', 'Veggie Tokri') : 'Veggie Tokri';
$brandLogo = asset_url('assets/images/logo.svg');
$reportApiUrl = url_base() . '/admin/meta/ajax/website-report.php';
$marketingApiUrl = url_base() . '/admin/meta/ajax/marketing-api.php';
$kpiApiUrl = url_base() . '/admin/meta/ajax/kpi-report.php';
$financeApiUrl = url_base() . '/admin/meta/ajax/finance-report.php';
$aiApiUrl = url_base() . '/admin/meta/ajax/ai-foundation.php';
$campaignAiApiUrl = url_base() . '/admin/meta/ajax/campaign-intelligence.php';
$websiteSettingsUrl = url_base() . '/admin/meta/index.php?page=website-settings';
$websiteReady = class_exists('WebsiteAnalytics') && WebsiteAnalytics::ready();
$marketingLoad = APNI_TOKRI_ROOT . '/includes/meta/marketing/load.php';
$marketingReportsFile = APNI_TOKRI_ROOT . '/includes/meta/marketing/reports.php';
if (is_file($marketingLoad) && is_file($marketingReportsFile)) {
    require_once $marketingLoad;
    require_once $marketingReportsFile;
}
$marketingReady = class_exists('MetaMarketingSettings') && MetaMarketingSettings::ready();
?>
<div class="meta-marketing"
     data-active-page="<?= Security::escape($activePage) ?>"
     data-report-url="<?= Security::escape($reportApiUrl) ?>"
     data-marketing-url="<?= Security::escape($marketingApiUrl) ?>"
     data-kpi-url="<?= Security::escape($kpiApiUrl) ?>"
     data-finance-url="<?= Security::escape($financeApiUrl) ?>"
     data-ai-url="<?= Security::escape($aiApiUrl) ?>"
     data-campaign-ai-url="<?= Security::escape($campaignAiApiUrl) ?>"
     data-settings-url="<?= Security::escape($websiteSettingsUrl) ?>"
     data-website-ready="<?= $websiteReady ? '1' : '0' ?>"
     data-marketing-ready="<?= $marketingReady ? '1' : '0' ?>"
     data-csrf-token="<?= Security::escape(Csrf::token()) ?>">
    <div class="vt-mod-frame">
        <aside class="vt-mod-rail" id="vt-mod-rail" aria-label="Marketing Intelligence sections">
            <div class="vt-rail-head">
                <div class="vt-rail-brand">
                    <img src="<?= Security::escape($brandLogo) ?>" alt="<?= Security::escape($brandName) ?>" class="vt-rail-logo">
                    <div class="vt-rail-brand-text">
                        <span class="vt-rail-title"><?= Security::escape($brandName) ?></span>
                        <span class="vt-rail-subtitle">Marketing Intelligence</span>
                    </div>
                </div>
                <button type="button" class="vt-rail-toggle" id="vt-rail-toggle" aria-expanded="true" aria-label="Collapse module navigation" title="Collapse / expand sidebar">
                    <?= vt_meta_mod_icon('panel-left') ?>
                </button>
            </div>
            <nav class="vt-nav-scroll">
                <?php foreach ($navGroups as $group): ?>
                    <div class="vt-nav-group" data-nav-group="<?= Security::escape($group['id']) ?>">
                        <button type="button" class="vt-nav-group-btn" aria-expanded="true">
                            <span><?= Security::escape($group['label']) ?></span>
                            <?= vt_meta_mod_icon('chevron-down') ?>
                        </button>
                        <div class="vt-nav-items">
                            <?php foreach ($group['items'] as $item):
                                $isActive = $item['slug'] === $activePage;
                                ?>
                                <a href="<?= Security::escape($item['href']) ?>"
                                   class="vt-nav-link<?= $isActive ? ' is-active' : '' ?>"
                                   title="<?= Security::escape($item['label']) ?>"
                                   <?= $isActive ? 'aria-current="page"' : '' ?>>
                                    <span class="vt-nav-icon"><?= vt_meta_mod_icon($item['icon']) ?></span>
                                    <span class="vt-nav-label"><?= Security::escape($item['label']) ?></span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </nav>
            <div class="vt-rail-foot">
                <a href="<?= Security::escape(url_base() . '/admin/dashboard.php') ?>" class="vt-rail-back" title="Back to Admin">
                    <span class="vt-nav-icon">←</span>
                    <span class="vt-rail-back-text">Back to Admin</span>
                </a>
            </div>
        </aside>

        <div class="vt-mod-backdrop" id="vt-mod-backdrop" aria-hidden="true"></div>

        <div class="vt-mod-main">
            <header class="vt-mod-header">
                <div class="vt-mod-header-left">
                    <button type="button" class="vt-mobile-rail-btn" id="vt-mobile-rail-btn" aria-expanded="false" aria-controls="vt-mod-rail" aria-label="Open module menu">
                        <?= vt_meta_mod_icon('menu') ?>
                    </button>
                    <div class="vt-mod-title-wrap">
                        <h2 class="vt-mod-title"><?= Security::escape($activeTitle === 'Overview Dashboard' ? 'Marketing Overview' : $activeTitle) ?></h2>
                        <p class="vt-mod-sub">Veggie Tokri Marketing Intelligence &amp; Tracking Workspace</p>
                    </div>
                </div>
                <div class="vt-mod-header-actions">
                    <span class="vt-badge <?= !empty($metaStatus['pixel_ready']) ? 'vt-badge--good' : 'vt-badge--warn' ?>">
                        <span class="vt-status-dot" aria-hidden="true"></span>
                        Website Pixel · <?= !empty($metaStatus['pixel_ready']) ? 'Ready' : 'Setup' ?>
                    </span>
                    <span class="vt-badge <?= !empty($metaStatus['capi_ready']) ? 'vt-badge--good' : 'vt-badge--warn' ?>">
                        <span class="vt-status-dot" aria-hidden="true"></span>
                        Website CAPI · <?= !empty($metaStatus['capi_ready']) ? 'Ready' : 'Setup' ?>
                    </span>
                </div>
            </header>

            <?php
            $directPages = ['overview', 'pixel-capi', 'website-settings', 'diagnostics', 'campaigns', 'ad-sets', 'ads', 'placements', 'funnel', 'orders', 'products', 'audience', 'profitability', 'retention', 'partner-acquisition', 'budget-forecasting', 'meta-connections', 'ai-providers', 'ai-settings', 'ai-action-center', 'ask-ai', 'ai-automation', 'ai-usage'];
            $pageFile = in_array($activePage, $directPages, true) ? $activePage : 'under-development';
            require APNI_TOKRI_ROOT . '/admin/meta/pages/' . $pageFile . '.php';
            ?>
        </div>
    </div>
</div>

<script src="<?= Security::escape($metaJsBase . '/animations.js') ?>"></script>
<script src="<?= Security::escape($metaJsBase . '/charts.js') ?>"></script>
<script src="<?= Security::escape($metaJsBase . '/reports.js') ?>"></script>
<script src="<?= Security::escape($metaJsBase . '/kpi-dashboard.js') ?>"></script>
<script src="<?= Security::escape($metaJsBase . '/finance-dashboard.js') ?>"></script>
<script src="<?= Security::escape($metaJsBase . '/ai-workspace.js') ?>"></script>
<script src="<?= Security::escape($metaJsBase . '/marketing-api.js') ?>"></script>
<script src="<?= Security::escape($metaJsBase . '/marketing.js') ?>"></script>
<?php
admin_layout_end();
