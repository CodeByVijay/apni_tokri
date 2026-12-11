<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$loader = require $root . '/scripts/data/live_raw_materials_master.php';
$items = $loader();
/** @var array<string, array{rate: float, confidence: string, source: string, date: string}> $dec2026 */
$dec2026 = require $root . '/scripts/data/rates_dec2026_indore.php';

$skipKeys = [
    'tomato',
    'onion',
    'bhindi',
    'okra (bhindi)',
    'potato (aloo)',
];

$out = [];
foreach ($items as $item) {
    $key = preg_replace('/\s+/u', ' ', trim($item['name'])) ?? trim($item['name']);
    $key = function_exists('mb_strtolower') ? mb_strtolower($key, 'UTF-8') : strtolower($key);
  if (in_array($key, $skipKeys, true)) {
        continue;
    }
    $rate = round((float) $item['rate'], 2);
    $confidence = 'indicative_dec2026';
    $source = 'Wholesale benchmark Dec 2026 — review in Purchase Rates';
    $sourceDate = '2026-12-01';
    if (isset($dec2026[$key])) {
        $rate = round((float) $dec2026[$key]['rate'], 2);
        $confidence = (string) $dec2026[$key]['confidence'];
        $source = (string) $dec2026[$key]['source'];
        $sourceDate = (string) $dec2026[$key]['date'];
    }
    $out[] = [
        'name' => $item['name'],
        'unit' => $item['unit'],
        'rate' => $rate,
        'confidence' => $confidence,
        'source' => $source,
        'source_date' => $sourceDate,
    ];
}

$batches = array_chunk($out, 50);
$dir = $root . '/storage/live-config';
if (!is_dir($dir)) {
    mkdir($dir, 0755, true);
}
file_put_contents($dir . '/raw-materials-all.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
file_put_contents(
    $dir . '/raw-materials-rate-audit.json',
    json_encode([
        'generated' => date('c'),
        'verified' => array_values(array_filter($out, static fn (array $r): bool => ($r['confidence'] ?? '') === 'verified')),
        'indicative' => array_values(array_filter($out, static fn (array $r): bool => ($r['confidence'] ?? '') !== 'verified')),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
);
foreach ($batches as $i => $batch) {
    file_put_contents($dir . '/raw-materials-batch-' . ($i + 1) . '.json', json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

echo 'Total new materials: ' . count($out) . "\n";
echo 'Batches: ' . count($batches) . "\n";