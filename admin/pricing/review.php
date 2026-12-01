<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/list-pagination.php';

AdminDemoPerms::denyIfCannot('pricing');

$useDb = Install::isSchemaReady() && AdminAuth::check();
$self = url_base() . '/admin/pricing/review.php';
$adminId = $useDb ? (int) AdminAuth::id() : 0;
$canPublish = $useDb && Permission::can('pricing.publish');

/* Filter state — preserved across every POST redirect. */
$fQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$fCat = isset($_GET['cat']) ? (int) $_GET['cat'] : 0;
$fMaterial = isset($_GET['material']) ? (int) $_GET['material'] : 0;
$fDirection = in_array($_GET['direction'] ?? '', ['increase', 'decrease', 'unchanged'], true) ? (string) $_GET['direction'] : '';
$fStatus = isset(PricingReview::STATUSES[(string) ($_GET['status'] ?? '')]) ? (string) $_GET['status'] : '';
$fErrOnly = !empty($_GET['err']) ? 1 : 0;
$fPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$fPerPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    if (!$useDb) {
        admin_flash_persistence_blocked('Review action (demo UI only).');
        header('Location: ' . $self, true, 302);
        exit;
    }
    $action = (string) ($_POST['review_action'] ?? '');
    // Rebuild filters from the submitted form so redirects preserve the admin's view.
    $postKeep = array_filter([
        'q' => trim((string) ($_POST['q'] ?? '')) !== '' ? trim((string) $_POST['q']) : null,
        'cat' => (int) ($_POST['cat'] ?? 0) > 0 ? (int) $_POST['cat'] : null,
        'material' => (int) ($_POST['material'] ?? 0) > 0 ? (int) $_POST['material'] : null,
        'direction' => in_array($_POST['direction'] ?? '', ['increase', 'decrease', 'unchanged'], true) ? (string) $_POST['direction'] : null,
        'status' => isset(PricingReview::STATUSES[(string) ($_POST['status'] ?? '')]) ? (string) $_POST['status'] : null,
        'err' => !empty($_POST['err']) ? '1' : null,
        'page' => (int) ($_POST['page'] ?? 0) > 1 ? (int) $_POST['page'] : null,
        'per_page' => (int) ($_POST['per_page'] ?? 0) > 0 ? (int) $_POST['per_page'] : null,
    ], static fn ($v): bool => $v !== null && $v !== '');
    $redirect = $self . ($postKeep !== [] ? '?' . http_build_query($postKeep) : '') . '#at-review-list';

    if ($action === 'calculate') {
        $scope = (string) ($_POST['scope'] ?? 'all');
        $done = 0;
        $errors = 0;
        if ($scope === 'all') {
            $r = PricingReview::calculateScope('all', 0, $adminId);
            $done = $r['calc']['summary']['variants'] ?? 0;
            $errors = $r['calc']['summary']['errors'] ?? 0;
        } elseif ($scope === 'category') {
            $r = PricingReview::calculateScope('category', (int) ($_POST['scope_category'] ?? 0), $adminId);
            $done = $r['calc']['summary']['variants'] ?? 0;
            $errors = $r['calc']['summary']['errors'] ?? 0;
        } elseif ($scope === 'material') {
            $r = PricingReview::calculateScope('material', (int) ($_POST['scope_material'] ?? 0), $adminId);
            $done = $r['calc']['summary']['variants'] ?? 0;
            $errors = $r['calc']['summary']['errors'] ?? 0;
        } elseif ($scope === 'products') {
            $ids = array_filter(array_map('intval', (array) ($_POST['scope_products'] ?? [])));
            foreach ($ids as $pid) {
                $r = PricingReview::calculateProduct($pid, $adminId);
                $done += $r['calc']['summary']['variants'] ?? 0;
                $errors += $r['calc']['summary']['errors'] ?? 0;
            }
        }
        if ($done > 0) {
            $msg = $done . ' variant' . ($done === 1 ? '' : 's') . ' calculated.';
            if ($errors > 0) {
                $msg .= ' ' . $errors . ' need' . ($errors === 1 ? 's' : '') . ' configuration.';
            }
            admin_flash_set($msg);
        } else {
            admin_flash_set('No configured variants found for that scope.', 'error');
        }
        header('Location: ' . $redirect, true, 302);
        exit;
    }

    if ($action === 'custom' || $action === 'sale_resolution' || str_starts_with($action, 'decide_')) {
        $sid = (int) ($_POST['suggestion_id'] ?? 0);
        $decision = str_starts_with($action, 'decide_') ? substr($action, 7) : $action;
        $result = PricingReview::decide($sid, $decision, $_POST, $adminId);
        if (!empty($result['ok'])) {
            admin_flash_set((string) ($result['message'] ?? 'Saved.'));
        } else {
            admin_flash_set(implode(' ', $result['errors'] ?? ['Action failed.']), 'error');
        }
        header('Location: ' . $redirect, true, 302);
        exit;
    }

    if ($action === 'bulk') {
        $ids = array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])));
        $bulkAction = (string) ($_POST['bulk_action'] ?? '');
        if ($ids === [] || !in_array($bulkAction, ['accept', 'reject', 'undo'], true)) {
            admin_flash_set('Select rows and choose a valid bulk action.', 'error');
        } else {
            $r = PricingReview::bulkDecide($ids, $bulkAction, $adminId);
            $msg = $r['done'] . ' row' . ($r['done'] === 1 ? '' : 's') . ' updated.';
            if ($r['failed'] > 0) {
                $msg .= ' ' . $r['failed'] . ' skipped' . ($r['error'] !== null ? ' — ' . $r['error'] : '.');
                admin_flash_set($msg, 'error');
            } else {
                admin_flash_set($msg);
            }
        }
        header('Location: ' . $redirect, true, 302);
        exit;
    }

    if ($action === 'publish') {
        $ids = array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])));
        $r = PricingReview::publish($ids, $adminId);
        if ($r['ok']) {
            admin_flash_set((string) $r['message']);
        } else {
            admin_flash_set((string) $r['message'] . ' ' . implode(' ', array_slice($r['errors'], 0, 4)), 'error');
        }
        header('Location: ' . $redirect, true, 302);
        exit;
    }

    admin_flash_set('Unknown action.', 'error');
    header('Location: ' . $redirect, true, 302);
    exit;
}

