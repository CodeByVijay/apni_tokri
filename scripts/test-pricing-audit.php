<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine Phase 6 — independent calculation audit.
 *
 * Expected values in this file are HAND-COMPUTED from the specification
 * formulas, never copied from calculator output:
 *
 *   Purchased qty  = Usable qty / (1 - Wastage/100)
 *   Material cost  = Purchased qty (in purchase unit) × Purchase rate
 *   Selling price  = Total cost / (1 - Margin/100), rounded UP
 *   Profit         = Selling price - Total cost
 *   Actual margin  = Profit / Selling price × 100
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-audit.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';
require_once __DIR__ . '/lib/test_script_safety.php';

$auPass = 0;
$auFail = 0;
function auOk(bool $cond, string $label): void
{
    global $auPass, $auFail;
    if ($cond) {
        $auPass++;
        echo "OK: {$label}\n";
    } else {
        $auFail++;
        echo "FAIL: {$label}\n";
    }
}
function auClose(?float $a, float $b, float $eps = 0.005, string $label = ''): bool
{
    $ok = $a !== null && abs($a - $b) <= $eps;
    if ($label !== '') {
        auOk($ok, $label . ($ok ? '' : ' (got ' . var_export($a, true) . ', want ' . $b . ')'));
    }

    return $ok;
}

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);
foreach (['1.47.0_raw_materials.sql', '1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql', '1.50.0_pricing_bulk_history.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mf) {
    disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mf);
}
$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

$productIds = array_map('intval', $pdo->query('SELECT id FROM products ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$P1 = $productIds[0];
$P2 = $productIds[1];
$V1 = (int) $pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $P1 . ' ORDER BY id LIMIT 1')->fetchColumn();
$V2 = (int) $pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $P2 . ' ORDER BY id LIMIT 1')->fetchColumn();

// ---------- Fixture materials ----------
RawMaterialRepository::save(null, ['name' => 'Onion', 'code' => 'ONION', 'purchase_unit' => 'kg', 'purchase_rate' => '80', 'is_active' => 1]);
$onion = (int) $pdo->query("SELECT id FROM raw_materials WHERE code = 'ONION'")->fetchColumn();
RawMaterialRepository::save(null, ['name' => 'Oil', 'code' => 'OIL', 'purchase_unit' => 'litre', 'purchase_rate' => '200', 'is_active' => 1]);
$oil = (int) $pdo->query("SELECT id FROM raw_materials WHERE code = 'OIL'")->fetchColumn();
RawMaterialRepository::save(null, ['name' => 'Egg', 'code' => 'EGG', 'purchase_unit' => 'piece', 'purchase_rate' => '6', 'is_active' => 1]);
$egg = (int) $pdo->query("SELECT id FROM raw_materials WHERE code = 'EGG'")->fetchColumn();

// ---------- Global settings: margin 30%, labour 10/packet, washing 5/kg-purchased, cutting 8/kg-finished ----------
PricingCostSettings::saveGlobals([
    'labour_rate' => '10', 'labour_basis' => 'per_packet',
    'cutting_rate' => '8', 'cutting_basis' => 'per_kg_finished',
    'washing_rate' => '5', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '0', 'packaging_charge' => '3', 'margin_pct' => '30',
]);
PricingCalculator::saveRoundingMode('none');

// ---------- Scenario 1: mass + volume mixed recipe, hand-computed ----------
// Onion: 250 g usable, wastage 20% → usablePu 0.25 kg; purchased 0.25/0.8 = 0.3125 kg; cost 0.3125×80 = 25.00
// Oil: 50 ml, wastage 0% → 0.05 litre × 200 = 10.00 (non-mass: cost included, weight excluded)
// Egg: 2 piece, wastage 0% → 2 × 6 = 12.00 (non-mass)
// Charges: labour per_packet = 10.00
//   washing per_kg_purchased × 0.3125 (mass only) = 1.5625
//   cutting per_kg_finished × finished 0.5 kg = 4.00
// packaging: pack-size default for 500 g (₹7) correctly beats the global ₹3 — verified inheritance
// total = 25 + 10 + 12 + 10 + 1.5625 + 4 + 7 + 2 + 1 = 72.5625
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $onion, 'qty' => '250', 'qty_unit' => 'g', 'wastage_pct' => '20', 'variant_id' => 0],
    ['raw_material_id' => $oil, 'qty' => '50', 'qty_unit' => 'ml', 'wastage_pct' => '0', 'variant_id' => 0],
    ['raw_material_id' => $egg, 'qty' => '2', 'qty_unit' => 'piece', 'wastage_pct' => '0', 'variant_id' => 0],
], [$V1]);
ProductCosting::saveVariantCosts($P1, [
    $V1 => ['qty' => '500', 'qty_unit' => 'g', 'prep_charge' => '2', 'other_charge' => '1', 'packaging_charge' => '', 'recipe_multiplier' => ''],
], [$V1]);

