<?php

declare(strict_types=1);

/**
 * Product edit save + validation UX acceptance (disposable DB).
 * CLI: php scripts/run-in-disposable-db.php scripts/test-product-edit-save-validation.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/catalogue/product_admin_save.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$pass = 0;
$fail = 0;
function pesOk(bool $c, string $l): void
{
    global $pass, $fail;
    echo ($c ? 'PASS' : 'FAIL') . ': ' . $l . PHP_EOL;
    $c ? $pass++ : $fail++;
}

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);
foreach (['1.47.0_raw_materials.sql', '1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mf) {
    disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mf);
}

$tok = bin2hex(random_bytes(3));
RawMaterialRepository::saveBulk([
    ['name' => 'Onion UAT ' . $tok, 'purchase_unit' => 'kg', 'purchase_rate' => '40'],
    ['name' => 'Paneer UAT ' . $tok, 'purchase_unit' => 'kg', 'purchase_rate' => '320'],
]);
$onionId = (int) $pdo->query("SELECT id FROM raw_materials WHERE name LIKE 'Onion UAT%' ORDER BY id DESC LIMIT 1")->fetchColumn();
$paneerId = (int) $pdo->query("SELECT id FROM raw_materials WHERE name LIKE 'Paneer UAT%' ORDER BY id DESC LIMIT 1")->fetchColumn();

$cat = CategoryRepository::save(null, ['name' => 'Combo UAT ' . $tok, 'slug' => 'combo-uat-' . $tok, 'is_active' => 1]);
$catId = (int) ($cat['id'] ?? 0);
$prod = ProductRepository::saveGeneral(null, [
    'name' => 'Paneer Mix UAT ' . $tok,
    'slug' => 'paneer-mix-uat-' . $tok,
    'sku' => 'VT-RC-PBV-' . $tok,
    'category_id' => $catId,
    'status' => 'published',
    'product_type' => 'cut',
]);
$pid = (int) ($prod['id'] ?? 0);
ProductRepository::saveVariants($pid, [
    ['id' => '', 'name' => '250 g', 'sku' => 'PBV-250-' . $tok, 'price' => '89', 'sale_price' => '89', 'stock_qty' => 20],
], false);
$vid = (int) $pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $pid . ' LIMIT 1')->fetchColumn();

$post = [
    'pricing_present' => '1',
    'ing_material' => [(string) $onionId, (string) $paneerId],
    'ing_qty' => ['', '100'],
    'ing_unit' => ['', 'g'],
    'ing_wastage' => ['', ''],
    'ing_scope' => ['', ''],
    ProductIngredientSync::LINEUP_POST => [(string) $onionId, (string) $paneerId],
    'vcost' => [
        (string) $vid => [
            'qty' => '250',
            'qty_unit' => 'g',
            'recipe_multiplier' => '1',
            'packaging_charge' => '',
            'prep_charge' => '',
            'other_charge' => '',
        ],
    ],
];
ProductPricingAdmin::savePricingConfig($pid, $post, 1);
pesOk($pid > 0, 'Fixture product with multi-ingredient legacy optional qty');

$beforeName = (string) $pdo->query('SELECT name FROM products WHERE id = ' . $pid)->fetchColumn();
$namePost = array_merge($post, [
    'name' => 'Paneer Mix Renamed ' . $tok,
    'slug' => 'paneer-mix-uat-' . $tok,
    'sku' => 'VT-RC-PBV-' . $tok,
    'category_id' => (string) $catId,
    'status' => 'published',
    'product_type' => 'cut',
    'short_description' => '',
    'description' => '',
    'variant_name' => ['250 g'],
    'variant_id' => [(string) $vid],
    'variant_sku' => ['PBV-250-' . $tok],
    'variant_price' => ['89'],
    'variant_sale' => ['89'],
    'variant_stock' => ['20'],
    'variant_low' => ['5'],
    'variant_max' => ['0'],
    'variant_min' => ['1'],
]);

pesOk(!ProductPricingAdmin::postedCostingDiffersFromStored($pid, $namePost), 'Unchanged costing POST matches stored snapshot');

$phantomUnitPost = array_merge($namePost, [
    'ing_qty' => ['', '100'],
    'ing_unit' => ['g', 'g'],
]);
pesOk(
    !ProductPricingAdmin::postedCostingDiffersFromStored($pid, $phantomUnitPost),
    'Phantom default unit with blank qty does not count as costing change'
);

$phantomIssues = ProductAdminForm::validationIssues(['ing_0' => 'Ingredient 1: enter both quantity and unit, or leave both blank until costing is ready.']);
pesOk(
    ($phantomIssues[0]['anchor'] ?? '') !== '' && ($phantomIssues[0]['tab'] ?? '') === 'pricing',
    'Ingredient validation issues include anchor and pricing tab'
);

$generalPost = array_merge($namePost, [
    'action' => ProductAdminSave::ACTION_GENERAL,
    'id' => (string) $pid,
    'slug_manual' => '1',
]);
$saveGen = ProductAdminSave::handlePost($generalPost);
pesOk(!empty($saveGen['ok']), 'save_general with stale variant/costing POST in form');
$afterName = (string) $pdo->query('SELECT name FROM products WHERE id = ' . $pid)->fetchColumn();
pesOk($afterName !== $beforeName && str_contains($afterName, 'Renamed'), 'Name-only tab save without re-persisting costing or variants');
$priceAfterGeneral = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $vid)->fetchColumn();
pesOk(abs($priceAfterGeneral - 89.0) < 0.02, 'save_general did not write variant prices from stale POST');

$resBad = ProductCosting::saveIngredients($pid, [
    ['raw_material_id' => $onionId, 'qty' => '5', 'qty_unit' => '', 'wastage_pct' => '', 'variant_id' => 0],
    ['raw_material_id' => $paneerId, 'qty' => '100', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$vid]);
$badIngErr = false;
foreach ($resBad['errors'] ?? [] as $k => $_m) {
    if (str_starts_with((string) $k, 'ing_')) {
        $badIngErr = true;
        break;
    }
}
pesOk(empty($resBad['ok']) && $badIngErr, 'Invalid partial ingredient qty rejected');

$issues = ProductAdminForm::validationIssues($resBad['errors'] ?? []);
pesOk($issues !== [] && ($issues[0]['tab'] ?? '') === 'pricing', 'Validation issues map to pricing tab');

$slugDup = ProductRepository::saveGeneral($pid, [
    'name' => 'Paneer Mix Renamed ' . $tok,
    'slug' => 'paneer-mix-uat-' . $tok,
    'slug_manual' => true,
    'sku' => 'VT-RC-PBV-' . $tok,
    'category_id' => $catId,
    'status' => 'published',
    'product_type' => 'cut',
]);
pesOk(!empty($slugDup['ok']), 'Same slug on same product still allowed');

$other = ProductRepository::saveGeneral(null, [
    'name' => 'SKU clash ' . $tok,
    'slug' => 'sku-clash-' . $tok,
    'sku' => 'VT-DUP-' . $tok,
    'category_id' => $catId,
    'status' => 'published',
    'product_type' => 'cut',
]);
$skuDup = ProductRepository::saveGeneral($pid, [
    'name' => 'Paneer Mix Renamed ' . $tok,
    'slug' => 'paneer-mix-uat-' . $tok,
    'slug_manual' => true,
    'sku' => 'VT-DUP-' . $tok,
    'category_id' => $catId,
    'status' => 'published',
    'product_type' => 'cut',
]);
pesOk(empty($skuDup['ok']) && isset($skuDup['errors']['sku']), 'Duplicate SKU rejected');

$priceBefore = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $vid)->fetchColumn();
$badCost = ProductAdminSave::handlePost([
    'action' => 'save_pricing_calc',
    'id' => (string) $pid,
    'pricing_present' => '1',
    'ing_material' => [(string) $onionId],
    'ing_qty' => ['1'],
    'ing_unit' => [''],
    'ing_wastage' => [''],
    'ing_scope' => [''],
    'vcost' => [(string) $vid => ['qty' => '250', 'qty_unit' => 'g', 'recipe_multiplier' => '1']],
]);
pesOk(empty($badCost['ok']), 'Invalid costing tab save rejected');
$priceAfter = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $vid)->fetchColumn();
$nameAfterBadCost = (string) $pdo->query('SELECT name FROM products WHERE id=' . $pid)->fetchColumn();
pesOk(abs($priceAfter - $priceBefore) < 0.02, 'Failed costing save leaves variant price unchanged');
pesOk(str_contains($nameAfterBadCost, 'Renamed'), 'Failed costing save leaves product name unchanged (' . $nameAfterBadCost . ')');

echo PHP_EOL . 'Summary: ' . $pass . ' passed, ' . $fail . ' failed' . PHP_EOL;
exit($fail > 0 ? 1 : 0);