<?php

declare(strict_types=1);

/**
 * Restore delivery zone rows after closing verification.
 * php8.3 scripts/restore-delivery-closing-fixtures.php [/tmp/at-closing-fixtures.json]
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$path = $argv[1] ?? (getenv('AT_CLOSING_FIXTURE') ?: '/tmp/at-closing-fixtures.json');
if (!is_readable($path)) {
    exit(0);
}
$fx = json_decode((string) file_get_contents($path), true);
if (!is_array($fx)) {
    exit(0);
}
$pdo = Database::pdo();
$temp = (int) ($fx['zoneBId'] ?? 0);
if ($temp > 0) {
    $pdo->exec('DELETE FROM delivery_zones WHERE id = ' . $temp);
}
$backup = $fx['zoneBackup'] ?? [];
if (is_array($backup)) {
    foreach ($backup as $zid => $row) {
        if (!is_array($row)) {
            continue;
        }
        $pdo->prepare('UPDATE delivery_zones SET flat_fee = ?, free_above = ? WHERE id = ?')
            ->execute([(float) $row['flat_fee'], (float) $row['free_above'], (int) $zid]);
    }
}
$tag = (string) ($fx['tag'] ?? '');
if ($tag !== '') {
    $cid = (int) ($fx['customerId'] ?? 0);
    if ($cid > 0) {
        $pdo->exec('DELETE FROM customer_addresses WHERE customer_id = ' . $cid);
        $pdo->exec('DELETE FROM customer_remember_tokens WHERE customer_id = ' . $cid);
        $pdo->exec('DELETE FROM customers WHERE id = ' . $cid);
    }
}
DeliveryConfig::resetCache();
echo "RESTORE_CLOSING_OK\n";