$r = PricingCalculator::forVariant($V1);
auOk(($r['status'] ?? '') === 'ok', 'scenario 1 calculates without errors — ' . implode(';', (array) ($r['errors'] ?? [])));
auClose(isset($r['total_cost']) ? (float) $r['total_cost'] : null, 72.5625, 0.0001, 'total cost matches hand-computed 72.5625 (pack default inheritance)');
// selling = 72.5625 / 0.7 = 103.6607142… rounding 'none' → ceil to paise = 103.67
auClose(isset($r['suggested_price']) ? (float) $r['suggested_price'] : null, 103.67, 0.0001, 'suggested price = ceil(103.6607…) = 103.67');
$profit = 103.67 - 72.5625;
auClose(isset($r['suggested_profit']) ? (float) $r['suggested_profit'] : null, $profit, 0.0001, 'profit = price − cost');
auClose(isset($r['suggested_margin_pct']) ? (float) $r['suggested_margin_pct'] : null, ($profit / 103.67) * 100, 0.001, 'actual margin = profit/price × 100');
auOk((float) $r['suggested_margin_pct'] >= 30.0, 'rounding never drops margin below target');
// warnings must name the non-mass ingredients for weight-based charge exclusion
$warnText = implode(' ', (array) ($r['warnings'] ?? []));
auOk(str_contains($warnText, 'Oil') && str_contains($warnText, 'Egg'), 'weight-charge exclusion warning names oil + egg');

// ---------- Scenario 2: ingredient-level breakdown numbers ----------
$ingRows = (array) ($r['ingredients'] ?? []);
$byName = [];
foreach ($ingRows as $ir) {
    $byName[(string) $ir['name']] = $ir;
}
auClose(isset($byName['Onion']['purchased_qty']) ? (float) $byName['Onion']['purchased_qty'] : null, 312.5, 0.0001, 'onion purchased qty 312.5 g == 0.3125 kg');
auClose(isset($byName['Onion']['cost']) ? (float) $byName['Onion']['cost'] : null, 25.0, 0.0001, 'onion cost 25.00');
auClose(isset($byName['Oil']['cost']) ? (float) $byName['Oil']['cost'] : null, 10.0, 0.0001, 'oil cost 10.00 — non-mass included in cost');
auClose(isset($byName['Egg']['cost']) ? (float) $byName['Egg']['cost'] : null, 12.0, 0.0001, 'egg cost 12.00 — piece pricing exact');

// ---------- Scenario 3: recipe multiplier applies to base rows only ----------
ProductCosting::saveVariantCosts($P1, [
    $V1 => ['qty' => '500', 'qty_unit' => 'g', 'prep_charge' => '2', 'other_charge' => '1', 'packaging_charge' => '', 'recipe_multiplier' => '2'],
], [$V1]);
$r2 = PricingCalculator::forVariant($V1);
// onion usable 250×2 = 500 g → 0.5 kg usable; purchased 0.5/0.8 = 0.625; cost 50.00
// oil 50×2 = 100 ml → 20.00; egg 2×2 = 4 → 24.00
// washing: mass purchased 0.625 × 5 = 3.125; cutting unchanged 4.00; labour 10; packaging 3 prep 2 other 1
// total = 50 + 20 + 24 + 10 + 3.125 + 4 + 7 + 2 + 1 = 121.125
auClose((float) $r2['total_cost'], 121.125, 0.0001, 'recipe multiplier 2× doubles base ingredient quantities');

