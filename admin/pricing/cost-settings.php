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
<?php $costErr = static function (?string $m): void { if ($m !== null && $m !== '') { echo '<p class="at-pricing-error">' . Security::escape($m) . '</p>'; } }; ?>
<form method="post" class="at-admin-card at-pricing-section" aria-labelledby="at-cost-h-charges">
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="save_globals">
    <header class="at-pricing-section__head">
        <h2 id="at-cost-h-charges">Labour, preparation and wastage</h2>
        <p>Shop-wide defaults applied to every product unless a category or product sets its own. Zero means no charge.</p>
    </header>
    <div class="at-pricing-section__body">
        <p class="at-pricing-notice"><strong>Avoid double counting:</strong> if cutting or washing is already covered inside your labour charge, keep those charges at zero here. <strong>Per kg purchased</strong> applies to the full weight you buy (1 kg); <strong>per kg prepared</strong> applies only to what you sell after cleaning (e.g. 900 g).</p>
        <div class="at-pricing-overrides">
        <?php foreach (PricingCostSettings::CHARGES as $key => $label): ?>
            <div class="at-pricing-override">
                <div class="at-pricing-override__name">
                    <label class="at-label" for="<?= Security::escape($key) ?>_rate"><?= Security::escape($label) ?> (₹)</label>
                </div>
                <div class="at-pricing-override__rate">
                    <input id="<?= Security::escape($key) ?>_rate" name="<?= Security::escape($key) ?>_rate" type="number"
                           step="0.01" min="0" inputmode="decimal" class="at-input at-focusable" required
                           value="<?= Security::escape((string) $globals['charges'][$key]['rate']) ?>">
                </div>
                <div class="at-pricing-override__basis">
                    <label class="sr-only" for="<?= Security::escape($key) ?>_basis">Charged per for <?= Security::escape($label) ?></label>
                    <select id="<?= Security::escape($key) ?>_basis" name="<?= Security::escape($key) ?>_basis" class="at-select at-focusable" required>
                        <?php foreach (PricingCostSettings::BASES as $bkey => $blabel): ?>
                            <option value="<?= Security::escape($bkey) ?>"<?= (string) $globals['charges'][$key]['basis'] === $bkey ? ' selected' : '' ?>><?= Security::escape($blabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php $costErr($errors[$key . '_rate'] ?? null); $costErr($errors[$key . '_basis'] ?? null); ?>
            </div>
        <?php endforeach; ?>
        </div>
        <div class="at-pricing-grid">
            <div class="at-pricing-field">
                <label class="at-label" for="wastage_pct">Cleaning &amp; cutting wastage</label>
                <div class="at-pricing-affix">
                    <input id="wastage_pct" name="wastage_pct" type="number" step="0.01" min="0" max="100" inputmode="decimal"
                           class="at-input at-focusable" required
                           value="<?= Security::escape((string) $globals['wastage_pct']) ?>">
                    <span class="at-pricing-affix__tag" aria-hidden="true">%</span>
                </div>
                <p class="at-pricing-hint">Share of purchased material lost while cleaning, peeling or cutting. 10% wastage means 1 kg purchased gives 900 g to sell.</p>
                <?php $costErr($errors['wastage_pct'] ?? null); ?>
            </div>
            <div class="at-pricing-field">
                <label class="at-label" for="packaging_charge">Packaging charge (₹ per packet)</label>
                <input id="packaging_charge" name="packaging_charge" type="number" step="0.01" min="0" inputmode="decimal"
                       class="at-input at-focusable" required
                       value="<?= Security::escape((string) $globals['packaging_charge']) ?>">
                <p class="at-pricing-hint">Fallback used when no pack-size default or override matches.</p>
                <?php $costErr($errors['packaging_charge'] ?? null); ?>
            </div>
        </div>
    </div>
    <footer class="at-pricing-section__foot">
        <p>Saves everything above — not the pack-size table below.</p>
        <button type="submit" class="at-btn at-btn--primary at-focusable">Save charges &amp; wastage</button>
    </footer>
</form>

<form method="post" class="at-admin-card at-pricing-section" id="pack-defaults" aria-labelledby="at-cost-h-packs">
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="save_pack_defaults">
    <header class="at-pricing-section__head">
        <h2 id="at-cost-h-packs">Packaging charge by pack size</h2>
        <p>Default packaging charge per packet for common finished pack sizes. Used when a product, category or pack has not set its own packaging charge.</p>
    </header>
    <div class="at-pricing-section__body">
        <div class="at-pricing-tablewrap">
            <table class="at-admin-table at-admin-table--cards at-pricing-packdefaults">
                <thead><tr>
                    <th scope="col">Pack size</th>
                    <th scope="col">Packaging charge (₹)</th>
                    <th scope="col" class="at-pricing-cell--actions"><span class="sr-only">Remove</span></th>
                </tr></thead>
                <tbody id="at-pack-rows">
                <?php foreach ($packDefaults as $i => $row): ?>
                    <tr data-at-pack-row>
                        <td data-label="Pack size">
                            <div class="at-pricing-qty">
                                <input name="pack_qty[]" type="number" step="0.001" min="0" inputmode="decimal" aria-label="Pack quantity"
                                       class="at-input at-focusable" value="<?= Security::escape((string) $row['qty']) ?>" placeholder="e.g. 250">
                                <select name="pack_unit[]" class="at-select at-focusable" aria-label="Unit">
                                    <?php foreach (PricingUnits::UNITS as $unit): ?>
                                        <option value="<?= Security::escape($unit) ?>"<?= (string) ($row['qty_unit'] ?? '') === $unit ? ' selected' : '' ?>><?= Security::escape($unit) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </td>
                        <td data-label="Packaging charge (₹)">
                            <input name="pack_charge[]" type="number" step="0.01" min="0" inputmode="decimal" aria-label="Packaging charge"
                                   class="at-input at-focusable" value="<?= Security::escape((string) $row['charge']) ?>" placeholder="e.g. 5">
                        </td>
                        <td data-label="" class="at-pricing-cell--actions">
                            <button type="button" class="at-btn at-btn--sm at-btn--ghost at-focusable" data-at-remove-pack>Remove</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="at-pricing-inline">
            <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable" data-at-add-pack>+ Add pack size</button>
        </div>
        <?php foreach ($errors as $ekey => $eMsg): if (str_starts_with((string) $ekey, 'pack_')): ?>
            <?php $costErr((string) $eMsg); ?>
        <?php endif; endforeach; ?>
    </div>
    <footer class="at-pricing-section__foot">
        <p>Saves only the pack-size packaging table.</p>
        <button type="submit" class="at-btn at-btn--primary at-focusable">Save packaging defaults</button>
    </footer>
</form>

<?php admin_layout_end(); ?>
