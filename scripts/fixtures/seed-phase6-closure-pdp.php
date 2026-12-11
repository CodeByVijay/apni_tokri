<?php

declare(strict_types=1);

/**
 * Short-lived variant offer for Phase 6 closure PDP browser test.
 *
 * CLI: php8.3 scripts/fixtures/seed-phase6-closure-pdp.php [--cleanup]
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli' || !Install::isSchemaReady()) {
    fwrite(STDERR, "CLI + schema required\n");
    exit(2);
}

$cleanup = in_array('--cleanup', $argv ?? [], true);
$pdo = Database::pdo();
$marker = 'PHASE6_CLOSURE_PDP';
$tz = new DateTimeZone('Asia/Kolkata');

if ($cleanup) {
    $pdo->exec("DELETE FROM offers WHERE name LIKE " . $pdo->quote($marker . '%'));
    OfferStorefront::resetProductCardIndex();
    echo "Cleaned {$marker}\n";
    exit(0);
}

$pdo->exec("DELETE FROM offers WHERE name LIKE " . $pdo->quote($marker . '%'));

$row = $pdo->query(
    "SELECT p.slug, p.id AS pid, GROUP_CONCAT(v.id ORDER BY v.id) AS vids
     FROM products p
     INNER JOIN product_variants v ON v.product_id = p.id AND v.is_active = 1
     WHERE p.status = 'published'
       AND p.id IN (
         SELECT product_id FROM product_variants WHERE is_active = 1 GROUP BY product_id HAVING COUNT(*) >= 2
       )
       AND EXISTS (
         SELECT 1 FROM product_variants vx
         WHERE vx.product_id = p.id AND vx.is_active = 1 AND COALESCE(vx.stock_qty, 0) > 0
       )
     GROUP BY p.id
     ORDER BY COUNT(v.id) DESC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    fwrite(STDERR, "Need a published product with >= 2 active variants\n");
    exit(1);
}

$vids = array_map('intval', explode(',', (string) ($row['vids'] ?? '')));
$vidTimed = $vids[0];
$vidOpen = $vids[1];
$slug = (string) $row['slug'];

$ends = (new DateTimeImmutable('+16 seconds', $tz))->format('Y-m-d H:i:s');
$pdo->prepare(
    'INSERT INTO offers (name, scope, target_id, discount_type, discount_value, ends_at, priority, stack_with_coupons, is_active)
     VALUES (?, \'variant\', ?, \'percent\', 11, ?, 50000, 1, 1)'
)->execute([$marker . '_timed', $vidTimed, $ends]);

$pdo->prepare(
    'INSERT INTO offers (name, scope, target_id, discount_type, discount_value, ends_at, priority, stack_with_coupons, is_active)
     VALUES (?, \'variant\', ?, \'percent\', 5, NULL, 10, 1, 1)'
)->execute([$marker . '_open', $vidOpen]);

OfferStorefront::resetProductCardIndex();
$endUnix = OfferStorefront::endsAtToUnix($ends);

echo "SLUG={$slug}\n";
echo "VID_TIMED={$vidTimed}\n";
echo "VID_OPEN={$vidOpen}\n";
echo "END_UNIX={$endUnix}\n";
echo "MARKER_HEADLINE={$marker}\n";
exit(0);