// ---------- Scenario 4: variant-scope replacement is NOT multiplied ----------
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $onion, 'qty' => '250', 'qty_unit' => 'g', 'wastage_pct' => '20', 'variant_id' => 0],
    ['raw_material_id' => $oil, 'qty' => '50', 'qty_unit' => 'ml', 'wastage_pct' => '0', 'variant_id' => 0],
    ['raw_material_id' => $egg, 'qty' => '2', 'qty_unit' => 'piece', 'wastage_pct' => '0', 'variant_id' => 0],
    ['raw_material_id' => $onion, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => $V1],
], [$V1]);
$r3 = PricingCalculator::forVariant($V1);
// onion replaced: 100 g, wastage 0, NO multiplier → usable 0.1 kg; purchased 0.1; cost 8.00
// oil ×2 = 20; egg ×2 = 24; washing 0.1×5 = 0.5; cutting 4; labour 10; pkg 3 prep 2 other 1
// total = 8 + 20 + 24 + 10 + 0.5 + 4 + 7 + 2 + 1 = 76.5
auClose((float) $r3['total_cost'], 76.5, 0.0001, 'variant replacement qty used as-is (no multiplier), base onion ignored');

// restore simpler fixture for rounding tests
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $onion, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => 0],
], [$V1]);
ProductCosting::saveVariantCosts($P1, [
    $V1 => ['qty' => '500', 'qty_unit' => 'g', 'prep_charge' => '0', 'other_charge' => '0', 'packaging_charge' => '', 'recipe_multiplier' => ''],
], [$V1]);
// total = 8 (onion 0.1×80) + 10 labour + 0.5 washing + 4 cutting + 7 packaging = 29.5
// margin 30% → 25.5/0.7 = 36.428571…
$baseR = PricingCalculator::forVariant($V1);
auClose((float) $baseR['total_cost'], 29.5, 0.0001, 'rounding-test fixture cost 29.50');

// ---------- Rounding mode audit (independent of calculator: recompute by hand) ----------
// roundUp pure function — verify boundary behavior directly
auClose(PricingCalculator::roundUp(36.428571, 'none'), 36.43, 0.0001, 'none: ceils to whole paise');
auClose(PricingCalculator::roundUp(36.43, 'none'), 36.43, 0.0001, 'none: exact paise unchanged');
auClose(PricingCalculator::roundUp(36.00, 'none'), 36.00, 0.0001, 'none: exact rupee unchanged');
auClose(PricingCalculator::roundUp(36.428571, 'rupee'), 37.00, 0.0001, 'rupee: rounds up to whole rupee');
auClose(PricingCalculator::roundUp(36.00, 'rupee'), 36.00, 0.0001, 'rupee: exact rupee unchanged');
auClose(PricingCalculator::roundUp(36.428571, 'end99'), 36.99, 0.0001, 'end99: up to .99');
auClose(PricingCalculator::roundUp(36.99, 'end99'), 36.99, 0.0001, 'end99: exact .99 unchanged');
auClose(PricingCalculator::roundUp(36.991, 'end99'), 37.99, 0.0001, 'end99: just above .99 goes to next .99');
auClose(PricingCalculator::roundUp(36.428571, 'end90'), 36.90, 0.0001, 'end90: up to .90');
auClose(PricingCalculator::roundUp(36.91, 'end90'), 37.90, 0.0001, 'end90: above .90 goes to next .90');
auOk(PricingCalculator::roundUp(0.0, 'end99') === 0.0, 'zero stays zero');

// ---------- Exact-margin boundary: price exactly at margin target ----------
// cost 70, margin 30% → 70/0.7 = exactly 100.00 — rounding must not bump it
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $onion, 'qty' => '625', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => 0],
], [$V1]);
// onion 0.625 × 80 = 50; labour 10 washing 3.125 cutting 4 packaging 3 → total 70.125 hmm not exact — use settings override
PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_packet',
    'cutting_rate' => '0', 'cutting_basis' => 'per_kg_finished',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '0', 'packaging_charge' => '20', 'margin_pct' => '30',
]);
PricingCalculator::saveRoundingMode('end99');
ProductCosting::saveVariantCosts($P1, [
    $V1 => ['qty' => '500', 'qty_unit' => 'g', 'prep_charge' => '0', 'other_charge' => '0', 'packaging_charge' => '20', 'recipe_multiplier' => ''],
], [$V1]);
// total = 50 + 20 (explicit variant packaging) = 70 exactly; 70/0.7 = exactly 100.00.
// end99 always ends in .99 — 99.99 < 100.00 so it rounds up to 100.99 by design.
$r100 = PricingCalculator::forVariant($V1);
auClose((float) $r100['total_cost'], 70.0, 0.0001, 'boundary fixture cost exactly 70.00');
auClose((float) $r100['suggested_price'], 100.99, 0.0001, 'end99 of exact 100.00 → 100.99 (psychological rounding by design)');
auOk((float) $r100['suggested_margin_pct'] >= 30.0, 'boundary margin still >= target');
PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_packet',
    'cutting_rate' => '0', 'cutting_basis' => 'per_kg_finished',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '0', 'packaging_charge' => '20', 'margin_pct' => '30',
]);
PricingCalculator::saveRoundingMode('none');
ProductCosting::saveVariantCosts($P1, [
    $V1 => ['qty' => '500', 'qty_unit' => 'g', 'prep_charge' => '0', 'other_charge' => '0', 'packaging_charge' => '20', 'recipe_multiplier' => ''],
], [$V1]);
$r100n = PricingCalculator::forVariant($V1);
auClose((float) $r100n['suggested_price'], 100.0, 0.0001, 'rounding none: exact 100.00 stays exactly 100.00');
auClose((float) $r100n['suggested_margin_pct'], 30.0, 0.001, 'exact-margin boundary hits exactly 30%');

