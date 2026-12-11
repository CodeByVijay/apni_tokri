<?php

declare(strict_types=1);

/**
 * Admin refinement acceptance — Chopped Tomato simple setup + Bhindi legacy mismatch (disposable DB).
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-admin-refinement-acceptance.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$pass = 0;
$fail = 0;
function ar(bool $c, string $l): void
{
    global $pass, $fail;
    echo ($c ? 'PASS' : 'FAIL') . ': ' . $l . PHP_EOL;
    $c ? $pass++ : $fail++;
}
function arClose(?float $a, float $b, float $eps = 0.02): bool
{
    return $a !== null && abs($a - $b) <= $eps;
}

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);
foreach (['1.47.0_raw_materials.sql', '1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql', '1.50.0_pricing_bulk_history.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mf) {
    disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mf);
}
$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_packet',
    'cutting_rate' => '0', 'cutting_basis' => 'per_kg_finished',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '0', 'packaging_charge' => '0', 'margin_pct' => '0',
]);

function ingCostPreview(float $qty, string $unit, float $rate, string $rateUnit, float $wastage): float
{
    $conv = PricingUnits::convert($qty, $unit, $rateUnit);
    if ($conv === null) {
        return -1.0;
    }

    return ($conv / (1.0 - $wastage / 100.0)) * $rate;
}

// ---------- Chopped Tomato fixture ----------
$tok = bin2hex(random_bytes(3));
ar(!empty(RawMaterialRepository::saveBulk([[
    'name' => 'Accept Tomato ' . $tok,
    'purchase_unit' => 'kg',
    'purchase_rate' => '25',
]])['ok']), 'Create tomato raw material @ ₹25/kg');
$tomId = (int) $pdo->query("SELECT id FROM raw_materials WHERE name = " . $pdo->quote('Accept Tomato ' . $tok) . ' LIMIT 1')->fetchColumn();
ar($tomId > 0, 'Tomato material id resolved');

$cat = CategoryRepository::save(null, ['name' => 'Fresh Cut UAT', 'slug' => 'fresh-cut-' . $tok, 'is_active' => 1]);
$catId = (int) ($cat['id'] ?? 0);
$prod = ProductRepository::saveGeneral(null, [
    'name' => 'Chopped Tomato UAT ' . $tok,
    'slug' => 'chopped-tomato-uat-' . $tok,
    'category_id' => $catId,
    'status' => 'draft',
    'product_type' => 'cut',
]);
$pidTom = (int) ($prod['id'] ?? 0);
ProductRepository::saveVariants($pidTom, [
    ['id' => '', 'name' => '100 g', 'sku' => 'CT-100-' . $tok, 'price' => '30', 'stock_qty' => 10],
    ['id' => '', 'name' => '250 g', 'sku' => 'CT-250-' . $tok, 'price' => '50', 'stock_qty' => 10],
    ['id' => '', 'name' => '500 g', 'sku' => 'CT-500-' . $tok, 'price' => '80', 'stock_qty' => 10],
    ['id' => '', 'name' => '1 kg', 'sku' => 'CT-1K-' . $tok, 'price' => '140', 'stock_qty' => 10],
], false);
$vars = ProductRepository::variants($pidTom);
$vids = [];
$vnames = [];
$packs = [
    ['100 g', '100', 'g', 2.78],
    ['250 g', '250', 'g', 6.94],
    ['500 g', '500', 'g', 13.89],
    ['1 kg', '1', 'kg', 27.78],
];
foreach ($vars as $i => $v) {
    $vid = (int) ($v['id'] ?? 0);
    $vids[] = $vid;
    $vnames[$vid] = (string) ($v['name'] ?? '');
}
ar(count($vids) === 4, 'Chopped Tomato: four pack variants');

$vcost = [];
foreach ($vids as $i => $vid) {
    $vcost[$vid] = ['qty' => $packs[$i][1], 'qty_unit' => $packs[$i][2]];
}
$exp = ProductCosting::expandSimpleRows($tomId, '10', $vcost, $vids, $vnames);
ar(!empty($exp['ok']), 'Simple setup expansion for four packs');

$postTom = [
    'simple_mode' => '1',
    'simple_material' => (string) $tomId,
    'simple_wastage' => '10',
    'vcost' => $vcost,
    ProductIngredientSync::MANAGED_FLAG => '1',
    ProductIngredientSync::LINEUP_POST => [(string) $tomId],
];
$simpleErr = ProductPricingAdmin::applySimpleModeToPost($pidTom, $postTom);
ar(($simpleErr['errors'] ?? []) === [], 'applySimpleModeToPost without errors');
$mergedTom = ProductIngredientSync::mergeIngredientRowsFromPost($postTom, $vids);
ProductCosting::saveIngredients($pidTom, $mergedTom, $vids);

foreach ($packs as $i => $p) {
    $vid = $vids[$i];
    $client = ingCostPreview((float) $p[1], $p[2], 25.0, 'kg', 10.0);
    ar(arClose($client, $p[3]), 'Client preview ' . $p[0] . ' ≈ ₹' . number_format($p[3], 2));
    $calc = PricingCalculator::forVariant($vid);
    $raw = (float) ($calc['raw_material_cost'] ?? $calc['usable_material_cost'] ?? 0);
    ar(arClose($raw, $p[3]), 'Server raw material cost ' . $p[0] . ' matches preview');
}

$reopenTom = ProductCosting::ingredientsForAdmin($pidTom);
ar(count(ProductIngredientSync::lineupMaterialIds($reopenTom)) === 1, 'Reopen: single lineup material');

// ---------- Bhindi Masala Kit fixture ----------
$names = ['Bhindi', 'Onion', 'Tomato', 'Green Chilli', 'Coriander'];
$mids = [];
foreach ($names as $n) {
    $label = $n . ' UAT ' . $tok;
    ar(!empty(RawMaterialRepository::saveBulk([[
        'name' => $label,
        'purchase_unit' => 'kg',
        'purchase_rate' => '40',
    ]])['ok']), 'Create material ' . $n);
    $mids[] = (int) $pdo->query('SELECT id FROM raw_materials WHERE name = ' . $pdo->quote($label) . ' LIMIT 1')->fetchColumn();
}
ar(count($mids) === 5, 'Create five kit raw materials');

$comboCat = CategoryRepository::save(null, ['name' => 'RTC Combos UAT', 'slug' => 'rtc-' . $tok, 'is_active' => 1]);
$comboCatId = (int) ($comboCat['id'] ?? 0);
$kit = ProductRepository::saveGeneral(null, [
    'name' => 'Bhindi Masala Kit UAT ' . $tok,
    'slug' => 'bhindi-kit-uat-' . $tok,
    'category_id' => $comboCatId,
    'status' => 'draft',
    'product_type' => ProductTypeRepository::defaultCode(),
]);
$pidKit = (int) ($kit['id'] ?? 0);
ProductRepository::saveVariants($pidKit, [
    ['id' => '', 'name' => '2 servings', 'sku' => 'BM-2-' . $tok, 'price' => '90', 'stock_qty' => 5],
    ['id' => '', 'name' => '4 servings', 'sku' => 'BM-4-' . $tok, 'price' => '150', 'stock_qty' => 5],
    ['id' => '', 'name' => '6 servings', 'sku' => 'BM-6-' . $tok, 'price' => '200', 'stock_qty' => 5],
], false);
$kitVars = ProductRepository::variants($pidKit);
$kitVids = array_map(static fn ($v) => (int) $v['id'], $kitVars);
ar(count($kitVids) === 3, 'Bhindi kit: three serving variants');

ProductRepository::saveAttributes($pidKit, [
    ['attr_key' => 'Ingredients', 'attr_value' => implode(', ', $names)],
]);
// Only Bhindi linked with quantity — legacy partial mismatch.
ProductCosting::saveIngredients($pidKit, [
    ['raw_material_id' => $mids[0], 'qty' => '200', 'qty_unit' => 'g', 'wastage_pct' => '5', 'variant_id' => 0],
], $kitVids);

$attrs = ProductRepository::attributes($pidKit);
$legacy = ProductIngredientSync::legacyLinkState($pidKit, array_map(
    static fn ($a) => ['label' => $a['attr_key'], 'value' => $a['attr_value']],
    $attrs
), RawMaterialRepository::listAll());
ar(!empty($legacy['partial_mismatch']), 'Legacy lists 5 names, lineup has 1 — partial mismatch detected');

$calcKit = PricingCalculator::forProduct($pidKit);
$blocked = false;
foreach ((array) ($calcKit['results'] ?? []) as $vr) {
    $errText = implode(' ', (array) ($vr['errors'] ?? []));
    if (str_contains($errText, 'legacy Ingredients')) {
        $blocked = true;
    }
    ar(($vr['status'] ?? '') !== 'ok', 'Calculator status not ok while mismatch unresolved');
}
ar($blocked, 'Server blocks calculation with legacy partial mismatch message');

$simplePost = [
    'simple_mode' => '1',
    'simple_material' => (string) $mids[0],
    'simple_wastage' => '5',
    'vcost' => [$kitVids[0] => ['qty' => '200', 'qty_unit' => 'g']],
    ProductIngredientSync::LINEUP_POST => array_map('strval', $mids),
];
$simpleBlock = ProductPricingAdmin::applySimpleModeToPost($pidKit, $simplePost);
ar(isset($simpleBlock['errors']['simple_material']), 'Simple setup POST blocked when lineup has five materials');

// Chip reorder persistence (lineup order in DB)
$postReorder = [
    ProductIngredientSync::MANAGED_FLAG => '1',
    ProductIngredientSync::LINEUP_POST => array_map('strval', array_reverse($mids)),
    'ing_material' => [],
    'ing_qty' => [],
    'ing_unit' => [],
    'ing_wastage' => [],
    'ing_scope' => [],
];
foreach ($mids as $mid) {
    $postReorder['ing_material'][] = (string) $mid;
    $postReorder['ing_qty'][] = '';
    $postReorder['ing_unit'][] = '';
    $postReorder['ing_wastage'][] = '';
    $postReorder['ing_scope'][] = '';
}
$mergedKit = ProductIngredientSync::mergeIngredientRowsFromPost($postReorder, $kitVids);
ProductCosting::saveIngredients($pidKit, $mergedKit, $kitVids);
$lineupAfter = ProductIngredientSync::lineupMaterialIds(ProductCosting::ingredientsForAdmin($pidKit));
ar($lineupAfter === array_reverse($mids), 'Reordered lineup persisted (five materials, no qty)');

echo PHP_EOL . "Totals — PASS: {$pass}, FAIL: {$fail}, SKIP: 0" . PHP_EOL;
exit($fail > 0 ? 1 : 0);