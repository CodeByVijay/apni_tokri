<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('pricing');

$useDb = Install::isSchemaReady() && AdminAuth::check();
$self = url_base() . '/admin/pricing/cost-settings.php';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    if ($useDb) {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'save_globals') {
            $result = PricingCostSettings::saveGlobals($_POST);
            if ($result['ok']) {
                admin_flash_set('Cost settings saved.');
                header('Location: ' . $self, true, 302);
                exit;
            }
            $errors = $result['errors'] ?? ['form' => 'Save failed.'];
        } elseif ($action === 'save_pack_defaults') {
            $rows = [];
            $qtys = $_POST['pack_qty'] ?? [];
            if (is_array($qtys)) {
                $units = $_POST['pack_unit'] ?? [];
                $charges = $_POST['pack_charge'] ?? [];
                foreach ($qtys as $i => $qty) {
                    $qty = trim((string) $qty);
                    $unit = trim((string) (is_array($units) ? ($units[$i] ?? '') : ''));
                    $charge = trim((string) (is_array($charges) ? ($charges[$i] ?? '') : ''));
                    if ($qty === '' && $unit === '' && $charge === '') {
                        continue;
                    }
                    $rows[] = ['qty' => $qty, 'qty_unit' => $unit, 'charge' => $charge];
                }
            }
            $result = PricingCostSettings::savePackDefaults($rows);
            if ($result['ok']) {
                admin_flash_set('Packaging defaults saved.');
                header('Location: ' . $self . '#pack-defaults', true, 302);
                exit;
            }
            $errors = $result['errors'] ?? ['form' => 'Save failed.'];
        }
    } else {
        admin_flash_persistence_blocked('Cost settings saved (demo UI only).');
        header('Location: ' . $self, true, 302);
        exit;
    }
}

$globals = PricingCostSettings::globalDefaults();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $errors !== [] && (string) ($_POST['action'] ?? '') === 'save_globals') {
    foreach (PricingCostSettings::CHARGES as $key => $_l) {
        $globals['charges'][$key]['rate'] = trim((string) ($_POST[$key . '_rate'] ?? ''));
        $globals['charges'][$key]['basis'] = (string) ($_POST[$key . '_basis'] ?? '');
    }
    $globals['wastage_pct'] = trim((string) ($_POST['wastage_pct'] ?? ''));
    $globals['packaging_charge'] = trim((string) ($_POST['packaging_charge'] ?? ''));
    $globals['margin_pct'] = trim((string) ($_POST['margin_pct'] ?? ''));
}
$packDefaults = PricingCostSettings::packDefaults();
if ($packDefaults === []) {
    $packDefaults = [['qty' => '', 'qty_unit' => 'g', 'charge' => '']];
}

admin_layout_start(['pageTitle' => 'Cost settings', 'activeAdminNav' => 'pricing']);
$pageHeading = 'Cost settings';
$pageDescription = 'Default processing charges, wastage and packaging costs shared by all products. Category and product pages can override each setting individually.';
$breadcrumbs = [
    ['label' => 'Catalogue'],
    ['label' => 'Pricing management'],
    ['label' => 'Cost settings'],
];
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

$pricingTab = 'cost';
require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-nav.php';