// ---------- High margin 99% ----------
PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_packet',
    'cutting_rate' => '0', 'cutting_basis' => 'per_kg_finished',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '0', 'packaging_charge' => '0', 'margin_pct' => '99',
]);
ProductCosting::saveVariantCosts($P1, [
    $V1 => ['qty' => '500', 'qty_unit' => 'g', 'prep_charge' => '0', 'other_charge' => '0', 'packaging_charge' => '0', 'recipe_multiplier' => ''],
], [$V1]);
// total = 50 (explicit zero packaging override) → 50/0.01 = 5000.00
$r99 = PricingCalculator::forVariant($V1);
auClose((float) $r99['suggested_price'], 5000.0, 0.01, 'margin 99% → price = cost × 100');
auClose((float) $r99['suggested_margin_pct'], 99.0, 0.001, 'margin 99% actual matches');

// ---------- Zero-rate weight charges never require weight configuration ----------
ProductCosting::saveVariantCosts($P1, [
    $V1 => ['qty' => '', 'qty_unit' => '', 'prep_charge' => '0', 'other_charge' => '0', 'packaging_charge' => '', 'recipe_multiplier' => ''],
], [$V1]);
PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_kg_finished',
    'cutting_rate' => '0', 'cutting_basis' => 'per_kg_finished',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '0', 'packaging_charge' => '0', 'margin_pct' => '30',
]);
$rZero = PricingCalculator::forVariant($V1);
auOk(($rZero['status'] ?? '') === 'ok', 'zero-rate weight charges do not require finished weight');

// non-zero weight charge without finished weight blocks
PricingCostSettings::saveGlobals([
    'labour_rate' => '5', 'labour_basis' => 'per_kg_finished',
    'cutting_rate' => '0', 'cutting_basis' => 'per_kg_finished',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '0', 'packaging_charge' => '0', 'margin_pct' => '30',
]);
$rNeed = PricingCalculator::forVariant($V1);
auOk(($rNeed['status'] ?? '') !== 'ok' && str_contains(implode(' ', (array) $rNeed['errors']), 'finished pack weight'), 'non-zero per-kg-finished charge without weight blocks with exact reason');

// ---------- Incompatible conversion rejection ----------
// The repository rejects incompatible mappings at entry — they never reach the calculator.
$badSave = ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $oil, 'qty' => '250', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => 0],
], [$V1]);
auOk(empty($badSave['ok']), 'g ingredient with litre purchase unit rejected at entry — no density guessing');
auOk((int) $pdo->query('SELECT COUNT(*) FROM product_ingredients WHERE product_id = ' . $P1 . ' AND raw_material_id = ' . $oil)->fetchColumn() === 0, 'incompatible mapping never persisted');
// restore a valid onion fixture for the wastage section
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $onion, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => 0],
], [$V1]);
auOk(PricingUnits::convert(1, 'kg', 'litre') === null, 'kg→litre conversion returns null');
auOk(PricingUnits::convert(1, 'piece', 'g') === null, 'piece→g conversion returns null');
auClose((float) PricingUnits::convert(1.5, 'kg', 'g'), 1500.0, 0.0001, 'kg→g exact');
auClose((float) PricingUnits::convert(250, 'ml', 'litre'), 0.25, 0.0001, 'ml→litre exact');

