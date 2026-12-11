<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine Phase 2 — cost settings, margins, ingredients,
 * variant cost config and unit conversion (schema 1.48.0).
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-cost-settings.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$fail = 0;
function psOk(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);

// ---------- Migrations ----------
$mig47 = disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.47.0_raw_materials.sql');
psOk(!empty($mig47['ok']), 'migration 1.47.0 applies cleanly');
$mig = disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.48.0_pricing_cost_settings.sql');
psOk(!empty($mig['ok']), 'migration 1.48.0 applies cleanly' . (empty($mig['ok']) ? ' — ' . (string) ($mig['message'] ?? '') : ''));
$mig2 = disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.48.0_pricing_cost_settings.sql');
psOk(!empty($mig2['ok']), 'migration 1.48.0 is safe to run twice');
foreach (['1.49.0_price_review.sql', '1.50.0_pricing_bulk_history.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mfx) {
    disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mfx);
}

$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
foreach (['category_pricing_settings', 'product_pricing_settings', 'variant_cost_settings', 'product_ingredients', 'pricing_pack_defaults'] as $t) {
    psOk(in_array($t, $tables, true), "table {$t} exists");
}
psOk((int) $pdo->query("SELECT COUNT(*) FROM pricing_pack_defaults")->fetchColumn() >= 5, 'pack-size defaults seeded');
psOk(AppSettings::get('pricing.margin_pct') !== null, 'global margin setting seeded');
psOk(abs(PricingMarginAdmin::regularPriceMarkupPct() - 25.0) < 0.01, 'default regular price markup is 25%');
$markupSave = PricingMarginAdmin::saveRegularPriceMarkup(['regular_price_markup_pct' => '20']);
psOk(!empty($markupSave['ok']) && PricingMarginAdmin::regularPriceMarkupPct() === 20.0, 'regular price markup saves');
PricingMarginAdmin::saveRegularPriceMarkup(['regular_price_markup_pct' => '25']);

// Admin session (audit columns + permission checks).
$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');
psOk(AdminAuth::id() === $superId, 'admin session active');
psOk(Permission::canModule('pricing'), 'pricing.manage permission works');

