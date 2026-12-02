<?php

declare(strict_types=1);

/**
 * Pricing History — selling price history with safe restore, purchase rate
 * history and CSV import history. All history tables are append-only.
 */

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/list-pagination.php';

AdminDemoPerms::denyIfCannot('pricing');

$useDb = Install::isSchemaReady() && AdminAuth::check();
$self = url_base() . '/admin/pricing/history.php';
$adminId = (int) (AdminAuth::id() ?? 0);

$tab = (string) ($_GET['tab'] ?? 'selling');
if (!in_array($tab, ['selling', 'rates', 'imports'], true)) {
    $tab = 'selling';
}

// ---------- POST: restore confirmation ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $useDb) {
    Csrf::requireValid();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'restore_confirm') {
        $historyId = (int) ($_POST['history_id'] ?? 0);
        $payload = [
            'expected_regular' => (string) ($_POST['expected_regular'] ?? ''),
            'expected_sale' => (string) ($_POST['expected_sale'] ?? ''),
            'confirm_below_target' => !empty($_POST['confirm_below_target']) ? 1 : 0,
            'reason' => trim((string) ($_POST['reason'] ?? '')),
        ];
        $res = PricingPriceRestore::restore($historyId, $payload, $adminId);
        admin_flash_set((string) $res['message'], !empty($res['ok']) ? 'success' : 'error');
        if (!empty($res['ok'])) {
            header('Location: ' . $self . '?tab=selling', true, 302);
        } else {
            header('Location: ' . $self . '?tab=selling&restore=' . $historyId, true, 302);
        }
        exit;
    }
    admin_flash_set('Unknown action.', 'error');
    header('Location: ' . $self . '?tab=' . $tab, true, 302);
    exit;
}

// ---------- GET ----------
$page = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$perPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);

// Restore preview state
$restorePreview = null;
$restoreError = null;
if ($tab === 'selling' && $useDb && isset($_GET['restore'])) {
    $rid = (int) $_GET['restore'];
    $restorePreview = PricingPriceRestore::preview($rid);
    if (empty($restorePreview['ok']) && empty($restorePreview['calc_error']) && empty($restorePreview['deleted'])) {
        $restoreError = (string) ($restorePreview['error'] ?? 'This record cannot be restored.');
        $restorePreview = null;
    }
}

admin_layout_start(['pageTitle' => 'Pricing history', 'activeAdminNav' => 'pricing']);
$pageHeading = 'Pricing history';
$pageDescription = 'Price change history — records are never deleted or changed. Cost and margin values are recorded at the time of the price change, not current values.';
$breadcrumbs = [
    ['label' => 'Catalogue'],
    ['label' => 'Pricing management'],
    ['label' => 'History'],
];
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

$pricingTab = 'history';
require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-nav.php';

?>
<nav class="at-admin-tabs mb-4" aria-label="History sections" style="border-bottom:1px solid var(--at-border, #e2e2e2)">
    <a href="<?= Security::escape($self) ?>?tab=selling" class="<?= $tab === 'selling' ? 'is-active' : '' ?> at-focusable">Selling Prices</a>
    <a href="<?= Security::escape($self) ?>?tab=rates" class="<?= $tab === 'rates' ? 'is-active' : '' ?> at-focusable">Purchase Rates</a>
    <a href="<?= Security::escape($self) ?>?tab=imports" class="<?= $tab === 'imports' ? 'is-active' : '' ?> at-focusable">CSV Imports</a>
</nav>
<?php

if (!$useDb) {
    echo '<div class="at-admin-card"><div class="at-admin-card__body">Database is not ready.</div></div>';
    admin_layout_end();
    exit;
}

