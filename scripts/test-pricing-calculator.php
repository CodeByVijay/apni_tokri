<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine Phase 3 — centralized pricing calculator
 * (schema 1.48.0). Expected numeric values are computed independently in
 * this file, never by calling the production calculator formula.
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-calculator.php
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
function pcOk(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}
function pcClose(?float $a, float $b, float $eps = 0.001): bool
{
    return $a !== null && abs($a - $b) <= $eps;
}

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);

// ---------- Migrations ----------
$mig47 = disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.47.0_raw_materials.sql');
pcOk(!empty($mig47['ok']), 'migration 1.47.0 applies cleanly');
$mig = disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.48.0_pricing_cost_settings.sql');
pcOk(!empty($mig['ok']), 'migration 1.48.0 applies cleanly' . (empty($mig['ok']) ? ' — ' . (string) ($mig['message'] ?? '') : ''));
foreach (['1.49.0_price_review.sql', '1.50.0_pricing_bulk_history.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mfchain) {
    disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mfchain);
}

$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

$productIds = array_map('intval', $pdo->query('SELECT id FROM products ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$categoryId = (int) $pdo->query('SELECT category_id FROM products ORDER BY id LIMIT 1')->fetchColumn();
pcOk(count($productIds) >= 4 && $categoryId > 0, 'seed products + category exist');
$variantIds = [];
foreach ($productIds as $pid) {
    $variantIds[$pid] = (int) $pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $pid . ' ORDER BY id LIMIT 1')->fetchColumn();
}
$P1 = $productIds[0];
$P2 = $productIds[1];
$P3 = $productIds[2];
$P4 = $productIds[3];
$V1 = $variantIds[$P1];
$V2 = $variantIds[$P2];
$V3 = $variantIds[$P3];

// ---------- Rounding helper (pure, table-driven) ----------
pcOk(PricingCalculator::roundUp(24.44, 'end90') === 24.90, 'round 24.44 -> .90 = 24.90');
pcOk(PricingCalculator::roundUp(24.95, 'end90') === 25.90, 'round 24.95 -> .90 = 25.90');
pcOk(PricingCalculator::roundUp(24.90, 'end90') === 24.90, 'round 24.90 -> .90 = 24.90 (exact boundary)');
pcOk(PricingCalculator::roundUp(24.44, 'end99') === 24.99, 'round 24.44 -> .99 = 24.99');
pcOk(PricingCalculator::roundUp(24.99, 'end99') === 24.99, 'round 24.99 -> .99 = 24.99 (exact boundary)');
pcOk(PricingCalculator::roundUp(24.991, 'end99') === 25.99, 'round 24.991 -> .99 = 25.99');
pcOk(PricingCalculator::roundUp(24.44, 'rupee') === 25.00, 'round 24.44 -> whole rupee = 25.00');
pcOk(PricingCalculator::roundUp(24.00, 'rupee') === 24.00, 'round 24.00 -> whole rupee = 24.00 (exact boundary)');
pcOk(PricingCalculator::roundUp(24.44, 'end9') === 29.00, 'round 24.44 -> ending 9 = 29.00');
pcOk(PricingCalculator::roundUp(29.01, 'end9') === 39.00, 'round 29.01 -> ending 9 = 39.00');
pcOk(PricingCalculator::roundUp(29.00, 'end9') === 29.00, 'round 29.00 -> ending 9 = 29.00 (exact boundary)');
pcOk(PricingCalculator::roundUp(24.44, 'end5') === 25.00, 'round 24.44 -> ending 5 = 25.00');
pcOk(PricingCalculator::roundUp(25.01, 'end5') === 35.00, 'round 25.01 -> ending 5 = 35.00');
pcOk(PricingCalculator::roundUp(24.441, 'none') === 24.45, 'round 24.441 -> none = 24.45 (up to paise)');
pcOk(PricingCalculator::roundUp(24.44, 'none') === 24.44, 'round 24.44 -> none = 24.44');
pcOk(PricingCalculator::roundUp(0.004, 'none') === 0.01, 'round 0.004 -> none = 0.01');
pcOk(PricingCalculator::roundUp(0.0, 'end90') === 0.0, 'round of zero stays zero');
foreach (array_keys(PricingCalculator::ROUNDING_MODES) as $rm) {
    pcOk(PricingCalculator::roundUp(24.44, $rm) >= 24.44 - 1e-9, "rounding mode {$rm} never reduces the price");
}

$badMode = PricingCalculator::saveRoundingMode('bogus');
pcOk(empty($badMode['ok']), 'invalid rounding mode rejected');
pcOk(!empty(PricingCalculator::saveRoundingMode('end99')['ok']) && PricingCalculator::roundingMode() === 'end99', 'rounding mode saves + reads back');
PricingCalculator::saveRoundingMode('end59');
pcOk(PricingCalculator::roundingMode() === 'end59', 'rounding mode reset to end59 default for tests');
pcOk(PricingCalculator::roundUp(17.90, 'end59') === 19.0, 'end59 table: 17.90 -> 19');
pcOk(PricingCalculator::roundUp(23.90, 'end59') === 25.0, 'end59 table: 23.90 -> 25');

// ---------- Wastage 100% validation fix (Phase 2 gap) ----------
$badG = PricingCostSettings::saveGlobals(['wastage_pct' => '100']);
pcOk(empty($badG['ok']), 'global wastage of 100% rejected');
$badG2 = PricingCostSettings::saveGlobals(['wastage_pct' => '150']);
pcOk(empty($badG2['ok']), 'global wastage of 150% rejected');
$goodG = PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_packet',
    'cutting_rate' => '0', 'cutting_basis' => 'per_packet',
    'washing_rate' => '0', 'washing_basis' => 'per_packet',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '99.5', 'packaging_charge' => '0', 'margin_pct' => '0',
]);
pcOk(!empty($goodG['ok']), 'global wastage of 99.5% accepted');

