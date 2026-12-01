<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/list-pagination.php';

AdminDemoPerms::denyIfCannot('pricing');

$useDb = Install::isSchemaReady() && AdminAuth::check();
$self = url_base() . '/admin/pricing/margins.php';
$adminId = $useDb ? (int) AdminAuth::id() : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    if ($useDb) {
        $action = (string) ($_POST['margin_action'] ?? '');
        $result = ['ok' => false, 'errors' => ['form' => 'Unknown action.'], 'message' => 'Unknown action.'];
        if ($action === 'save_global') {
            $result = PricingMarginAdmin::saveGlobalMargin($_POST);
        } elseif ($action === 'save_category') {
            $result = PricingMarginAdmin::saveCategoryMargin(
                (int) ($_POST['category_id'] ?? 0),
                (string) ($_POST['margin_pct'] ?? ''),
                $adminId
            );
        } elseif ($action === 'save_product') {
            $result = PricingMarginAdmin::saveProductMargin(
                (int) ($_POST['product_id'] ?? 0),
                (string) ($_POST['margin_pct'] ?? ''),
                $adminId
            );
        } elseif ($action === 'bulk') {
            $result = PricingMarginAdmin::bulkApply($_POST, $adminId);
        } elseif ($action === 'save_rounding') {
            $result = PricingCalculator::saveRoundingMode((string) ($_POST['rounding_mode'] ?? ''));
        }
        if ($result['ok']) {
            admin_flash_set((string) ($result['message'] ?? 'Margin saved.'));
        } else {
            admin_flash_set(implode(' ', $result['errors'] ?? ['Save failed.']), 'error');
        }
        $keep = [];
        foreach (['q', 'cat', 'page', 'per_page'] as $k) {
            if (isset($_POST[$k]) && (string) $_POST[$k] !== '') {
                $keep[$k] = (string) $_POST[$k];
            }
        }
        header('Location: ' . $self . ($keep !== [] ? '?' . http_build_query($keep) : '') . '#product-margins', true, 302);
        exit;
    }
    admin_flash_persistence_blocked('Margin saved (demo UI only).');
    header('Location: ' . $self, true, 302);
    exit;
}

$globalMargin = PricingMarginAdmin::globalMargin()['value'];
$categories = PricingMarginAdmin::categoriesWithMargin();
$catMargin = [];
foreach ($categories as $c) {
    $catMargin[(int) $c['id']] = $c['margin_pct'] === null ? null : (float) $c['margin_pct'];
}

$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$listCat = isset($_GET['cat']) ? (int) $_GET['cat'] : 0;
$listPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$listPerPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);
$products = PricingMarginAdmin::productsSearch($listQ, $listCat, $listPage, $listPerPage);
$queryBase = array_filter([
    'q' => $listQ !== '' ? $listQ : null,
    'cat' => $listCat > 0 ? $listCat : null,
]);
$globalMarginText = rtrim(rtrim(number_format($globalMargin, 2, '.', ''), '0'), '.');

admin_layout_start(['pageTitle' => 'Margin settings', 'activeAdminNav' => 'pricing']);
$pageHeading = 'Margin settings';
$pageDescription = 'Profit margin as a share of the selling price. Example: if total cost is ₹75 and selling price is ₹100, profit is ₹25 — a 25% margin. You can set a default margin for all products and a different margin for a category or a single product. A blank field always uses the default.';
$breadcrumbs = [
    ['label' => 'Catalogue'],
    ['label' => 'Pricing management'],
    ['label' => 'Margin settings'],
];
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