/* ================= Selling price history ================= */
if ($tab === 'selling') {
    $f = [
        'q' => trim((string) ($_GET['q'] ?? '')),
        'cat' => (int) ($_GET['cat'] ?? 0),
        'from' => (string) ($_GET['from'] ?? ''),
        'to' => (string) ($_GET['to'] ?? ''),
        'approval' => (string) ($_GET['approval'] ?? ''),
        'direction' => (string) ($_GET['direction'] ?? ''),
        'page' => $page,
        'per_page' => $perPage,
    ];
    $list = PricingPriceRestore::historyList($f);
    $total = (int) $list['total'];
    $categories = [];
    foreach (Database::pdo()->query('SELECT id, name FROM categories ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
        $categories[(int) $c['id']] = (string) $c['name'];
    }
    $queryBase = array_filter([
        'tab' => 'selling',
        'q' => $f['q'] !== '' ? $f['q'] : null,
        'cat' => $f['cat'] > 0 ? $f['cat'] : null,
        'from' => $f['from'] !== '' ? $f['from'] : null,
        'to' => $f['to'] !== '' ? $f['to'] : null,
        'approval' => $f['approval'] !== '' ? $f['approval'] : null,
        'direction' => $f['direction'] !== '' ? $f['direction'] : null,
    ]);
    ?>
<form method="get" class="at-admin-card at-pricing-filters" aria-label="Filter history">
    <input type="hidden" name="tab" value="selling">
    <div class="at-pricing-filters__row at-pricing-filters__row--wrap">
        <div class="at-pricing-field at-pricing-filters__search">
            <label class="at-label" for="q">Search</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape((string) $f['q']) ?>" placeholder="Product, variant or SKU">
        </div>
        <div>
            <label class="at-label" for="cat">Category</label>
            <select id="cat" name="cat" class="at-select at-focusable">
                <option value="0">All</option>
                <?php foreach ($categories as $cid => $cname): ?>
                    <option value="<?= $cid ?>"<?= (int) $f['cat'] === $cid ? ' selected' : '' ?>><?= Security::escape($cname) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="at-label" for="from">From</label>
            <input id="from" name="from" type="date" class="at-input at-focusable" value="<?= Security::escape((string) $f['from']) ?>">
        </div>
        <div>
            <label class="at-label" for="to">To</label>
            <input id="to" name="to" type="date" class="at-input at-focusable" value="<?= Security::escape((string) $f['to']) ?>">
        </div>
        <div>
            <label class="at-label" for="approval">Approval</label>
            <select id="approval" name="approval" class="at-select at-focusable">
                <option value="">All</option>
                <?php foreach (['accepted' => 'Accepted', 'custom' => 'Custom', 'restored' => 'Restored'] as $av => $al): ?>
                    <option value="<?= $av ?>"<?= $f['approval'] === $av ? ' selected' : '' ?>><?= $al ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="at-label" for="direction">Change</label>
            <select id="direction" name="direction" class="at-select at-focusable">
                <option value="">All</option>
                <option value="increase"<?= $f['direction'] === 'increase' ? ' selected' : '' ?>>Increases</option>
                <option value="decrease"<?= $f['direction'] === 'decrease' ? ' selected' : '' ?>>Decreases</option>
            </select>
        </div>
        <input type="hidden" name="per_page" value="<?= (int) $perPage ?>">
        <button type="submit" class="at-btn at-btn--secondary at-focusable">Filter</button>
    </div>
</form>

<?php if ($restoreError !== null): ?>
    <div class="at-alert at-alert--error mb-4"><?= Security::escape($restoreError) ?></div>
<?php endif; ?>

<?php if ($restorePreview !== null):
    $hist = (array) $restorePreview['history'];
    $canRestore = empty($restorePreview['deleted']) && empty($restorePreview['calc_error']) && empty($restorePreview['below_cost']);
    $curSale = $restorePreview['current_sale'];
    $restSale = $restorePreview['restore_sale'];
    $fmtP = static fn ($v): string => $v !== null ? '₹' . number_format((float) $v, 2) : '—';
    ?>
<section class="at-admin-card at-pricing-section" id="restore-preview" aria-labelledby="at-hist-h-restore">
    <header class="at-pricing-section__head">
        <h2 id="at-hist-h-restore">Restore preview — <?= Security::escape(trim((string) $hist['product_name'] . ' – ' . (string) $hist['variant_name'], ' –')) ?></h2>
        <p>Review the change before restoring. Restoring never edits the original history record.</p>
    </header>
    <div class="at-pricing-section__body">
        <div class="at-pricing-tablewrap">
        <table class="at-admin-table at-admin-table--cards">
            <thead><tr><th></th><th class="at-pricing-cell--num">Regular</th><th class="at-pricing-cell--num">Sale</th><th class="at-pricing-cell--num">Customer pays</th></tr></thead>
            <tbody>
                <tr>
                    <td data-label=""><strong>Current price</strong></td>
                    <td data-label="Regular" class="at-pricing-cell--num"><?= $fmtP($restorePreview['current_regular']) ?></td>
                    <td data-label="Sale" class="at-pricing-cell--num"><?= $fmtP($curSale) ?></td>
                    <td data-label="Customer pays" class="at-pricing-cell--num"><strong><?= $fmtP($restorePreview['current_effective']) ?></strong></td>
                </tr>
                <tr>
                    <td data-label=""><strong>Price to restore</strong> <span class="text-xs opacity-75">(published <?= Security::escape(admin_format_audit_datetime((string) $hist['updated_at'])) ?>)</span></td>
                    <td data-label="Regular" class="at-pricing-cell--num"><?= $fmtP($restorePreview['restore_regular']) ?></td>
                    <td data-label="Sale" class="at-pricing-cell--num"><?= $fmtP($restSale) ?></td>
                    <td data-label="Customer pays" class="at-pricing-cell--num"><strong><?= $fmtP($restorePreview['restore_effective']) ?></strong></td>
                </tr>
            </tbody>
        </table>
        </div>
        <?php if (!empty($restorePreview['deleted'])): ?>
            <div class="at-alert at-alert--error">This variant no longer exists — restoration is unavailable. The record stays visible for audit purposes.</div>
        <?php elseif (!empty($restorePreview['calc_error'])): ?>
            <div class="at-alert at-alert--error">Current costing configuration is incomplete — restoration is blocked: <?= Security::escape((string) $restorePreview['calc_error']) ?></div>
        <?php else: ?>
            <p class="at-pricing-summaryline">
                Current total cost: <strong><?= $fmtP($restorePreview['cost']) ?></strong>
                · target margin: <strong><?= number_format((float) $restorePreview['target_margin'], 1) ?>%</strong>
                · margin after restore: <strong><?= $restorePreview['margin_after'] !== null ? number_format((float) $restorePreview['margin_after'], 1) . '%' : '—' ?></strong>
            </p>
            <?php if (!empty($restorePreview['below_cost'])): ?>
                <div class="at-alert at-alert--error">Restoring <?= $fmtP($restorePreview['restore_effective']) ?> would be below the current total cost <?= $fmtP($restorePreview['cost']) ?> — selling at a loss is not allowed.</div>
            <?php elseif (!empty($restorePreview['below_target'])): ?>
                <div class="at-alert at-alert--warning">Your target margin is <?= number_format((float) $restorePreview['target_margin'], 1) ?>%, but the restored price provides only <?= number_format((float) $restorePreview['margin_after'], 1) ?>%. Confirmation and a reason are required.</div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($canRestore): ?>
        <form method="post" class="at-pricing-block" onsubmit="return confirm('Restore this previous selling price? This will update the live website.');">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="restore_confirm">
            <input type="hidden" name="history_id" value="<?= (int) $hist['id'] ?>">
            <input type="hidden" name="expected_regular" value="<?= number_format((float) $restorePreview['current_regular'], 2, '.', '') ?>">
            <input type="hidden" name="expected_sale" value="<?= $curSale !== null ? number_format((float) $curSale, 2, '.', '') : '' ?>">
            <?php if (!empty($restorePreview['below_target'])): ?>
                <label class="at-pricing-check">
                    <input type="checkbox" name="confirm_below_target" value="1" class="at-focusable">
                    <span>Confirm below-target margin (<?= number_format((float) $restorePreview['margin_after'], 1) ?>% &lt; <?= number_format((float) $restorePreview['target_margin'], 1) ?>%)</span>
                </label>
                <div class="at-pricing-field at-pricing-field--wide">
                    <label class="at-label" for="restore_reason">Reason (required for below-target restore)</label>
                    <input id="restore_reason" name="reason" class="at-input at-focusable" maxlength="255" placeholder="Why restore this price?">
                </div>
            <?php else: ?>
                <div class="at-pricing-field at-pricing-field--wide">
                    <label class="at-label" for="restore_reason">Reason (optional)</label>
                    <input id="restore_reason" name="reason" class="at-input at-focusable" maxlength="255" placeholder="Why restore this price?">
                </div>
            <?php endif; ?>
            <div class="at-pricing-inline">
                <button type="submit" class="at-btn at-btn--primary at-focusable">Restore this previous selling price</button>
                <a href="<?= Security::escape($self) ?>?tab=selling" class="at-btn at-btn--ghost at-focusable">Cancel</a>
            </div>
            <p class="at-pricing-hint">This will update the live website. Restoration is recorded as a new history entry — the original record is never modified.</p>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<div class="at-admin-card at-pricing-section">
    <div class="at-pricing-section__body">
        <div class="at-pricing-tablewrap">
        <table class="at-admin-table at-admin-table--cards at-admin-table--compact">
            <thead><tr>
                <th class="is-grow">Product / Variant</th><th class="at-pricing-cell--num">Previous price</th><th class="at-pricing-cell--num">New price</th><th class="at-pricing-cell--num">Change</th><th>Updated by</th><th>Date</th><th class="at-pricing-cell--actions">Action</th>
            </tr></thead>
            <tbody>
            <?php foreach ((array) $list['rows'] as $row):
                $hid = (int) $row['id'];
                $prevEff = (float) $row['prev_effective_price'];
                $newEff = (float) $row['new_effective_price'];
                $diff = $newEff - $prevEff;
                $live = $row['live_variant_id'] !== null;
                ?>
                <tr>
                    <td data-label="Product / Variant" class="is-grow">
                        <details>
                            <summary class="at-focusable" style="cursor:pointer">
                                <?= Security::escape((string) $row['product_name']) ?>
                                <?php if ((string) $row['variant_name'] !== ''): ?>– <?= Security::escape((string) $row['variant_name']) ?><?php endif; ?>
                                <?= $live ? '' : ' <span class="at-status at-status--neutral">Deleted</span>' ?>
                            </summary>
                            <div class="text-sm mt-2" style="line-height:1.7">
                                <?php if ((string) ($row['sku'] ?? '') !== ''): ?>SKU: <?= Security::escape((string) $row['sku']) ?><br><?php endif; ?>
                                Previous regular: ₹<?= number_format((float) $row['prev_regular_price'], 2) ?>
                                · sale: <?= $row['prev_sale_price'] !== null ? '₹' . number_format((float) $row['prev_sale_price'], 2) : '—' ?><br>
                                New regular: ₹<?= number_format((float) $row['new_regular_price'], 2) ?>
                                · sale: <?= $row['new_sale_price'] !== null ? '₹' . number_format((float) $row['new_sale_price'], 2) : '—' ?><br>
                                <em>At publication:</em> cost ₹<?= number_format((float) $row['total_cost'], 2) ?>
                                · target margin <?= number_format((float) $row['target_margin_pct'], 1) ?>%
                                · approved margin <?= $row['approved_margin_pct'] !== null ? number_format((float) $row['approved_margin_pct'], 1) . '%' : '—' ?><br>
                                <?php if ($row['suggested_price'] !== null): ?>Suggested: ₹<?= number_format((float) $row['suggested_price'], 2) ?> · <?php endif; ?>
                                Approved: ₹<?= number_format((float) $row['approved_price'], 2) ?>
                                (<?= Security::escape(ucfirst((string) $row['approval_type'])) ?>)<br>
                                <?php if ((string) ($row['custom_reason'] ?? '') !== ''): ?>Reason: <?= Security::escape((string) $row['custom_reason']) ?><br><?php endif; ?>
                            </div>
                        </details>
                    </td>
                    <td data-label="Previous price" class="at-pricing-cell--num">₹<?= number_format($prevEff, 2) ?></td>
                    <td data-label="New price" class="at-pricing-cell--num">₹<?= number_format($newEff, 2) ?></td>
                    <td data-label="Change" class="at-pricing-cell--num"<?php if (abs($diff) > 0.004): ?> style="color:var(--at-<?= $diff > 0 ? 'danger' : 'success' ?>)"<?php endif; ?>>
                        <?= abs($diff) > 0.004 ? ($diff > 0 ? '↑ ' : '↓ ') . '₹' . number_format(abs($diff), 2) : '—' ?>
                    </td>
                    <td data-label="Updated by"><?= Security::escape((string) ($row['admin_name'] ?? '—')) ?></td>
                    <td data-label="Date"><?= Security::escape(admin_format_audit_datetime((string) $row['updated_at'])) ?></td>
                    <td data-label="Action" class="at-pricing-cell--actions">
                        <?php if ($live): ?>
                            <a href="<?= Security::escape($self) ?>?tab=selling&restore=<?= $hid ?>#restore-preview" class="at-btn at-btn--sm at-btn--secondary at-focusable">Restore old price</a>
                        <?php else: ?>
                            <span class="text-xs opacity-60">Unavailable</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ((array) $list['rows'] === []): ?>
                <tr><td colspan="7">No selling price history yet. Prices appear here once approved suggestions are published in Review Prices.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>
<?php
    if ($total > 0) {
        admin_list_pagination($page, $total, $perPage, $queryBase, $self, AdminServerList::PER_PAGE_OPTIONS, $total === 1 ? 'record' : 'records', true, true);
    }
}

/* ================= Purchase rate history ================= */
if ($tab === 'rates') {
    $f = [
        'material' => (int) ($_GET['material'] ?? 0),
        'source' => (string) ($_GET['source'] ?? ''),
        'from' => (string) ($_GET['from'] ?? ''),
        'to' => (string) ($_GET['to'] ?? ''),
        'page' => $page,
        'per_page' => $perPage,
    ];
    $list = PricingRateUpdates::rateHistory($f);
    $total = (int) $list['total'];
    $materials = RawMaterialRepository::listAll();
    $queryBase = array_filter([
        'tab' => 'rates',
        'material' => $f['material'] > 0 ? $f['material'] : null,
        'source' => $f['source'] !== '' ? $f['source'] : null,
        'from' => $f['from'] !== '' ? $f['from'] : null,
        'to' => $f['to'] !== '' ? $f['to'] : null,
    ]);
    ?>
<form method="get" class="at-admin-card at-pricing-filters" aria-label="Filter history">
    <input type="hidden" name="tab" value="rates">
    <div class="at-pricing-filters__row at-pricing-filters__row--wrap">
        <div>
            <label class="at-label" for="material">Material</label>
            <select id="material" name="material" class="at-select at-focusable">
                <option value="0">All</option>
                <?php foreach ($materials as $m): ?>
                    <option value="<?= (int) $m['id'] ?>"<?= (int) $f['material'] === (int) $m['id'] ? ' selected' : '' ?>><?= Security::escape((string) $m['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="at-label" for="source">Source</label>
            <select id="source" name="source" class="at-select at-focusable">
                <option value="">All</option>
                <option value="manual"<?= $f['source'] === 'manual' ? ' selected' : '' ?>>Manual</option>
                <option value="csv"<?= $f['source'] === 'csv' ? ' selected' : '' ?>>CSV import</option>
            </select>
        </div>
        <div>
            <label class="at-label" for="from">From</label>
            <input id="from" name="from" type="date" class="at-input at-focusable" value="<?= Security::escape((string) $f['from']) ?>">
        </div>
        <div>
            <label class="at-label" for="to">To</label>
            <input id="to" name="to" type="date" class="at-input at-focusable" value="<?= Security::escape((string) $f['to']) ?>">
        </div>
        <input type="hidden" name="per_page" value="<?= (int) $perPage ?>">
        <button type="submit" class="at-btn at-btn--secondary at-focusable">Filter</button>
    </div>
</form>

<div class="at-admin-card at-pricing-section">
    <div class="at-pricing-section__body">
        <div class="at-pricing-tablewrap">
        <table class="at-admin-table at-admin-table--cards at-admin-table--compact">
            <thead><tr>
                <th class="is-grow">Raw material</th><th class="at-pricing-cell--num">Previous rate</th><th class="at-pricing-cell--num">New rate</th><th>Unit</th><th class="at-pricing-cell--num">Difference</th><th>Source</th><th>Updated by</th><th>Date</th>
            </tr></thead>
            <tbody>
            <?php foreach ((array) $list['rows'] as $row):
                $prev = $row['previous_rate'] !== null ? (float) $row['previous_rate'] : null;
                $new = (float) $row['new_rate'];
                $diff = $prev !== null ? $new - $prev : null;
                ?>
                <tr>
                    <td data-label="Raw material" class="is-grow"><?= Security::escape((string) ($row['material_name'] ?? '—')) ?> <span class="text-xs opacity-60"><?= Security::escape((string) ($row['material_code'] ?? '')) ?></span></td>
                    <td data-label="Previous rate" class="at-pricing-cell--num"><?= $prev !== null ? '₹' . number_format($prev, 2) : '—' ?></td>
                    <td data-label="New rate" class="at-pricing-cell--num">₹<?= number_format($new, 2) ?></td>
                    <td data-label="Unit"><?= Security::escape(RawMaterialRepository::unitLabel((string) $row['purchase_unit'])) ?></td>
                    <td data-label="Difference" class="at-pricing-cell--num"<?php if ($diff !== null && abs($diff) > 0.004): ?> style="color:var(--at-<?= $diff > 0 ? 'danger' : 'success' ?>)"<?php endif; ?>>
                        <?= $diff !== null && abs($diff) > 0.004 ? ($diff > 0 ? '↑ ' : '↓ ') . '₹' . number_format(abs($diff), 2) : '—' ?>
                    </td>
                    <td data-label="Source"><span class="at-status at-status--<?= $row['source'] === 'csv' ? 'info' : 'neutral' ?>"><?= $row['source'] === 'csv' ? 'CSV import' : 'Manual' ?></span></td>
                    <td data-label="Updated by"><?= Security::escape((string) ($row['admin_name'] ?? '—')) ?></td>
                    <td data-label="Date"><?= Security::escape(admin_format_audit_datetime((string) $row['created_at'])) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ((array) $list['rows'] === []): ?>
                <tr><td colspan="8">No purchase rate history yet.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>
<?php
    if ($total > 0) {
        admin_list_pagination($page, $total, $perPage, $queryBase, $self, AdminServerList::PER_PAGE_OPTIONS, $total === 1 ? 'record' : 'records', true, true);
    }
}

/* ================= CSV import history ================= */
if ($tab === 'imports') {
    $list = PricingRateUpdates::importHistory($page, $perPage);
    $total = (int) $list['total'];
    $queryBase = ['tab' => 'imports'];
    ?>
<div class="at-admin-card at-pricing-section">
    <div class="at-pricing-section__body">
        <div class="at-pricing-tablewrap">
        <table class="at-admin-table at-admin-table--cards at-admin-table--compact">
            <thead><tr>
                <th class="is-grow">File</th><th class="at-pricing-cell--num">Total rows</th><th class="at-pricing-cell--num">Changed</th><th class="at-pricing-cell--num">Unchanged/skipped</th><th>Status</th><th>Imported by</th><th>Date</th>
            </tr></thead>
            <tbody>
            <?php foreach ((array) $list['rows'] as $row):
                $impId = (int) $row['id'];
                $rates = PricingRateUpdates::ratesForImport($impId);
                ?>
                <tr>
                    <td data-label="File" class="is-grow">
                        <details>
                            <summary class="at-focusable" style="cursor:pointer"><?= Security::escape((string) $row['filename']) ?></summary>
                            <div class="text-sm mt-2" style="line-height:1.7">
                                <?php if ($rates === []): ?>
                                    No rate changes recorded for this import.
                                <?php endif; ?>
                                <?php foreach ($rates as $rr): ?>
                                    <?= Security::escape((string) ($rr['material_name'] ?? '—')) ?>:
                                    <?= $rr['previous_rate'] !== null ? '₹' . number_format((float) $rr['previous_rate'], 2) : '—' ?>
                                    → ₹<?= number_format((float) $rr['new_rate'], 2) ?>/<?= Security::escape((string) $rr['purchase_unit']) ?><br>
                                <?php endforeach; ?>
                            </div>
                        </details>
                    </td>
                    <td data-label="Total rows" class="at-pricing-cell--num"><?= (int) $row['total_rows'] ?></td>
                    <td data-label="Changed" class="at-pricing-cell--num"><?= (int) $row['changed_rows'] ?></td>
                    <td data-label="Unchanged/skipped" class="at-pricing-cell--num"><?= (int) $row['unchanged_rows'] ?></td>
                    <td data-label="Status"><span class="at-status <?= admin_status_class((string) $row['status']) ?>"><?= Security::escape(ucfirst((string) $row['status'])) ?></span></td>
                    <td data-label="Imported by"><?= Security::escape((string) ($row['admin_name'] ?? '—')) ?></td>
                    <td data-label="Date"><?= Security::escape(admin_format_audit_datetime((string) $row['created_at'])) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ((array) $list['rows'] === []): ?>
                <tr><td colspan="7">No CSV imports yet. Upload a rates CSV on the Purchase Rates page.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>
<?php
    if ($total > 0) {
        admin_list_pagination($page, $total, $perPage, $queryBase, $self, AdminServerList::PER_PAGE_OPTIONS, $total === 1 ? 'import' : 'imports', true, true);
    }
}

admin_layout_end();
