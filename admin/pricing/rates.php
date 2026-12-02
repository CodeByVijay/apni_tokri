<?php

declare(strict_types=1);

/**
 * Purchase Rates — the daily operational page for raw material rate updates.
 * Manual bulk entry, combined CSV export/import with validated preview, and
 * affected-product calculation. Selling prices are never changed here.
 */

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/list-pagination.php';

AdminDemoPerms::denyIfCannot('pricing');

$useDb = Install::isSchemaReady() && AdminAuth::check();
$self = url_base() . '/admin/pricing/rates.php';
$adminId = (int) (AdminAuth::id() ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $useDb) {
    Csrf::requireValid();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'export') {
        $materials = RawMaterialRepository::listAll();
        $active = array_values(array_filter($materials, static fn ($m): bool => (int) $m['is_active'] === 1));
        PricingRateUpdates::streamExport($active);
        exit;
    }

    if ($action === 'save_rates') {
        $newRates = (array) ($_POST['new_rate'] ?? []);
        $expected = (array) ($_POST['expected_rate'] ?? []);
        $rates = [];
        $exp = [];
        $invalid = [];
        foreach ($newRates as $mid => $raw) {
            $mid = (int) $mid;
            $raw = trim((string) $raw);
            if ($raw === '') {
                continue; // blank = no change, never zero
            }
            $v = PricingRateUpdates::validateRateValue($raw);
            if ($v['rate'] === null) {
                $invalid[] = 'Material #' . $mid . ': ' . (string) $v['error'];
                continue;
            }
            $rates[$mid] = $v['rate'];
            if (isset($expected[$mid]) && $expected[$mid] !== '') {
                $exp[$mid] = (float) $expected[$mid];
            }
        }
        if ($invalid !== []) {
            admin_flash_set('No rates were saved. ' . implode(' ', $invalid), 'error');
        } elseif ($rates === []) {
            admin_flash_set('Nothing to save — enter a new rate for at least one material.', 'info');
        } else {
            $res = PricingRateUpdates::bulkSave($rates, $exp, $adminId, 'manual');
            if (!empty($res['ok'])) {
                $_SESSION['pricing_rates_last_updated'] = array_values(array_unique(array_merge((array) ($_SESSION['pricing_rates_last_updated'] ?? []), (array) $res['material_ids'])));
                $msg = $res['updated'] . ' rate' . ($res['updated'] === 1 ? '' : 's') . ' updated. Selling prices were not changed.';
                admin_flash_set($msg, 'success');
            } else {
                $msg = 'No rates were saved. ' . implode(' ', array_merge($res['conflicts'], $res['errors']));
                admin_flash_set($msg, 'error');
            }
        }
        header('Location: ' . $self, true, 302);
        exit;
    }

    if ($action === 'import_upload') {
        $file = $_FILES['rates_csv'] ?? null;
        $err = null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = 'Choose a CSV file to upload.';
        } elseif ((int) $file['size'] > 2 * 1024 * 1024) {
            $err = 'The file is too large (maximum 2 MB).';
        } elseif (strtolower((string) pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'csv') {
            $err = 'Only .csv files are supported. Export the rates CSV, edit it and upload the same file.';
        }
        if ($err !== null) {
            admin_flash_set($err, 'error');
            header('Location: ' . $self, true, 302);
            exit;
        }
        $parsed = PricingRateUpdates::parseCsvFile((string) $file['tmp_name']);
        if (empty($parsed['ok'])) {
            admin_flash_set('Could not read the CSV: ' . (string) ($parsed['error'] ?? 'unknown error'), 'error');
            header('Location: ' . $self, true, 302);
            exit;
        }
        $validated = PricingRateUpdates::validateImportRows($parsed['rows']);
        $token = PricingRateUpdates::storePreview($validated, (string) $file['name']);
        header('Location: ' . $self . '?preview=' . $token, true, 302);
        exit;
    }

    if ($action === 'import_confirm' || $action === 'import_cancel') {
        $token = (string) ($_POST['token'] ?? '');
        $entry = PricingRateUpdates::loadPreview($token);
        if ($action === 'import_cancel') {
            PricingRateUpdates::dropPreview($token);
            admin_flash_set('Import cancelled — nothing was saved.', 'info');
            header('Location: ' . $self, true, 302);
            exit;
        }
        if ($entry === null) {
            admin_flash_set('This import preview has expired — upload the CSV again.', 'error');
            header('Location: ' . $self, true, 302);
            exit;
        }
        $preview = (array) $entry['preview'];
        $result = PricingRateUpdates::commitImport((array) ($preview['rows'] ?? []), (string) $entry['filename'], $adminId);
        if (!empty($result['ok'])) {
            PricingRateUpdates::dropPreview($token);
            $_SESSION['pricing_rates_last_updated'] = array_values(array_unique(array_merge((array) ($_SESSION['pricing_rates_last_updated'] ?? []), (array) ($result['material_ids'] ?? []))));
            admin_flash_set((string) $result['message'] . ' Selling prices were not changed.', 'success');
        } else {
            admin_flash_set((string) $result['message'], 'error');
            // Keep the preview so the admin sees the revalidation errors.
            header('Location: ' . $self . '?preview=' . $token, true, 302);
            exit;
        }
        header('Location: ' . $self, true, 302);
        exit;
    }

    if ($action === 'calculate') {
        $ids = array_filter(array_map('intval', (array) ($_SESSION['pricing_rates_last_updated'] ?? [])));
        if ($ids === []) {
            admin_flash_set('No recently saved rates — save rates first, then calculate affected products.', 'error');
            header('Location: ' . $self, true, 302);
            exit;
        }
        $calc = PricingRateUpdates::calculateAffected($ids, $adminId);
        unset($_SESSION['pricing_rates_last_updated']);
        if ($calc['products'] === 0) {
            admin_flash_set('No configured products use the updated materials — nothing to calculate.', 'info');
            header('Location: ' . $self, true, 302);
            exit;
        }
        admin_flash_set(
            'Calculated ' . $calc['variants'] . ' variant' . ($calc['variants'] === 1 ? '' : 's')
            . ' across ' . $calc['products'] . ' affected product' . ($calc['products'] === 1 ? '' : 's')
            . '. Review and approve — nothing is published automatically.',
            'success'
        );
        header('Location: ' . url_base() . '/admin/pricing/review.php', true, 302);
        exit;
    }

    admin_flash_set('Unknown action.', 'error');
    header('Location: ' . $self, true, 302);
    exit;
}

