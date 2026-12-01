<?php

declare(strict_types=1);

/**
 * "Cost & Pricing" tab for admin/products/edit.php.
 *
 * Expected variables (set by the page before require):
 *   $pricingProductId     int
 *   $pricingVariants      array<int, array<string, mixed>>  display variant rows (id, name)
 *   $pricingIngredients   array<int, array<string, mixed>>  display ingredient rows
 *   $pricingVariantCosts  array<int, array<string, mixed>>  variant_id => cost row
 *   $pricingOverrides     array<string, mixed>              input values for override fields
 *   $pricingEffective     array<string, mixed>              PricingCostSettings::resolveForProduct()
 *   $pricingMaterials     array<int, array<string, mixed>>  RawMaterialRepository::listAll()
 *   $pricingPackDefaults  array<int, array<string, mixed>>  PricingCostSettings::packDefaults()
 *   $pricingErrors        array<string, string>
 *   $pricingReviewRows    array<int, array<string, mixed>>  PricingReview::forProduct() rows
 *   $pricingCanPublish    bool                            pricing.publish permission
 */

$simpleRealRows = array_values(array_filter((array) $pricingIngredients, static fn ($r): bool => (int) ($r['raw_material_id'] ?? 0) > 0));
$simpleState = class_exists('ProductCosting') ? ProductCosting::simpleModeState($simpleRealRows) : ['eligible' => false, 'material_id' => null];
$simpleMaterial = (int) ($simpleState['material_id'] ?? 0);
$simpleWastage = '';
foreach ($simpleRealRows as $si) {
    $tw = trim((string) ($si['wastage_pct'] ?? ''));
    if ($tw !== '') { $simpleWastage = $tw; break; }
}
$pricingSourceLabels = [
    'global' => 'Global default',
    'category' => 'Category default',
    'product' => 'Product override',
    'variant' => 'Variant override',
    'pack_default' => 'Pack-size default',
];
$pricingBasisShort = [
    'per_kg_purchased' => 'per kg purchased',
    'per_kg_finished' => 'per kg finished',
    'per_packet' => 'per packet',
];
$pricingMaterialOptions = [];
foreach ($pricingMaterials as $m) {
    $mid = (int) $m['id'];
    $pricingMaterialOptions[$mid] = $m;
}
$pricingSavedVariants = [];
foreach ($pricingVariants as $pv) {
    $pvid = (int) ($pv['id'] ?? 0);
    if ($pvid > 0) {
        $pricingSavedVariants[$pvid] = (string) ($pv['name'] ?? ('Variant ' . $pvid));
    }
}
if ($pricingIngredients === []) {
    $pricingIngredients = [[
        'raw_material_id' => '', 'qty' => '', 'qty_unit' => '', 'wastage_pct' => '', 'variant_id' => 0,
    ]];
}
$simpleActive = !empty($_POST['simple_mode'])
    || ($_SERVER['REQUEST_METHOD'] !== 'POST' && $simpleState['eligible'] && $simpleRealRows === [])
    || ($simpleMaterial > 0 && $simpleRealRows !== [] && count(array_unique(array_map(static fn ($r) => (int) ($r['raw_material_id'] ?? 0), $simpleRealRows))) === 1);
$showAdvancedPricing = !$simpleState['eligible']
    || !empty($_POST['advanced_pricing'])
    || (!$simpleActive && $simpleRealRows !== []);
$hideAdvancedUi = $simpleState['eligible'] && $simpleActive && !$showAdvancedPricing;
$selectedSimpleMaterial = (int) ($_POST['simple_material'] ?? ($simpleActive ? $simpleMaterial : 0));
$selectedMaterialRow = $pricingMaterialOptions[$selectedSimpleMaterial] ?? null;
foreach ($pricingSavedVariants as $pvid => $pvname) {
    if (!isset($pricingVariantCosts[$pvid])) {
        $pricingVariantCosts[$pvid] = [];
    }
    $guess = ProductPricingAdmin::guessPackFromVariantName($pvname);
    if ($guess !== null) {
        if (trim((string) ($pricingVariantCosts[$pvid]['qty'] ?? '')) === '') {
            $pricingVariantCosts[$pvid]['qty'] = $guess['qty'];
        }
        if (trim((string) ($pricingVariantCosts[$pvid]['qty_unit'] ?? '')) === '') {
            $pricingVariantCosts[$pvid]['qty_unit'] = $guess['unit'];
        }
    }
}
$pricingDisplayNum = static function ($v): string {
    if ($v === null || $v === '') {
        return '';
    }
    if (!is_numeric($v)) {
        return (string) $v;
    }

    return rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
};
?>
<input type="hidden" name="pricing_present" value="1">
<input type="hidden" name="pricing_save_mode" value="" data-at-pricing-save-mode form="at-product-edit-form">
<div class="at-pricing-panel" data-at-product-pricing-panel>
<div class="at-admin-card at-pricing-section">
    <div class="at-admin-card__head">
        <h2>Cost configuration</h2>
        <p class="at-muted">Set up ingredients and pack weights. Defaults apply for labour, packaging and margin unless you open advanced settings.</p>
    </div>
    <div class="at-admin-card__body space-y-3">
        <div>
