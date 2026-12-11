<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/list-pagination.php';

AdminDemoPerms::denyIfCannot('marketing');
CartRecoveryTemplateSeeder::ensureDefaults();
$useDb = AdminPersistence::isAvailable() && CartRecoverySchema::ready();
$base = url_base() . '/admin/marketing/abandoned-carts';

$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$listPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$listPerPage = AdminServerList::perPageFromRequestWithOptions(
    isset($_GET['per_page']) ? (int) $_GET['per_page'] : null,
    [10, 25, 50],
    25
);
$sort = (string) ($_GET['sort'] ?? 'activity');
$dir = (string) ($_GET['dir'] ?? 'desc');
$filterKind = (string) ($_GET['kind'] ?? 'all');

$result = $useDb
    ? AbandonedCartListReadService::listPage($listPage, $listPerPage, $listQ, $filterKind, $sort, $dir)
    : [
        'kpis' => [
            'abandoned_count' => 0,
            'potential_merchandise_inr' => 0.0,
            'contacted_customers' => 0,
            'attributed_carts' => 0,
            'attributed_revenue_inr' => 0.0,
        ],
        'rows' => [],
        'total' => 0,
        'page' => 1,
        'per_page' => $listPerPage,
        'total_pages' => 1,
        'query_count' => 0,
    ];

admin_layout_start(['pageTitle' => 'Abandoned carts', 'activeAdminNav' => 'abandoned_carts']);
$pageHeading = 'Abandoned carts';
$pageDescription = 'Manual recovery for logged-in customers. Recovery is off until enabled under Marketing settings. WhatsApp opens compose — it does not confirm delivery.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
AdminPersistence::renderUnavailableAlert();
if ($useDb && !CartRecoverySettings::enabled()): ?>
    <div class="at-card mb-4 border-amber-300"><div class="at-card__body text-sm">
        <strong>Recovery is disabled.</strong> Enable it in
        <a class="underline font-semibold at-focusable" href="<?= Security::escape(url_base()) ?>/admin/marketing/index.php#cart-recovery">Marketing settings</a>
        before sending reminders.
    </div></div>
<?php endif;
$queryBase = array_filter([
    'q' => $listQ !== '' ? $listQ : null,
    'kind' => $filterKind !== 'all' ? $filterKind : null,
    'sort' => $sort !== 'activity' ? $sort : null,
    'dir' => strtolower($dir) !== 'desc' ? $dir : null,
]);
require APNI_TOKRI_ROOT . '/includes/partials/admin/abandoned-cart-list.php';
?>
<script src="<?= Security::escape(asset_url('assets/js/admin-cart-recovery.js')) ?>" defer></script>
<?php
admin_layout_end();