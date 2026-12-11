<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$loader = require $root . '/scripts/data/live_raw_materials_master.php';
$items = $loader();

require_once $root . '/includes/bootstrap.php';

$keys = [];
$dupes = [];
foreach ($items as $item) {
    $name = trim((string) $item['name']);
    $key = RawMaterialRepository::nameKey($name);
    if (isset($keys[$key])) {
        $dupes[] = [$keys[$key], $name];
    } else {
        $keys[$key] = $name;
    }
}

echo 'Total master rows: ' . count($items) . PHP_EOL;
echo 'Unique name_key: ' . count($keys) . PHP_EOL;
echo 'In-master duplicates: ' . count($dupes) . PHP_EOL;
foreach ($dupes as [$a, $b]) {
    echo "  DUPE: [$a] vs [$b]\n";
}

$invalidUnits = [];
foreach ($items as $item) {
    if (!RawMaterialRepository::isValidUnit((string) $item['unit'])) {
        $invalidUnits[] = $item['name'];
    }
}
echo 'Invalid units: ' . count($invalidUnits) . PHP_EOL;