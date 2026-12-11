<?php

declare(strict_types=1);

/**
 * Seed stable cart session, run Playwright browser acceptance, restore zone settings.
 *
 * php8.3 scripts/run-cart-benefits-browser-acceptance.php
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$root = dirname(__DIR__);
$fixture = getenv('AT_CART_BENEFITS_FIXTURE_OUT') ?: '/tmp/at-cart-benefits-browser-fixtures.json';

passthru(PHP_BINARY . ' ' . escapeshellarg($root . '/scripts/seed-cart-benefits-browser-fixtures.php'), $seedCode);
if ($seedCode !== 0) {
    exit($seedCode);
}

$node = 'node';
$cmd = 'AT_CART_BENEFITS_FIXTURE=' . escapeshellarg($fixture) . ' ' . $node . ' '
    . escapeshellarg($root . '/scripts/verify-cart-benefits-browser-acceptance.mjs');
passthru($cmd, $browserCode);

if (is_file($fixture)) {
    $fx = json_decode((string) file_get_contents($fixture), true);
    if (is_array($fx) && !empty($fx['zoneId']) && is_array($fx['zoneBackup'] ?? null)) {
        require_once $root . '/includes/bootstrap.php';
        $pdo = Database::pdo();
        $zoneId = (int) $fx['zoneId'];
        $backup = $fx['zoneBackup'];
        if (!empty($fx['hasZoneMinCol'])) {
            $pdo->prepare('UPDATE delivery_zones SET minimum_order_amount = ?, free_above = ? WHERE id = ?')
                ->execute([$backup['minimum_order_amount'], $backup['free_above'], $zoneId]);
        } else {
            $pdo->prepare('UPDATE delivery_zones SET free_above = ? WHERE id = ?')
                ->execute([$backup['free_above'], $zoneId]);
        }
        DeliveryConfig::resetCache();
    }
    if (!empty($fx['variantIdForRestore'])) {
        $vid = (int) $fx['variantIdForRestore'];
        $w = $fx['weightKgBackup'] ?? null;
        if ($w === null || $w === '') {
            $pdo->prepare('UPDATE product_variants SET weight_kg = NULL WHERE id = ?')->execute([$vid]);
        } else {
            $pdo->prepare('UPDATE product_variants SET weight_kg = ? WHERE id = ?')->execute([(float) $w, $vid]);
        }
    }
    @unlink($fixture);
}

exit($browserCode);