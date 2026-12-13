<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
AdminDemoPerms::denyIfCannot('meta');

require_once __DIR__ . '/fixtures/marketing_data.php';
require_once __DIR__ . '/components/nav.php';
require_once __DIR__ . '/components/kpi_card.php';
require_once __DIR__ . '/components/chart_card.php';
require_once __DIR__ . '/components/ai_widgets.php';
require_once __DIR__ . '/components/shell.php';

$navGroups = vt_meta_preview_navigation();
$validPages = [];
$pageTitles = [];
foreach ($navGroups as $group) {
    foreach ($group['items'] as $item) {
        $validPages[] = $item['slug'];
        $pageTitles[$item['slug']] = $item['label'];
    }
}

$requestedPage = isset($_GET['page']) && is_string($_GET['page']) ? trim($_GET['page']) : 'overview';
$activePage = in_array($requestedPage, $validPages, true) ? $requestedPage : 'overview';
$baseUrl = url_base();
$fixtures = vt_meta_preview_fixtures($baseUrl);

$ctx = [
    'pageTitle' => $pageTitles[$activePage] ?? 'Overview Dashboard',
    'activePage' => $activePage,
    'navGroups' => $navGroups,
    'metaInfo' => $fixtures['meta'],
    'baseUrl' => $baseUrl,
    'fixtures' => $fixtures,
];

vt_meta_render_shell_start($ctx);
require __DIR__ . '/pages/' . $activePage . '.php';
vt_meta_render_shell_end($ctx);