/* ------------------------------------------------------------- data */

$categories = $useDb ? PricingMarginAdmin::categoriesWithMargin() : [];
$materials = $useDb ? RawMaterialRepository::listAll() : [];
$allProducts = $useDb ? ProductRepository::adminList() : [];

$list = $useDb ? PricingReview::listLatest([
    'q' => $fQ,
    'cat' => $fCat,
    'material' => $fMaterial,
    'direction' => $fDirection,
    'status' => $fStatus,
    'error_only' => $fErrOnly,
    'page' => $fPage,
    'per_page' => $fPerPage,
]) : ['rows' => [], 'total' => 0];
$summary = $useDb ? PricingReview::summaryCounts() : [
    'total' => 0, 'increase' => 0, 'decrease' => 0, 'unchanged' => 0,
    'errors' => 0, 'pending_review' => 0, 'ready' => 0, 'applied' => 0,
];
$covPage = max(1, (int) ($_GET['cov_page'] ?? 1));
$coverage = $useDb ? PricingCalculator::configurationCoverage($covPage, 10) : [
    'total' => 0, 'configured' => 0, 'partial' => 0, 'not_configured' => 0,
    'error_variants' => 0, 'worklist' => [], 'worklist_total' => 0,
];

$queryBase = array_filter([
    'q' => $fQ !== '' ? $fQ : null,
    'cat' => $fCat > 0 ? $fCat : null,
    'material' => $fMaterial > 0 ? $fMaterial : null,
    'direction' => $fDirection !== '' ? $fDirection : null,
    'status' => $fStatus !== '' ? $fStatus : null,
    'err' => $fErrOnly ? '1' : null,
]);

$fmtMoney = static fn ($v): string => $v === null ? '—' : '₹' . number_format((float) $v, 2);
$fmtPct = static fn ($v): string => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') . '%';

admin_layout_start(['pageTitle' => 'Review prices', 'activeAdminNav' => 'pricing']);
$pageHeading = 'Review prices';
$pageDescription = 'Calculate suggested selling prices, review them here or in product details, then publish approved prices with Save Prices. Nothing changes on the live website until you save.';
$breadcrumbs = [
    ['label' => 'Catalogue'],
    ['label' => 'Pricing management'],
    ['label' => 'Review prices'],
];
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

