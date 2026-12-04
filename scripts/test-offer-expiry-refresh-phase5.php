<?php

declare(strict_types=1);

/**
 * Phase 5 offer expiry — server-side recalculation (no HTTP timer wait).
 *
 * CLI: php8.3 scripts/test-offer-expiry-refresh-phase5.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
$ok = static function (bool $pass, string $msg) use (&$fail): void {
    echo ($pass ? 'OK' : 'FAIL') . "  {$msg}\n";
    if (!$pass) {
        $fail++;
    }
};

if (!Install::isSchemaReady() || !CommerceGateway::useDatabase()) {
    fwrite(STDERR, "Schema/DB not ready for integration test\n");
    exit(2);
}

$pdo = Database::pdo();
$fixture = $pdo->query(
    "SELECT p.id AS product_id, p.category_id, v.id AS variant_id, v.price
     FROM products p INNER JOIN product_variants v ON v.product_id = p.id AND v.is_active = 1
     WHERE p.status = 'published' LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
if (!$fixture) {
    fwrite(STDERR, "No fixture product\n");
    exit(1);
}

$line = static function (int $qty) use ($fixture): array {
    return [
        'qty' => $qty,
        'unit_price' => (float) $fixture['price'],
        'regular_price' => (float) $fixture['price'],
        'on_sale' => false,
        'product_id' => (int) $fixture['product_id'],
        'category_id' => (int) $fixture['category_id'],
        'variant_id' => (int) $fixture['variant_id'],
    ];
};

$marker = 'P5EXP_' . bin2hex(random_bytes(2));
$future = (new DateTimeImmutable('+1 hour', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i:s');
$past = (new DateTimeImmutable('-1 minute', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i:s');

$pdo->prepare(
    'INSERT INTO offers (name, scope, target_id, discount_type, discount_value, min_cart_value, ends_at, priority, stack_with_coupons, is_active)
     VALUES (?, \'store\', NULL, \'percent\', 99, NULL, ?, 99999, 1, 1)'
)->execute([$marker, $future]);
$offerId = (int) $pdo->lastInsertId();
$ok($offerId > 0, 'fixture offer created');

$lines = [$line(5)];
$totalsLive = PricingService::totalsFromLines($lines, null);
$ok((int) ($totalsLive['offer_id'] ?? 0) === $offerId, 'timed fixture is winning offer while active');
$ok(!empty($totalsLive['offer_countdown_end_unix']), 'countdown unix present while active');

$pdo->prepare('UPDATE offers SET ends_at = ? WHERE id = ?')->execute([$past, $offerId]);
OfferStorefront::resetProductCardIndex();
$totalsExpired = PricingService::totalsFromLines($lines, null);
$ok((int) ($totalsExpired['offer_id'] ?? 0) !== $offerId, 'expired fixture no longer wins pricing');
$ok(empty($totalsExpired['offer_countdown_end_unix']), 'no countdown after expiry');

$badge = OfferStorefront::productCardBadge(
    ['slug' => (string) ($pdo->query('SELECT slug FROM products WHERE id = ' . (int) $fixture['product_id'])->fetchColumn() ?: '')],
    (int) $fixture['variant_id'],
    null
);
$ok($badge === null || empty($badge['limited_time']), 'product card: no limited_time after offer ends');

$pdo->exec('DELETE FROM offers WHERE id = ' . $offerId);

echo $fail === 0 ? "\nAll Phase 5 server expiry tests passed.\n" : "\n{$fail} failed.\n";
exit($fail > 0 ? 1 : 0);