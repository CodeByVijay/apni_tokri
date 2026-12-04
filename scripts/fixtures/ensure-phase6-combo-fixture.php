<?php

declare(strict_types=1);

/**
 * Ensures ready-to-cook-combos category + published product for combo badge tests.
 *
 * CLI: php8.3 scripts/fixtures/ensure-phase6-combo-fixture.php [--cleanup]
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli' || !Install::isSchemaReady()) {
    fwrite(STDERR, "CLI + schema required\n");
    exit(2);
}

$cleanup = in_array('--cleanup', $argv ?? [], true);
$pdo = Database::pdo();
$catSlug = 'ready-to-cook-combos';
$marker = 'PHASE6_RTC_FIXTURE';

if ($cleanup) {
    $pdo->exec("DELETE FROM products WHERE sku LIKE 'PHASE6_RTC_%'");
    echo "Cleaned PHASE6_RTC products\n";
    exit(0);
}

$catId = (int) ($pdo->query(
    "SELECT id FROM categories WHERE slug = " . $pdo->quote($catSlug)
)->fetchColumn() ?: 0);
if ($catId <= 0) {
    $res = CategoryRepository::save(null, [
        'name' => 'Ready to Cook Combos',
        'slug' => $catSlug,
        'is_active' => 1,
    ]);
    $catId = (int) ($res['id'] ?? 0);
}
if ($catId <= 0) {
    fwrite(STDERR, "Could not ensure RTC category\n");
    exit(1);
}

$existing = $pdo->query(
    "SELECT slug FROM products WHERE category_id = {$catId} AND status = 'published' LIMIT 1"
)->fetchColumn();
if (is_string($existing) && $existing !== '') {
    echo "RTC combo product exists: {$existing}\n";
    exit(0);
}

$save = ProductRepository::saveGeneral(null, [
    'name' => 'Phase 6 RTC Combo Fixture',
    'slug' => 'phase6-rtc-combo-fixture',
    'sku' => 'PHASE6_RTC_001',
    'category_id' => $catId,
    'product_type' => 'packaged',
    'status' => 'published',
    'short_description' => 'Acceptance fixture',
    'description' => 'Combo badge fixture',
]);
$productId = (int) ($save['id'] ?? 0);
if ($productId <= 0) {
    fwrite(STDERR, "Product save failed\n");
    exit(1);
}
ProductRepository::saveVariants($productId, [
    ['name' => '1 kit', 'sku' => $marker . '_V1', 'price' => 199, 'stock_qty' => 25, 'is_active' => 1],
]);

CatalogueGateway::reset();
echo "Created RTC combo fixture product id {$productId}\n";
exit(0);