$pricingTab = 'review';
require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-nav.php';
?>

<form method="post" class="at-admin-card mb-4">
    <div class="at-admin-card__body flex flex-wrap items-end gap-3">
        <?= Csrf::field() ?>
        <input type="hidden" name="review_action" value="calculate">
        <div class="min-w-[12rem]">
            <label class="at-label" for="scope">Calculate prices for</label>
            <select id="scope" name="scope" class="at-select at-focusable" data-at-review-scope>
                <option value="all">All configured products</option>
                <option value="category">Selected category</option>
                <option value="material">Products using a raw material</option>
                <option value="products">Selected products</option>
            </select>
        </div>
        <div data-at-scope-pane="category" hidden>
            <label class="at-label" for="scope_category">Category</label>
            <select id="scope_category" name="scope_category" class="at-select at-focusable">
                <?php foreach ($categories as $c): ?>
                    <option value="<?= (int) $c['id'] ?>"><?= Security::escape((string) $c['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div data-at-scope-pane="material" hidden>
            <label class="at-label" for="scope_material">Raw material</label>
            <select id="scope_material" name="scope_material" class="at-select at-focusable">
                <?php foreach ($materials as $m): ?>
                    <option value="<?= (int) $m['id'] ?>"><?= Security::escape((string) $m['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div data-at-scope-pane="products" hidden>
            <label class="at-label" for="scope_products">Products</label>
            <select id="scope_products" name="scope_products[]" class="at-select at-focusable" multiple size="4" style="min-width:14rem">
                <?php foreach ($allProducts as $p): ?>
                    <option value="<?= (int) $p['id'] ?>"><?= Security::escape((string) $p['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="at-btn at-btn--primary at-focusable">Calculate prices</button>
    </div>
</form>

<?php if ($summary['total'] > 0): ?>
<div class="at-admin-card mb-4">
    <div class="at-admin-card__body">
        <p class="text-sm m-0">
            <strong><?= (int) $summary['total'] ?></strong> variants ·
            <span style="color:var(--at-danger)"><?= (int) $summary['increase'] ?> increases</span> ·
            <span style="color:var(--at-success,#15803d)"><?= (int) $summary['decrease'] ?> decreases</span> ·
            <?= (int) $summary['unchanged'] ?> unchanged ·
            <?= (int) $summary['errors'] ?> need correction ·
            <?= (int) $summary['pending_review'] ?> pending review ·
            <strong><?= (int) $summary['ready'] ?> ready to save</strong>
        </p>
    </div>
</div>
<?php endif; ?>

<?php if ($coverage['total'] > 0): ?>
<div class="at-admin-card mb-4">
    <div class="at-admin-card__body">
        <p class="text-sm m-0">
            Product setup progress:
            <span style="color:var(--at-success,#15803d)"><?= (int) $coverage['configured'] ?> ready for pricing</span> ·
            <?= (int) $coverage['partial'] ?> need corrections ·
            <strong><?= (int) $coverage['not_configured'] ?> not set up yet</strong>
            (<?= (int) $coverage['total'] ?> products total)
        </p>
        <?php if ($coverage['not_configured'] > 0): ?>
        <details class="mt-2">
            <summary class="at-focusable text-sm" style="cursor:pointer">Products not set up yet (<?= (int) $coverage['worklist_total'] ?>) — these never produce price suggestions</summary>
            <div class="at-admin-table-wrap mt-2">
            <table class="at-admin-table at-admin-table--cards">
                <thead><tr><th>Product</th><th>Category</th><th class="at-num">Variants</th><th>Status</th><th class="at-actions">Action</th></tr></thead>
                <tbody>
                <?php foreach ((array) $coverage['worklist'] as $wp): ?>
                    <tr>
                        <td data-label="Product"><?= Security::escape((string) $wp['name']) ?></td>
                        <td data-label="Category"><?= Security::escape((string) ($wp['category_name'] ?? '—')) ?></td>
                        <td data-label="Variants" class="at-num"><?= (int) $wp['variant_count'] ?></td>
                        <td data-label="Status"><span class="at-status at-status--neutral">Not configured</span></td>
                        <td data-label="Action" class="at-actions">
                            <a href="<?= Security::escape(url_base()) ?>/admin/products/edit.php?id=<?= (int) $wp['id'] ?>#pricing" class="at-btn at-btn--sm at-btn--secondary at-focusable">Set up cost</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php
            $covPages = max(1, (int) ceil($coverage['worklist_total'] / 10));
            if ($covPages > 1):
            ?>
            <div class="flex gap-2 mt-2 text-sm items-center">
                <?php if ($covPage > 1): ?>
                    <a class="at-btn at-btn--sm at-btn--ghost at-focusable" href="<?= Security::escape(url_base() . '/admin/pricing/review.php?' . http_build_query(array_merge($queryBase, ['cov_page' => $covPage - 1]))) ?>">← Previous</a>
                <?php endif; ?>
                <span>Page <?= (int) $covPage ?> of <?= $covPages ?></span>
                <?php if ($covPage < $covPages): ?>
                    <a class="at-btn at-btn--sm at-btn--ghost at-focusable" href="<?= Security::escape(url_base() . '/admin/pricing/review.php?' . http_build_query(array_merge($queryBase, ['cov_page' => $covPage + 1]))) ?>">Next →</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </details>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<form method="get" class="at-admin-card mb-4">
    <div class="at-admin-card__body flex flex-wrap gap-3 items-end">
        <div class="flex-1 min-w-[10rem]">
            <label class="at-label" for="q">Search</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($fQ) ?>" placeholder="Product, variant or SKU">
        </div>
        <details class="w-full"<?= $fCat > 0 || $fMaterial > 0 || $fDirection !== '' || $fStatus !== '' || $fErrOnly ? ' open' : '' ?>>
            <summary class="text-sm underline cursor-pointer mb-2">More filters</summary>
        <div>
            <label class="at-label" for="cat">Category</label>
            <select id="cat" name="cat" class="at-select at-focusable">
                <option value="0">All</option>
                <?php foreach ($categories as $c): ?>
                    <option value="<?= (int) $c['id'] ?>"<?= $fCat === (int) $c['id'] ? ' selected' : '' ?>><?= Security::escape((string) $c['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="at-label" for="material">Raw material</label>
            <select id="material" name="material" class="at-select at-focusable">
                <option value="0">All</option>
                <?php foreach ($materials as $m): ?>
                    <option value="<?= (int) $m['id'] ?>"<?= $fMaterial === (int) $m['id'] ? ' selected' : '' ?>><?= Security::escape((string) $m['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="at-label" for="direction">Price direction</label>
            <select id="direction" name="direction" class="at-select at-focusable">
                <option value="">All</option>
                <option value="increase"<?= $fDirection === 'increase' ? ' selected' : '' ?>>Increase</option>
                <option value="decrease"<?= $fDirection === 'decrease' ? ' selected' : '' ?>>Decrease</option>
                <option value="unchanged"<?= $fDirection === 'unchanged' ? ' selected' : '' ?>>Unchanged</option>
            </select>
        </div>
        <div>
            <label class="at-label" for="status">Review status</label>
            <select id="status" name="status" class="at-select at-focusable">
                <option value="">All</option>
                <?php foreach (PricingReview::STATUSES as $stKey => $stLabel): ?>
                    <option value="<?= Security::escape($stKey) ?>"<?= $fStatus === $stKey ? ' selected' : '' ?>><?= Security::escape($stLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <label class="flex items-center gap-2 text-sm mb-2">
            <input type="checkbox" name="err" value="1" class="at-focusable"<?= $fErrOnly ? ' checked' : '' ?>>
            Needing correction only
        </label>
        </details>
        <input type="hidden" name="per_page" value="<?= (int) $fPerPage ?>">
        <button type="submit" class="at-btn at-btn--secondary at-focusable">Filter</button>
    </div>
</form>

<div class="at-admin-card mb-4" id="at-review-list">
    <div class="at-admin-card__body space-y-3">
        <p class="text-xs at-muted mb-2">Accept — use the suggested price · Reject — keep the current price · Custom price — enter your own price. <strong>Accepting never changes the website</strong> — only Save Prices publishes approved prices.</p>
<div class="at-admin-table-wrap">
            <table class="at-admin-table at-admin-table--cards at-pricing-review-table">
                <thead><tr>
                    <th scope="col"><span class="sr-only">Select</span></th>
                    <th scope="col">Product / Variant</th>
                    <th scope="col" class="text-right">Current price</th>
                    <th scope="col" class="text-right">Total cost</th>
                    <th scope="col" class="text-right">Suggested price</th>
                    <th scope="col" class="text-right">Target margin</th>
                    <th scope="col" class="text-right">Difference</th>
                    <th scope="col" class="is-actions">Actions</th>
                </tr></thead>
                <tbody>
                <?php
                $reviewRows = $list['rows'];
                $reviewContext = 'central';
                $reviewMoney = $fmtMoney;
                $reviewPct = $fmtPct;
                $reviewQueryBase = $queryBase;
                $reviewPage = $fPage;
                $reviewPerPage = $fPerPage;
                require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-review-table-rows.php';
                if ($list['rows'] === []) {
                    echo '<tr><td colspan="8"><p class="at-pricing-empty m-0">No suggestions yet — use Calculate prices above.</p></td></tr>';
                }
                ?>
                </tbody>
            </table>
        </div>

        <form method="post" id="at-review-bulk-form" class="at-pricing-review-bulk">
            <?= Csrf::field() ?>
            <?php foreach ($queryBase as $qk => $qv): ?>
                <input type="hidden" name="<?= Security::escape((string) $qk) ?>" value="<?= Security::escape((string) $qv) ?>">
            <?php endforeach; ?>
            <input type="hidden" name="page" value="<?= (int) $fPage ?>">
            <input type="hidden" name="per_page" value="<?= (int) $fPerPage ?>">
            <input type="hidden" name="review_action" value="bulk" data-at-review-action-input data-publish-value="publish">
            <div class="at-pricing-review-bulk__row at-pricing-review-bulk__row--select">
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" class="at-focusable" data-at-review-check-all>
                    Select all on this page
                </label>
                <span class="text-sm at-muted" data-at-review-count role="status" aria-live="polite">0 selected</span>
            </div>
            <div class="at-pricing-review-bulk__row at-pricing-review-bulk__row--actions">
                <button type="submit" name="bulk_action" value="accept" class="at-btn at-btn--secondary at-focusable" data-at-bulk-submit="accept" disabled>Accept selected</button>
                <button type="submit" name="bulk_action" value="reject" class="at-btn at-btn--ghost at-focusable" data-at-bulk-submit="reject" disabled>Reject selected</button>
                <button type="submit" name="bulk_action" value="undo" class="at-btn at-btn--ghost at-focusable" data-at-bulk-submit="undo" disabled>Clear decisions</button>
                <?php if ($canPublish): ?>
                    <button type="button" class="at-btn at-btn--primary at-focusable" data-at-review-save disabled>Save selected prices…</button>
                <?php endif; ?>
            </div>
            <p class="text-xs at-muted m-0 mt-2">Bulk actions apply only to the rows you ticked. Accepting never changes live prices — use Save selected prices to publish accepted and custom prices.</p>
        </form>

        <?php admin_list_pagination(
            $fPage, (int) $list['total'], $fPerPage,
            $queryBase, $self . '#at-review-list', AdminServerList::PER_PAGE_OPTIONS,
            'suggestions', true, true
        ); ?>
    </div>
</div>

<?php if ($canPublish): ?>
<div id="at-review-save-modal" class="at-modal-backdrop" aria-hidden="true" role="presentation">
    <div class="at-modal" role="dialog" aria-modal="true" aria-labelledby="at-review-save-title">
        <div class="at-modal__header">
            <h2 id="at-review-save-title" class="at-modal__title">Save approved prices?</h2>
            <button type="button" class="at-close at-focusable" data-at-review-save-close aria-label="Close"><span aria-hidden="true">×</span></button>
        </div>
        <div class="at-modal__body space-y-2">
            <p class="text-sm" data-at-review-save-summary></p>
            <ul class="text-sm at-muted max-h-48 overflow-y-auto list-disc pl-5 space-y-1" data-at-review-save-list></ul>
            <p class="text-sm" style="color:var(--at-danger)">These changes will update selling prices on the live website.</p>
        </div>
        <div class="at-modal__footer flex gap-2">
            <button type="button" class="at-btn at-btn--ghost at-focusable" data-at-review-save-close>Cancel</button>
            <button type="button" class="at-btn at-btn--primary at-focusable" data-at-review-save-confirm>Confirm &amp; save</button>
        </div>
    </div>
</div>
<?php endif; ?>

<?php admin_layout_end(); ?>