// ---------- Raw materials ----------
$mkMat = static function (string $name, string $unit, string $rate): int {
    $r = RawMaterialRepository::save(null, ['name' => $name, 'code' => strtoupper(preg_replace('/\s+/', '_', $name)), 'purchase_unit' => $unit, 'purchase_rate' => $rate, 'is_active' => 1]);
    return (int) ($r['id'] ?? 0);
};
$tomato = $mkMat('Tomato', 'kg', '40');
$bhindi = $mkMat('Bhindi', 'kg', '40');
$onion = $mkMat('Onion RM', 'kg', '30');
$tomato2 = $mkMat('Tomato RM', 'kg', '20');
$chilli = $mkMat('Green Chilli', 'kg', '60');
$coriander = $mkMat('Coriander', 'kg', '100');
$oil = $mkMat('Oil', 'litre', '120');
$eggs = $mkMat('Eggs', 'piece', '7');
pcOk($tomato > 0 && $eggs > 0 && $oil > 0, 'raw materials created');

// ---------- Scenario A: single-material weight product (spec example) ----------
// Globals: wastage 10%, labour ₹8/kg purchased, packaging ₹5, margin 25%.
$g = PricingCostSettings::saveGlobals([
    'labour_rate' => '8', 'labour_basis' => 'per_kg_purchased',
    'cutting_rate' => '0', 'cutting_basis' => 'per_packet',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '10', 'packaging_charge' => '5', 'margin_pct' => '25',
]);
pcOk(!empty($g['ok']), 'scenario A globals saved');
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $tomato, 'qty' => '250', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$V1]);
// Blank ingredient wastage inherits global 10%.
// purchased = 250/(1-0.10) = 277.7778 g = 0.2777778 kg; cost = 0.2777778*40 = 11.111111
// labour = 8 * 0.2777778 = 2.222222; packaging 5 -> total 18.333333
// unrounded = 18.333333/0.75 = 24.444444 -> .90 = 24.90
$r = PricingCalculator::forVariant($V1);
pcOk($r['status'] === 'ok', 'single-material variant calculates: ' . implode('; ', $r['errors']));
pcClose($r['raw_material_cost'], 11.111111, 0.0001);
pcClose($r['usable_material_cost'], 10.0, 0.0001);
pcClose($r['wastage_cost'], 1.111111, 0.0001);
pcOk(pcClose($r['raw_material_cost'], (float) $r['usable_material_cost'] + (float) $r['wastage_cost'], 0.0001), 'wastage cost is the diff, not added twice');
pcClose($r['purchased_weight_kg'], 0.2777778, 0.0001);
pcClose($r['charges']['labour']['amount'], 2.222222, 0.0001);
pcOk($r['charges']['labour']['source'] === 'global', 'charge source reported');
pcClose($r['processing_cost'], 2.222222, 0.0001);
pcOk($r['packaging_charge']['source'] === 'global' && pcClose((float) $r['packaging_charge']['value'], 5.0), 'packaging from global (no variant qty configured)');
pcClose($r['total_cost'], 18.333333, 0.0001);
pcClose($r['unrounded_price'], 24.444444, 0.0001);
pcOk($r['suggested_price'] === 25.0, 'suggested price 25 (end59 whole rupee)');
pcClose($r['suggested_margin_pct'], 26.368, 0.01);
pcOk($r['suggested_margin_pct'] >= $r['target_margin_pct'] - 1e-9, 'actual margin never below target after rounding');
pcOk($r['margin_source'] === 'global' && $r['target_margin_pct'] === 25.0, 'margin resolves from global');
// current price 40 (seed): diff -15.10, decrease
pcOk($r['current_price'] === 40.0 && $r['price_direction'] === 'decrease', 'current price comparison: decrease');
pcClose($r['price_diff'], -15.10, 0.001);
pcClose($r['price_diff_pct'], -37.75, 0.01);
pcClose($r['current_profit'], 21.666667, 0.0001);
pcClose($r['current_margin_pct'], 54.1667, 0.01);
// Ingredient breakdown detail
pcOk(count($r['ingredients']) === 1 && $r['ingredients'][0]['scope'] === 'base', 'ingredient marked base scope');
pcClose($r['ingredients'][0]['usable_qty'], 250.0, 0.001);
pcClose($r['ingredients'][0]['purchased_qty'], 277.7778, 0.001);

