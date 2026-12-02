<?php

declare(strict_types=1);

/**
 * Unified ingredients acceptance (disposable DB only).
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-unified-ingredients-acceptance.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$pass = 0;
$fail = 0;
function ua(bool $c, string $l): void
{
    global $pass, $fail;
    echo ($c ? 'PASS' : 'FAIL') . ': ' . $l . PHP_EOL;
    $c ? $pass++ : $fail++;
}

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);
foreach (['1.47.0_raw_materials.sql', '1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql', '1.50.0_pricing_bulk_history.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mf) {
    disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mf);
}
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';
$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

$tag = 'uni-acc-' . bin2hex(random_bytes(3));
$matTag = 'uni-mat-' . $tag;
ua(!empty(RawMaterialRepository::saveBulk([
    ['name' => 'Sync A ' . $matTag, 'purchase_unit' => 'kg', 'purchase_rate' => '30'],
    ['name' => 'Sync B ' . $matTag, 'purchase_unit' => 'kg', 'purchase_rate' => '35'],
])['ok']), 'Seed two raw materials');
$midA = (int) $pdo->query('SELECT id FROM raw_materials WHERE name = ' . $pdo->quote('Sync A ' . $matTag) . ' LIMIT 1')->fetchColumn();
$midB = (int) $pdo->query('SELECT id FROM raw_materials WHERE name = ' . $pdo->quote('Sync B ' . $matTag) . ' LIMIT 1')->fetchColumn();
$cat = CategoryRepository::save(null, ['name' => 'UAT ' . $tag, 'slug' => 'uat-' . $tag, 'is_active' => 1]);
$catId = (int) ($cat['id'] ?? 0);
$prod = ProductRepository::saveGeneral(null, [
    'name' => 'UAT Unified ' . $tag,
    'slug' => 'uat-uni-' . $tag,
    'category_id' => $catId,
    'status' => 'draft',
    'product_type' => ProductTypeRepository::defaultCode(),
]);
$pid = (int) ($prod['id'] ?? 0);
ProductRepository::saveVariants($pid, [
    ['id' => '', 'name' => '250 g', 'sku' => 'U-' . $tag . '-250', 'price' => '40', 'sale_price' => null, 'stock_qty' => 5, 'low_stock_threshold' => 2],
    ['id' => '', 'name' => '500 g', 'sku' => 'U-' . $tag . '-500', 'price' => '70', 'sale_price' => null, 'stock_qty' => 5, 'low_stock_threshold' => 2],
], false);
$variants = ProductRepository::variants($pid);
$v1 = (int) ($variants[0]['id'] ?? 0);
$v2 = (int) ($variants[1]['id'] ?? 0);
ua($pid > 0 && $v1 > 0, 'Create local UAT product with two variants');

ua($midA > 0 && $midB > 0 && $midA !== $midB, 'Raw materials available');
$materials = RawMaterialRepository::listAll();

$post = [
    ProductIngredientSync::MANAGED_FLAG => '1',
    ProductIngredientSync::LINEUP_POST => [(string) $midA, (string) $midB],
    'ing_material' => [(string) $midA, (string) $midB],
    'ing_qty' => ['', ''],
    'ing_unit' => ['', ''],
    'ing_wastage' => ['', ''],
    'ing_scope' => ['', ''],
];
$merged = ProductIngredientSync::mergeIngredientRowsFromPost($post, [$v1, $v2]);
$s1 = ProductCosting::saveIngredients($pid, $merged, [$v1, $v2]);
ua(!empty($s1['ok']), 'Save ingredients without costing quantities');

$reopen = ProductCosting::ingredientsForAdmin($pid);
ua(count($reopen) === 2, 'Reopen shows two ingredient rows after save');
$hasNull = false;
foreach ($reopen as $r) {
    if ($r['qty'] === null || $r['qty'] === '') {
        $hasNull = true;
    }
}
ua($hasNull, 'Incomplete qty persisted as empty/NULL not dummy');

$lineup = ProductIngredientSync::lineupMaterialIds($reopen);
ua($lineup === [$midA, $midB], 'Lineup order preserved');

$post['ing_qty'] = ['250', ''];
$post['ing_unit'] = ['g', ''];
$post['ing_wastage'] = ['5', ''];
$merged2 = ProductIngredientSync::mergeIngredientRowsFromPost($post, [$v1, $v2]);
$s2 = ProductCosting::saveIngredients($pid, $merged2, [$v1, $v2]);
ua(!empty($s2['ok']), 'Partial qty on first ingredient saves');

// Incomplete recipe must block calculation before both ingredients are costed.
$calcPartial = PricingCalculator::forProduct($pid);
$needsConfig = false;
foreach ((array) ($calcPartial['results'] ?? []) as $vr) {
    if (($vr['status'] ?? '') !== 'ok') {
        $needsConfig = true;
    }
}
ua($needsConfig, 'Incomplete / partial recipe blocks calculator (needs_configuration)');

$reopen2 = ProductCosting::ingredientsForAdmin($pid);
$rowA = null;
foreach ($reopen2 as $r) {
    if ((int) $r['raw_material_id'] === $midA) {
        $rowA = $r;
    }
}
ua($rowA !== null && (float) $rowA['qty'] === 250.0 && (string) $rowA['qty_unit'] === 'g', 'Quantities and units preserved on one row');

$dup = ProductCosting::saveIngredients($pid, [
    ['raw_material_id' => $midA, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
    ['raw_material_id' => $midA, 'qty' => '50', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$v1, $v2]);
ua(empty($dup['ok']), 'Duplicate base-scope ingredient rejected');

ProductCosting::saveIngredients($pid, [
    ['raw_material_id' => $midA, 'qty' => '250', 'qty_unit' => 'g', 'wastage_pct' => '5', 'variant_id' => 0],
    ['raw_material_id' => $midB, 'qty' => '80', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => $v2],
], [$v1, $v2]);
$byVar = ProductIngredientSync::customerTextByVariant($pid);
ua(str_contains((string) ($byVar[$v2] ?? ''), (string) ($materials[1]['name'] ?? '')), 'Variant-specific customer ingredient text');

$attrs = ProductIngredientSync::applyAttributesOnSave($pid, [
    ['label' => 'Storage', 'value' => 'Cold'],
], [ProductIngredientSync::MANAGED_FLAG => '1']);
ProductRepository::saveAttributes($pid, $attrs);
$legacySafe = true;
foreach (ProductRepository::attributes($pid) as $a) {
    if (ProductIngredientSync::isIngredientsKey((string) $a['attr_key'])) {
        $legacySafe = trim((string) $a['attr_value']) !== '';
    }
}
ua($legacySafe, 'Managed save generates Ingredients attribute text');

ProductRepository::saveGeneral($pid, [
    'name' => 'UAT Unified ' . $tag,
    'slug' => 'uat-del-' . $tag,
    'category_id' => $catId,
    'status' => 'archived',
    'product_type' => ProductTypeRepository::defaultCode(),
]);

echo PHP_EOL . "Totals — PASS: {$pass}, FAIL: {$fail}, SKIP: 0" . PHP_EOL;
exit($fail > 0 ? 1 : 0);