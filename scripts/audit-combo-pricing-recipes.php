#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Report Ready-to-Cook / multi-ingredient products with incomplete costing recipes.
 * Read-only — does not modify products or prices.
 */
$root = dirname(__DIR__);
require_once $root . '/includes/bootstrap.php';

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "Database schema not ready.\n");
    exit(1);
}

Install::ensureConnection();
$pdo = Database::pdo();

$catSlugs = ProductCosting::MULTI_INGREDIENT_CATEGORY_SLUGS;

$placeholders = implode(',', array_fill(0, count($catSlugs), '?'));
$stmt = $pdo->prepare(
    "SELECT p.id, p.name, p.sku, c.name AS category_name, c.slug AS category_slug
     FROM products p
     JOIN categories c ON c.id = p.category_id
     WHERE c.slug IN ($placeholders)
     ORDER BY p.id"
);
$stmt->execute($catSlugs);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$ingStmt = $pdo->prepare(
    'SELECT COUNT(DISTINCT raw_material_id) AS material_count, COUNT(*) AS row_count
     FROM product_ingredients WHERE product_id = ? AND raw_material_id > 0'
);

echo "Combo / kit pricing recipe audit (read-only)\n";
echo str_repeat('=', 72) . "\n";

$issues = [];
foreach ($products as $p) {
    $pid = (int) $p['id'];
    $ingStmt->execute([$pid]);
    $ing = $ingStmt->fetch(PDO::FETCH_ASSOC) ?: ['material_count' => 0, 'row_count' => 0];
    $matCount = (int) ($ing['material_count'] ?? 0);
    $rowCount = (int) ($ing['row_count'] ?? 0);
  $status = 'ok';
    $note = '';
    if ($matCount === 0) {
        $status = 'missing_recipe';
        $note = 'No costing ingredients configured';
    } elseif ($matCount === 1) {
        $status = 'single_only';
        $note = 'Only one raw material in recipe — likely simple-setup misconfiguration';
    }
    if ($status !== 'ok') {
        $issues[] = [
            'id' => $pid,
            'name' => (string) $p['name'],
            'sku' => (string) ($p['sku'] ?? ''),
            'category' => (string) $p['category_name'],
            'material_count' => $matCount,
            'row_count' => $rowCount,
            'status' => $status,
            'note' => $note,
        ];
    }
    printf(
        "ID %-4d | %s | materials: %d | rows: %d | %s\n",
        $pid,
        substr((string) $p['name'], 0, 42),
        $matCount,
        $rowCount,
        $status === 'ok' ? 'OK' : $note
    );
}

echo str_repeat('-', 72) . "\n";
echo count($products) . " products in combo categories; " . count($issues) . " need attention.\n";
if ($issues !== []) {
    echo "\nAffected product IDs: " . implode(', ', array_column($issues, 'id')) . "\n";
}

exit($issues === [] ? 0 : 2);