$pricingTab = 'margins';
require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-nav.php';
?>
<form method="post" class="at-admin-card max-w-2xl mb-4">
    <div class="at-admin-card__body space-y-3">
        <?= Csrf::field() ?>
        <input type="hidden" name="margin_action" value="save_global">
        <div>
            <h3 class="font-bold text-sm">Default margin for all products</h3>
            <p class="text-xs at-muted mt-1">Default margin for all products. Example: cost ₹75 + 25% margin → selling price ₹100 (profit ₹25).</p>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-[10rem]">
                <label class="at-label" for="margin_pct">Margin (%)</label>
                <input id="margin_pct" name="margin_pct" type="number" step="0.01" min="0" max="99.99" inputmode="decimal"
                       class="at-input at-focusable" required value="<?= Security::escape($globalMarginText) ?>">
            </div>
            <button type="submit" class="at-btn at-btn--primary at-focusable">Save global margin</button>
        </div>
    </div>
</form>

<form method="post" class="at-admin-card max-w-2xl mb-4">
    <div class="at-admin-card__body space-y-3">
        <?= Csrf::field() ?>
        <input type="hidden" name="margin_action" value="save_rounding">
        <div>
            <h3 class="font-bold text-sm">Price rounding</h3>
            <p class="text-xs at-muted mt-1">Applied to suggested selling prices after the margin calculation. Rounding only ever rounds up, so the suggested price never falls below the price needed for the target margin. Changing this does not change live prices.</p>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-[16rem]">
                <label class="at-label" for="rounding_mode">Rounding rule</label>
                <select id="rounding_mode" name="rounding_mode" class="at-select at-focusable">
                    <?php $curRounding = PricingCalculator::roundingMode();
                    foreach (PricingCalculator::ROUNDING_MODES as $rMode => $rLabel): ?>
                        <option value="<?= Security::escape($rMode) ?>" <?= $rMode === $curRounding ? 'selected' : '' ?>><?= Security::escape($rLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="at-btn at-btn--primary at-focusable">Save rounding</button>
        </div>
    </div>
</form>

<div class="at-admin-card mb-4">
    <div class="at-admin-card__body space-y-3">
        <div>
            <h3 class="font-bold text-sm">Different margin for a category</h3>
            <p class="text-xs at-muted mt-1">Leave blank to use the global margin (<?= Security::escape($globalMarginText) ?>%).</p>
        </div>
        <div class="at-admin-table-wrap">
            <table class="at-admin-table at-admin-table--cards">
                <thead><tr>
                    <th scope="col">Category</th>
                    <th scope="col" class="text-right">Products</th>
                    <th scope="col">Margin (%) — blank uses default</th>
                </tr></thead>
                <tbody>
                <?php foreach ($categories as $c):
                    $cid = (int) $c['id'];
                    $override = $catMargin[$cid];
                    $formId = 'at-cat-margin-' . $cid; ?>
                    <tr>
                        <td data-label="Category">
                            <?= Security::escape((string) $c['name']) ?>
                            <form method="post" id="<?= Security::escape($formId) ?>">
                                <?= Csrf::field() ?>
                                <input type="hidden" name="margin_action" value="save_category">
                                <input type="hidden" name="category_id" value="<?= $cid ?>">
                                <input type="hidden" name="q" value="<?= Security::escape($listQ) ?>">
                                <input type="hidden" name="cat" value="<?= (int) $listCat ?>">
                            </form>
                        </td>
                        <td data-label="Products" class="text-right"><?= (int) ($c['product_count'] ?? 0) ?></td>
                        <td data-label="Margin override (%)">
                            <div class="flex items-center gap-2">
                                <input name="margin_pct" type="number" step="0.01" min="0" max="99.99" inputmode="decimal"
                                       class="at-input at-focusable" style="max-width:7rem" form="<?= Security::escape($formId) ?>"
                                       value="<?= $override === null ? '' : Security::escape(rtrim(rtrim(number_format($override, 2, '.', ''), '0'), '.')) ?>"
                                       placeholder="<?= Security::escape($globalMarginText) ?>% (global)">
                                <button type="submit" class="at-btn at-btn--secondary at-btn--sm at-focusable" form="<?= Security::escape($formId) ?>">Save</button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<form method="get" class="at-admin-card mb-4">
    <div class="at-admin-card__body flex flex-wrap gap-3 items-end">
        <div class="flex-1 min-w-[10rem]">
            <label class="at-label" for="q">Search products</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Name or SKU">
        </div>
        <div>
            <label class="at-label" for="cat">Category</label>
            <select id="cat" name="cat" class="at-select at-focusable">
                <option value="0">All</option>
                <?php foreach ($categories as $c): ?>
                    <option value="<?= (int) $c['id'] ?>"<?= $listCat === (int) $c['id'] ? ' selected' : '' ?>><?= Security::escape((string) $c['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <input type="hidden" name="per_page" value="<?= (int) $listPerPage ?>">
        <button type="submit" class="at-btn at-btn--secondary at-focusable">Search</button>
    </div>
</form>

<div class="at-admin-card mb-4" id="product-margins">
    <div class="at-admin-card__body space-y-3">
        <div>
            <h3 class="font-bold text-sm">Different margin for a product</h3>
            <p class="text-xs at-muted mt-1">Leave blank to use the category margin when set, otherwise the default margin. Tick products to apply a bulk margin below.</p>
        </div>
        <div class="at-admin-table-wrap">
            <table class="at-admin-table at-admin-table--cards">
                <thead><tr>
                    <th scope="col"><span class="sr-only">Select</span></th>
                    <th scope="col">Product</th>
                    <th scope="col">Category</th>
                    <th scope="col">Effective margin</th>
                    <th scope="col">Margin (%) — blank uses default</th>
                </tr></thead>
                <tbody>
                <?php foreach ($products['rows'] as $p):
                    $pid = (int) $p['id'];
                    $resolved = $useDb ? PricingCostSettings::resolveMargin($pid) : ['value' => 0.0, 'source' => 'global'];
                    $sourceLabel = ['global' => 'Global', 'category' => 'Category', 'product' => 'Product'][$resolved['source']] ?? $resolved['source'];
                    $override = $p['margin_pct'] === null ? null : (float) $p['margin_pct'];
                    $pFormId = 'at-prod-margin-' . $pid; ?>
                    <tr>
                        <td data-label="Select">
                            <input type="checkbox" name="product_ids[]" value="<?= $pid ?>" class="at-focusable" form="at-bulk-margin-form">
                            <form method="post" id="<?= Security::escape($pFormId) ?>">
                                <?= Csrf::field() ?>
                                <input type="hidden" name="margin_action" value="save_product">
                                <input type="hidden" name="product_id" value="<?= $pid ?>">
                                <input type="hidden" name="q" value="<?= Security::escape($listQ) ?>">
                                <input type="hidden" name="cat" value="<?= (int) $listCat ?>">
                                <input type="hidden" name="page" value="<?= (int) $products['page'] ?>">
                            </form>
                        </td>
                        <td data-label="Product"><?= Security::escape((string) $p['name']) ?>
                            <?php if (trim((string) ($p['sku'] ?? '')) !== ''): ?><span class="at-muted text-xs">(<?= Security::escape((string) $p['sku']) ?>)</span><?php endif; ?>
                        </td>
                        <td data-label="Category"><?= Security::escape((string) ($p['category_name'] ?? '—')) ?></td>
                        <td data-label="Effective margin"><?= Security::escape(rtrim(rtrim(number_format((float) $resolved['value'], 2, '.', ''), '0'), '.')) ?>% <span class="at-muted text-xs">· <?= Security::escape($sourceLabel) ?></span></td>
                        <td data-label="Override (%)">
                            <div class="flex items-center gap-2">
                                <input name="margin_pct" type="number" step="0.01" min="0" max="99.99" inputmode="decimal"
                                       class="at-input at-focusable" style="max-width:7rem" form="<?= Security::escape($pFormId) ?>"
                                       value="<?= $override === null ? '' : Security::escape(rtrim(rtrim(number_format($override, 2, '.', ''), '0'), '.')) ?>"
                                       placeholder="inherit">
                                <button type="submit" class="at-btn at-btn--secondary at-btn--sm at-focusable" form="<?= Security::escape($pFormId) ?>">Save</button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($products['rows'] === []): ?>
                    <tr><td colspan="5" class="text-center at-muted">No products found.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <form method="post" id="at-bulk-margin-form" class="border-t pt-3 mt-3 space-y-3" style="border-color:#e3e8e2">
            <?= Csrf::field() ?>
            <input type="hidden" name="margin_action" value="bulk">
            <input type="hidden" name="q" value="<?= Security::escape($listQ) ?>">
            <input type="hidden" name="cat" value="<?= (int) $listCat ?>">
            <input type="hidden" name="page" value="<?= (int) $products['page'] ?>">
            <h4 class="font-bold text-sm">Bulk apply margin</h4>
            <div class="flex flex-wrap items-end gap-3">
                <div>
                    <label class="at-label" for="bulk_scope">Apply to</label>
                    <select id="bulk_scope" name="scope" class="at-select at-focusable" data-at-bulk-scope>
                        <option value="products">Selected products above</option>
                        <option value="category">Selected categories below</option>
                        <option value="all">Every product (global margin)</option>
                    </select>
                </div>
                <div class="min-w-[8rem]">
                    <label class="at-label" for="bulk_margin">Margin (%)</label>
                    <input id="bulk_margin" name="margin_pct" type="number" step="0.01" min="0" max="99.99" inputmode="decimal"
                           class="at-input at-focusable" placeholder="blank clears">
                </div>
                <button type="submit" class="at-btn at-btn--primary at-focusable">Apply margin</button>
            </div>
            <div data-at-bulk-pane="category" hidden>
                <label class="at-label">Categories</label>
                <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-1">
                    <?php foreach ($categories as $c): ?>
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" name="category_ids[]" value="<?= (int) $c['id'] ?>" class="at-focusable">
                            <?= Security::escape((string) $c['name']) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
                <label class="flex items-center gap-2 text-sm mt-2">
                    <input type="checkbox" name="reset_products" value="1" class="at-focusable" data-at-reset-flag>
                    Also clear product-level margin overrides inside these categories
                </label>
            </div>
            <div data-at-bulk-pane="products">
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="overwrite" value="1" class="at-focusable" data-at-reset-flag>
                    Replace existing product margin overrides (default keeps them)
                </label>
            </div>
            <div data-at-bulk-pane="all" hidden>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="reset_lower" value="1" class="at-focusable" data-at-reset-flag>
                    Also clear all category and product margin overrides
                </label>
            </div>
        </form>
        <?php if ($products['total'] > 0): ?>
            <?php admin_list_pagination(
                (int) $products['page'], (int) $products['total'], (int) $products['per_page'],
                $queryBase, $self . '#product-margins', AdminServerList::PER_PAGE_OPTIONS,
                $products['total'] === 1 ? 'product' : 'products', true, true
            ); ?>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var scope = document.querySelector('[data-at-bulk-scope]');
    var panes = document.querySelectorAll('[data-at-bulk-pane]');
    var form = document.getElementById('at-bulk-margin-form');
    if (scope) {
        var sync = function () {
            panes.forEach(function (p) { p.hidden = p.getAttribute('data-at-bulk-pane') !== scope.value; });
        };
        scope.addEventListener('change', sync);
        sync();
    }
    if (form) {
        form.addEventListener('submit', function (e) {
            var resets = form.querySelectorAll('[data-at-reset-flag]:checked');
            if (resets.length > 0 && !window.confirm('This will remove existing margin overrides for the selected scope and restore inheritance. Continue?')) {
                e.preventDefault();
            }
        });
    }
})();
</script>

<?php admin_layout_end(); ?>