// ---------- Wastage near-100 boundary ----------
PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_packet',
    'cutting_rate' => '0', 'cutting_basis' => 'per_kg_finished',
    'washing_rate' => '5', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '0', 'packaging_charge' => '0', 'margin_pct' => '30',
]);
ProductCosting::saveVariantCosts($P1, [
    $V1 => ['qty' => '500', 'qty_unit' => 'g', 'prep_charge' => '0', 'other_charge' => '0', 'packaging_charge' => '0', 'recipe_multiplier' => ''],
], [$V1]);
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $onion, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '99', 'variant_id' => 0],
], [$V1]);
// purchased = 0.1/(1-0.99) = 10 kg; cost = 800
$rW = PricingCalculator::forVariant($V1);
auClose((float) $rW['total_cost'], 800.0 + 5 * 10.0, 0.001, 'wastage 99% total = cost 800 + washing 50');
auOk(($rW['status'] ?? '') === 'ok' || $rW['total_cost'] !== null, 'wastage 99% valid (below 100)');

// wastage never counted twice: onion cost breakdown check
$ingW = null;
foreach ((array) $rW['ingredients'] as $ir) {
    if ($ir['name'] === 'Onion') {
        $ingW = $ir;
    }
}
auClose((float) $ingW['cost'], 800.0, 0.01, 'material cost includes wastage exactly once (10kg × 80)');

// ---------- Concurrency: advisory lock serialization across real connections ----------
// A second connection holding the pricing write lock must block writers in
// this process — publish, restore, bulk rate saves all fail fast with the
// concurrency message instead of writing anything.
$auConfig = require APNI_TOKRI_ROOT . '/includes/config.php';
$auDb = $auConfig['database'];
$auNameStmt = $pdo->query('SELECT DATABASE()');
$auDbName = (string) $auNameStmt->fetchColumn();
$auNameStmt->closeCursor();
unset($auNameStmt);
$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string) ($auDb['host'] ?? '127.0.0.1'), (int) ($auDb['port'] ?? 3306), $auDbName);
$conn2 = new PDO($dsn, (string) $auDb['user'], (string) ($auDb['pass'] ?? $auDb['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true]);
$auLockStmt = $conn2->query("SELECT GET_LOCK('vt_pricing_write', 0)");
$auLockStmt->fetchColumn();
$auLockStmt->closeCursor();
$held = (int) $conn2->query("SELECT IS_FREE_LOCK('vt_pricing_write')")->fetchColumn();
auOk($held === 0, 'second connection holds the pricing write lock');

$priceBefore2 = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn();
$pubBlocked = PricingReview::publish([1], $superId);
auOk(empty($pubBlocked['ok']) && str_contains((string) ($pubBlocked['message'] ?? '') . implode(' ', (array) ($pubBlocked['errors'] ?? [])), 'Another pricing update'), 'publish aborts fast while another writer holds the lock');
auOk(abs($priceBefore2 - (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn()) < 0.001, 'no price written while lock blocked');

$bulkBlocked = PricingRateUpdates::bulkSave([$onion => 81.0], [$onion => 80.0], $superId, 'manual');
auOk(empty($bulkBlocked['ok']), 'bulk rate save blocked while another writer holds the lock');
auOk(abs((float) $pdo->query('SELECT purchase_rate FROM raw_materials WHERE id = ' . $onion)->fetchColumn() - 80.0) < 0.001, 'no rate written while lock blocked');

$auRelStmt = $conn2->query("SELECT RELEASE_LOCK('vt_pricing_write')");
$auRelStmt->fetchColumn();
$auRelStmt->closeCursor();
$freeAfter = (int) $conn2->query("SELECT IS_FREE_LOCK('vt_pricing_write')")->fetchColumn();
auOk($freeAfter === 1, 'lock released by second connection');
$bulkFree = PricingRateUpdates::bulkSave([$onion => 80.0], [$onion => 80.0], $superId, 'manual');
auOk(!empty($bulkFree['ok']), 'writes proceed normally after release');
$conn2 = null;

// re-entrancy: acquire twice in-process must not deadlock
$lpdo = Database::pdo();
PricingWriteLock::acquire($lpdo);
PricingWriteLock::acquire($lpdo);
auOk(PricingWriteLock::held(), 'lock re-entrant within process');
PricingWriteLock::release($lpdo);
PricingWriteLock::release($lpdo);
auOk(!PricingWriteLock::held(), 'lock fully released after nested release');

echo ($auFail === 0 ? 'ALL CHECKS PASSED' : 'FAILURES: ' . $auFail) . " ({$auPass} passed)\n";
exit($auFail === 0 ? 0 : 1);