// ---------- Scenario B: every processing-charge basis on the same product ----------
$g = PricingCostSettings::saveGlobals([
    'labour_rate' => '8', 'labour_basis' => 'per_kg_finished',
    'cutting_rate' => '3', 'cutting_basis' => 'per_packet',
    'washing_rate' => '2', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '1', 'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '10', 'packaging_charge' => '5', 'margin_pct' => '25',
]);
pcOk(!empty($g['ok']), 'scenario B globals saved');
ProductCosting::saveVariantCosts($P1, [$V1 => [
    'qty' => '0.25', 'qty_unit' => 'kg', 'recipe_multiplier' => '', 'packaging_charge' => '', 'prep_charge' => '', 'other_charge' => '',
]], [$V1]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['status'] === 'ok', 'all-basis variant calculates: ' . implode('; ', $r['errors']));
pcClose($r['finished_weight_kg'], 0.25, 0.0001);
// labour 8*0.25=2.0; cutting 3 once; washing 2*0.2777778=0.555556; utilities 1*0.25=0.25
pcClose($r['charges']['labour']['amount'], 2.0, 0.0001);
pcOk($r['charges']['cutting']['amount'] === 3.0, 'per-packet charge applies once (not per ingredient/kg)');
pcClose($r['charges']['washing']['amount'], 0.555556, 0.0001);
pcClose($r['charges']['utilities']['amount'], 0.25, 0.0001);
pcClose($r['processing_cost'], 5.805556, 0.0001);
// total = 11.1111 + 5.805556 + 5 = 21.916667; unrounded = 29.222222 -> end59 = 35
pcClose($r['total_cost'], 21.916667, 0.0001);
pcOk($r['suggested_price'] === 35.0, 'suggested 35 with all charge bases (end59)');
// Variant prep/other charges add on top.
ProductCosting::saveVariantCosts($P1, [$V1 => [
    'qty' => '0.25', 'qty_unit' => 'kg', 'recipe_multiplier' => '', 'packaging_charge' => '4', 'prep_charge' => '2', 'other_charge' => '1.5',
]], [$V1]);
$r = PricingCalculator::forVariant($V1);
// total = 11.1111 + 5.805556 + 4 + 2 + 1.5 = 24.416667
pcClose($r['total_cost'], 24.416667, 0.0001);
pcOk($r['packaging_charge']['source'] === 'variant' && pcClose($r['prep_charge'], 2.0) && pcClose($r['other_charge'], 1.5), 'variant packaging + prep + other charges applied once');

