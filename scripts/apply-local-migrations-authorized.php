<?php

declare(strict_types=1);

/**
 * Authorized local DB migration runner (non-disposable). CLI only.
 * php8.3 scripts/apply-local-migrations-authorized.php [--dry-run]
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/install/sql_importer.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$dry = in_array('--dry-run', $argv ?? [], true);
$pdo = Database::pdo();
$db = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($db !== 'apni_tokri') {
    fwrite(STDERR, "Refusing: expected database apni_tokri, got {$db}\n");
    exit(2);
}

$root = dirname(__DIR__);
$chain = [
    '1.51.0_product_ingredients_optional_qty.sql',
    '1.52.0_order_offer_snapshot.sql',
    '1.53.0_customer_last_selected_address.sql',
    '1.54.0_customer_cart_events.sql',
    '1.54.1_order_cart_cleanup_reservations.sql',
    '1.55.0_cart_recovery_phase3.sql',
    '1.57.0_subscription_phase3.sql',
];

$verBefore = Install::installedSchemaVersion();
echo "schema_version before: {$verBefore}\n";
$ordersBefore = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
$piBefore = (int) $pdo->query('SELECT COUNT(*) FROM product_ingredients')->fetchColumn();

foreach ($chain as $file) {
    $path = $root . '/database/migrations/' . $file;
    if (!is_readable($path)) {
        fwrite(STDERR, "Missing {$path}\n");
        exit(1);
    }
    echo ($dry ? 'DRY ' : '') . "Applying {$file}...\n";
    if ($dry) {
        continue;
    }
    $result = InstallSqlImporter::importFile($pdo, $path);
    if (empty($result['ok'])) {
        $msg = (string) ($result['message'] ?? 'unknown');
        if (!str_contains($msg, 'Duplicate column') && !str_contains($msg, 'Duplicate key')) {
            fwrite(STDERR, "Failed: {$msg}\n");
            exit(1);
        }
        echo "  (idempotent skip: {$msg})\n";
    } else {
        echo "  OK\n";
    }
}

$verAfter = Install::installedSchemaVersion();
echo "schema_version after: {$verAfter}\n";
echo 'Install::SCHEMA_VERSION: ' . Install::SCHEMA_VERSION . "\n";
echo 'offer columns ready: ' . (OrderDiscountAttribution::columnsReady() ? 'yes' : 'no') . "\n";
$ordersAfter = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
$piAfter = (int) $pdo->query('SELECT COUNT(*) FROM product_ingredients')->fetchColumn();
echo "orders count: {$ordersBefore} -> {$ordersAfter}\n";
echo "product_ingredients count: {$piBefore} -> {$piAfter}\n";
$qtyCol = $pdo->query("SHOW COLUMNS FROM product_ingredients LIKE 'qty'")->fetch(PDO::FETCH_ASSOC);
echo 'product_ingredients.qty Null: ' . (is_array($qtyCol) ? ($qtyCol['Null'] ?? '?') : 'n/a') . "\n";
exit(0);