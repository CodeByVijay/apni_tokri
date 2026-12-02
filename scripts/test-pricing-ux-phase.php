<?php
declare(strict_types=1);
/**
 * UX simplification phase — targeted tests:
 * bulk raw-material creation, simple fresh-cut expansion/equivalence,
 * configuration coverage accuracy, explicit zero handling.
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-ux-phase.php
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
function uxOk(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}
Install::ensureConnection();
$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);
foreach (['1.47.0_raw_materials.sql', '1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql', '1.50.0_pricing_bulk_history.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mf) {
    disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mf);
}
$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

// ============ BULK RAW MATERIAL CREATION ============
$res = RawMaterialRepository::saveBulk([
    ['name' => 'Bulk Tomato', 'purchase_unit' => 'kg', 'purchase_rate' => '40'],
    ['name' => 'Bulk Onion', 'purchase_unit' => 'kg', 'purchase_rate' => '30'],
    ['name' => 'Bulk Oil', 'purchase_unit' => 'litre', 'purchase_rate' => '180'],
]);
uxOk(!empty($res['ok']) && (int) $res['created'] === 3, 'bulk: three valid rows create three materials');
$count = (int) $pdo->query("SELECT COUNT(*) FROM raw_materials WHERE name LIKE 'Bulk %'")->fetchColumn();
uxOk($count === 3, 'bulk: all three rows visible in database');
$codes = $pdo->query("SELECT code FROM raw_materials WHERE name LIKE 'Bulk %' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
uxOk(count(array_unique($codes)) === 3, 'bulk: auto-generated codes are unique');
$rateRows = (int) $pdo->query("SELECT COUNT(*) FROM raw_material_rates rr JOIN raw_materials rm ON rm.id = rr.raw_material_id WHERE rm.name LIKE 'Bulk %'")->fetchColumn();
uxOk($rateRows === 3, 'bulk: initial rate history written for each material');

// atomicity: one invalid row → nothing written
$res = RawMaterialRepository::saveBulk([
    ['name' => 'Atomic Good', 'purchase_unit' => 'kg', 'purchase_rate' => '50'],
    ['name' => 'Atomic Bad', 'purchase_unit' => 'wrongunit', 'purchase_rate' => '50'],
]);
uxOk(empty($res['ok']) && (array) ($res['errors'] ?? []) !== [], 'bulk: invalid unit rejected with row error');
uxOk((int) $pdo->query("SELECT COUNT(*) FROM raw_materials WHERE name LIKE 'Atomic %'")->fetchColumn() === 0, 'bulk: atomic — valid row in same batch was NOT written');

// in-batch duplicate names
$res = RawMaterialRepository::saveBulk([
    ['name' => 'Dup Veg', 'purchase_unit' => 'kg', 'purchase_rate' => '10'],
    ['name' => 'dup veg', 'purchase_unit' => 'kg', 'purchase_rate' => '12'],
]);
uxOk(empty($res['ok']), 'bulk: in-batch duplicate names rejected');
uxOk((int) $pdo->query("SELECT COUNT(*) FROM raw_materials WHERE name_key = 'dup veg' OR name LIKE 'Dup Veg%'")->fetchColumn() === 0, 'bulk: duplicate batch fully rolled back');

// existing material detection
$res = RawMaterialRepository::saveBulk([
    ['name' => 'Bulk Tomato', 'purchase_unit' => 'kg', 'purchase_rate' => '55'],
]);
uxOk(empty($res['ok']) && implode(' ', array_map('strval', (array) $res['errors'])) !== '', 'bulk: existing material name rejected');

// blank rows ignored, negative rate rejected atomically
$res = RawMaterialRepository::saveBulk([
    ['name' => '', 'purchase_unit' => '', 'purchase_rate' => ''],
    ['name' => 'Neg Rate Veg', 'purchase_unit' => 'kg', 'purchase_rate' => '-5'],
]);
uxOk(empty($res['ok']), 'bulk: negative rate rejected');
uxOk((int) $pdo->query("SELECT COUNT(*) FROM raw_materials WHERE name = 'Neg Rate Veg'")->fetchColumn() === 0, 'bulk: negative-rate batch rolled back');
$res = RawMaterialRepository::saveBulk([['name' => '', 'purchase_unit' => '', 'purchase_rate' => '']]);
uxOk(empty($res['ok']), 'bulk: all-blank submission rejected');

// permission enforcement
stage14_p1_clear_session();
$res = RawMaterialRepository::saveBulk([['name' => 'No Perm Veg', 'purchase_unit' => 'kg', 'purchase_rate' => '10']]);
uxOk(empty($res['ok']), 'bulk: write denied without authenticated permission');
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

// ============ SIMPLE FRESH-CUT EXPANSION ============
$tom = (int) $pdo->query("SELECT id FROM raw_materials WHERE name = 'Bulk Tomato'")->fetchColumn();
// use a seeded product and add a second variant
$P = (int) $pdo->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
$VA = (int) $pdo->query("SELECT id FROM product_variants WHERE product_id = $P ORDER BY id LIMIT 1")->fetchColumn();
$pdo->exec("INSERT INTO product_variants (product_id, name, sku, price, stock_qty) VALUES ($P, '250 g small', 'TMP-SMALL-1', 60, 1000)");
$VB = (int) $pdo->lastInsertId();
$pdo->prepare("UPDATE product_variants SET name = '500 g' WHERE id = ?")->execute([$VA]);
$vids = [$VA, $VB];
$names = [$VA => '250 g', $VB => '500 g'];

// happy path expansion
$exp = ProductCosting::expandSimpleRows($tom, '10', [
    $VA => ['qty' => '250', 'qty_unit' => 'g'],
    $VB => ['qty' => '500', 'qty_unit' => 'g'],
], $vids, $names);
uxOk(!empty($exp['ok']) && count((array) $exp['rows']) === 2, 'simple: expansion creates one row per pack size');
$rows = (array) $exp['rows'];
uxOk((float) $rows[0]['qty'] === 250.0 && (int) $rows[0]['variant_id'] === $VA, 'simple: usable qty equals explicit finished pack quantity');
uxOk((string) $rows[0]['wastage_pct'] === '10', 'simple: wastage carried onto rows (calculator applies it once)');

// missing pack quantity blocks
$exp = ProductCosting::expandSimpleRows($tom, '10', [
    $VA => ['qty' => '250', 'qty_unit' => 'g'],
    $VB => ['qty' => '', 'qty_unit' => 'g'],
], $vids, $names);
uxOk(empty($exp['ok']) && isset($exp['errors']['simple_qty_' . $VB]), 'simple: blank pack quantity blocks expansion — never guessed');

// unit mismatch gives plain guidance
$exp = ProductCosting::expandSimpleRows($tom, '10', [
    $VA => ['qty' => '2', 'qty_unit' => 'piece'],
    $VB => ['qty' => '2', 'qty_unit' => 'piece'],
], $vids, $names);
uxOk(empty($exp['ok']), 'simple: incompatible pack unit rejected');
uxOk(str_contains(implode(' ', array_map('strval', (array) $exp['errors'])), 'purchased by'), 'simple: unit mismatch message explains purchase unit');

// invalid/inactive material
$exp = ProductCosting::expandSimpleRows(999999, '10', [$VA => ['qty' => '250', 'qty_unit' => 'g'], $VB => ['qty' => '500', 'qty_unit' => 'g']], $vids, $names);
uxOk(empty($exp['ok']), 'simple: unknown material rejected');

// mode state detection
uxOk(ProductCosting::simpleModeState([])['eligible'] === true, 'simple state: empty product eligible');
$state = ProductCosting::simpleModeState([['raw_material_id' => $tom], ['raw_material_id' => $tom]]);
uxOk($state['eligible'] === true && (int) $state['material_id'] === $tom, 'simple state: single-material rows eligible');
$state = ProductCosting::simpleModeState([['raw_material_id' => $tom], ['raw_material_id' => (int) $pdo->query("SELECT id FROM raw_materials WHERE name = 'Bulk Onion'")->fetchColumn()]]);
uxOk($state['eligible'] === false, 'simple state: multi-material products NOT offered simple mode — advanced preserved');

// equivalence: simple-generated rows vs identical manual advanced rows → identical calculator results
PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_packet',
    'cutting_rate' => '0', 'cutting_basis' => 'per_kg_finished',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '0', 'packaging_charge' => '0', 'margin_pct' => '0',
]);
$genRows = ProductCosting::expandSimpleRows($tom, '10', [
    $VA => ['qty' => '250', 'qty_unit' => 'g'],
    $VB => ['qty' => '500', 'qty_unit' => 'g'],
], $vids, $names)['rows'];
ProductCosting::saveIngredients($P, $genRows, $vids);
$calcSimple = PricingCalculator::forVariant($VA);
// hand-computed: 250 g usable, wastage 10% → purchased 0.25/0.9 kg = 0.27777…; × ₹40/kg = 11.111…
$expected = 0.25 / 0.9 * 40.0;
uxOk(abs((float) $calcSimple['total_cost'] - $expected) < 0.01, 'simple: wastage applied exactly once (250g usable ÷ 0.9 × ₹40/kg ≈ ₹11.11)');
ProductCosting::saveIngredients($P, [
    ['raw_material_id' => $tom, 'qty' => '250', 'qty_unit' => 'g', 'wastage_pct' => '10', 'variant_id' => $VA],
    ['raw_material_id' => $tom, 'qty' => '500', 'qty_unit' => 'g', 'wastage_pct' => '10', 'variant_id' => $VB],
], $vids);
$calcAdvanced = PricingCalculator::forVariant($VA);
uxOk(abs((float) $calcSimple['total_cost'] - (float) $calcAdvanced['total_cost']) < 0.000001, 'simple vs advanced: identical rows produce identical results');
uxOk((float) PricingCalculator::forVariant($VB)['total_cost'] > (float) $calcAdvanced['total_cost'], 'simple: larger pack scales cost up proportionally');

// Regression: admin product save with Quick Setup must not call a missing loader
// (admin/products/edit.php loads existing rows before simpleModeState).
$existingForSimple = ProductCosting::ingredientsForAdmin($P);
uxOk(is_array($existingForSimple), 'product quick-setup save: ingredientsForAdmin loads existing rows');
uxOk(ProductCosting::simpleModeState($existingForSimple)['eligible'] === true, 'product quick-setup save: simpleModeState runs on ingredientsForAdmin rows');
$fourPackQty = [$VA => ['qty' => '100', 'qty_unit' => 'g'], $VB => ['qty' => '250', 'qty_unit' => 'g']];
$fourVids = [$VA, $VB];
$fourNames = [$VA => '100 g', $VB => '250 g'];
$expFour = ProductCosting::expandSimpleRows($tom, '15', $fourPackQty, $fourVids, $fourNames);
uxOk(!empty($expFour['ok']), 'product quick-setup save: expansion for Chopped-Tomato-style packs succeeds');
$ingRows = [];
foreach ((array) ($expFour['rows'] ?? []) as $er) {
    $ingRows[] = [
        'raw_material_id' => (int) $er['raw_material_id'],
        'qty' => (string) $er['qty'],
        'qty_unit' => (string) $er['qty_unit'],
        'wastage_pct' => (string) $er['wastage_pct'],
        'variant_id' => (int) $er['variant_id'],
    ];
}
$saveFour = ProductCosting::saveIngredients($P, $ingRows, $fourVids);
uxOk(!empty($saveFour['ok']), 'product quick-setup save: ingredients persist after expansion');
$vcSave = ProductCosting::saveVariantCosts($P, $fourPackQty + [
    $VA => ['qty' => '100', 'qty_unit' => 'g', 'recipe_multiplier' => '1', 'packaging_charge' => '10', 'prep_charge' => '5', 'other_charge' => ''],
    $VB => ['qty' => '250', 'qty_unit' => 'g', 'recipe_multiplier' => '1', 'packaging_charge' => '10', 'prep_charge' => '5', 'other_charge' => ''],
], $fourVids);
uxOk(!empty($vcSave['ok']), 'product quick-setup save: variant packaging/prep charges save with pack qty');

// explicit zero values stay zero, not "missing"
PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_packet',
    'cutting_rate' => '0', 'cutting_basis' => 'per_packet',
    'washing_rate' => '0', 'washing_basis' => 'per_packet',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '0', 'packaging_charge' => '0', 'margin_pct' => '0',
]);
$glob = PricingCostSettings::globalDefaults();
uxOk((float) ($glob['margin_pct'] ?? -1) === 0.0, 'zero margin: explicit zero persisted as a real saved setting');
$rowCount = (int) $pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'pricing.%'")->fetchColumn();
uxOk($rowCount > 5, 'zero margin: settings rows exist even when all values are zero — checklist must not treat zero as unconfigured');

// coverage accuracy: product with only overrides but NO ingredients must not count as configured
$P2 = (int) $pdo->query('SELECT id FROM products ORDER BY id LIMIT 1 OFFSET 1')->fetchColumn();
$cov = PricingCalculator::configurationCoverage();
$before = (int) ($cov['configured'] ?? -1);
PricingCostSettings::saveProductOverrides($P2, ['ov_margin_pct' => '25'], $superId);
$cov = PricingCalculator::configurationCoverage();
uxOk((int) ($cov['configured'] ?? -1) === $before, 'coverage: margin-override-only product still counts as NOT configured');
ProductCosting::saveIngredients($P2, [['raw_material_id' => $tom, 'qty' => '900', 'qty_unit' => 'g', 'wastage_pct' => '0', 'variant_id' => 0]], []);
$cov = PricingCalculator::configurationCoverage();
uxOk((int) ($cov['configured'] ?? -1) === $before + 1, 'coverage: adding real ingredients marks product configured');

// setup checklist accuracy: zero-configured settings still count as reviewed
$prog = PricingSetupProgress::status();
uxOk($prog['steps'] !== [] && count($prog['steps']) === 5, 'checklist: five real setup steps exposed');
$byKey = [];
foreach ($prog['steps'] as $st) { $byKey[$st['key']] = $st['done']; }
uxOk(!empty($byKey['vegetables']), 'checklist: vegetables step done when active materials exist');
uxOk(!empty($byKey['charges']) && !empty($byKey['margin']), 'checklist: explicit zero charges/margin count as reviewed — row existence, not value');
uxOk(empty($byKey['products']), 'checklist: products step NOT done while unconfigured products remain');

stage14_p1_cleanup($pdo);
echo ($fail === 0 ? 'ALL PASS' : 'FAILURES: ' . $fail) . PHP_EOL;
exit($fail === 0 ? 0 : 1);