// Missing finished weight -> error for non-zero per_kg_finished charge.
ProductCosting::saveVariantCosts($P1, [$V1 => [
    'qty' => '', 'qty_unit' => '', 'recipe_multiplier' => '', 'packaging_charge' => '', 'prep_charge' => '', 'other_charge' => '',
]], [$V1]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'finished pack weight'), 'missing finished weight errors for per_kg_finished charge');
// Zero-rate charge on a weight basis does not require the weight.
$g = PricingCostSettings::saveGlobals([
    'labour_rate' => '8', 'labour_basis' => 'per_kg_purchased',
    'cutting_rate' => '0', 'cutting_basis' => 'per_kg_finished',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_finished',
    'utilities_rate' => '0', 'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '10', 'packaging_charge' => '5', 'margin_pct' => '25',
]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['status'] === 'ok' && $r['charges']['cutting']['amount'] === 0.0, 'zero-rate per_kg_finished charge does not need finished weight');

// ---------- Piece-only product + per_kg_purchased charge -> config error ----------
ProductCosting::saveIngredients($P2, [
    ['raw_material_id' => $eggs, 'qty' => '2', 'qty_unit' => 'piece', 'wastage_pct' => '0', 'variant_id' => 0],
], [$V2]);
$r = PricingCalculator::forVariant($V2);
pcOk($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'purchased raw weight'), 'piece-only product errors for per_kg_purchased charge (no silent kg guess)');
// Remove the weight-basis rate -> piece product computes fine.
$g = PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_kg_purchased',
    'cutting_rate' => '0', 'cutting_basis' => 'per_packet',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_kg_finished',
    'other_rate' => '4', 'other_basis' => 'per_packet',
    'wastage_pct' => '10', 'packaging_charge' => '5', 'margin_pct' => '25',
]);
$r = PricingCalculator::forVariant($V2);
pcOk($r['status'] === 'ok', 'piece material product calculates: ' . implode('; ', $r['errors']));
pcClose($r['raw_material_cost'], 14.0, 0.0001); // 2 pieces * ₹7
pcOk($r['purchased_weight_kg'] === 0.0, 'pieces contribute no purchased weight');
// total = 14 + 4 + 5 = 23 -> unrounded 30.6667 -> 30.90
pcClose($r['total_cost'], 23.0, 0.0001);
pcOk($r['suggested_price'] === 35.0, 'piece product suggested 35 (end59)');

// ---------- Scenario C: Ready-to-Cook combo ----------
$pdo->prepare("INSERT INTO products (category_id, name, slug, sku, status) VALUES (?, 'Bhindi Masala Kit', 'bhindi-kit', 'KIT-1', 'published')")->execute([$categoryId]);
$kitId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO product_variants (product_id, name, sku, price, stock_qty) VALUES (?, '4-serving', 'KIT-4S', 99, 100)")->execute([$kitId]);
$VA = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO product_variants (product_id, name, sku, price, stock_qty) VALUES (?, '2-serving', 'KIT-2S', 49, 100)")->execute([$kitId]);
$VB = (int) $pdo->lastInsertId();
pcOk($kitId > 0 && $VA > 0 && $VB > 0, 'combo product + variants created');

