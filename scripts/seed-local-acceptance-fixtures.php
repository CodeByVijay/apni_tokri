<?php

declare(strict_types=1);

/**
 * Idempotent local acceptance fixtures (Chopped Tomato + Bhindi kit). CLI only — never production.
 * php8.3 scripts/seed-local-acceptance-fixtures.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$host = strtolower((string) (getenv('HTTP_HOST') ?: ''));
$dbName = (string) Database::pdo()->query('SELECT DATABASE()')->fetchColumn();
if (str_contains($dbName, 'prod') || str_contains($host, 'veggietokri.com')) {
    fwrite(STDERR, "ABORT: refuse to seed on production-like database.\n");
    exit(2);
}

$outFile = dirname(__DIR__) . '/docs/pricing-acceptance/local-fixture-ids.json';

function ensureMaterial(PDO $pdo, string $name, string $rate): int
{
    $stmt = $pdo->prepare('SELECT id FROM raw_materials WHERE name = ? LIMIT 1');
    $stmt->execute([$name]);
    $existing = (int) ($stmt->fetchColumn() ?: 0);
    if ($existing > 0) {
        $pdo->prepare('UPDATE raw_materials SET purchase_rate = ?, purchase_unit = ?, is_active = 1 WHERE id = ?')->execute([$rate, 'kg', $existing]);

        return $existing;
    }
    $res = RawMaterialRepository::save(null, [
        'name' => $name,
        'purchase_unit' => 'kg',
        'purchase_rate' => $rate,
        'is_active' => 1,
        'rate_source' => 'manual',
        'rate_note' => 'Acceptance fixture',
    ]);

    return (int) (($res['id'] ?? 0));
}

// Session for RawMaterialRepository permission gates.
$superId = (int) (Database::pdo()->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
if ($superId > 0) {
    require_once __DIR__ . '/includes/stage14_phase1_fixture.php';
    stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');
}

$pdo = Database::pdo();
$tomMat = ensureMaterial($pdo, 'Acceptance Chopped Tomato', '25');

$slugTom = 'acceptance-chopped-tomato';
$stmt = $pdo->prepare('SELECT id FROM products WHERE slug = ? LIMIT 1');
$stmt->execute([$slugTom]);
$pidTom = (int) ($stmt->fetchColumn() ?: 0);
if ($pidTom <= 0) {
    $catId = (int) ($pdo->query("SELECT id FROM categories WHERE status = 'published' ORDER BY id LIMIT 1")->fetchColumn() ?: 1);
    $prod = ProductRepository::saveGeneral(null, [
        'name' => 'Acceptance Chopped Tomato',
        'slug' => $slugTom,
        'category_id' => $catId,
        'status' => 'draft',
        'product_type' => 'cut',
    ]);
    $pidTom = (int) ($prod['id'] ?? 0);
    ProductRepository::saveVariants($pidTom, [
        ['id' => '', 'name' => '100 g', 'sku' => 'ACC-CT-100', 'price' => '30', 'stock_qty' => 10, 'is_active' => 1],
        ['id' => '', 'name' => '250 g', 'sku' => 'ACC-CT-250', 'price' => '50', 'stock_qty' => 10, 'is_active' => 1],
        ['id' => '', 'name' => '500 g', 'sku' => 'ACC-CT-500', 'price' => '80', 'stock_qty' => 10, 'is_active' => 1],
        ['id' => '', 'name' => '1 kg', 'sku' => 'ACC-CT-1K', 'price' => '140', 'stock_qty' => 10, 'is_active' => 1],
    ], false);
}
$varsTom = ProductRepository::variants($pidTom);
$vidsTom = [];
$vcost = [];
$packs = [['100', 'g'], ['250', 'g'], ['500', 'g'], ['1', 'kg']];
foreach ($varsTom as $i => $v) {
    $vid = (int) ($v['id'] ?? 0);
    $vidsTom[] = $vid;
    if (isset($packs[$i])) {
        $vcost[$vid] = ['qty' => $packs[$i][0], 'qty_unit' => $packs[$i][1]];
    }
}
$postTom = [
    'simple_mode' => '1',
    'simple_material' => (string) $tomMat,
    'simple_wastage' => '10',
    'vcost' => $vcost,
    ProductIngredientSync::MANAGED_FLAG => '1',
    ProductIngredientSync::LINEUP_POST => [(string) $tomMat],
];
ProductPricingAdmin::applySimpleModeToPost($pidTom, $postTom);
ProductCosting::saveIngredients($pidTom, ProductIngredientSync::mergeIngredientRowsFromPost($postTom, $vidsTom), $vidsTom);

$kitNames = ['Bhindi', 'Onion', 'Tomato', 'Green Chilli', 'Coriander'];
$kitMids = [];
foreach ($kitNames as $kn) {
    $kitMids[] = ensureMaterial($pdo, 'Acceptance ' . $kn, '40');
}
$slugKit = 'acceptance-bhindi-masala-kit';
$stmt->execute([$slugKit]);
$pidKit = (int) ($stmt->fetchColumn() ?: 0);
if ($pidKit <= 0) {
    $catId = (int) ($pdo->query("SELECT id FROM categories WHERE slug LIKE '%combo%' OR name LIKE '%Combo%' LIMIT 1")->fetchColumn()
        ?: $pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn());
    $kit = ProductRepository::saveGeneral(null, [
        'name' => 'Acceptance Bhindi Masala Kit',
        'slug' => $slugKit,
        'category_id' => $catId,
        'status' => 'draft',
        'product_type' => ProductTypeRepository::defaultCode(),
    ]);
    $pidKit = (int) ($kit['id'] ?? 0);
    ProductRepository::saveVariants($pidKit, [
        ['id' => '', 'name' => '2 servings', 'sku' => 'ACC-BM-2', 'price' => '90', 'stock_qty' => 5],
        ['id' => '', 'name' => '4 servings', 'sku' => 'ACC-BM-4', 'price' => '150', 'stock_qty' => 5],
        ['id' => '', 'name' => '6 servings', 'sku' => 'ACC-BM-6', 'price' => '200', 'stock_qty' => 5],
    ], false);
}
ProductRepository::saveAttributes($pidKit, [
    ['attr_key' => 'Ingredients', 'attr_value' => implode(', ', $kitNames)],
]);
$kitVids = array_map(static fn ($v) => (int) $v['id'], ProductRepository::variants($pidKit));
ProductCosting::saveIngredients($pidKit, [
    ['raw_material_id' => $kitMids[0], 'qty' => '200', 'qty_unit' => 'g', 'wastage_pct' => '5', 'variant_id' => 0],
], $kitVids);

$payload = [
    'generated_at' => gmdate('c'),
    'chopped_tomato' => ['product_id' => $pidTom, 'material_id' => $tomMat, 'slug' => $slugTom],
    'bhindi_kit' => ['product_id' => $pidKit, 'material_ids' => $kitMids, 'slug' => $slugKit],
];
file_put_contents($outFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "Seeded local fixtures — see {$outFile}\n";
echo "Chopped Tomato product #{$pidTom}, Bhindi kit #{$pidKit}\n";