if ($errors !== []) {
    echo '<div class="at-alert at-alert--error mb-4">' . Security::escape(implode(' ', $errors)) . '</div>';
}
?>
<form method="post" class="at-admin-card max-w-3xl mb-4">
    <div class="at-admin-card__body space-y-4">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="save_globals">
        <div>
            <h3 class="font-bold text-sm">Labour and preparation charges</h3>
            <p class="text-xs at-muted mt-1">Charges to make the product ready for sale. Zero means no charge.
               <strong>Important:</strong> if cutting or washing work is already covered inside your labour charge, keep those charges at zero here so they are not counted twice.</p>
            <p class="text-xs at-muted mt-1"><strong>Per kg purchased vs per kg prepared:</strong> if you buy 1 kg of vegetables and get 900 g after cleaning and cutting, a charge per kg <em>purchased</em> applies to the full 1 kg, while a charge per kg <em>prepared</em> applies only to the 900 g you actually sell.</p>
        </div>
        <?php
        $chargeGroups = [
            'labour' => null, 'cutting' => null, 'washing' => null,
            'utilities' => 'Electricity, water and other charges', 'other' => null,
        ];
        $groupHeaded = [];
        foreach (PricingCostSettings::CHARGES as $key => $label):
            if ($key === 'utilities' && !isset($groupHeaded['utilities'])):
                $groupHeaded['utilities'] = true;
                ?>
                <h4 class="font-bold text-sm mt-2 mb-0">Electricity, water and other charges</h4>
            <?php endif; ?>
            <div class="grid sm:grid-cols-2 gap-3">
                <div>
                    <label class="at-label" for="<?= Security::escape($key) ?>_rate"><?= Security::escape($label) ?> (₹)</label>
                    <input id="<?= Security::escape($key) ?>_rate" name="<?= Security::escape($key) ?>_rate" type="number"
                           step="0.01" min="0" inputmode="decimal" class="at-input at-focusable" required
                           value="<?= Security::escape((string) $globals['charges'][$key]['rate']) ?>">
                    <?php if (isset($errors[$key . '_rate'])): ?><p class="text-xs mt-1" style="color:var(--at-danger)"><?= Security::escape($errors[$key . '_rate']) ?></p><?php endif; ?>
                </div>
                <div>
                    <label class="at-label" for="<?= Security::escape($key) ?>_basis">Charged per</label>
                    <select id="<?= Security::escape($key) ?>_basis" name="<?= Security::escape($key) ?>_basis" class="at-select at-focusable" required>
                        <?php foreach (PricingCostSettings::BASES as $bkey => $blabel): ?>
                            <option value="<?= Security::escape($bkey) ?>"<?= (string) $globals['charges'][$key]['basis'] === $bkey ? ' selected' : '' ?>><?= Security::escape($blabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (isset($errors[$key . '_basis'])): ?><p class="text-xs mt-1" style="color:var(--at-danger)"><?= Security::escape($errors[$key . '_basis']) ?></p><?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <h4 class="font-bold text-sm mt-2 mb-0">Cleaning and cutting wastage</h4>
        <div class="grid sm:grid-cols-2 gap-3">
            <div>
                <label class="at-label" for="wastage_pct">Wastage (%)</label>
                <input id="wastage_pct" name="wastage_pct" type="number" step="0.01" min="0" max="100" inputmode="decimal"
                       class="at-input at-focusable" required
                       value="<?= Security::escape((string) $globals['wastage_pct']) ?>">
                <p class="text-xs at-muted mt-1">Percentage of purchased material lost during cleaning, peeling or cutting. Example: 10% wastage means 1 kg purchased gives 900 g to sell.</p>
                <?php if (isset($errors['wastage_pct'])): ?><p class="text-xs mt-1" style="color:var(--at-danger)"><?= Security::escape($errors['wastage_pct']) ?></p><?php endif; ?>
            </div>
            <div>
                <label class="at-label" for="packaging_charge">Packaging charge (₹ per packet)</label>
                <input id="packaging_charge" name="packaging_charge" type="number" step="0.01" min="0" inputmode="decimal"
                       class="at-input at-focusable" required
                       value="<?= Security::escape((string) $globals['packaging_charge']) ?>">
                <p class="text-xs at-muted mt-1">Fallback charge when no pack-size default or override matches.</p>
                <?php if (isset($errors['packaging_charge'])): ?><p class="text-xs mt-1" style="color:var(--at-danger)"><?= Security::escape($errors['packaging_charge']) ?></p><?php endif; ?>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-3 pt-1">
            <button type="submit" class="at-btn at-btn--primary at-focusable">Save charges &amp; wastage</button>
            <span class="text-xs at-muted">Saves everything above — not the pack-size table below.</span>
        </div>
    </div>
</form>

<form method="post" class="at-admin-card max-w-3xl" id="pack-defaults">
    <div class="at-admin-card__body space-y-3">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="save_pack_defaults">
        <div>
            <h3 class="font-bold text-sm">Packaging charge by pack size</h3>
            <p class="text-xs at-muted mt-1">Default packaging charge per packet for common finished pack sizes. These apply when a product, category or variant has not set its own packaging charge.</p>
        </div>
        <div class="at-admin-table-wrap">
            <table class="at-admin-table at-admin-table--compact">
                <thead><tr>
                    <th scope="col">Pack quantity</th>
                    <th scope="col">Unit</th>
                    <th scope="col">Packaging charge (₹)</th>
                    <th scope="col"><span class="sr-only">Remove</span></th>
                </tr></thead>
                <tbody id="at-pack-rows">
                <?php foreach ($packDefaults as $i => $row): ?>
                    <tr data-at-pack-row>
                        <td data-label="Pack quantity">
                            <input name="pack_qty[]" type="number" step="0.001" min="0" inputmode="decimal"
                                   class="at-input at-focusable" value="<?= Security::escape((string) $row['qty']) ?>" placeholder="e.g. 250">
                        </td>
                        <td data-label="Unit">
                            <select name="pack_unit[]" class="at-select at-focusable">
                                <?php foreach (PricingUnits::UNITS as $unit): ?>
                                    <option value="<?= Security::escape($unit) ?>"<?= (string) ($row['qty_unit'] ?? '') === $unit ? ' selected' : '' ?>><?= Security::escape($unit) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td data-label="Packaging charge (₹)">
                            <input name="pack_charge[]" type="number" step="0.01" min="0" inputmode="decimal"
                                   class="at-input at-focusable" value="<?= Security::escape((string) $row['charge']) ?>" placeholder="e.g. 5">
                        </td>
                        <td data-label="" class="text-right">
                            <button type="button" class="at-btn at-btn--sm at-btn--ghost at-focusable" data-at-remove-pack>Remove</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="flex flex-wrap gap-3">
            <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable" data-at-add-pack>Add pack size</button>
            <button type="submit" class="at-btn at-btn--primary at-focusable">Save packaging defaults</button>
        </div>
        <?php foreach ($errors as $ekey => $eMsg): if (str_starts_with((string) $ekey, 'pack_')): ?>
            <p class="text-xs" style="color:var(--at-danger)"><?= Security::escape($eMsg) ?></p>
        <?php endif; endforeach; ?>
    </div>
</form>

<?php admin_layout_end(); ?>