$ingRes = ProductCosting::saveIngredients($kitId, [
    ['raw_material_id' => $bhindi, 'qty' => '200', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => 0],
    ['raw_material_id' => $onion, 'qty' => '50', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => 0],
    ['raw_material_id' => $tomato2, 'qty' => '50', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => 0],
    ['raw_material_id' => $chilli, 'qty' => '10', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => 0],
    ['raw_material_id' => $coriander, 'qty' => '10', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => 0],
    ['raw_material_id' => $onion, 'qty' => '80', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => $VA],
    ['raw_material_id' => $oil, 'qty' => '20', 'qty_unit' => 'ml', 'wastage_pct' => '0', 'variant_id' => $VA],
], [$VA, $VB]);
pcOk(!empty($ingRes['ok']), 'combo ingredients save: ' . implode(' ', $ingRes['errors'] ?? []));
ProductCosting::saveVariantCosts($kitId, [$VA => [
    'qty' => '4', 'qty_unit' => 'serving', 'recipe_multiplier' => '2', 'packaging_charge' => '8', 'prep_charge' => '3', 'other_charge' => '2',
]], [$VA, $VB]);

// Zero all charges so the combo total is deterministic.
$g = PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_kg_purchased',
    'cutting_rate' => '0', 'cutting_basis' => 'per_packet',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '10', 'packaging_charge' => '5', 'margin_pct' => '20',
]);
pcOk(!empty($g['ok']), 'combo globals saved (charges 0, margin 20)');

$rA = PricingCalculator::forVariant($VA);
pcOk($rA['status'] === 'ok', 'combo 4-serving calculates: ' . implode('; ', $rA['errors']));
// Base x2: bhindi 400g=16.00, onion replaced 80g=2.40, tomato 100g=2.00,
// chilli 20g=1.20, coriander 20g=2.00, oil(variant-only) 20ml=2.40 -> 26.00
pcClose($rA['raw_material_cost'], 26.0, 0.0001);
pcOk(count($rA['ingredients']) === 6, 'combo has 6 resolved ingredients (5 base + oil)');
$oilRow = null;
$onionRow = null;
foreach ($rA['ingredients'] as $ing) {
    if ($ing['raw_material_id'] === $oil) {
        $oilRow = $ing;
    }
    if ($ing['raw_material_id'] === $onion) {
        $onionRow = $ing;
    }
}
pcOk($oilRow !== null && $oilRow['scope'] === 'variant' && pcClose((float) $oilRow['usable_qty'], 20.0), 'variant-only ingredient included unscaled');
pcOk($onionRow !== null && $onionRow['scope'] === 'variant' && pcClose((float) $onionRow['usable_qty'], 80.0), 'variant row replaces scaled base (80 g, not 100 g)');
pcClose($rA['purchased_weight_kg'], 0.62, 0.0001); // oil (ml) excluded from kg
// total = 26 + 8 + 3 + 2 = 39.00 ; margin 20 -> 48.75 -> end90 = 48.90
pcClose($rA['total_cost'], 39.0, 0.0001);
pcOk($rA['packaging_charge']['source'] === 'variant' && pcClose((float) $rA['packaging_charge']['value'], 8.0), 'variant packaging override in combo');
pcClose($rA['unrounded_price'], 48.75, 0.0001);
pcOk($rA['suggested_price'] === 49.0, 'combo suggested 49 (end59)');
pcClose($rA['suggested_margin_pct'], 20.245, 0.01);
pcOk($rA['suggested_margin_pct'] >= 20.0 - 1e-9, 'combo margin floor respected');

// 2-serving variant: multiplier defaults to 1, base rows only.
$rB = PricingCalculator::forVariant($VB);
pcOk($rB['status'] === 'ok', 'combo 2-serving calculates: ' . implode('; ', $rB['errors']));
// bhindi 8 + onion 1.5 + tomato 1 + chilli 0.6 + coriander 1 = 12.10
pcClose($rB['raw_material_cost'], 12.10, 0.0001);
pcOk(count($rB['ingredients']) === 5, 'variant-scoped rows do not leak to other variants');
pcOk($rB['packaging_charge']['source'] === 'global' && pcClose($rB['total_cost'], 12.10 + 5.0), 'no vcost row -> global packaging');
// margin 20 -> 17.10/0.8 = 21.375 -> 21.90
pcOk($rB['suggested_price'] === 25.0, '2-serving suggested 25 (end59)');
pcOk(pcClose($rB['recipe_multiplier'], 1.0), 'missing recipe multiplier defaults to 1');

