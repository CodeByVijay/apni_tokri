<?php

declare(strict_types=1);

/**
 * Seeds a 14-second store offer for live browser expiry tests.
 *
 * CLI: php8.3 scripts/fixtures/seed-phase6-short-offer.php [--cleanup]
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli' || !Install::isSchemaReady()) {
    exit(2);
}

$cleanup = in_array('--cleanup', $argv ?? [], true);
$pdo = Database::pdo();
$marker = 'PHASE6_SHORT_EXP';

if ($cleanup) {
    $pdo->exec("DELETE FROM offers WHERE name = " . $pdo->quote($marker));
    OfferStorefront::resetProductCardIndex();
    echo "Cleaned\n";
    exit(0);
}

$pdo->exec("DELETE FROM offers WHERE name = " . $pdo->quote($marker));
$ends = (new DateTimeImmutable('+14 seconds', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i:s');
$pdo->prepare(
    'INSERT INTO offers (name, scope, target_id, discount_type, discount_value, min_cart_value, ends_at, priority, stack_with_coupons, is_active)
     VALUES (?, \'store\', NULL, \'percent\', 8, NULL, ?, 99999, 1, 1)'
)->execute([$marker, $ends]);
$id = (int) $pdo->lastInsertId();
$unix = OfferStorefront::endsAtToUnix($ends);
OfferStorefront::resetProductCardIndex();
$row = $pdo->query(
    "SELECT p.slug, v.id AS vid FROM products p INNER JOIN product_variants v ON v.product_id = p.id
     WHERE p.status = 'published' AND v.is_active = 1 AND COALESCE(v.stock_qty, 0) > 0 LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
echo "OFFER_ID={$id}\nEND_UNIX={$unix}\n";
echo 'PRODUCT_SLUG=' . (string) ($row['slug'] ?? '') . "\n";
echo 'VARIANT_ID=' . (int) ($row['vid'] ?? 0) . "\n";
exit(0);