<?php if ($simpleState['eligible']): ?>
            <div class="at-pricing-simple mb-3" data-at-pricing-simple-panel>
                <p class="at-pricing-simple__title m-0">Simple setup — one vegetable (fresh-cut)</p>
                <p class="text-xs at-muted mb-2 mt-1">Pick the vegetable and wastage. Pack names (100g, 250g, 1kg) fill quantities below.</p>
                <label class="flex items-center gap-2 mb-2 text-sm font-semibold">
                    <input type="checkbox" name="simple_mode" value="1" <?= $simpleActive ? 'checked' : '' ?> class="at-focusable" data-at-simple-mode-toggle>
                    Use simple setup
                </label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3" data-at-simple-fields>
                    <div>
                        <label class="at-label">Vegetable / ingredient</label>
                        <select name="simple_material" class="at-select at-focusable" data-at-simple-material-select>
                            <option value="">Choose…</option>
                            <?php foreach ((array) $pricingMaterials as $sm): ?>
                                <option value="<?= (int) $sm['id'] ?>" data-purchase-rate="<?= Security::escape(number_format((float) $sm['purchase_rate'], 2, '.', '')) ?>" data-purchase-unit="<?= Security::escape((string) $sm['purchase_unit']) ?>"<?= $selectedSimpleMaterial === (int) $sm['id'] ? ' selected' : '' ?>><?= Security::escape((string) $sm['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="at-pricing-simple__rate" data-at-simple-material-rate aria-live="polite">
                            <?php if ($selectedMaterialRow !== null): ?>
                                Today&rsquo;s rate: ₹<?= Security::escape(number_format((float) $selectedMaterialRow['purchase_rate'], 2)) ?>/<?= Security::escape((string) $selectedMaterialRow['purchase_unit']) ?>
                            <?php else: ?>
                                <span class="at-muted font-normal">Choose a vegetable to see today&rsquo;s purchase rate.</span>
                            <?php endif; ?>
                        </p>
                    </div>
                    <div>
                        <label class="at-label">Cleaning &amp; cutting wastage %</label>
                        <input type="number" name="simple_wastage" step="0.01" min="0" max="90" inputmode="decimal" class="at-input at-focusable"
                               value="<?= Security::escape((string) ($_POST['simple_wastage'] ?? ($simpleWastage !== '' ? $simpleWastage : (string) ($pricingEffective['wastage_pct']['value'] ?? '')))) ?>" placeholder="e.g. 15">
                    </div>
                </div>
                <label class="flex items-center gap-2 mt-3 text-xs at-muted">
                    <input type="checkbox" name="advanced_pricing" value="1" class="at-focusable" data-at-advanced-pricing-toggle<?= $showAdvancedPricing ? ' checked' : '' ?>>
                    Show advanced ingredient &amp; charge overrides
                </label>
                <?php if ($simpleRealRows !== [] && $simpleActive): ?>
                    <p class="at-pricing-simple__notice">Simple setup rebuilds ingredient rows from pack sizes. Multi-ingredient recipes stay unchanged unless you turn off simple setup first.</p>
                <?php endif; ?>
            </div>
<?php endif; ?>
        <div data-at-pricing-advanced class="<?= $hideAdvancedUi ? 'hidden' : '' ?>"<?= $hideAdvancedUi ? ' hidden' : '' ?>>
        <h3 class="font-bold text-sm">Raw materials &amp; ingredients (advanced)</h3>
        <p class="text-xs at-muted mt-1">For combo kits and custom recipes.</p>
        <?php if ($pricingMaterials === []) : ?>
            <p class="text-sm at-muted">No raw materials yet. <a class="underline" href="<?= Security::escape(url_base()) ?>/admin/pricing/edit.php">Add a raw material</a> first.</p>
        <?php else: ?>
        <div class="at-admin-table-wrap">
            <table class="at-admin-table at-admin-table--cards">
                <thead><tr>
                    <th scope="col">Ingredient</th>
                    <th scope="col">Qty</th>
                    <th scope="col">Unit</th>
                    <th scope="col">Wastage %</th>
                    <th scope="col">Applies to</th>
                    <th scope="col" class="text-right"><span class="sr-only">Remove</span></th>
                </tr></thead>
                <tbody id="at-ingredient-rows">
                <?php foreach ($pricingIngredients as $ing):
                    $ingMid = (int) ($ing['raw_material_id'] ?? 0);
                    $ingVariant = (int) ($ing['variant_id'] ?? 0);
                    $ingMaterial = $pricingMaterialOptions[$ingMid] ?? null;
                    $ingInactive = $ingMaterial !== null && (int) ($ingMaterial['is_active'] ?? 0) !== 1; ?>
                    <tr data-at-ingredient-row>
                        <td data-label="Ingredient">
                            <select name="ing_material[]" class="at-select at-focusable">
                                <option value="">Choose material…</option>
                                <?php foreach ($pricingMaterials as $m):
                                    $mmid = (int) $m['id'];
                                    $mlabel = (string) $m['name'] . ' — ₹' . number_format((float) $m['purchase_rate'], 2) . '/' . (string) $m['purchase_unit'];
                                    if ((int) ($m['is_active'] ?? 0) !== 1) {
                                        $mlabel .= ' (inactive)';
                                    }
                                    ?>
                                    <option value="<?= $mmid ?>"<?= $mmid === $ingMid ? ' selected' : '' ?>><?= Security::escape($mlabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($ingInactive): ?>
                                <p class="text-xs mt-1" style="color:var(--at-danger)" data-at-ingredient-flag>This material is inactive — it stays linked, but cannot be added to other products.</p>
                            <?php endif; ?>
                        </td>
                        <td data-label="Qty">
                            <input name="ing_qty[]" type="number" step="0.001" min="0" inputmode="decimal" class="at-input at-focusable"
                                   value="<?= Security::escape((string) ($ing['qty'] ?? '')) ?>" placeholder="e.g. 200">
                        </td>
                        <td data-label="Unit">
                            <select name="ing_unit[]" class="at-select at-focusable">
                                <?php foreach (PricingUnits::UNITS as $u): ?>
                                    <option value="<?= Security::escape($u) ?>"<?= (string) ($ing['qty_unit'] ?? '') === $u ? ' selected' : '' ?>><?= Security::escape($u) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td data-label="Wastage %">
                            <input name="ing_wastage[]" type="number" step="0.01" min="0" max="100" inputmode="decimal" class="at-input at-focusable"
                                   value="<?= Security::escape((string) ($ing['wastage_pct'] ?? '')) ?>"
                                   placeholder="<?= Security::escape((string) ($pricingEffective['wastage_pct']['value'] ?? 0)) ?> (default)">
                        </td>
                        <td data-label="Applies to">
                            <select name="ing_scope[]" class="at-select at-focusable">
                                <option value="">All pack sizes</option>
                                <?php foreach ($pricingSavedVariants as $pvid => $pvname): ?>
                                    <option value="<?= $pvid ?>"<?= $ingVariant === $pvid ? ' selected' : '' ?>><?= Security::escape($pvname) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td data-label="" class="text-right">
                            <button type="button" class="at-btn at-btn--sm at-btn--ghost at-focusable" data-at-remove-ingredient>Remove</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable" data-at-add-ingredient>+ Add ingredient</button>
        <p class="text-xs at-muted">Base rows apply to every variant and are scaled by the variant's recipe multiplier below. Pick a specific variant when that pack needs a different quantity.</p>
        <?php endif; ?>
        <?php if (isset($pricingErrors['ingredients'])): ?><p class="text-xs" style="color:var(--at-danger)"><?= Security::escape($pricingErrors['ingredients']) ?></p><?php endif; ?>
        <?php foreach ($pricingErrors as $peKey => $peMsg): if (str_starts_with((string) $peKey, 'ing_')): ?>
            <p class="text-xs" style="color:var(--at-danger)"><?= Security::escape($peMsg) ?></p>
        <?php endif; endforeach; ?>
        <details class="mt-3">
            <summary class="font-bold text-sm cursor-pointer">Cost &amp; margin overrides <span class="at-muted font-normal">(optional)</span></summary>
            <div class="space-y-3 mt-3">
                <?php foreach (PricingCostSettings::CHARGES as $pk => $plabel):
                    $eff = $pricingEffective['charges'][$pk];
                    $effText = '₹' . rtrim(rtrim(number_format((float) $eff['rate'], 2, '.', ''), '0'), '.')
                        . ' ' . ($pricingBasisShort[$eff['basis']] ?? $eff['basis'])
                        . ' — ' . ($pricingSourceLabels[$eff['source']] ?? $eff['source']);
                    $oRate = $pricingOverrides[$pk . '_rate'] ?? null;
                    $oBasis = $pricingOverrides[$pk . '_basis'] ?? null; ?>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div>
                            <label class="at-label" for="pr_<?= Security::escape($pk) ?>_rate"><?= Security::escape($plabel) ?> (₹)</label>
                            <input id="pr_<?= Security::escape($pk) ?>_rate" name="<?= Security::escape($pk) ?>_rate" type="number"
                                   step="0.01" min="0" inputmode="decimal" class="at-input at-focusable"
                                   value="<?= $oRate === null || $oRate === '' ? '' : Security::escape((string) $oRate) ?>"
                                   placeholder="<?= Security::escape((string) $eff['rate']) ?> (inherited)">
                            <p class="text-xs at-muted mt-1">Effective: <?= Security::escape($effText) ?></p>
                            <?php if (isset($pricingErrors[$pk . '_rate'])): ?><p class="text-xs mt-1" style="color:var(--at-danger)"><?= Security::escape($pricingErrors[$pk . '_rate']) ?></p><?php endif; ?>
                        </div>
                        <div>
                            <label class="at-label" for="pr_<?= Security::escape($pk) ?>_basis">Basis</label>
                            <select id="pr_<?= Security::escape($pk) ?>_basis" name="<?= Security::escape($pk) ?>_basis" class="at-select at-focusable">
                                <?php foreach (PricingCostSettings::BASES as $bk => $bl):
                                    $sel = ($oBasis === $bk) || ($oBasis === null && $eff['basis'] === $bk) ? ' selected' : ''; ?>
                                    <option value="<?= Security::escape($bk) ?>"<?= $sel ?>><?= Security::escape($bl) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (isset($pricingErrors[$pk . '_basis'])): ?><p class="text-xs mt-1" style="color:var(--at-danger)"><?= Security::escape($pricingErrors[$pk . '_basis']) ?></p><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                <div class="grid sm:grid-cols-3 gap-3">
                    <?php foreach ([
                        'wastage_pct' => ['label' => 'Wastage (%)', 'suffix' => '%'],
                        'packaging_charge' => ['label' => 'Packaging (₹/packet)', 'suffix' => '₹'],
                        'margin_pct' => ['label' => 'Profit margin (%)', 'suffix' => '%'],
                    ] as $pk => $meta):
                        $eff = $pricingEffective[$pk];
                        $ov = $pricingOverrides[$pk] ?? null; ?>
                        <div>
                            <label class="at-label" for="pr_<?= Security::escape($pk) ?>"><?= Security::escape($meta['label']) ?></label>
                            <input id="pr_<?= Security::escape($pk) ?>" name="<?= Security::escape($pk) ?>" type="number"
                                   step="0.01" min="0" <?= $pk !== 'packaging_charge' ? 'max="100"' : '' ?> inputmode="decimal"
                                   class="at-input at-focusable"
                                   value="<?= $ov === null || $ov === '' ? '' : Security::escape((string) $ov) ?>"
                                   placeholder="<?= Security::escape((string) $eff['value']) ?> (inherited)">
                            <p class="text-xs at-muted mt-1">Effective: <?= Security::escape((string) $eff['value']) ?><?= Security::escape($meta['suffix']) ?> — <?= Security::escape($pricingSourceLabels[$eff['source']] ?? $eff['source']) ?></p>
                            <?php if (isset($pricingErrors[$pk])): ?><p class="text-xs mt-1" style="color:var(--at-danger)"><?= Security::escape($pricingErrors[$pk]) ?></p><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </details>
        </div>
    </div>
</div>

<div class="at-admin-card at-pricing-section">
    <div class="at-admin-card__head">
        <h2><?= ($simpleState['eligible'] && $simpleActive) ? 'Pack sizes for costing' : 'Variant cost configuration' ?></h2>
        <p class="at-muted"><?= ($simpleState['eligible'] && $simpleActive)
            ? 'Confirm each pack&rsquo;s weight. Packaging and prep use shop defaults unless you set overrides in advanced settings.'
            : 'Finished pack details for cost calculation. These do not change variant prices or stock.' ?></p>
    </div>
    <div class="at-admin-card__body space-y-3">
        <?php if ($pricingSavedVariants === []): ?>
            <p class="at-pricing-empty">Save the product first to configure cost details for its variants.</p>
        <?php else: ?>
        <div class="at-admin-table-wrap">
            <table class="at-admin-table at-admin-table--cards at-pricing-table--pack">
                <thead><tr>
                    <th scope="col">Variant</th>
                    <th scope="col">Pack quantity</th>
                    <th scope="col">Unit</th>
                    <th scope="col" data-at-vcost-multiplier-col class="<?= ($simpleState['eligible'] && $simpleActive && !$showAdvancedPricing) ? 'hidden' : '' ?>">Qty multiplier</th>
                    <th scope="col" data-at-vcost-charge-cols class="<?= ($simpleState['eligible'] && $simpleActive && !$showAdvancedPricing) ? 'hidden' : '' ?>">Packaging ₹</th>
                    <th scope="col" data-at-vcost-charge-cols class="<?= ($simpleState['eligible'] && $simpleActive && !$showAdvancedPricing) ? 'hidden' : '' ?>">Prep ₹</th>
                    <th scope="col" data-at-vcost-charge-cols class="<?= ($simpleState['eligible'] && $simpleActive && !$showAdvancedPricing) ? 'hidden' : '' ?>">Other ₹</th>
                </tr></thead>
                <tbody>
                <?php foreach ($pricingSavedVariants as $pvid => $pvname):
                    $vc = $pricingVariantCosts[$pvid] ?? [];
                    $resolvedPack = PricingCostSettings::resolvePackagingCharge($pvid); ?>
                    <tr>
                        <td data-label="Variant" class="font-semibold"><?= Security::escape($pvname) ?></td>
                        <td data-label="Pack quantity" class="is-num">
                            <input name="vcost[<?= $pvid ?>][qty]" type="number" step="0.001" min="0" inputmode="decimal"
                                   class="at-input at-focusable"
                                   value="<?= Security::escape($pricingDisplayNum($vc['qty'] ?? '')) ?>" placeholder="e.g. 250">
                        </td>
                        <td data-label="Unit">
                            <select name="vcost[<?= $pvid ?>][qty_unit]" class="at-select at-focusable">
                                <option value=""></option>
                                <?php foreach (PricingUnits::UNITS as $u): ?>
                                    <option value="<?= Security::escape($u) ?>"<?= (string) ($vc['qty_unit'] ?? '') === $u ? ' selected' : '' ?>><?= Security::escape($u) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td data-label="Qty multiplier" data-at-vcost-multiplier-col class="<?= ($simpleState['eligible'] && $simpleActive && !$showAdvancedPricing) ? 'hidden' : '' ?>">
                            <input name="vcost[<?= $pvid ?>][recipe_multiplier]" type="number" step="0.001" min="0" inputmode="decimal"
                                   class="at-input at-focusable" style="min-width:4.5rem"
                                   value="<?= Security::escape((string) ($vc['recipe_multiplier'] ?? '')) ?>" placeholder="1">
                        </td>
                        <td data-label="Packaging ₹" data-at-vcost-charge-cols class="<?= ($simpleState['eligible'] && $simpleActive && !$showAdvancedPricing) ? 'hidden' : '' ?>">
                            <input name="vcost[<?= $pvid ?>][packaging_charge]" type="number" step="0.01" min="0" inputmode="decimal"
                                   class="at-input at-focusable" style="min-width:5rem"
                                   value="<?= Security::escape((string) ($vc['packaging_charge'] ?? '')) ?>"
                                   placeholder="<?= Security::escape(rtrim(rtrim(number_format((float) $resolvedPack['value'], 2, '.', ''), '0'), '.')) ?>">
                            <p class="text-xs at-muted mt-1">blank = <?= Security::escape($pricingSourceLabels[$resolvedPack['source']] ?? $resolvedPack['source']) ?></p>
                        </td>
                        <td data-label="Prep ₹" data-at-vcost-charge-cols class="<?= ($simpleState['eligible'] && $simpleActive && !$showAdvancedPricing) ? 'hidden' : '' ?>">
                            <input name="vcost[<?= $pvid ?>][prep_charge]" type="number" step="0.01" min="0" inputmode="decimal"
                                   class="at-input at-focusable" style="min-width:5rem"
                                   value="<?= Security::escape((string) ($vc['prep_charge'] ?? '')) ?>" placeholder="0">
                        </td>
                        <td data-label="Other ₹" data-at-vcost-charge-cols class="<?= ($simpleState['eligible'] && $simpleActive && !$showAdvancedPricing) ? 'hidden' : '' ?>">
                            <input name="vcost[<?= $pvid ?>][other_charge]" type="number" step="0.01" min="0" inputmode="decimal"
                                   class="at-input at-focusable" style="min-width:5rem"
                                   value="<?= Security::escape((string) ($vc['other_charge'] ?? '')) ?>" placeholder="0">
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="text-xs at-muted<?= ($simpleState['eligible'] && $simpleActive && !$showAdvancedPricing) ? ' hidden' : '' ?>" data-at-vcost-multiplier-help>Qty multiplier scales the ingredient quantities above for this pack size — leave blank for no scaling, enter 2 for double, 0.5 for half. Pack sizes added in the Variants &amp; stock tab appear here after saving.</p>
        <?php endif; ?>
        <?php foreach ($pricingErrors as $peKey => $peMsg): if (str_starts_with((string) $peKey, 'vcost_')): ?>
            <p class="text-xs" style="color:var(--at-danger)"><?= Security::escape($peMsg) ?></p>
        <?php endif; endforeach; ?>
    </div>
</div>

<?php if ($pricingProductId > 0): ?>
<div class="at-pricing-save-bar">
    <p class="at-pricing-save-bar__hint">Saves <strong>costing only</strong> — not product name or stock. Calculates suggested selling prices for review below.</p>
    <button type="submit" name="action" value="save_pricing_calc" class="at-btn at-btn--primary at-focusable" data-at-submit-once data-at-save-pricing-calc form="at-product-edit-form">
        Save &amp; calculate prices
    </button>
</div>
<?php endif; ?>

<?php
$pricingLinkedMaterials = [];
foreach ($pricingIngredients as $ingLink) {
    $ingLinkMid = (int) ($ingLink['raw_material_id'] ?? 0);
    if ($ingLinkMid > 0 && isset($pricingMaterialOptions[$ingLinkMid])) {
        $pricingLinkedMaterials[$ingLinkMid] = $pricingMaterialOptions[$ingLinkMid];
    }
}
if ($pricingLinkedMaterials !== [] && !($simpleState['eligible'] && $simpleActive && !$showAdvancedPricing)): ?>
<div class="at-admin-card">
    <div class="at-admin-card__body space-y-3">
        <div>
            <h3 class="font-bold text-sm">Raw material purchase rates</h3>
            <p class="text-xs at-muted mt-1">These rates are <strong>shared across all products</strong> using each material — updating here changes the cost basis everywhere. Updating a rate never changes selling prices automatically; affected price suggestions will need recalculation.</p>
        </div>
        <div class="at-admin-table-wrap">
            <table class="at-admin-table at-admin-table--cards">
                <thead><tr>
                    <th scope="col">Raw material</th>
                    <th scope="col" class="text-right">Current rate</th>
                    <th scope="col">New rate (₹)</th>
                    <th scope="col" class="text-right"><span class="sr-only">Update</span></th>
                </tr></thead>
                <tbody>
                <?php foreach ($pricingLinkedMaterials as $rateMat):
                    $rateMid = (int) $rateMat['id']; ?>
                    <tr>
                        <td data-label="Raw material"><?= Security::escape((string) $rateMat['name']) ?></td>
                        <td data-label="Current rate" class="text-right">₹<?= Security::escape(number_format((float) $rateMat['purchase_rate'], 2)) ?>/<?= Security::escape((string) $rateMat['purchase_unit']) ?></td>
                        <td data-label="New rate (₹)">
                            <input name="purchase_rate" type="number" step="0.01" min="0" inputmode="decimal" class="at-input at-focusable" style="max-width:8rem"
                                   form="at-rate-form-<?= $rateMid ?>" value="<?= Security::escape(number_format((float) $rateMat['purchase_rate'], 2, '.', '')) ?>">
                        </td>
                        <td data-label="" class="text-right">
                            <button type="submit" class="at-btn at-btn--sm at-btn--secondary at-focusable" form="at-rate-form-<?= $rateMid ?>"
                                    onclick="return window.confirm('Update the shared purchase rate for <?= Security::escape((string) $rateMat['name']) ?>? This affects every product using this material. No selling prices will change automatically.');">Update purchase rate</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="at-admin-card at-pricing-section">
    <div class="at-admin-card__head">
        <h2>Price review &amp; approval</h2>
        <p class="at-muted"><?= ($simpleState['eligible'] && $simpleActive)
            ? 'After saving costing above, accept suggestions here. Accepting does not change live prices — use <strong>Save prices</strong> to publish.'
            : 'Review calculated prices from saved configuration. Only <strong>Save prices</strong> updates the storefront.' ?></p>
    </div>
    <div class="at-admin-card__body space-y-3">
        <?php if ($pricingProductId <= 0): ?>
            <p class="at-pricing-empty">Save the product first to review calculated prices.</p>
        <?php else:
            $prMoney = static fn ($v): string => $v === null ? '—' : '₹' . number_format((float) $v, 2);
            $prPct = static fn ($v): string => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') . '%';
            $prReady = 0;
            $prPending = 0;
            foreach ($pricingReviewRows as $prc) {
                if (in_array((string) $prc['status'], ['accepted', 'custom'], true)) {
                    $prReady++;
                }
                if ((string) $prc['status'] === 'pending') {
                    $prPending++;
                }
            }
            ?>
            <div class="at-pricing-review-toolbar">
                <button type="submit" form="at-pricing-calculate" class="at-btn at-btn--secondary at-focusable<?= ($simpleState['eligible'] && $simpleActive) ? ' hidden' : '' ?>" data-at-pricing-calc-only>Calculate prices</button>
                <?php if ($pricingReviewRows !== []): ?>
                    <button type="submit" form="at-pricing-accept-all" class="at-btn at-btn--secondary at-focusable"
                            onclick="return window.confirm('Accept all valid pending suggestions for this product? This does not change live prices.');">Accept all valid suggestions</button>
                    <a class="at-btn at-btn--ghost at-focusable" href="<?= Security::escape(url_base()) ?>/admin/pricing/review.php?q=<?= Security::escape(rawurlencode((string) ($pricingReviewRows[0]['product_name'] ?? ''))) ?>">Open in central review</a>
                <?php endif; ?>
                <?php if ($pricingReviewRows !== []): ?>
                    <span class="text-xs at-muted"><?= count($pricingReviewRows) ?> suggestion(s) · <?= (int) $prPending ?> pending · <strong><?= (int) $prReady ?> ready to save</strong></span>
                <?php endif; ?>
            </div>
            <?php if ($pricingReviewRows === []): ?>
                <p class="at-pricing-empty">No suggestions yet — use <strong>Save &amp; calculate prices</strong><?= ($simpleState['eligible'] && $simpleActive) ? '' : ' or Calculate prices' ?> above.</p>
            <?php else: ?>
            <div class="at-admin-table-wrap">
                <table class="at-admin-table at-admin-table--cards at-pricing-review-table">
                    <thead><tr>
                        <th scope="col"><span class="sr-only">Select</span></th>
                        <th scope="col">Variant</th>
                        <th scope="col" class="text-right">Current</th>
                        <th scope="col" class="text-right">Cost</th>
                        <th scope="col" class="text-right is-num">Suggested</th>
                        <th scope="col" class="text-right">Margin</th>
                        <th scope="col" class="text-right">Difference</th>
                        <th scope="col" class="is-actions">Actions</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($pricingReviewRows as $pr):
                        $prSid = (int) $pr['id'];
                        $prStatus = (string) $pr['status'];
                        $prIsConfig = $prStatus === 'needs_configuration';
                        $prIsApplied = $prStatus === 'applied';
                        $prConflict = !$prIsConfig && PricingReview::isSaleConflict($pr);
                        $prResolution = (string) ($pr['sale_resolution'] ?? '');
                        $prPublishable = in_array($prStatus, ['accepted', 'custom'], true) && !($prConflict && $prResolution !== 'regular');
                        $prReviewable = in_array($prStatus, ['pending', 'accepted', 'rejected', 'custom'], true);
                        $prSnap = json_decode((string) ($pr['result_json'] ?? ''), true);
                        $prSnap = is_array($prSnap) ? $prSnap : [];
                        $prDiff = null;
                        if ($pr['suggested_price'] !== null && $pr['current_price'] !== null) {
                            $prDiff = (float) $pr['suggested_price'] - (float) $pr['current_price'];
                        }
                        $prDirection = $prDiff === null ? '' : (abs($prDiff) <= 0.004 ? 'unchanged' : ($prDiff > 0 ? 'increase' : 'decrease'));
                        $prFormId = 'at-review-row-' . $prSid;
                        ?>
                        <tr>
                            <td data-label="Select">
                                <?php if ($prReviewable): ?>
                                    <input type="checkbox" name="ids[]" value="<?= $prSid ?>" class="at-focusable" form="at-review-bulk-form"
                                           data-at-review-check
                                           data-direction="<?= Security::escape($prDirection) ?>"
                                           data-status="<?= Security::escape($prStatus) ?>"
                                           data-publishable="<?= $prPublishable ? '1' : '0' ?>"
                                           data-custom="<?= $prStatus === 'custom' ? '1' : '0' ?>"
                                           data-below-target="<?= (int) ($pr['below_target'] ?? 0) === 1 ? '1' : '0' ?>"
                                           data-conflict="<?= ($prConflict && $prResolution !== 'regular') ? '1' : '0' ?>"
                                           data-label="<?= Security::escape(trim((string) $pr['product_name'] . ' – ' . (string) $pr['variant_name'], ' –')) ?>">
                                <?php endif; ?>
                            </td>
                            <td data-label="Variant">
                                <span class="font-semibold"><?= Security::escape((string) $pr['variant_name']) ?></span>
                                <div class="mt-1">
                                    <span class="at-status <?= admin_status_class(str_replace('_', ' ', $prStatus)) ?>"><?= Security::escape(PricingReview::STATUSES[$prStatus] ?? $prStatus) ?></span>
                                    <?php if ((int) ($pr['below_target'] ?? 0) === 1): ?>
                                        <span class="at-status at-status--warn">Below target</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($prIsConfig): ?>
                                    <p class="text-xs mt-1 mb-0" style="color:var(--at-danger)"><?= Security::escape((string) ($pr['error_text'] ?? 'Configuration incomplete.')) ?></p>
                                <?php endif; ?>
                                <?php if ($prSnap !== []): ?>
                                    <details class="mt-1 at-pricing-breakdown">
                                        <summary>View cost breakdown</summary>
                                        <ul class="text-xs space-y-1 mt-2 list-none pl-0">
                                            <?php foreach ((array) ($prSnap['ingredients'] ?? []) as $pri): ?>
                                                <li><?= Security::escape((string) ($pri['name'] ?? '')) ?>:
                                                    <?= Security::escape((string) ($pri['usable_qty'] ?? '')) ?> <?= Security::escape((string) ($pri['qty_unit'] ?? '')) ?> usable,
                                                    → <?= Security::escape((string) ($pri['purchased_qty'] ?? '')) ?> <?= Security::escape((string) ($pri['purchase_unit'] ?? '')) ?> purchased
                                                    @ <?= $prMoney($pri['purchase_rate'] ?? null) ?> = <strong><?= $prMoney($pri['cost'] ?? null) ?></strong></li>
                                            <?php endforeach; ?>
                                            <?php foreach ((array) ($prSnap['charges'] ?? []) as $prChKey => $prCh): if ((float) ($prCh['rate'] ?? 0) === 0.0) { continue; } ?>
                                                <li><?= Security::escape((string) ($prCh['label'] ?? $prChKey)) ?>: <strong><?= $prMoney($prCh['amount'] ?? null) ?></strong> <span class="at-muted">(<?= Security::escape((string) ($prCh['source'] ?? '')) ?>)</span></li>
                                            <?php endforeach; ?>
                                            <?php if ((float) ($prSnap['wastage_cost'] ?? 0) > 0): ?>
                                                <li class="at-muted">Wastage cost included: <?= $prMoney($prSnap['wastage_cost']) ?></li>
                                            <?php endif; ?>
                                            <li class="font-semibold">Total cost: <?= $prMoney($pr['total_cost']) ?></li>
                                            <li>Unrounded <?= $prMoney($prSnap['unrounded_price'] ?? null) ?> → <strong><?= $prMoney($pr['suggested_price']) ?></strong> <span class="at-muted">(<?= Security::escape((string) ($pr['rounding_mode'] ?? '')) ?>)</span></li>
                                            <?php foreach ((array) ($prSnap['warnings'] ?? []) as $prWarn): ?>
                                                <li style="color:var(--at-warning,#b45309)"><?= Security::escape((string) $prWarn) ?></li>
                                            <?php endforeach; ?>
                                            <li class="at-muted">Calculated <?= Security::escape((string) ($pr['calculated_at'] ?? '')) ?></li>
                                        </ul>
                                    </details>
                                <?php endif; ?>
                            </td>
                            <td data-label="Current" class="text-right">
                                <?= $prMoney($pr['current_price']) ?>
                                <?php if ($pr['sale_price'] !== null && (float) $pr['sale_price'] > 0 && (float) $pr['sale_price'] < (float) $pr['regular_price']): ?>
                                    <div class="text-xs at-muted">on sale</div>
                                <?php endif; ?>
                            </td>
                            <td data-label="Cost" class="text-right"><?= $prMoney($pr['total_cost']) ?></td>
                            <td data-label="Suggested" class="text-right is-num at-pricing-suggested">
                                <?php if ($prStatus === 'custom' && $pr['custom_price'] !== null): ?>
                                    <?= $prMoney($pr['custom_price']) ?>
                                    <div class="text-xs at-muted font-normal">custom · suggested <?= $prMoney($pr['suggested_price']) ?></div>
                                <?php else: ?>
                                    <?= $prMoney($pr['suggested_price']) ?>
                                <?php endif; ?>
                            </td>
                            <td data-label="Margin" class="text-right"><?= $prPct($pr['target_margin_pct']) ?></td>
                            <td data-label="Difference" class="text-right">
                                <?php if ($prDiff !== null): ?>
                                    <?php if (abs($prDiff) <= 0.004): ?>
                                        <span class="at-pricing-diff--flat">No change</span>
                                    <?php elseif ($prDiff > 0): ?>
                                        <span class="at-pricing-diff--up">₹<?= number_format(abs($prDiff), 2) ?></span>
                                    <?php else: ?>
                                        <span class="at-pricing-diff--down">₹<?= number_format(abs($prDiff), 2) ?></span>
                                    <?php endif; ?>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <td data-label="Actions" class="is-actions">
                                <?php if ($prIsApplied): ?>
                                    <span class="text-xs at-muted">Published <?= Security::escape((string) ($pr['applied_at'] ?? '')) ?></span>
                                <?php elseif ($prStatus === 'needs_recalculation'): ?>
                                    <span class="text-xs" style="color:var(--at-warning,#b45309)">Inputs changed — recalculate, then review again.</span>
                                <?php elseif ($prIsConfig): ?>
                                    <span class="text-xs at-muted">Fix the configuration above and recalculate.</span>
                                <?php elseif ($prReviewable): ?>
                                    <div class="at-pricing-row-actions">
                                        <?php if ($prStatus !== 'accepted'): ?>
                                            <button type="submit" class="at-btn at-btn--sm at-btn--primary at-focusable" form="<?= Security::escape($prFormId) ?>"
                                                    name="action" value="review_decide_accept">Accept</button>
                                        <?php endif; ?>
                                        <?php if ($prStatus !== 'rejected'): ?>
                                            <button type="submit" class="at-btn at-btn--sm at-btn--secondary at-focusable" form="<?= Security::escape($prFormId) ?>"
                                                    name="action" value="review_decide_reject">Reject</button>
                                        <?php endif; ?>
                                        <?php if ($prStatus !== 'pending'): ?>
                                            <button type="submit" class="at-btn at-btn--sm at-btn--ghost at-focusable" form="<?= Security::escape($prFormId) ?>"
                                                    name="action" value="review_decide_undo">Undo</button>
                                        <?php endif; ?>
                                    </div>
                                    <details class="mt-2 at-pricing-custom" data-at-custom-box>
                                        <summary><span class="at-pricing-custom__toggle">Custom price</span></summary>
                                        <div class="mt-1 space-y-2">
                                            <div class="flex flex-wrap items-end gap-2">
                                                <div>
                                                    <label class="at-label" for="pr_custom_price_<?= $prSid ?>">Selling price (₹)</label>
                                                    <input id="pr_custom_price_<?= $prSid ?>" name="custom_price" type="number" step="0.01" min="0.01" inputmode="decimal"
                                                           class="at-input at-focusable" style="max-width:8rem" form="<?= Security::escape($prFormId) ?>"
                                                           data-at-custom-input
                                                           data-cost="<?= Security::escape((string) ($pr['total_cost'] ?? '0')) ?>"
                                                           data-target="<?= Security::escape((string) ($pr['target_margin_pct'] ?? '0')) ?>"
                                                           data-current="<?= Security::escape((string) ($pr['current_price'] ?? '0')) ?>"
                                                           data-suggested="<?= Security::escape((string) ($pr['suggested_price'] ?? '0')) ?>"
                                                           value="<?= $prStatus === 'custom' && $pr['custom_price'] !== null ? Security::escape(number_format((float) $pr['custom_price'], 2, '.', '')) : '' ?>">
                                                </div>
                                                <button type="submit" class="at-btn at-btn--sm at-btn--secondary at-focusable" form="<?= Security::escape($prFormId) ?>"
                                                        name="action" value="review_custom">Save custom</button>
                                            </div>
                                            <p class="text-xs at-muted m-0" data-at-custom-preview>Enter a price to preview profit and margin.</p>
                                            <div data-at-custom-confirm hidden>
                                                <label class="flex items-center gap-2 text-xs">
                                                    <input type="checkbox" name="confirm_below_target" value="1" class="at-focusable" form="<?= Security::escape($prFormId) ?>">
                                                    Confirm below-target-margin price
                                                </label>
                                                <input name="custom_reason" class="at-input at-focusable mt-1" style="max-width:18rem" form="<?= Security::escape($prFormId) ?>"
                                                       placeholder="Reason (required below target)" maxlength="255"
                                                       value="<?= Security::escape((string) ($pr['custom_reason'] ?? '')) ?>">
                                            </div>
                                        </div>
                                    </details>
                                    <?php if ($prConflict): ?>
                                        <div class="mt-2 text-xs space-y-1" style="color:var(--at-warning,#b45309)">
                                            <p class="m-0">Suggested price is at or above the regular price while a sale is active:</p>
                                            <label class="flex items-center gap-1">
                                                <input type="radio" name="sale_resolution" value="regular" form="<?= Security::escape($prFormId) ?>"<?= $prResolution === 'regular' ? ' checked' : '' ?>>
                                                Update regular price and end the sale
                                            </label>
                                            <label class="flex items-center gap-1">
                                                <input type="radio" name="sale_resolution" value="skip" form="<?= Security::escape($prFormId) ?>"<?= $prResolution === 'skip' ? ' checked' : '' ?>>
                                                Skip this variant when saving
                                            </label>
                                            <button type="submit" class="at-btn at-btn--sm at-btn--secondary at-focusable" form="<?= Security::escape($prFormId) ?>"
                                                    name="action" value="review_sale_resolution">Save choice</button>
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="at-pricing-review-bulk space-y-3">
                <div class="flex flex-wrap items-center gap-2">
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" class="at-focusable" data-at-review-check-all>
                        Select all
                    </label>
                    <span class="text-sm at-muted" data-at-review-count role="status" aria-live="polite">0 selected</span>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="submit" form="at-review-bulk-form" name="bulk_action" value="accept" class="at-btn at-btn--secondary at-focusable" data-at-bulk-submit="accept" disabled>Accept selected</button>
                    <button type="submit" form="at-review-bulk-form" name="bulk_action" value="reject" class="at-btn at-btn--ghost at-focusable" data-at-bulk-submit="reject" disabled>Reject selected</button>
                    <button type="submit" form="at-review-bulk-form" name="bulk_action" value="undo" class="at-btn at-btn--ghost at-focusable" data-at-bulk-submit="undo" disabled>Clear decisions</button>
                    <?php if ($pricingCanPublish): ?>
                        <button type="button" class="at-btn at-btn--primary at-focusable" data-at-review-save disabled>Save prices…</button>
                    <?php endif; ?>
                </div>
                <p class="text-xs at-muted m-0">Saving prices updates only the selling prices of the variants you select — product details, stock and other settings are never touched. This action is independent of the Save Product button.</p>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
</div>