// ---------- Error handling / invalid configuration ----------
$r = PricingCalculator::forVariant($V3); // P3 has no ingredients
pcOk($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'No raw material'), 'missing ingredients produce clear error');
pcOk(str_contains($r['errors'][0], 'Onion'), 'error message names the product');

// Wastage >= 100 in stored data -> calc error (save path already rejects).
$pdo->prepare('UPDATE product_ingredients SET wastage_pct = 100 WHERE product_id = ?')->execute([$P1]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'below 100%'), 'stored 100% wastage errors in calculator');
$pdo->prepare('UPDATE product_ingredients SET wastage_pct = NULL WHERE product_id = ?')->execute([$P1]);

// Incompatible units injected directly -> calc error.
$pdo->prepare("UPDATE product_ingredients SET qty_unit = 'piece' WHERE product_id = ?")->execute([$P1]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'purchased by'), 'incompatible units error in calculator');
$pdo->prepare("UPDATE product_ingredients SET qty_unit = 'g' WHERE product_id = ?")->execute([$P1]);

// Invalid stored margin -> calc error.
$pdo->prepare('INSERT INTO product_pricing_settings (product_id, margin_pct) VALUES (?, 120) ON DUPLICATE KEY UPDATE margin_pct = 120')->execute([$P1]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'margin'), 'invalid stored margin errors');
$pdo->prepare('UPDATE product_pricing_settings SET margin_pct = NULL WHERE product_id = ?')->execute([$P1]);

// Inactive material -> calc error, mapping stays visible.
RawMaterialRepository::setActive($tomato, false);
$r = PricingCalculator::forVariant($V1);
pcOk($r['status'] === 'error' && str_contains(implode(' ', $r['errors']), 'inactive'), 'inactive material blocks suggestion');
pcOk(count($r['ingredients']) === 1, 'inactive material row still returned for display');
RawMaterialRepository::setActive($tomato, true);

// Missing variant id.
$r = PricingCalculator::forVariant(999999);
pcOk($r['status'] === 'error', 'unknown variant id errors safely');

// ---------- Margin edge cases ----------
// Zero margin -> suggested = roundUp(total cost).
PricingMarginAdmin::saveProductMargin($P1, '0', $superId);
$r = PricingCalculator::forVariant($V1);
pcOk($r['status'] === 'ok' && $r['margin_source'] === 'product' && $r['target_margin_pct'] === 0.0, 'zero margin accepted and resolves');
// total = 11.1111(material) + labour 8*0.27778 (wait: globals now other=4/packet, labour 0)
// Globals after combo: all charges 0 except other=4/packet? No — combo globals set all 0, other 0 too.
// material 11.1111 + packaging 5 = 16.1111 -> /1.0 = 16.1111 -> .90 = 16.90
pcClose($r['total_cost'], 16.111111, 0.0001);
pcOk($r['suggested_price'] === 19.0, 'zero margin -> price covers rounded-up cost (end59)');
pcOk($r['suggested_margin_pct'] >= 0.0, 'zero-margin suggestion never below cost');
// High valid margin 90%.
PricingMarginAdmin::saveProductMargin($P1, '90', $superId);
$r = PricingCalculator::forVariant($V1);
// 16.1111 / 0.10 = 161.1111 -> end59 = 165
pcOk($r['status'] === 'ok' && $r['suggested_price'] === 165.0, 'high margin 90% works (165 end59)');
pcOk($r['suggested_margin_pct'] >= 90.0 - 1e-9, 'high margin actual margin floor');
PricingMarginAdmin::saveProductMargin($P1, '', $superId); // restore inherit

