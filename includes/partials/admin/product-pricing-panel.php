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
<?php $pricingErrLine = static function (?string $msg): void { if ($msg !== null && $msg !== '') { echo '<p class="at-pricing-error">' . Security::escape($msg) . '</p>'; } }; ?>

<section class="at-admin-card at-pricing-section" aria-labelledby="at-pricing-h-config">
    <header class="at-pricing-section__head">
        <h2 id="at-pricing-h-config">Cost configuration</h2>
        <p>Choose what goes into this product. Shop defaults cover labour, packaging and margin unless you open advanced settings.</p>
    </header>
    <div class="at-pricing-section__body">
<?php if ($simpleState['eligible']): ?>
        <div class="at-pricing-block" data-at-pricing-simple-panel>
            <div class="at-pricing-block__head">
                <div>
                    <h3 class="at-pricing-block__title">Simple setup</h3>
                    <p class="at-pricing-block__desc">One vegetable, fresh-cut. Pack names (100g, 250g, 1kg) fill quantities below.</p>
                </div>
                <label class="at-pricing-switch">
                    <input type="checkbox" name="simple_mode" value="1" <?= $simpleActive ? 'checked' : '' ?> class="at-focusable" data-at-simple-mode-toggle>
                    <span>Use simple setup</span>
                </label>
            </div>
            <div class="at-pricing-grid" data-at-simple-fields>
                <div class="at-pricing-field">
                    <label class="at-label" for="at-pricing-simple-material">Vegetable / ingredient</label>
                    <select id="at-pricing-simple-material" name="simple_material" class="at-select at-focusable" data-at-simple-material-select>
                        <option value="">Choose…</option>
                        <?php foreach ((array) $pricingMaterials as $sm): ?>
                            <option value="<?= (int) $sm['id'] ?>" data-purchase-rate="<?= Security::escape(number_format((float) $sm['purchase_rate'], 2, '.', '')) ?>" data-purchase-unit="<?= Security::escape((string) $sm['purchase_unit']) ?>"<?= $selectedSimpleMaterial === (int) $sm['id'] ? ' selected' : '' ?>><?= Security::escape((string) $sm['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="at-pricing-hint" data-at-simple-material-rate aria-live="polite">
                        <?php if ($selectedMaterialRow !== null): ?>
                            Today&rsquo;s rate: <strong>₹<?= Security::escape(number_format((float) $selectedMaterialRow['purchase_rate'], 2)) ?>/<?= Security::escape((string) $selectedMaterialRow['purchase_unit']) ?></strong>
                        <?php else: ?>
                            Choose a vegetable to see today&rsquo;s purchase rate.
                        <?php endif; ?>
                    </p>
                </div>
                <div class="at-pricing-field">
                    <label class="at-label" for="at-pricing-simple-wastage">Cleaning &amp; cutting wastage</label>
                    <div class="at-pricing-affix">
                        <input id="at-pricing-simple-wastage" type="number" name="simple_wastage" step="0.01" min="0" max="90" inputmode="decimal" class="at-input at-focusable"
                               value="<?= Security::escape((string) ($_POST['simple_wastage'] ?? ($simpleWastage !== '' ? $simpleWastage : (string) ($pricingEffective['wastage_pct']['value'] ?? '')))) ?>" placeholder="e.g. 15">
                        <span class="at-pricing-affix__tag" aria-hidden="true">%</span>
                    </div>
                    <p class="at-pricing-hint">Share of the purchased weight lost while cleaning and cutting.</p>
                </div>
            </div>
            <?php if ($simpleRealRows !== [] && $simpleActive): ?>
                <p class="at-pricing-notice">Simple setup rebuilds ingredient rows from pack sizes. Multi-ingredient recipes stay unchanged unless you turn off simple setup first.</p>
            <?php endif; ?>
            <label class="at-pricing-check at-pricing-check--quiet">
                <input type="checkbox" name="advanced_pricing" value="1" class="at-focusable" data-at-advanced-pricing-toggle<?= $showAdvancedPricing ? ' checked' : '' ?>>
                <span>Show advanced ingredient &amp; charge overrides</span>
            </label>
        </div>
<?php endif; ?>

        <div class="at-pricing-block at-pricing-block--advanced" data-at-pricing-advanced<?= $hideAdvancedUi ? ' hidden' : '' ?>>
            <div class="at-pricing-block__head">
                <div>
                    <h3 class="at-pricing-block__title">Advanced settings</h3>
                    <p class="at-pricing-block__desc">Ingredients for combo kits and custom recipes, plus optional cost and margin overrides.</p>
                </div>
            </div>
        <?php if ($pricingMaterials === []) : ?>
            <p class="at-pricing-empty">No raw materials yet. <a href="<?= Security::escape(url_base()) ?>/admin/pricing/edit.php">Add a raw material</a> first.</p>
        <?php else: ?>
            <div class="at-pricing-tablewrap">
                <table class="at-admin-table at-admin-table--cards at-pricing-ingredients at-admin-table--compact">
                    <thead><tr>
                        <th scope="col" class="is-grow">Ingredient</th>
                        <th scope="col">Quantity</th>
                        <th scope="col">Wastage %</th>
                        <th scope="col">Applies to</th>
                        <th scope="col" class="at-pricing-cell--actions"><span class="sr-only">Remove</span></th>
                    </tr></thead>
                    <tbody id="at-ingredient-rows">
                    <?php foreach ($pricingIngredients as $ing):
                        $ingMid = (int) ($ing['raw_material_id'] ?? 0);
                        $ingVariant = (int) ($ing['variant_id'] ?? 0);
                        $ingMaterial = $pricingMaterialOptions[$ingMid] ?? null;
                        $ingInactive = $ingMaterial !== null && (int) ($ingMaterial['is_active'] ?? 0) !== 1; ?>
                        <tr data-at-ingredient-row>
                            <td data-label="Ingredient" class="is-grow">
                                <select name="ing_material[]" class="at-select at-focusable" aria-label="Ingredient">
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
                                    <p class="at-pricing-error" data-at-ingredient-flag>This material is inactive — it stays linked, but cannot be added to other products.</p>
                                <?php endif; ?>
                            </td>
                            <td data-label="Quantity">
                                <div class="at-pricing-qty">
                                    <input name="ing_qty[]" type="number" step="0.001" min="0" inputmode="decimal" class="at-input at-focusable" aria-label="Quantity"
                                           value="<?= Security::escape((string) ($ing['qty'] ?? '')) ?>" placeholder="e.g. 200">
                                    <select name="ing_unit[]" class="at-select at-focusable" aria-label="Unit">
                                        <?php foreach (PricingUnits::UNITS as $u): ?>
                                            <option value="<?= Security::escape($u) ?>"<?= (string) ($ing['qty_unit'] ?? '') === $u ? ' selected' : '' ?>><?= Security::escape($u) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </td>
                            <td data-label="Wastage %">
                                <input name="ing_wastage[]" type="number" step="0.01" min="0" max="100" inputmode="decimal" class="at-input at-focusable" aria-label="Wastage percent"
                                       value="<?= Security::escape((string) ($ing['wastage_pct'] ?? '')) ?>"
                                       placeholder="<?= Security::escape((string) ($pricingEffective['wastage_pct']['value'] ?? 0)) ?> (default)">
                            </td>
                            <td data-label="Applies to">
                                <select name="ing_scope[]" class="at-select at-focusable" aria-label="Applies to">
                                    <option value="">All pack sizes</option>
                                    <?php foreach ($pricingSavedVariants as $pvid => $pvname): ?>
                                        <option value="<?= $pvid ?>"<?= $ingVariant === $pvid ? ' selected' : '' ?>><?= Security::escape($pvname) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td data-label="" class="at-pricing-cell--actions">
                                <button type="button" class="at-btn at-btn--sm at-btn--ghost at-focusable" data-at-remove-ingredient>Remove</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="at-pricing-inline">
                <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable" data-at-add-ingredient>+ Add ingredient</button>
                <p class="at-pricing-hint">Base rows apply to every pack size and are scaled by the pack&rsquo;s quantity multiplier. Pick a specific pack when it needs a different quantity.</p>
            </div>
        <?php endif; ?>
        <?php $pricingErrLine($pricingErrors['ingredients'] ?? null); ?>
        <?php foreach ($pricingErrors as $peKey => $peMsg): if (str_starts_with((string) $peKey, 'ing_')): ?>
            <?php $pricingErrLine((string) $peMsg); ?>
        <?php endif; endforeach; ?>

        <details class="at-pricing-disclosure">
            <summary>Cost &amp; margin overrides <span class="at-pricing-hint">(optional)</span></summary>
            <div class="at-pricing-overrides">
                <?php foreach (PricingCostSettings::CHARGES as $pk => $plabel):
                    $eff = $pricingEffective['charges'][$pk];
                    $effText = '₹' . rtrim(rtrim(number_format((float) $eff['rate'], 2, '.', ''), '0'), '.')
                        . ' ' . ($pricingBasisShort[$eff['basis']] ?? $eff['basis'])
                        . ' — ' . ($pricingSourceLabels[$eff['source']] ?? $eff['source']);
                    $oRate = $pricingOverrides[$pk . '_rate'] ?? null;
                    $oBasis = $pricingOverrides[$pk . '_basis'] ?? null; ?>
                    <div class="at-pricing-override">
                        <div class="at-pricing-override__name">
                            <label class="at-label" for="pr_<?= Security::escape($pk) ?>_rate"><?= Security::escape($plabel) ?> (₹)</label>
                            <p class="at-pricing-hint">Currently <?= Security::escape($effText) ?></p>
                        </div>
                        <div class="at-pricing-override__rate">
                            <input id="pr_<?= Security::escape($pk) ?>_rate" name="<?= Security::escape($pk) ?>_rate" type="number"
                                   step="0.01" min="0" inputmode="decimal" class="at-input at-focusable"
                                   value="<?= $oRate === null || $oRate === '' ? '' : Security::escape((string) $oRate) ?>"
                                   placeholder="<?= Security::escape((string) $eff['rate']) ?> (inherited)">
                        </div>
                        <div class="at-pricing-override__basis">
                            <label class="sr-only" for="pr_<?= Security::escape($pk) ?>_basis">Basis for <?= Security::escape($plabel) ?></label>
                            <select id="pr_<?= Security::escape($pk) ?>_basis" name="<?= Security::escape($pk) ?>_basis" class="at-select at-focusable">
                                <?php foreach (PricingCostSettings::BASES as $bk => $bl):
                                    $sel = ($oBasis === $bk) || ($oBasis === null && $eff['basis'] === $bk) ? ' selected' : ''; ?>
                                    <option value="<?= Security::escape($bk) ?>"<?= $sel ?>><?= Security::escape($bl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php $pricingErrLine($pricingErrors[$pk . '_rate'] ?? null); ?>
                        <?php $pricingErrLine($pricingErrors[$pk . '_basis'] ?? null); ?>
                    </div>
                <?php endforeach; ?>
                <div class="at-pricing-grid at-pricing-grid--3">
                    <?php foreach ([
                        'wastage_pct' => ['label' => 'Wastage (%)', 'suffix' => '%'],
                        'packaging_charge' => ['label' => 'Packaging (₹/packet)', 'suffix' => '₹'],
                        'margin_pct' => ['label' => 'Profit margin (%)', 'suffix' => '%'],
                    ] as $pk => $meta):
                        $eff = $pricingEffective[$pk];
                        $ov = $pricingOverrides[$pk] ?? null; ?>
                        <div class="at-pricing-field">
                            <label class="at-label" for="pr_<?= Security::escape($pk) ?>"><?= Security::escape($meta['label']) ?></label>
                            <input id="pr_<?= Security::escape($pk) ?>" name="<?= Security::escape($pk) ?>" type="number"
                                   step="0.01" min="0" <?= $pk !== 'packaging_charge' ? 'max="100"' : '' ?> inputmode="decimal"
                                   class="at-input at-focusable"
                                   value="<?= $ov === null || $ov === '' ? '' : Security::escape((string) $ov) ?>"
                                   placeholder="<?= Security::escape((string) $eff['value']) ?> (inherited)">
                            <p class="at-pricing-hint">Currently <?= Security::escape((string) $eff['value']) ?><?= Security::escape($meta['suffix']) ?> — <?= Security::escape($pricingSourceLabels[$eff['source']] ?? $eff['source']) ?></p>
                            <?php $pricingErrLine($pricingErrors[$pk] ?? null); ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </details>
        </div>
    </div>
</section>

<?php $packSimpleHidden = $simpleState['eligible'] && $simpleActive && !$showAdvancedPricing; ?>
<section class="at-admin-card at-pricing-section" aria-labelledby="at-pricing-h-packs">
    <header class="at-pricing-section__head">
        <h2 id="at-pricing-h-packs"><?= ($simpleState['eligible'] && $simpleActive) ? 'Pack sizes' : 'Variant cost configuration' ?></h2>
        <p><?= ($simpleState['eligible'] && $simpleActive)
            ? 'Confirm each pack&rsquo;s weight. Packaging and prep use shop defaults unless you set overrides in advanced settings.'
            : 'Finished pack details for cost calculation. These do not change selling prices or stock.' ?></p>
    </header>
    <div class="at-pricing-section__body">
        <?php if ($pricingSavedVariants === []): ?>
            <p class="at-pricing-empty">Save the product first to configure cost details for its variants.</p>
        <?php else: ?>
        <div class="at-pricing-tablewrap">
            <table class="at-pricing-pack">
                <thead><tr>
                    <th scope="col" class="at-pricing-pack__variant">Pack</th>
                    <th scope="col" class="at-pricing-pack__size">Pack size</th>
                    <th scope="col" data-at-vcost-multiplier-col class="<?= $packSimpleHidden ? 'hidden' : '' ?>">Qty multiplier</th>
                    <th scope="col" data-at-vcost-charge-cols class="<?= $packSimpleHidden ? 'hidden' : '' ?>">Packaging ₹</th>
                    <th scope="col" data-at-vcost-charge-cols class="<?= $packSimpleHidden ? 'hidden' : '' ?>">Prep ₹</th>
                    <th scope="col" data-at-vcost-charge-cols class="<?= $packSimpleHidden ? 'hidden' : '' ?>">Other ₹</th>
                </tr></thead>
                <tbody>
                <?php foreach ($pricingSavedVariants as $pvid => $pvname):
                    $vc = $pricingVariantCosts[$pvid] ?? [];
                    $resolvedPack = PricingCostSettings::resolvePackagingCharge($pvid);
                    $packInherit = rtrim(rtrim(number_format((float) $resolvedPack['value'], 2, '.', ''), '0'), '.');
                    $packSrc = $pricingSourceLabels[$resolvedPack['source']] ?? (string) $resolvedPack['source'];
                    $packOvr = trim((string) ($vc['packaging_charge'] ?? ''));
                    $prepOvr = trim((string) ($vc['prep_charge'] ?? ''));
                    $otherOvr = trim((string) ($vc['other_charge'] ?? '')); ?>
                    <tr>
                        <td data-label="Pack" class="at-pricing-pack__variant"><?= Security::escape($pvname) ?></td>
                        <td data-label="Pack size" class="at-pricing-pack__size">
                            <div class="at-pricing-qty">
                                <input name="vcost[<?= $pvid ?>][qty]" type="number" step="0.001" min="0" inputmode="decimal"
                                       class="at-input at-focusable" aria-label="Pack quantity for <?= Security::escape($pvname) ?>"
                                       value="<?= Security::escape($pricingDisplayNum($vc['qty'] ?? '')) ?>" placeholder="e.g. 250">
                                <select name="vcost[<?= $pvid ?>][qty_unit]" class="at-select at-focusable" aria-label="Unit for <?= Security::escape($pvname) ?>">
                                    <option value=""></option>
                                    <?php foreach (PricingUnits::UNITS as $u): ?>
                                        <option value="<?= Security::escape($u) ?>"<?= (string) ($vc['qty_unit'] ?? '') === $u ? ' selected' : '' ?>><?= Security::escape($u) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </td>
                        <td data-label="Qty multiplier" data-at-vcost-multiplier-col class="<?= $packSimpleHidden ? 'hidden' : '' ?>">
                            <input name="vcost[<?= $pvid ?>][recipe_multiplier]" type="number" step="0.001" min="0" inputmode="decimal"
                                   class="at-input at-focusable" aria-label="Quantity multiplier for <?= Security::escape($pvname) ?>"
                                   value="<?= Security::escape((string) ($vc['recipe_multiplier'] ?? '')) ?>" placeholder="1">
                        </td>
                        <td data-label="Packaging ₹" data-at-vcost-charge-cols class="<?= $packSimpleHidden ? 'hidden' : '' ?>">
                            <input name="vcost[<?= $pvid ?>][packaging_charge]" type="number" step="0.01" min="0" inputmode="decimal"
                                   class="at-input at-focusable" aria-label="Packaging charge for <?= Security::escape($pvname) ?>"
                                   value="<?= Security::escape((string) ($vc['packaging_charge'] ?? '')) ?>"
                                   placeholder="<?= Security::escape($packInherit) ?>"
                                   title="<?= $packOvr === '' ? 'Blank = inherit ' . Security::escape($packSrc) . ' (₹' . Security::escape($packInherit) . ')' : 'Override — clear to inherit ' . Security::escape($packSrc) ?>">
                            <?php if ($packOvr !== ''): ?><span class="at-pricing-tag at-pricing-tag--override">Override</span><?php endif; ?>
                        </td>
                        <td data-label="Prep ₹" data-at-vcost-charge-cols class="<?= $packSimpleHidden ? 'hidden' : '' ?>">
                            <input name="vcost[<?= $pvid ?>][prep_charge]" type="number" step="0.01" min="0" inputmode="decimal"
                                   class="at-input at-focusable" aria-label="Prep charge for <?= Security::escape($pvname) ?>"
                                   value="<?= Security::escape((string) ($vc['prep_charge'] ?? '')) ?>" placeholder="0"
                                   title="<?= $prepOvr === '' ? 'Blank = no extra prep (standard is ₹0)' : 'Override — added on top of shop charges' ?>">
                            <?php if ($prepOvr !== ''): ?><span class="at-pricing-tag at-pricing-tag--override">Override</span><?php endif; ?>
                        </td>
                        <td data-label="Other ₹" data-at-vcost-charge-cols class="<?= $packSimpleHidden ? 'hidden' : '' ?>">
                            <input name="vcost[<?= $pvid ?>][other_charge]" type="number" step="0.01" min="0" inputmode="decimal"
                                   class="at-input at-focusable" aria-label="Other charge for <?= Security::escape($pvname) ?>"
                                   value="<?= Security::escape((string) ($vc['other_charge'] ?? '')) ?>" placeholder="0"
                                   title="<?= $otherOvr === '' ? 'Blank = shop \'other charges\' apply' : 'Override — separate from shop \'other charges\'' ?>">
                            <?php if ($otherOvr !== ''): ?><span class="at-pricing-tag at-pricing-tag--override">Override</span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="at-pricing-hint<?= $packSimpleHidden ? ' hidden' : '' ?>" data-at-vcost-multiplier-help>Blank override fields use your shop defaults (shown as the grey value). Qty multiplier scales the ingredient quantities for this pack — leave blank for no scaling, enter 2 for double, 0.5 for half. Pack sizes added in the Variants &amp; stock tab appear here after saving.</p>
        <?php endif; ?>
        <?php foreach ($pricingErrors as $peKey => $peMsg): if (str_starts_with((string) $peKey, 'vcost_')): ?>
            <?php $pricingErrLine((string) $peMsg); ?>
        <?php endif; endforeach; ?>
    </div>
    <?php if ($pricingProductId > 0): ?>
    <footer class="at-pricing-section__foot">
        <p>Saves <strong>costing only</strong> — not the product name or stock. Then calculates suggested prices for review below.</p>
        <button type="submit" name="action" value="save_pricing_calc" class="at-btn at-btn--primary at-focusable" data-at-submit-once data-at-save-pricing-calc form="at-product-edit-form">
            Save &amp; calculate prices
        </button>
    </footer>
    <?php endif; ?>
</section>

<?php
$pricingLinkedMaterials = [];
foreach ($pricingIngredients as $ingLink) {
    $ingLinkMid = (int) ($ingLink['raw_material_id'] ?? 0);
    if ($ingLinkMid > 0 && isset($pricingMaterialOptions[$ingLinkMid])) {
        $pricingLinkedMaterials[$ingLinkMid] = $pricingMaterialOptions[$ingLinkMid];
    }
}
if ($pricingLinkedMaterials !== [] && !($simpleState['eligible'] && $simpleActive && !$showAdvancedPricing)): ?>
<section class="at-admin-card at-pricing-section" aria-labelledby="at-pricing-h-rates">
    <header class="at-pricing-section__head">
        <h2 id="at-pricing-h-rates">Raw material purchase rates</h2>
        <p>These rates are <strong>shared across all products</strong> that use each material. Updating a rate never changes selling prices — affected suggestions will need recalculation.</p>
    </header>
    <div class="at-pricing-section__body">
        <div class="at-pricing-tablewrap">
            <table class="at-admin-table at-admin-table--cards at-pricing-rates">
                <thead><tr>
                    <th scope="col">Raw material</th>
                    <th scope="col" class="at-pricing-cell--num">Current rate</th>
                    <th scope="col">New rate (₹)</th>
                    <th scope="col" class="at-pricing-cell--actions"><span class="sr-only">Update</span></th>
                </tr></thead>
                <tbody>
                <?php foreach ($pricingLinkedMaterials as $rateMat):
                    $rateMid = (int) $rateMat['id']; ?>
                    <tr>
                        <td data-label="Raw material" class="at-pricing-pack__variant"><?= Security::escape((string) $rateMat['name']) ?></td>
                        <td data-label="Current rate" class="at-pricing-cell--num">₹<?= Security::escape(number_format((float) $rateMat['purchase_rate'], 2)) ?>/<?= Security::escape((string) $rateMat['purchase_unit']) ?></td>
                        <td data-label="New rate (₹)">
                            <input name="purchase_rate" type="number" step="0.01" min="0" inputmode="decimal" class="at-input at-focusable" aria-label="New purchase rate for <?= Security::escape((string) $rateMat['name']) ?>"
                                   form="at-rate-form-<?= $rateMid ?>" value="<?= Security::escape(number_format((float) $rateMat['purchase_rate'], 2, '.', '')) ?>">
                        </td>
                        <td data-label="" class="at-pricing-cell--actions">
                            <button type="submit" class="at-btn at-btn--sm at-btn--secondary at-focusable" form="at-rate-form-<?= $rateMid ?>"
                                    onclick="return window.confirm('Update the shared purchase rate for <?= Security::escape((string) $rateMat['name']) ?>? This affects every product using this material. No selling prices will change automatically.');">Update rate</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="at-admin-card at-pricing-section" aria-labelledby="at-pricing-h-review">
    <header class="at-pricing-section__head">
        <h2 id="at-pricing-h-review">Price review &amp; approval</h2>
        <p><?= ($simpleState['eligible'] && $simpleActive)
            ? 'After saving costing above, accept suggestions here. Accepting alone does not change live prices — use <strong>Save prices</strong> for selected rows or <strong>Accept &amp; Save All Prices</strong> for all eligible rows.'
            : 'Review calculated prices from saved configuration. Accepting alone does not publish — use <strong>Save prices</strong> for selected rows or <strong>Accept &amp; Save All Prices</strong> for all eligible rows.' ?></p>
    </header>
    <div class="at-pricing-section__body at-pricing-section__body--flush">
        <?php if ($pricingProductId <= 0): ?>
            <p class="at-pricing-empty">Save the product first to review calculated prices.</p>
        <?php else:
            $prMoney = static fn ($v): string => $v === null ? '—' : '₹' . number_format((float) $v, 2);
            $prPct = static fn ($v): string => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') . '%';
            $prReady = 0;
            $prPending = 0;
            $prAcceptSaveEligible = 0;
            foreach ($pricingReviewRows as $prc) {
                if (in_array((string) $prc['status'], ['accepted', 'custom'], true)) {
                    $prReady++;
                }
                if ((string) $prc['status'] === 'pending') {
                    $prPending++;
                }
                if (((string) $prc['status'] === 'pending' && $prc['suggested_price'] !== null && (float) $prc['suggested_price'] > 0.0)
                    || (in_array((string) $prc['status'], ['accepted', 'custom'], true) && PricingReview::approvedPrice($prc) !== null)) {
                    $prAcceptSaveEligible++;
                }
            }
            ?>
            <div class="at-pricing-toolbar">
                <button type="submit" form="at-pricing-calculate" class="at-btn at-btn--secondary at-btn--sm at-focusable<?= ($simpleState['eligible'] && $simpleActive) ? ' hidden' : '' ?>" data-at-pricing-calc-only>Calculate prices</button>
                <?php if ($pricingReviewRows !== []): ?>
                    <button type="submit" form="at-pricing-accept-all" class="at-btn at-btn--sm at-btn--secondary at-focusable"
                            onclick="return window.confirm('Accept all valid pending suggestions for this product? This does not change live prices.');">Accept all valid suggestions</button>
                <?php endif; ?>
                <?php if ($pricingCanPublish): ?>
                    <button type="submit" form="at-pricing-accept-save-all" class="at-btn at-btn--sm at-btn--primary at-btn--accept-save-all at-focusable"
                            data-at-accept-save-all data-processing-label="Saving prices..."
                            title="Accept all valid pending suggestions and publish all eligible approved prices"
                            <?= $prAcceptSaveEligible === 0 ? 'disabled aria-disabled="true"' : '' ?>>
                        <?= at_icon('check-circle', 'w-4 h-4') ?><span data-at-accept-save-all-label>Accept &amp; Save All Prices</span>
                    </button>
                <?php endif; ?>
                <?php if ($pricingReviewRows !== []): ?>
                    <a class="at-btn at-btn--sm at-btn--ghost at-focusable" href="<?= Security::escape(url_base()) ?>/admin/pricing/review.php?q=<?= Security::escape(rawurlencode((string) ($pricingReviewRows[0]['product_name'] ?? ''))) ?>">Open in central review</a>
                    <span class="at-pricing-toolbar__meta"><?= count($pricingReviewRows) ?> suggestion<?= count($pricingReviewRows) === 1 ? '' : 's' ?></span>
                <?php endif; ?>
            </div>
            <?php if ($pricingReviewRows === []): ?>
                <p class="at-pricing-empty at-pricing-empty--inset">No suggestions yet — use <strong>Save &amp; calculate prices</strong><?= ($simpleState['eligible'] && $simpleActive) ? '' : ' or Calculate prices' ?> above.</p>
            <?php else: ?>
            <div class="at-pricing-review">
                <table class="at-pricing-review-table">
                    <?php $reviewContext = 'product'; require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-review-table-head.php'; ?>
                    <tbody>
                    <?php
                    $reviewRows = $pricingReviewRows;
                    $reviewContext = 'product';
                    $reviewMoney = $prMoney;
                    $reviewPct = $prPct;
                    require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-review-table-rows.php';
                    ?>
                    </tbody>
                </table>
            </div>
            <?php
            $bulkContext = 'product';
            $bulkPending = $prPending;
            $bulkReady = $prReady;
            $bulkCanPublish = !empty($pricingCanPublish);
            require APNI_TOKRI_ROOT . '/includes/partials/admin/pricing-review-bulkbar.php';
            ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
</div>
