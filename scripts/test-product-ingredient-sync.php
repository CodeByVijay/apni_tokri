<?php

declare(strict_types=1);

/**
 * Unified ingredients sync — lineup, attributes text, variant storefront labels.
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-product-ingredient-sync.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);
foreach (['1.47.0_raw_materials.sql', '1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql', '1.50.0_pricing_bulk_history.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mf) {
    disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mf);
}

function isOk(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "OK: {$msg}\n";
}

$cat = CategoryRepository::save(null, ['name' => 'Sync Test Cat', 'slug' => 'sync-test-' . bin2hex(random_bytes(3)), 'is_active' => 1]);
$catId = (int) ($cat['id'] ?? 0);
$prod = ProductRepository::saveGeneral(null, [
    'name' => 'Sync Ingredient Product',
    'slug' => 'sync-ing-' . bin2hex(random_bytes(3)),
    'category_id' => $catId,
    'status' => 'draft',
    'product_type' => ProductTypeRepository::defaultCode(),
]);
$pid = (int) ($prod['id'] ?? 0);
$var = ProductRepository::saveVariants($pid, [
    ['id' => '', 'name' => '250 g', 'sku' => 'SYNC-250', 'price' => '50', 'sale_price' => null, 'stock_qty' => 10, 'low_stock_threshold' => 5],
    ['id' => '', 'name' => '500 g', 'sku' => 'SYNC-500', 'price' => '90', 'sale_price' => null, 'stock_qty' => 10, 'low_stock_threshold' => 5],
], false);
$variants = ProductRepository::variants($pid);
$v1 = (int) ($variants[0]['id'] ?? 0);
$v2 = (int) ($variants[1]['id'] ?? 0);
isOk($pid > 0 && $v1 > 0 && $v2 > 0, 'product + variants');

$m1 = RawMaterialRepository::save(null, ['name' => 'Sync Tomato', 'code' => 'SYNCTOM', 'purchase_unit' => 'kg', 'purchase_rate' => '40', 'is_active' => 1]);
$m2 = RawMaterialRepository::save(null, ['name' => 'Sync Onion', 'code' => 'SYNCON', 'purchase_unit' => 'kg', 'purchase_rate' => '30', 'is_active' => 1]);
$mid1 = (int) ($m1['id'] ?? 0);
$mid2 = (int) ($m2['id'] ?? 0);

$post = [
    ProductIngredientSync::MANAGED_FLAG => '1',
    ProductIngredientSync::LINEUP_POST => [(string) $mid1, (string) $mid2],
    'ing_material' => [(string) $mid1, (string) $mid2],
    'ing_qty' => ['100', ''],
    'ing_unit' => ['g', ''],
    'ing_wastage' => ['', ''],
    'ing_scope' => ['', ''],
];
$merged = ProductIngredientSync::mergeIngredientRowsFromPost($post, [$v1, $v2]);
isOk(count($merged) === 2, 'merge keeps lineup with incomplete second row');
$saved = ProductCosting::saveIngredients($pid, $merged, [$v1, $v2]);
isOk(!empty($saved['ok']), 'save merged lineup');
$lineup = ProductIngredientSync::lineupMaterialIds(ProductCosting::ingredientsForAdmin($pid));
isOk($lineup === [$mid1, $mid2], 'lineup order from sort_order');
$rowsAfterMerge = ProductCosting::ingredientsForAdmin($pid);
$incompleteOk = false;
foreach ($rowsAfterMerge as $r) {
    if ((int) ($r['raw_material_id'] ?? 0) === $mid2 && ($r['qty'] === null || $r['qty'] === '')) {
        $incompleteOk = true;
    }
}
isOk($incompleteOk, 'incomplete lineup row remains without dummy qty');

ProductCosting::saveIngredients($pid, [
    ['raw_material_id' => $mid1, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
    ['raw_material_id' => $mid2, 'qty' => '50', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => $v2],
], [$v1, $v2]);
$byVar = ProductIngredientSync::customerTextByVariant($pid);
isOk(str_contains((string) ($byVar[$v2] ?? ''), 'Sync Onion'), 'variant-specific ingredient list for pack');
isOk(str_contains((string) ($byVar[$v1] ?? ''), 'Sync Tomato'), 'base lineup on smaller pack');

$attrs = ProductIngredientSync::applyAttributesOnSave($pid, [
    ['label' => 'Cut size', 'value' => 'Medium'],
], [ProductIngredientSync::MANAGED_FLAG => '1']);
$ingAttr = null;
foreach ($attrs as $a) {
    if (ProductIngredientSync::isIngredientsKey((string) ($a['label'] ?? ''))) {
        $ingAttr = $a;
    }
}
isOk($ingAttr !== null && str_contains((string) $ingAttr['value'], 'Sync Tomato'), 'generated Ingredients attribute');

ProductRepository::saveGeneral($pid, ['name' => 'Sync Ingredient Product', 'slug' => 'sync-del-' . bin2hex(random_bytes(2)), 'category_id' => $catId, 'status' => 'archived', 'product_type' => ProductTypeRepository::defaultCode()]);
echo "Product ingredient sync tests passed.\n";