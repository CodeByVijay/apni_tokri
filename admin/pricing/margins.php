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
        } elseif ($action === 'save_regular_markup') {
            $result = PricingMarginAdmin::saveRegularPriceMarkup($_POST);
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
$regularMarkup = PricingMarginAdmin::regularPriceMarkupPct();
$regularMarkupText = rtrim(rtrim(number_format($regularMarkup, 2, '.', ''), '0'), '.');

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
<div class="at-pricing-twocol">
<form method="post" class="at-admin-card at-pricing-section" aria-labelledby="at-mar-h-global">
    <?= Csrf::field() ?>
    <input type="hidden" name="margin_action" value="save_global">
    <header class="at-pricing-section__head">
        <h2 id="at-mar-h-global">Default margin for all products</h2>
        <p>Profit as a share of the selling price. Example: cost ₹75 + 25% margin → selling price ₹100 (profit ₹25).</p>
    </header>
    <div class="at-pricing-section__body">
        <div class="at-pricing-field at-pricing-field--short">
            <label class="at-label" for="margin_pct">Margin</label>
            <div class="at-pricing-affix">
                <input id="margin_pct" name="margin_pct" type="number" step="0.01" min="0" max="99.99" inputmode="decimal"
                       class="at-input at-focusable" required value="<?= Security::escape($globalMarginText) ?>">
                <span class="at-pricing-affix__tag" aria-hidden="true">%</span>
            </div>
        </div>
    </div>
    <footer class="at-pricing-section__foot">
        <p>Used unless a category or product sets its own.</p>
        <button type="submit" class="at-btn at-btn--primary at-focusable">Save global margin</button>
    </footer>
</form>

<form method="post" class="at-admin-card at-pricing-section" aria-labelledby="at-mar-h-regular-markup">
    <?= Csrf::field() ?>
    <input type="hidden" name="margin_action" value="save_regular_markup">
    <header class="at-pricing-section__head">
        <h2 id="at-mar-h-regular-markup">Regular price markup</h2>
        <p>When selling prices are published, the approved price is saved as the <strong>sale price</strong>. The <strong>regular price</strong> is set higher by this markup (for example 25% → sale ₹17.90 and regular ₹22.38).</p>
    </header>
    <div class="at-pricing-section__body">
        <div class="at-pricing-field at-pricing-field--short">
            <label class="at-label" for="regular_price_markup_pct">Regular price markup</label>
            <div class="at-pricing-affix">
                <input id="regular_price_markup_pct" name="regular_price_markup_pct" type="number" step="0.01" min="0" max="500" inputmode="decimal"
                       class="at-input at-focusable" required value="<?= Security::escape($regularMarkupText) ?>">
                <span class="at-pricing-affix__tag" aria-hidden="true">%</span>
            </div>
        </div>
    </div>
    <footer class="at-pricing-section__foot">
        <p>Used at publish time only — it does not change cost formulas or suggested prices.</p>
        <button type="submit" class="at-btn at-btn--primary at-focusable">Save regular price markup</button>
    </footer>
</form>

<form method="post" class="at-admin-card at-pricing-section" aria-labelledby="at-mar-h-round">
    <?= Csrf::field() ?>
    <input type="hidden" name="margin_action" value="save_rounding">
    <header class="at-pricing-section__head">
        <h2 id="at-mar-h-round">Price rounding</h2>
        <p>Applied to suggested prices after the margin calculation. Rounding only ever rounds up, so a price never falls below what the target margin needs. Changing this does not change live prices.</p>
    </header>
    <div class="at-pricing-section__body">
        <div class="at-pricing-field">
            <label class="at-label" for="rounding_mode">Rounding rule</label>
            <select id="rounding_mode" name="rounding_mode" class="at-select at-focusable">
                <?php $curRounding = PricingCalculator::roundingMode();
                foreach (PricingCalculator::ROUNDING_MODES as $rMode => $rLabel): ?>
                    <option value="<?= Security::escape($rMode) ?>" <?= $rMode === $curRounding ? 'selected' : '' ?>><?= Security::escape($rLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <footer class="at-pricing-section__foot">
        <p>Takes effect the next time prices are calculated.</p>
        <button type="submit" class="at-btn at-btn--primary at-focusable">Save rounding</button>
    </footer>
</form>
</div>

<section class="at-admin-card at-pricing-section" aria-labelledby="at-mar-h-cat">
    <header class="at-pricing-section__head">
        <h2 id="at-mar-h-cat">Different margin for a category</h2>
        <p>Leave blank to use the global margin (<?= Security::escape($globalMarginText) ?>%).</p>
    </header>
    <div class="at-pricing-section__body">
        <div class="at-pricing-tablewrap">
            <table class="at-admin-table at-admin-table--cards at-admin-table--compact">
                <thead><tr>
                    <th scope="col" class="is-grow">Category</th>
                    <th scope="col" class="text-right">Products</th>
                    <th scope="col">Margin (%) — blank uses default</th>
                </tr></thead>
                <tbody>
                <?php foreach ($categories as $c):
                    $cid = (int) $c['id'];
                    $override = $catMargin[$cid];
                    $formId = 'at-cat-margin-' . $cid; ?>
                    <tr>
                        <td data-label="Category" class="is-grow">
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
                            <div class="at-pricing-inline at-pricing-inline--tight">
                                <input name="margin_pct" type="number" step="0.01" min="0" max="99.99" inputmode="decimal"
                                       class="at-input at-focusable" form="<?= Security::escape($formId) ?>"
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
</section>

<form method="get" class="at-admin-card at-pricing-filters" aria-label="Search products">
    <div class="at-pricing-filters__row at-pricing-filters__row--wrap">
        <div class="at-pricing-field at-pricing-filters__search">
            <label class="at-label" for="q">Search products</label>
            <input id="q" name="q" type="search" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Name or SKU">
        </div>
        <div class="at-pricing-field at-pricing-field--select">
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

<section class="at-admin-card at-pricing-section" id="product-margins" aria-labelledby="at-mar-h-prod">
    <header class="at-pricing-section__head">
        <h2 id="at-mar-h-prod">Different margin for a product</h2>
        <p>Leave blank to use the category margin when set, otherwise the default margin. Tick products to apply a bulk margin below.</p>
    </header>
    <div class="at-pricing-section__body">
        <div class="at-pricing-tablewrap">
            <table class="at-admin-table at-admin-table--cards at-admin-table--compact">
                <thead><tr>
                    <th scope="col"><span class="sr-only">Select</span></th>
                    <th scope="col" class="is-grow">Product</th>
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
                        <td data-label="Product" class="is-grow"><?= Security::escape((string) $p['name']) ?>
                            <?php if (trim((string) ($p['sku'] ?? '')) !== ''): ?><span class="at-muted text-xs">(<?= Security::escape((string) $p['sku']) ?>)</span><?php endif; ?>
                        </td>
                        <td data-label="Category"><?= Security::escape((string) ($p['category_name'] ?? '—')) ?></td>
                        <td data-label="Effective margin"><?= Security::escape(rtrim(rtrim(number_format((float) $resolved['value'], 2, '.', ''), '0'), '.')) ?>% <span class="at-muted text-xs">· <?= Security::escape($sourceLabel) ?></span></td>
                        <td data-label="Override (%)">
                            <div class="at-pricing-inline at-pricing-inline--tight">
                                <input name="margin_pct" type="number" step="0.01" min="0" max="99.99" inputmode="decimal"
                                       class="at-input at-focusable" form="<?= Security::escape($pFormId) ?>"
                                       value="<?= $override === null ? '' : Security::escape(rtrim(rtrim(number_format($override, 2, '.', ''), '0'), '.')) ?>"
                                       placeholder="inherit">
                                <button type="submit" class="at-btn at-btn--secondary at-btn--sm at-focusable" form="<?= Security::escape($pFormId) ?>">Save</button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($products['rows'] === []): ?>
                    <tr><td colspan="5" class="at-pricing-empty at-pricing-empty--cell">No products found.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <form method="post" id="at-bulk-margin-form" class="at-pricing-block">
            <?= Csrf::field() ?>
            <input type="hidden" name="margin_action" value="bulk">
            <input type="hidden" name="q" value="<?= Security::escape($listQ) ?>">
            <input type="hidden" name="cat" value="<?= (int) $listCat ?>">
            <input type="hidden" name="page" value="<?= (int) $products['page'] ?>">
            <h3 class="at-pricing-block__title">Bulk apply margin</h3>
            <div class="at-pricing-calc__row">
                <div class="at-pricing-field">
                    <label class="at-label" for="bulk_scope">Apply to</label>
                    <select id="bulk_scope" name="scope" class="at-select at-focusable" data-at-bulk-scope>
                        <option value="products">Selected products above</option>
                        <option value="category">Selected categories below</option>
                        <option value="all">Every product (global margin)</option>
                    </select>
                </div>
                <div class="at-pricing-field at-pricing-field--select">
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
                        <label class="at-pricing-check">
                            <input type="checkbox" name="category_ids[]" value="<?= (int) $c['id'] ?>" class="at-focusable">
                            <span><?= Security::escape((string) $c['name']) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <label class="at-pricing-check">
                    <input type="checkbox" name="reset_products" value="1" class="at-focusable" data-at-reset-flag>
                    <span>Also clear product-level margin overrides inside these categories</span>
                </label>
            </div>
            <div data-at-bulk-pane="products">
                <label class="at-pricing-check">
                    <input type="checkbox" name="overwrite" value="1" class="at-focusable" data-at-reset-flag>
                    <span>Replace existing product margin overrides (default keeps them)</span>
                </label>
            </div>
            <div data-at-bulk-pane="all" hidden>
                <label class="at-pricing-check">
                    <input type="checkbox" name="reset_lower" value="1" class="at-focusable" data-at-reset-flag>
                    <span>Also clear all category and product margin overrides</span>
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
</section>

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
