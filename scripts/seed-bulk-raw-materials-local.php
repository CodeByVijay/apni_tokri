<?php

declare(strict_types=1);

/**
 * Add synthetic raw materials until count >= target (local acceptance for searchable dropdowns).
 * php8.3 scripts/seed-bulk-raw-materials-local.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$target = max(10, (int) (getenv('APNI_TOKRI_BULK_MATERIALS_TARGET') ?: 350));
$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if (str_contains(strtolower($dbName), 'prod')) {
    fwrite(STDERR, "ABORT: refuse production-like database.\n");
    exit(2);
}

$superId = stage14_p1_super_admin_id($pdo);
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

$count = (int) $pdo->query('SELECT COUNT(*) FROM raw_materials')->fetchColumn();
$need = max(0, $target - $count);
if ($need === 0) {
    echo "OK: already {$count} raw materials (target {$target}).\n";
    exit(0);
}

$batch = [];
for ($i = 0; $i < $need; $i++) {
    $n = 'Bench Veg ' . str_pad((string) ($count + $i + 1), 4, '0', STR_PAD_LEFT);
    $batch[] = ['name' => $n, 'purchase_unit' => 'kg', 'purchase_rate' => '30'];
}
$created = 0;
$stmt = $pdo->prepare(
    'INSERT INTO raw_materials (name, name_key, code, purchase_unit, purchase_rate, is_active)
     VALUES (?, ?, ?, ?, ?, 1)'
);
foreach ($batch as $i => $row) {
    $name = (string) $row['name'];
    $code = 'bench-' . bin2hex(random_bytes(4));
    $key = RawMaterialRepository::nameKey($name);
    try {
        $stmt->execute([$name, $key, $code, 'kg', '30.00']);
        $created++;
    } catch (Throwable $e) {
        fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}

$final = (int) $pdo->query('SELECT COUNT(*) FROM raw_materials')->fetchColumn();
echo "Created {$created} materials; total now {$final}.\n";