// ---------- GET ----------
$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$listStatus = isset($_GET['status']) ? trim((string) $_GET['status']) : 'active';
if (!in_array($listStatus, ['active', 'inactive', ''], true)) {
    $listStatus = 'active';
}
$queryBase = array_filter([
    'q' => $listQ !== '' ? $listQ : null,
    'status' => $listStatus !== '' ? $listStatus : null,
]);

$materials = [];
if ($useDb) {
    foreach (RawMaterialRepository::listAll() as $m) {
        if ($listStatus === 'active' && (int) $m['is_active'] !== 1) {
            continue;
        }
        if ($listStatus === 'inactive' && (int) $m['is_active'] === 1) {
            continue;
        }
        if ($listQ !== '') {
            $needle = mb_strtolower($listQ);
            if (!str_contains(mb_strtolower((string) $m['name']), $needle)
                && !str_contains(mb_strtolower((string) $m['code']), $needle)) {
                continue;
            }
        }
        $materials[] = $m;
    }
    usort($materials, static fn ($a, $b): int => strcasecmp((string) $a['name'], (string) $b['name']));
}

$previewEntry = null;
$previewToken = isset($_GET['preview']) ? (string) $_GET['preview'] : '';
if ($previewToken !== '' && $useDb) {
    $previewEntry = PricingRateUpdates::loadPreview($previewToken);
    if ($previewEntry === null) {
        admin_flash_set('This import preview has expired — upload the CSV again.', 'error');
    }
}
$hasLastUpdated = !empty($_SESSION['pricing_rates_last_updated']);
$lastUpdatedNames = [];
if ($hasLastUpdated) {
    $luIds = array_filter(array_map('intval', (array) $_SESSION['pricing_rates_last_updated']));
    if ($luIds !== []) {
        $luIn = implode(',', array_fill(0, count($luIds), '?'));
        $luStmt = Database::pdo()->prepare("SELECT name FROM raw_materials WHERE id IN ({$luIn}) ORDER BY name");
        $luStmt->execute(array_values($luIds));
        $lastUpdatedNames = array_map('strval', $luStmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }
}

admin_layout_start(['pageTitle' => 'Purchase rates', 'activeAdminNav' => 'pricing']);
$pageHeading = 'Purchase rates';
$pageDescription = 'Update daily purchase rates in bulk or by CSV. Rate updates never change selling prices — affected products must be reviewed and approved in Review Prices.';
$breadcrumbs = [
    ['label' => 'Catalogue'],
    ['label' => 'Pricing management'],
    ['label' => 'Purchase rates'],
];
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

$pricingTab = 'rates';
require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-nav.php';

if (!$useDb) {
    echo '<div class="at-admin-card"><div class="at-admin-card__body">Database is not ready.</div></div>';
    admin_layout_end();
    exit;
}
?>
<?php if ($hasLastUpdated && $lastUpdatedNames !== []): ?>
<div class="at-admin-card at-pricing-highlight-card">
    <div class="at-admin-card__body">
        <div>
            <div class="at-pricing-link-card__title">Next step: calculate affected products</div>
            <p class="at-pricing-hint"><?= count($lastUpdatedNames) ?> rate<?= count($lastUpdatedNames) === 1 ? ' was' : 's were' ?> updated (<?= Security::escape(implode(', ', $lastUpdatedNames)) ?>) — <strong>selling prices have not changed yet</strong>. Calculate to see the products that need a price review.</p>
        </div>
        <form method="post" class="flex-shrink-0" onsubmit="return confirm('Calculate affected products for all rates saved since the last calculation? You will review and approve prices in Review Prices — nothing publishes automatically.');">
            <?= Csrf::field() ?>
            <button type="submit" name="action" value="calculate" class="at-btn at-btn--primary at-focusable">Calculate affected products</button>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($previewEntry !== null):
    $pv = (array) $previewEntry['preview'];
    $counts = (array) ($pv['counts'] ?? []);
    $pvRows = (array) ($pv['rows'] ?? []);
    $blocked = !empty($pv['blocked']);
    ?>
<section class="at-admin-card at-pricing-section" id="import-preview" aria-labelledby="at-rates-h-preview">
    <header class="at-pricing-section__head">
        <h2 id="at-rates-h-preview">Import preview — <?= Security::escape((string) $previewEntry['filename']) ?></h2>
        <p>
            <?= (int) ($counts['total'] ?? 0) ?> rows:
            <?= (int) ($counts['changed'] ?? 0) ?> changed ·
            <?= (int) ($counts['unchanged'] ?? 0) ?> unchanged ·
            <?= (int) ($counts['blank'] ?? 0) ?> blank (skipped) ·
            <?= (int) ($counts['invalid'] ?? 0) ?> invalid ·
            <?= (int) ($counts['stale'] ?? 0) ?> outdated
        </p>
    </header>
    <div class="at-pricing-section__body">
        <?php if ($blocked): ?>
            <div class="at-alert at-alert--error">This file contains errors or rates that no longer match the current rates. Nothing can be imported — export a fresh file, fix it and upload again.</div>
        <?php endif; ?>
        <div class="at-pricing-tablewrap">
        <table class="at-admin-table at-admin-table--cards at-admin-table--compact">
            <thead><tr>
                <th class="is-grow">Material</th><th>Code</th><th class="at-pricing-cell--num">Existing rate</th><th class="at-pricing-cell--num">Imported rate</th><th class="at-pricing-cell--num">Difference</th><th>Status</th>
            </tr></thead>
            <tbody>
            <?php foreach ($pvRows as $r):
                $cur = $r['current_rate'] !== null ? (float) $r['current_rate'] : null;
                $imp = $r['imported_rate'] !== null ? (float) $r['imported_rate'] : null;
                $diff = ($cur !== null && $imp !== null) ? $imp - $cur : null;
                $st = (string) $r['status'];
                $badge = $st === 'changed' ? 'info' : ($st === 'unchanged' || $st === 'blank' ? 'neutral' : 'bad');
                ?>
                <tr>
                    <td data-label="Material" class="at-pricing-pack__variant is-grow"><?= Security::escape((string) ($r['name'] !== '' ? $r['name'] : $r['code'])) ?></td>
                    <td data-label="Code"><?= Security::escape((string) $r['code']) ?></td>
                    <td data-label="Existing rate" class="at-pricing-cell--num"><?= $cur !== null ? '₹' . number_format($cur, 2) : '—' ?></td>
                    <td data-label="Imported rate" class="at-pricing-cell--num"><?= $imp !== null ? '₹' . number_format($imp, 2) : '—' ?></td>
                    <td data-label="Difference" class="at-pricing-cell--num"><?php
                        if ($diff !== null && abs($diff) > 0.000001) {
                            $arrow = $diff > 0 ? '↑' : '↓';
                            echo $arrow . ' ₹' . number_format(abs($diff), 2);
                        } else {
                            echo '—';
                        }
                    ?></td>
                    <td data-label="Status">
                        <span class="at-status at-status--<?= $badge ?>"><?= Security::escape(ucfirst($st)) ?></span>
                        <?php if ((string) ($r['reason'] ?? '') !== '' && $st !== 'blank' && $st !== 'unchanged'): ?>
                            <div class="at-pricing-hint"><?= Security::escape((string) $r['reason']) ?></div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
    <footer class="at-pricing-section__foot">
        <p>Nothing is saved until you confirm.</p>
        <div class="at-pricing-inline">
            <form method="post">
                <?= Csrf::field() ?>
                <input type="hidden" name="token" value="<?= Security::escape($previewToken) ?>">
                <button type="submit" name="action" value="import_cancel" class="at-btn at-btn--ghost at-focusable">Cancel import</button>
            </form>
            <?php if (!$blocked && (int) ($counts['changed'] ?? 0) > 0): ?>
            <form method="post" onsubmit="return confirm('Import <?= (int) ($counts['changed'] ?? 0) ?> purchase rate<?= (int) ($counts['changed'] ?? 0) === 1 ? '' : 's' ?>? Selling prices will not change automatically.');">
                <?= Csrf::field() ?>
                <input type="hidden" name="token" value="<?= Security::escape($previewToken) ?>">
                <button type="submit" name="action" value="import_confirm" class="at-btn at-btn--primary at-focusable">Confirm and save <?= (int) ($counts['changed'] ?? 0) ?> rate<?= (int) ($counts['changed'] ?? 0) === 1 ? '' : 's' ?></button>
            </form>
            <?php endif; ?>
        </div>
    </footer>
</section>
<?php endif; ?>

<div class="at-admin-card at-pricing-filters">
    <div class="at-pricing-filters__row at-pricing-filters__row--wrap">
        <form method="get" class="at-pricing-filters__form">
            <div class="at-pricing-field at-pricing-filters__search">
                <label class="at-label" for="q">Search</label>
                <input id="q" name="q" type="search" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Material name or code">
            </div>
            <div class="at-pricing-field at-pricing-field--select">
                <label class="at-label" for="status">Status</label>
                <select id="status" name="status" class="at-select at-focusable">
                    <option value="active"<?= $listStatus === 'active' ? ' selected' : '' ?>>Active</option>
                    <option value="inactive"<?= $listStatus === 'inactive' ? ' selected' : '' ?>>Inactive</option>
                    <option value=""<?= $listStatus === '' ? ' selected' : '' ?>>All</option>
                </select>
            </div>
            <button type="submit" class="at-btn at-btn--secondary at-focusable">Search</button>
        </form>
        <form method="post" class="at-pricing-filters__export">
            <?= Csrf::field() ?>
            <button type="submit" name="action" value="export" class="at-btn at-btn--secondary at-focusable">Export rates CSV</button>
        </form>
    </div>
</div>

<form method="post" id="rates-save-form">
<?= Csrf::field() ?>
<input type="hidden" name="action" value="save_rates">
</form>

<section class="at-admin-card at-pricing-section" aria-labelledby="at-rates-h-entry">
    <header class="at-pricing-section__head at-pricing-section__head--split">
        <div>
            <h2 id="at-rates-h-entry">Daily rate entry</h2>
            <p>Type today&rsquo;s purchase rate only for the vegetables that changed.</p>
        </div>
        <div class="at-pricing-chip" data-rates-summary>Enter new rates — changes are calculated as you type.</div>
    </header>
    <div class="at-pricing-section__body">
        <div class="at-pricing-tablewrap">
        <table class="at-admin-table at-admin-table--cards at-pricing-rates-entry at-admin-table--compact" data-rates-table>
            <thead><tr>
                <th class="is-grow">Raw material</th><th>Code</th><th>Unit</th><th class="at-pricing-cell--num">Current rate</th><th>Last updated</th><th class="at-pricing-cell--num">New rate</th><th class="at-pricing-cell--num">Change</th>
            </tr></thead>
            <tbody>
            <?php foreach ($materials as $m):
                $mid = (int) $m['id'];
                $rate = (float) $m['purchase_rate'];
                $isActive = (int) $m['is_active'] === 1;
                ?>
                <tr data-rate-row data-current="<?= number_format($rate, 2, '.', '') ?>"<?= $isActive ? '' : ' class="opacity-60"' ?>>
                    <td data-label="Raw material" class="at-pricing-pack__variant is-grow">
                        <?= Security::escape((string) $m['name']) ?>
                        <?= $isActive ? '' : ' <span class="at-status at-status--neutral">Inactive</span>' ?>
                    </td>
                    <td data-label="Code"><?= Security::escape((string) $m['code']) ?></td>
                    <td data-label="Unit"><?= Security::escape(RawMaterialRepository::unitLabel((string) $m['purchase_unit'])) ?></td>
                    <td data-label="Current rate" class="at-pricing-cell--num">₹<?= number_format($rate, 2) ?></td>
                    <td data-label="Last updated"><?= Security::escape(admin_format_audit_datetime((string) ($m['updated_at'] ?? ''))) ?></td>
                    <td data-label="New rate" class="at-pricing-cell--num">
                        <input type="hidden" name="expected_rate[<?= $mid ?>]" value="<?= number_format($rate, 2, '.', '') ?>" form="rates-save-form">
                        <input type="number" name="new_rate[<?= $mid ?>]" form="rates-save-form"
                               class="at-input at-input--sm at-pricing-rateinput at-focusable"
                               step="0.01" min="0.01" inputmode="decimal" placeholder="<?= number_format($rate, 2, '.', '') ?>"
                               data-rate-input aria-label="New rate for <?= Security::escape((string) $m['name']) ?>"<?= $isActive ? '' : ' disabled' ?>>
                    </td>
                    <td data-label="Change" class="at-pricing-cell--num" data-rate-diff>—</td>
                </tr>
            <?php endforeach; ?>
            <?php if ($materials === []): ?>
                <tr><td colspan="7" class="at-pricing-empty at-pricing-empty--cell">No materials match. Adjust the search or add materials in Raw Materials.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
    <footer class="at-pricing-section__foot">
        <p>Only changed rates are saved. Inactive materials cannot be updated here — reactivate them in Raw Materials first. Saving never changes selling prices.</p>
        <button type="submit" form="rates-save-form" class="at-btn at-btn--primary at-focusable">Save rates</button>
    </footer>
</section>

<section class="at-admin-card at-pricing-section" aria-labelledby="at-rates-h-import">
    <header class="at-pricing-section__head">
        <h2 id="at-rates-h-import">Import rates from CSV</h2>
        <p>1. Export the current rates CSV · 2. Fill only the <code>new_rate</code> column · 3. Upload · 4. Review the preview · 5. Confirm. Materials are matched by code — names, codes and units are never changed by an import.</p>
    </header>
    <form method="post" enctype="multipart/form-data" class="at-pricing-section__body at-pricing-calc__row">
        <?= Csrf::field() ?>
        <div class="at-pricing-field at-pricing-filters__search">
            <label class="sr-only" for="rates_csv">Rates CSV file</label>
            <input id="rates_csv" type="file" name="rates_csv" accept=".csv,text/csv" class="at-input at-input--file at-focusable" required>
        </div>
        <button type="submit" name="action" value="import_upload" class="at-btn at-btn--secondary at-focusable">Upload and preview</button>
    </form>
</section>

<script>
(function () {
    var dirty = false;
    function fmt(n) { return '₹' + Math.abs(n).toFixed(2); }
    function refresh() {
        var changed = 0, up = 0, down = 0;
        document.querySelectorAll('[data-rate-row]').forEach(function (row) {
            var input = row.querySelector('[data-rate-input]');
            var diffCell = row.querySelector('[data-rate-diff]');
            var current = parseFloat(row.getAttribute('data-current'));
            var raw = input.value.trim();
            if (raw === '') {
                diffCell.textContent = '—';
                diffCell.style.color = '';
                row.removeAttribute('data-dirty');
                return;
            }
            var val = parseFloat(raw);
            if (isNaN(val)) {
                diffCell.textContent = 'invalid';
                row.setAttribute('data-dirty', '1');
                return;
            }
            var diff = val - current;
            if (Math.abs(diff) < 0.000001) {
                diffCell.textContent = 'unchanged';
                diffCell.style.color = '';
                row.removeAttribute('data-dirty');
                return;
            }
            var pct = current > 0 ? ' (' + (Math.abs(diff) / current * 100).toFixed(1) + '%)' : '';
            diffCell.textContent = (diff > 0 ? '↑ ' : '↓ ') + fmt(diff) + pct;
            diffCell.style.color = diff > 0 ? 'var(--at-danger)' : 'var(--at-success)';
            row.setAttribute('data-dirty', '1');
            changed++;
            if (diff > 0) { up++; } else { down++; }
        });
        dirty = changed > 0 || !!document.querySelector('[data-rate-input][data-dirty]');
        var summary = document.querySelector('[data-rates-summary]');
        if (summary) {
            summary.textContent = changed > 0
                ? changed + ' changed (' + up + ' increase' + (up === 1 ? '' : 's') + ', ' + down + ' decrease' + (down === 1 ? '' : 's') + ')'
                : 'Enter new rates — changes are calculated as you type.';
        }
    }
    document.querySelectorAll('[data-rate-input]').forEach(function (input) {
        input.addEventListener('input', function () {
            input.setAttribute('data-touched', '1');
            refresh();
        });
    });
    refresh();
    window.addEventListener('beforeunload', function (e) {
        if (document.querySelector('[data-rate-row][data-dirty]')) {
            e.preventDefault();
            e.returnValue = '';
        }
    });
    document.getElementById('rates-save-form').addEventListener('submit', function () {
        window.removeEventListener('beforeunload', function () {});
        document.querySelectorAll('[data-rate-row]').forEach(function (row) { row.removeAttribute('data-dirty'); });
    });
})();
</script>
<?php

admin_layout_end();