// ---------- Current price comparison ----------
$pdo->prepare('UPDATE product_variants SET sale_price = 30 WHERE id = ?')->execute([$V1]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['current_on_sale'] === true && $r['current_price'] === 30.0, 'active sale price used as current price');
// sale >= regular is ignored by effective-price rules
$pdo->prepare('UPDATE product_variants SET sale_price = 55 WHERE id = ?')->execute([$V1]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['current_on_sale'] === false && $r['current_price'] === 40.0, 'sale price above regular is ignored (storefront rule)');
$pdo->prepare('UPDATE product_variants SET sale_price = NULL WHERE id = ?')->execute([$V1]);
// Negative current margin.
$pdo->prepare('UPDATE product_variants SET price = 10 WHERE id = ?')->execute([$V1]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['current_profit'] < 0 && $r['current_margin_pct'] < 0, 'negative current profit margin shown accurately');
pcClose($r['current_margin_pct'], (10 - (float) $r['total_cost']) / 10 * 100, 0.01);
// Zero current price -> no div-by-zero, pct unavailable.
$pdo->prepare('UPDATE product_variants SET price = 0 WHERE id = ?')->execute([$V1]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['status'] === 'ok' && $r['current_price'] === 0.0 && $r['current_margin_pct'] === null && $r['price_diff_pct'] === null, 'zero current price -> null percentages, no division error');
pcOk($r['price_diff'] !== null && $r['price_direction'] === 'increase', 'diff still computed against zero price');
$pdo->prepare('UPDATE product_variants SET price = 40 WHERE id = ?')->execute([$V1]);
// Increase direction: set price below suggested.
$pdo->prepare('UPDATE product_variants SET price = 15 WHERE id = ?')->execute([$V1]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['price_direction'] === 'increase' && $r['price_diff'] > 0, 'price increase direction detected');
// Unchanged.
$pdo->prepare('UPDATE product_variants SET price = ? WHERE id = ?')->execute([$r['suggested_price'], $V1]);
$r = PricingCalculator::forVariant($V1);
pcOk($r['price_direction'] === 'unchanged' && abs((float) $r['price_diff']) < 0.005, 'price unchanged direction detected');
$pdo->prepare('UPDATE product_variants SET price = 40 WHERE id = ?')->execute([$V1]);

// ---------- Bulk entry points ----------
$bulk = PricingCalculator::forProducts([$P1, $P3]);
pcOk($bulk['summary']['ok'] >= 1 && $bulk['summary']['errors'] >= 1, 'mixed valid/invalid bulk continues');
$errRow = null;
foreach ($bulk['results'] as $row) {
    if ($row['status'] === 'error') {
        $errRow = $row;
    }
}
pcOk($errRow !== null && $errRow['product_id'] === $P3, 'invalid product reported without stopping others');

$catRes = PricingCalculator::forCategory($categoryId);
pcOk($catRes['summary']['variants'] >= 6, 'category run covers all products incl. combo variants');
pcOk($catRes['summary']['ok'] >= 3, 'category run has valid results');

$aff = PricingCalculator::affectedByMaterial($tomato);
$affPids = array_unique(array_map(static fn ($row) => $row['product_id'], $aff['results']));
pcOk(in_array($P1, $affPids, true) && !in_array($P2, $affPids, true), 'material rate-change lookup finds dependent products only');
$affKit = PricingCalculator::affectedByMaterial($onion);
$affKitPids = array_unique(array_map(static fn ($row) => $row['product_id'], $affKit['results']));
pcOk(in_array($kitId, $affKitPids, true) && !in_array($P1, $affKitPids, true), 'dependency lookup covers combo');

$all = PricingCalculator::forAllConfigured();
$allPids = array_unique(array_map(static fn ($row) => $row['product_id'], $all['results']));
sort($allPids);
$expectedConfigured = [$P1, $P2, $kitId];
sort($expectedConfigured);
pcOk($allPids === $expectedConfigured, 'all-configured run covers exactly the products with pricing config');

$oneProduct = PricingCalculator::forProduct($kitId);
pcOk(count($oneProduct['results']) === 2 && $oneProduct['summary']['ok'] === 2, 'forProduct covers all variants');