// Seeded product + variant from the runner.
$productId = (int) ($pdo->query("SELECT id FROM products ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
psOk($productId > 0, 'seed product exists');
$variants = ProductRepository::variants($productId);
$variantId = (int) ($variants[0]['id'] ?? 0);
psOk($variantId > 0, 'seed variant exists');
$categoryId = (int) ($pdo->query('SELECT category_id FROM products WHERE id = ' . $productId)->fetchColumn() ?: 0);
psOk($categoryId > 0, 'seed product has category');
$priceBefore = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $variantId)->fetchColumn();

// ---------- Unit conversion ----------
psOk(PricingUnits::convert(1.0, 'kg', 'g') === 1000.0, '1 kg converts to 1000 g');
psOk(PricingUnits::convert(250.0, 'g', 'kg') === 0.25, '250 g converts to 0.25 kg');
psOk(PricingUnits::convert(1.5, 'litre', 'ml') === 1500.0, '1.5 litre converts to 1500 ml');
psOk(PricingUnits::convert(3.0, 'piece', 'piece') === 3.0, 'piece converts to piece');
psOk(PricingUnits::convert(1.0, 'kg', 'litre') === null, 'kg -> litre rejected');
psOk(PricingUnits::convert(1.0, 'piece', 'g') === null, 'piece -> g rejected');
psOk(PricingUnits::normalize('Litre') === 'litre' && PricingUnits::normalize('grams') === 'g', 'unit aliases normalized');
psOk(PricingUnits::compatible('kg', 'g') && !PricingUnits::compatible('kg', 'ml'), 'compatibility check');

// ---------- Global cost settings ----------
$g = PricingCostSettings::saveGlobals([
    'labour_rate' => '8', 'labour_basis' => 'per_kg_finished',
    'cutting_rate' => '0', 'cutting_basis' => 'per_packet',
    'washing_rate' => '2', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '10', 'packaging_charge' => '5', 'margin_pct' => '25',
]);
psOk(!empty($g['ok']), 'global cost settings save');
$gd = PricingCostSettings::globalDefaults();
psOk((float) $gd['charges']['labour']['rate'] === 8.0 && $gd['charges']['labour']['basis'] === 'per_kg_finished', 'global labour saved with basis');
psOk((float) $gd['wastage_pct'] === 10.0 && (float) $gd['margin_pct'] === 25.0, 'global wastage + margin saved');
$marginBefore = (string) AppSettings::get('pricing.margin_pct');
$chargesOnly = PricingCostSettings::saveGlobals([
    'labour_rate' => '1', 'labour_basis' => 'per_kg_finished',
    'cutting_rate' => '0', 'cutting_basis' => 'per_packet',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_finished',
    'utilities_rate' => '0', 'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '12', 'packaging_charge' => '5',
]);
psOk(!empty($chargesOnly['ok']), 'save globals without margin_pct succeeds');
psOk((string) AppSettings::get('pricing.margin_pct') === $marginBefore, 'margin unchanged when margin_pct omitted from cost save');
$gd2 = PricingCostSettings::globalDefaults();
psOk((float) $gd2['wastage_pct'] === 12.0 && (float) $gd2['packaging_charge'] === 5.0, 'charges-only save updates wastage without touching margin');
$bad = PricingMarginAdmin::saveGlobalMargin(['margin_pct' => '100']);
psOk(empty($bad['ok']), 'margin of 100% rejected');
$bad = PricingCostSettings::saveGlobals(['margin_pct' => '100', 'labour_rate' => '0', 'labour_basis' => 'per_kg_finished', 'cutting_rate' => '0', 'cutting_basis' => 'per_packet', 'washing_rate' => '0', 'washing_basis' => 'per_kg_finished', 'utilities_rate' => '0', 'utilities_basis' => 'per_kg_finished', 'other_rate' => '0', 'other_basis' => 'per_packet', 'wastage_pct' => '0', 'packaging_charge' => '0']);
psOk(empty($bad['ok']), 'explicit margin_pct in saveGlobals still validated when provided');
$bad = PricingCostSettings::saveGlobals(['labour_rate' => 'abc']);
psOk(empty($bad['ok']), 'non-numeric charge rejected');
$bad = PricingCostSettings::saveGlobals(['washing_basis' => 'per_gram']);
psOk(empty($bad['ok']), 'invalid charge basis rejected');

// ---------- Category overrides ----------
$cat1 = PricingCostSettings::saveCategoryOverrides($categoryId, [
    'labour_rate' => '12', 'labour_basis' => 'per_packet',
    'wastage_pct' => '0',
    'margin_pct' => '30',
], $superId);
psOk(!empty($cat1['ok']), 'category overrides save');
$catRow = PricingCostSettings::categoryOverrides($categoryId);
psOk($catRow !== null && (float) $catRow['labour_rate'] === 12.0, 'category labour override stored');
psOk($catRow !== null && $catRow['wastage_pct'] !== null && (float) $catRow['wastage_pct'] === 0.0, 'explicit zero override preserved (not treated as inherit)');
psOk($catRow !== null && (float) $catRow['margin_pct'] === 30.0, 'category margin override stored');
$catClear = PricingCostSettings::saveCategoryOverrides($categoryId, [], $superId);
psOk(!empty($catClear['ok']) && PricingCostSettings::categoryOverrides($categoryId) === null, 'removing all overrides restores inheritance (row deleted)');

// ---------- Inheritance resolution ----------
// Set category labour=12/packet + margin 30; product washing=5 only.
PricingCostSettings::saveCategoryOverrides($categoryId, [
    'labour_rate' => '12', 'labour_basis' => 'per_packet',
    'margin_pct' => '30',
], $superId);
PricingCostSettings::saveProductOverrides($productId, ['washing_rate' => '5', 'washing_basis' => 'per_kg_purchased'], $superId);
$res = PricingCostSettings::resolveForProduct($productId);
psOk((float) $res['charges']['labour']['rate'] === 12.0 && $res['charges']['labour']['source'] === 'category', 'labour resolves from category override');
psOk((float) $res['charges']['washing']['rate'] === 5.0 && $res['charges']['washing']['source'] === 'product', 'washing resolves from product override');
psOk((float) $res['charges']['cutting']['rate'] === 0.0 && $res['charges']['cutting']['source'] === 'global', 'unset charge falls back to global');
psOk($res['margin_pct']['source'] === 'category' && (float) $res['margin_pct']['value'] === 30.0, 'margin resolves from category');

// Product override wins over category.
PricingCostSettings::saveProductOverrides($productId, ['washing_rate' => '5', 'washing_basis' => 'per_kg_purchased', 'margin_pct' => '45'], $superId);
$rm = PricingCostSettings::resolveMargin($productId);
psOk($rm['source'] === 'product' && (float) $rm['value'] === 45.0, 'product margin beats category margin');
PricingCostSettings::saveProductOverrides($productId, ['margin_pct' => ''], $superId); // clears to inherit
$rm = PricingCostSettings::resolveMargin($productId);
psOk($rm['source'] === 'category' && (float) $rm['value'] === 30.0, 'clearing product margin restores category inheritance');

// ---------- Packaging charge resolution (variant -> product -> category -> pack default -> global) ----------
// Global pack default 250 g = ₹5; give variant qty 250 g -> pack_default source.
$vcRes = ProductCosting::saveVariantCosts($productId, [$variantId => [
    'qty' => '250', 'qty_unit' => 'g', 'recipe_multiplier' => '1', 'packaging_charge' => '', 'prep_charge' => '', 'other_charge' => '',
]], [$variantId]);
psOk(!empty($vcRes['ok']), 'variant cost config saves (qty 250 g)');
$pack = PricingCostSettings::resolvePackagingCharge($variantId);
psOk($pack['source'] === 'pack_default' && (float) $pack['value'] === 5.0, 'packaging resolves from pack-size default (250 g)');
// 0.25 kg variant qty should also match the 250 g pack default via unit conversion.
ProductCosting::saveVariantCosts($productId, [$variantId => ['qty' => '0.25', 'qty_unit' => 'kg', 'recipe_multiplier' => '', 'packaging_charge' => '', 'prep_charge' => '', 'other_charge' => '']], [$variantId]);
$pack = PricingCostSettings::resolvePackagingCharge($variantId);
psOk($pack['source'] === 'pack_default' && (float) $pack['value'] === 5.0, '0.25 kg variant matches 250 g pack default (unit conversion)');
// Category packaging override beats pack default.
PricingCostSettings::saveCategoryOverrides($categoryId, ['labour_rate' => '12', 'labour_basis' => 'per_packet', 'margin_pct' => '30', 'packaging_charge' => '9'], $superId);
$pack = PricingCostSettings::resolvePackagingCharge($variantId);
psOk($pack['source'] === 'category' && (float) $pack['value'] === 9.0, 'category packaging override wins over pack default');
// Variant packaging override beats everything.
ProductCosting::saveVariantCosts($productId, [$variantId => ['qty' => '0.25', 'qty_unit' => 'kg', 'recipe_multiplier' => '', 'packaging_charge' => '4', 'prep_charge' => '', 'other_charge' => '']], [$variantId]);
$pack = PricingCostSettings::resolvePackagingCharge($variantId);
psOk($pack['source'] === 'variant' && (float) $pack['value'] === 4.0, 'variant packaging override wins');

// Unknown-size variant falls back to global packaging charge.
PricingCostSettings::saveCategoryOverrides($categoryId, [], $superId);
ProductCosting::saveVariantCosts($productId, [$variantId => ['qty' => '77', 'qty_unit' => 'g', 'recipe_multiplier' => '', 'packaging_charge' => '', 'prep_charge' => '', 'other_charge' => '']], [$variantId]);
$pack = PricingCostSettings::resolvePackagingCharge($variantId);
psOk($pack['source'] === 'global' && (float) $pack['value'] === 5.0, 'unmatched pack size falls back to global packaging charge');

// Blank variant cost row clears existing config.
$clearVc = ProductCosting::saveVariantCosts($productId, [$variantId => [
    'qty' => '', 'qty_unit' => '', 'recipe_multiplier' => '', 'packaging_charge' => '', 'prep_charge' => '', 'other_charge' => '',
]], [$variantId]);
psOk(!empty($clearVc['ok']), 'blank variant cost row clears config');
psOk(ProductCosting::variantCostsForAdmin($productId) === [], 'cleared variant cost row deleted');

$badVc = ProductCosting::saveVariantCosts($productId, [$variantId => ['qty' => 'abc', 'qty_unit' => 'g', 'recipe_multiplier' => '', 'packaging_charge' => '', 'prep_charge' => '', 'other_charge' => '']], [$variantId]);
psOk(empty($badVc['ok']), 'non-numeric variant qty rejected');
$badVc = ProductCosting::saveVariantCosts($productId, [$variantId => ['qty' => '100', 'qty_unit' => 'furlong', 'recipe_multiplier' => '', 'packaging_charge' => '', 'prep_charge' => '', 'other_charge' => '']], [$variantId]);
psOk(empty($badVc['ok']), 'invalid variant unit rejected');
$forgedVc = ProductCosting::saveVariantCosts($productId, [999999 => ['qty' => '100', 'qty_unit' => 'g', 'recipe_multiplier' => '', 'packaging_charge' => '3', 'prep_charge' => '', 'other_charge' => '']], [$variantId]);
psOk(!empty($forgedVc['ok']) && ProductCosting::variantCostsForAdmin($productId) === [], 'variant cost for a foreign variant id is ignored');

// ---------- Ingredients / raw material mapping ----------
$m1 = RawMaterialRepository::save(null, ['name' => 'Tomato', 'code' => 'TOMATO', 'purchase_unit' => 'kg', 'purchase_rate' => '40', 'is_active' => 1]);
$tomatoId = (int) ($m1['id'] ?? 0);
$m2 = RawMaterialRepository::save(null, ['name' => 'Eggs', 'code' => 'EGGS', 'purchase_unit' => 'piece', 'purchase_rate' => '7', 'is_active' => 1]);
$eggsId = (int) ($m2['id'] ?? 0);
psOk($tomatoId > 0 && $eggsId > 0, 'raw materials created for mapping');

$ing = ProductCosting::saveIngredients($productId, [
    ['raw_material_id' => $tomatoId, 'qty' => '200', 'qty_unit' => 'g', 'wastage_pct' => '10', 'variant_id' => 0],
    ['raw_material_id' => $tomatoId, 'qty' => '0.5', 'qty_unit' => 'kg', 'wastage_pct' => '', 'variant_id' => $variantId],
], [$variantId]);
psOk(!empty($ing['ok']), 'base + variant-scoped ingredient rows save');
$rows = ProductCosting::ingredientsForAdmin($productId);
psOk(count($rows) === 2 && (int) $rows[0]['raw_material_id'] === $tomatoId, 'ingredient rows persisted');
psOk((float) $rows[0]['material_rate'] === 40.0 && (string) $rows[0]['material_unit'] === 'kg', 'shared purchase rate shown from raw_materials');

$dup = ProductCosting::saveIngredients($productId, [
    ['raw_material_id' => $tomatoId, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
    ['raw_material_id' => $tomatoId, 'qty' => '50', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$variantId]);
psOk(empty($dup['ok']), 'duplicate ingredient for same scope rejected');

$incomplete = ProductCosting::saveIngredients($productId, [
    ['raw_material_id' => $tomatoId, 'qty' => '', 'qty_unit' => '', 'wastage_pct' => '', 'variant_id' => 0],
], [$variantId]);
psOk(!empty($incomplete['ok']), 'incomplete ingredient lineup (no qty) saves');
$inRows = ProductCosting::ingredientsForAdmin($productId);
psOk($inRows !== [] && $inRows[0]['qty'] === null, 'incomplete row persisted with NULL qty');

$badIng = ProductCosting::saveIngredients($productId, [
    ['raw_material_id' => $tomatoId, 'qty' => '0', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$variantId]);
psOk(empty($badIng['ok']), 'zero quantity ingredient rejected');

$badUnit = ProductCosting::saveIngredients($productId, [
    ['raw_material_id' => $eggsId, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$variantId]);
psOk(empty($badUnit['ok']), 'incompatible unit (piece material + g qty) rejected');
$okPiece = ProductCosting::saveIngredients($productId, [
    ['raw_material_id' => $eggsId, 'qty' => '2', 'qty_unit' => 'piece', 'wastage_pct' => '', 'variant_id' => 0],
], [$variantId]);
psOk(!empty($okPiece['ok']), 'piece material + piece qty accepted');

$badScope = ProductCosting::saveIngredients($productId, [
    ['raw_material_id' => $tomatoId, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 999999],
], [$variantId]);
psOk(empty($badScope['ok']), 'ingredient scoped to foreign variant rejected');

$badWaste = ProductCosting::saveIngredients($productId, [
    ['raw_material_id' => $tomatoId, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '150', 'variant_id' => 0],
], [$variantId]);
psOk(empty($badWaste['ok']), 'wastage over 100% rejected');

// Inactive material: new mapping rejected, existing mapping kept.
$m3 = RawMaterialRepository::save(null, ['name' => 'Old Spice', 'code' => 'OLDSPICE', 'purchase_unit' => 'kg', 'purchase_rate' => '100', 'is_active' => 1]);
$spiceId = (int) ($m3['id'] ?? 0);
ProductCosting::saveIngredients($productId, [
    ['raw_material_id' => $spiceId, 'qty' => '10', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$variantId]);
RawMaterialRepository::setActive($spiceId, false);
$keepInactive = ProductCosting::saveIngredients($productId, [
    ['raw_material_id' => $spiceId, 'qty' => '10', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$variantId]);
psOk(!empty($keepInactive['ok']), 'existing inactive-material mapping is preserved on save');
$newInactive = ProductCosting::saveIngredients($productId, [
    ['raw_material_id' => $tomatoId, 'qty' => '10', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
    ['raw_material_id' => $spiceId, 'qty' => '10', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => $variantId],
], [$variantId]);
psOk(empty($newInactive['ok']), 'new mapping to inactive material rejected');
$rows = ProductCosting::ingredientsForAdmin($productId);
psOk(count($rows) === 1 && (int) $rows[0]['raw_material_id'] === $spiceId && (int) $rows[0]['material_active'] === 0, 'failed save left existing rows untouched (inactive mapping visible)');

// ---------- Pack defaults ----------
$pd = PricingCostSettings::savePackDefaults([
    ['qty' => '100', 'qty_unit' => 'g', 'charge' => '3'],
    ['qty' => '250', 'qty_unit' => 'g', 'charge' => '5'],
    ['qty' => '1', 'qty_unit' => 'kg', 'charge' => '10'],
]);
psOk(!empty($pd['ok']) && count(PricingCostSettings::packDefaults()) === 3, 'pack defaults replace-all save');
$dupPd = PricingCostSettings::savePackDefaults([
    ['qty' => '100', 'qty_unit' => 'g', 'charge' => '3'],
    ['qty' => '100', 'qty_unit' => 'g', 'charge' => '4'],
]);
psOk(empty($dupPd['ok']), 'duplicate pack sizes rejected');
$found = PricingCostSettings::packDefaultFor(0.25, 'kg');
psOk($found !== null && (float) $found['charge'] === 5.0, 'packDefaultFor matches 0.25 kg -> 250 g');
psOk(PricingCostSettings::packDefaultFor(1, 'litre') === null, 'incompatible unit finds no pack default');

// ---------- Margin admin ----------
$gm = PricingMarginAdmin::saveGlobalMargin(['margin_pct' => '30']);
psOk(!empty($gm['ok']) && (float) PricingMarginAdmin::globalMargin()['value'] === 30.0, 'global margin saves');
psOk(empty(PricingMarginAdmin::saveGlobalMargin(['margin_pct' => '150'])['ok']), 'global margin >= 100 rejected');
psOk(empty(PricingMarginAdmin::saveCategoryMargin($categoryId, 'abc')['ok']), 'invalid category margin rejected');
psOk(!empty(PricingMarginAdmin::saveCategoryMargin($categoryId, '35', $superId)['ok']), 'category margin saves');
psOk(!empty(PricingMarginAdmin::saveCategoryMargin($categoryId, '', $superId)['ok']), 'blank category margin clears override');

// Products list + bulk apply.
$search = PricingMarginAdmin::productsSearch('', 0, 1, 50);
psOk($search['total'] >= 4, 'margin centre product search returns seeded products');
$pids = array_map('intval', array_column($search['rows'], 'id'));
$bulk1 = PricingMarginAdmin::bulkApply(['scope' => 'products', 'margin_pct' => '20', 'product_ids' => [$productId]], $superId);
psOk(!empty($bulk1['ok']), 'bulk apply margin to selected product');
$pm = PricingCostSettings::resolveMargin($productId);
psOk($pm['source'] === 'product' && (float) $pm['value'] === 20.0, 'bulk-set product margin resolves');
$bulk2 = PricingMarginAdmin::bulkApply(['scope' => 'products', 'margin_pct' => '15', 'product_ids' => [$productId]], $superId);
psOk(!empty($bulk2['ok']) && (float) PricingCostSettings::resolveMargin($productId)['value'] === 20.0, 'existing product override preserved by default on bulk apply');
$bulk3 = PricingMarginAdmin::bulkApply(['scope' => 'products', 'margin_pct' => '15', 'product_ids' => [$productId], 'overwrite' => '1'], $superId);
psOk(!empty($bulk3['ok']) && (float) PricingCostSettings::resolveMargin($productId)['value'] === 15.0, 'overwrite flag replaces existing product margin');
$bulkClear = PricingMarginAdmin::bulkApply(['scope' => 'products', 'margin_pct' => '', 'product_ids' => [$productId]], $superId);
psOk(!empty($bulkClear['ok']) && PricingCostSettings::resolveMargin($productId)['source'] === 'global', 'blank bulk margin clears product override');

$bulkCat = PricingMarginAdmin::bulkApply(['scope' => 'category', 'margin_pct' => '22', 'category_ids' => [$categoryId]], $superId);
psOk(!empty($bulkCat['ok']) && PricingCostSettings::resolveMargin($productId)['value'] === 22.0, 'bulk category margin applies to products via inheritance');
PricingMarginAdmin::saveProductMargin($productId, '50', $superId);
$bulkCatReset = PricingMarginAdmin::bulkApply(['scope' => 'category', 'margin_pct' => '22', 'category_ids' => [$categoryId], 'reset_products' => '1'], $superId);
psOk(!empty($bulkCatReset['ok']) && PricingCostSettings::resolveMargin($productId)['source'] === 'category', 'category bulk reset clears lower-level product margins');

// Regression: reset must clear products whose category_id matches, not
// products whose id coincidentally matches a category id.
$cat2Res = CategoryRepository::save(null, [
    'name' => 'Bulk Reset Cat', 'slug' => '', 'slug_manual' => false, 'parent_id' => '',
    'description' => '', 'sort_order' => 0, 'status' => 'published',
]);
$cat2Id = (int) ($cat2Res['id'] ?? 0);
psOk($cat2Id > 0, 'second category created for reset regression');
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'Bulk Prod', 'bulk-prod', 'BULK-1', 'published')")->execute([$cat2Id]);
$prod2Id = (int) $pdo->lastInsertId();
psOk($prod2Id > 0 && $prod2Id !== $cat2Id, 'product id differs from category id');
PricingMarginAdmin::saveProductMargin($prod2Id, '60', $superId);
PricingMarginAdmin::bulkApply(['scope' => 'category', 'margin_pct' => '10', 'category_ids' => [$cat2Id], 'reset_products' => '1'], $superId);
psOk(PricingCostSettings::resolveMargin($prod2Id)['source'] === 'category', 'reset_products clears margins of products inside the category');

$bulkAll = PricingMarginAdmin::bulkApply(['scope' => 'all', 'margin_pct' => '28'], $superId);
psOk(!empty($bulkAll['ok']) && (float) PricingMarginAdmin::globalMargin()['value'] === 28.0, 'bulk apply to all updates global margin');
$bulkAllReset = PricingMarginAdmin::bulkApply(['scope' => 'all', 'margin_pct' => '28', 'reset_lower' => '1'], $superId);
$catMarginRow = PricingCostSettings::categoryOverrides($categoryId);
$catMarginVal = $catMarginRow === null ? null : $catMarginRow['margin_pct'];
psOk(!empty($bulkAllReset['ok']) && $catMarginVal === null, 'global bulk reset clears category + product margin overrides');
psOk(PricingCostSettings::resolveMargin($productId)['source'] === 'global' && (float) PricingCostSettings::resolveMargin($productId)['value'] === 28.0, 'product margin resolves global after reset');

$badBulk = PricingMarginAdmin::bulkApply(['scope' => 'products', 'margin_pct' => '10', 'product_ids' => []], $superId);
psOk(empty($badBulk['ok']), 'bulk apply with no products rejected');
$badBulk = PricingMarginAdmin::bulkApply(['scope' => 'everything', 'margin_pct' => '10'], $superId);
psOk(empty($badBulk['ok']), 'unknown bulk scope rejected');

// ---------- Safety: prices + unrelated data untouched ----------
$priceAfter = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $variantId)->fetchColumn();
psOk($priceAfter === $priceBefore, 'variant selling price unchanged after all pricing config');

echo PHP_EOL . ($fail === 0 ? 'ALL CHECKS PASSED' : $fail . ' CHECK(S) FAILED') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
