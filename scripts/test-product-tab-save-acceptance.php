<?php

declare(strict_types=1);

/**
 * Independent tab save scopes — disposable DB + ProductAdminSave handler contract.
 * CLI: php scripts/run-in-disposable-db.php scripts/test-product-tab-save-acceptance.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/catalogue/product_admin_save.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$pass = 0;
$fail = 0;
$tOk = static function (bool $c, string $l) use (&$pass, &$fail): void {
    echo ($c ? 'PASS' : 'FAIL') . ': ' . $l . PHP_EOL;
    $c ? $pass++ : $fail++;
};

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);
foreach (['1.47.0_raw_materials.sql', '1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mf) {
    disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mf);
}

$tok = bin2hex(random_bytes(3));
$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 1);
stage14_p1_session($superId, 'tab-uat@apnitokri.local', 'Tab UAT');
$cat = CategoryRepository::save(null, ['name' => 'Tab UAT ' . $tok, 'slug' => 'tab-uat-' . $tok, 'is_active' => 1]);
$catId = (int) ($cat['id'] ?? 0);
$seoTitle = 'Tab SEO ' . $tok;
$create = ProductAdminSave::handlePost([
    'action' => ProductAdminSave::ACTION_GENERAL,
    'name' => 'Tab Product ' . $tok,
    'slug' => 'tab-product-' . $tok,
    'category_id' => (string) $catId,
    'status' => 'published',
    'product_type' => 'cut',
]);
$tOk(!empty($create['ok']), 'save_general creates product');
$pid = (int) ($create['product_id'] ?? 0);

ProductRepository::saveSeoFields($pid, ['meta_title' => $seoTitle, 'meta_description' => 'Locked', 'robots_index' => 1]);
$gen = ProductAdminSave::handlePost([
    'action' => ProductAdminSave::ACTION_GENERAL,
    'id' => (string) $pid,
    'name' => 'Tab Product Renamed ' . $tok,
    'slug' => 'tab-product-' . $tok,
    'slug_manual' => '1',
    'category_id' => (string) $catId,
    'status' => 'published',
    'product_type' => 'cut',
    'meta_title' => 'Hijack title',
    'meta_description' => 'Hijack desc',
    'robots_index' => '',
]);
$tOk(!empty($gen['ok']), 'save_general updates name');
$row2 = $pdo->query('SELECT name, meta_title, meta_description FROM products WHERE id = ' . $pid)->fetch(PDO::FETCH_ASSOC);
$tOk(str_contains((string) $row2['name'], 'Renamed'), 'Name persisted');
$tOk((string) $row2['meta_title'] === $seoTitle, 'General save preserves existing SEO (catalog scope)');
$tOk((string) $row2['meta_description'] === 'Locked', 'General save does not overwrite meta_description');

$vRes = ProductRepository::saveVariants($pid, [
    ['id' => '', 'name' => '100 g', 'sku' => 'TAB-' . $tok, 'price' => '40', 'sale_price' => '38', 'stock_qty' => 9],
], false);
$tOk(!empty($vRes['ok']), 'fixture variant');
$vid = (int) $pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $pid . ' LIMIT 1')->fetchColumn();

$variantsPost = [
    'action' => ProductAdminSave::ACTION_VARIANTS,
    'id' => (string) $pid,
    'name' => 'Ignored name',
    'variant_name' => ['200 g'],
    'variant_id' => [''],
    'variant_sku' => ['TAB2-' . $tok],
    'variant_price' => ['55'],
    'variant_sale' => ['50'],
    'variant_stock' => ['7'],
    'variant_low' => ['5'],
    'variant_max' => ['0'],
    'variant_min' => ['1'],
];
$vSave = ProductAdminSave::handlePost($variantsPost);
$tOk(!empty($vSave['ok']), 'save_variants');
$prodName = (string) $pdo->query('SELECT name FROM products WHERE id = ' . $pid)->fetchColumn();
$tOk(str_contains($prodName, 'Renamed'), 'Variants save does not change product name');
$vRow = $pdo->query("SELECT price, sale_price, stock_qty FROM product_variants WHERE product_id = $pid AND sku = 'TAB2-$tok' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$tOk(
    $vRow !== false
    && abs((float) $vRow['price'] - 55.0) < 0.02
    && abs((float) $vRow['sale_price'] - 50.0) < 0.02
    && (int) $vRow['stock_qty'] === 7,
    'Variants save updates variant row only'
);

$seo = ProductAdminSave::handlePost([
    'action' => ProductAdminSave::ACTION_SEO,
    'id' => (string) $pid,
    'meta_title' => 'SEO only ' . $tok,
    'meta_description' => 'Only SEO',
    'robots_index' => '1',
]);
$tOk(!empty($seo['ok']), 'save_seo');
$tOk((string) $pdo->query('SELECT meta_title FROM products WHERE id = ' . $pid)->fetchColumn() === 'SEO only ' . $tok, 'SEO title updated');

$badAction = ProductAdminSave::handlePost(['action' => 'save_hack', 'id' => (string) $pid]);
$tOk(empty($badAction['ok']) && isset($badAction['errors']['save_action']), 'Unknown save action rejected');

$emptyAction = ProductAdminSave::handlePost(['at_product_tab_form' => '1', 'id' => (string) $pid, 'name' => 'x']);
$tOk(empty($emptyAction['ok']) && isset($emptyAction['errors']['save_action']), 'Empty action rejected (not silent save_general)');

$scopeFallback = ProductAdminSave::handlePost([
    'at_save_scope' => ProductAdminSave::ACTION_SEO,
    'id' => (string) $pid,
    'meta_title' => 'Scope fallback ' . $tok,
    'meta_description' => 'via scope',
    'robots_index' => '1',
]);
$tOk(!empty($scopeFallback['ok']), 'at_save_scope fallback when action field missing');

$costBefore = (string) $pdo->query('SELECT price FROM product_variants WHERE product_id = ' . $pid . ' LIMIT 1')->fetchColumn();
RawMaterialRepository::saveBulk([['name' => 'Mat ' . $tok, 'purchase_unit' => 'kg', 'purchase_rate' => '50']]);
$mid = (int) $pdo->query("SELECT id FROM raw_materials WHERE name LIKE 'Mat %' ORDER BY id DESC LIMIT 1")->fetchColumn();
$costPost = [
    'action' => 'save_pricing_calc',
    'id' => (string) $pid,
    'pricing_present' => '1',
    'simple_mode' => '1',
    'simple_material' => (string) $mid,
    'simple_wastage' => '5',
    'ing_material' => [(string) $mid],
    'ing_qty' => ['100'],
    'ing_unit' => ['g'],
    'ing_wastage' => [''],
    'ing_scope' => [''],
    'vcost' => [(string) $vid => ['qty' => '200', 'qty_unit' => 'g', 'recipe_multiplier' => '1']],
];
$cost = ProductAdminSave::handlePost($costPost);
$tOk(!empty($cost['ok']), 'save_pricing_calc');
$costAfter = (string) $pdo->query('SELECT price FROM product_variants WHERE product_id = ' . $pid . ' LIMIT 1')->fetchColumn();
$tOk($costBefore === $costAfter, 'Costing save does not change live variant price column');

$attr = ProductAdminSave::handlePost([
    'action' => ProductAdminSave::ACTION_ATTRIBUTES,
    'id' => (string) $pid,
    'attr_label' => ['Storage'],
    'attr_value' => ['Chilled'],
]);
$tOk(!empty($attr['ok']), 'save_attributes');
$tOk((int) $pdo->query("SELECT COUNT(*) FROM product_attributes WHERE product_id = $pid AND attr_key = 'Storage'")->fetchColumn() === 1, 'Attribute row stored');

echo PHP_EOL . 'Summary: ' . $pass . ' passed, ' . $fail . ' failed' . PHP_EOL;
exit($fail > 0 ? 1 : 0);