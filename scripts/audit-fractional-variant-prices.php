<?php

declare(strict_types=1);

/**
 * Report variant rows whose stored regular or sale price has paise (not corrected automatically).
 *
 * php8.3 scripts/audit-fractional-variant-prices.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

Install::ensureConnection();
$pdo = Database::pdo();

$sql = "SELECT pv.id, pv.product_id, p.name AS product_name, pv.name AS variant_name,
               pv.price, pv.sale_price
        FROM product_variants pv
        JOIN products p ON p.id = pv.product_id
        WHERE (pv.price - FLOOR(pv.price) > 0.001)
           OR (pv.sale_price IS NOT NULL AND pv.sale_price - FLOOR(pv.sale_price) > 0.001)
        ORDER BY p.name, pv.sort_order, pv.id";

$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
$outPath = dirname(__DIR__) . '/docs/pricing-acceptance/fractional-variant-prices-audit.json';
$data = [
    'generated_at' => gmdate('c'),
    'count' => count($rows),
    'rows' => array_map(static function (array $r): array {
        return [
            'variant_id' => (int) $r['id'],
            'product_id' => (int) $r['product_id'],
            'product' => (string) $r['product_name'],
            'variant' => (string) $r['variant_name'],
            'price' => (float) $r['price'],
            'sale_price' => $r['sale_price'] !== null ? (float) $r['sale_price'] : null,
        ];
    }, $rows),
];

if (!is_dir(dirname($outPath))) {
    mkdir(dirname($outPath), 0755, true);
}
file_put_contents($outPath, json_encode($data, JSON_PRETTY_PRINT));

echo 'Fractional variant prices: ' . count($rows) . PHP_EOL;
echo 'Report: ' . $outPath . PHP_EOL;
foreach ($rows as $r) {
    echo sprintf(
        "  #%d %s – %s  regular=%s sale=%s\n",
        (int) $r['id'],
        $r['product_name'],
        $r['variant_name'],
        $r['price'],
        $r['sale_price'] ?? '—'
    );
}

exit(0);