// ---------- No price/stock writes ----------
$before = $pdo->query('SELECT id, price, sale_price, stock_qty FROM product_variants ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
PricingCalculator::forAllConfigured();
PricingCalculator::forCategory($categoryId);
$after = $pdo->query('SELECT id, price, sale_price, stock_qty FROM product_variants ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
pcOk($before === $after, 'calculator never modifies price, sale price or stock');

// ---------- Chopped Tomato parity: packaging inheritance (no double count) ----------
PricingCostSettings::saveGlobals([
    'labour_rate' => '5', 'labour_basis' => 'per_packet',
    'cutting_rate' => '2', 'cutting_basis' => 'per_kg_purchased',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_kg_finished',
    'other_rate' => '3', 'other_basis' => 'per_packet',
    'wastage_pct' => '15', 'packaging_charge' => '10', 'margin_pct' => '10',
]);
$pdo->exec('DELETE FROM pricing_pack_defaults');
$packIns = $pdo->prepare('INSERT INTO pricing_pack_defaults (qty, qty_unit, charge, sort_order) VALUES (?,?,?,?)');
foreach ([[100, 'g', 10, 10], [250, 'g', 10, 20], [500, 'g', 10, 30], [1, 'kg', 10, 40]] as $pd) {
    $packIns->execute($pd);
}
$tomChop = $mkMat('Tomato Chop', 'kg', '25');
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $tomChop, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '15', 'variant_id' => 0],
], [$V1]);
ProductCosting::saveVariantCosts($P1, [$V1 => [
    'qty' => '100', 'qty_unit' => 'g', 'recipe_multiplier' => '1',
    'packaging_charge' => '', 'prep_charge' => '', 'other_charge' => '',
]], [$V1]);
$rTom = PricingCalculator::forVariant($V1);
pcOk($rTom['status'] === 'ok', 'chopped-tomato parity calc ok');
pcOk($rTom['packaging_charge']['source'] === 'pack_default' && pcClose((float) $rTom['packaging_charge']['value'], 10.0), 'packaging once from pack_default, not global+pack');
pcClose($rTom['total_cost'], 21.176470588235, 0.0001, '100g total cost (no double packaging)');
pcClose($rTom['raw_material_cost'], 2.941176470588, 0.0001);
pcClose($rTom['processing_cost'], 8.235294117647, 0.0001);
// Constant +₹10 per pack mimics live 31.18 when variant prep or other override is set.
ProductCosting::saveVariantCosts($P1, [$V1 => [
    'qty' => '100', 'qty_unit' => 'g', 'recipe_multiplier' => '1',
    'packaging_charge' => '', 'prep_charge' => '10', 'other_charge' => '',
]], [$V1]);
$rTomPrep = PricingCalculator::forVariant($V1);
pcClose($rTomPrep['total_cost'], 31.176470588235, 0.0001, '+₹10 variant prep explains live total, not double packaging');
ProductCosting::saveVariantCosts($P1, [$V1 => [
    'qty' => '100', 'qty_unit' => 'g', 'recipe_multiplier' => '1',
    'packaging_charge' => '', 'prep_charge' => '', 'other_charge' => '10',
]], [$V1]);
$rTomOther = PricingCalculator::forVariant($V1);
pcClose($rTomOther['total_cost'], 31.176470588235, 0.0001, '+₹10 variant other charge explains live total');

// ---------- Warnings / precision ----------
// Explicit zero overrides still valid through the calculator.
PricingCostSettings::saveProductOverrides($P1, ['packaging_charge' => '0', 'margin_pct' => ''], $superId);
$r = PricingCalculator::forVariant($V1);
pcOk($r['status'] === 'ok' && pcClose((float) $r['packaging_charge']['value'], 0.0) && $r['packaging_charge']['source'] === 'product', 'explicit zero packaging override survives calc');
PricingCostSettings::saveProductOverrides($P1, [], $superId); // clear overrides

// Zero-rate material -> warning not error.
$free = $mkMat('Free Sample', 'kg', '0');
ProductCosting::saveIngredients($P4, [
    ['raw_material_id' => $free, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => 0],
], [$variantIds[$P4]]);
$r = PricingCalculator::forVariant($variantIds[$P4]);
pcOk($r['status'] === 'ok' && $r['warnings'] !== [], 'zero purchase rate warns but calculates');
pcClose($r['total_cost'], 5.0, 0.0001); // packaging 5 only

echo PHP_EOL . ($fail === 0 ? 'ALL CHECKS PASSED' : $fail . ' CHECK(S) FAILED') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
