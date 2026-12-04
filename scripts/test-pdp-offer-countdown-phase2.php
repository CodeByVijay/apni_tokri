<?php

declare(strict_types=1);

/**
 * Phase 2 PDP offer countdown (disposable DB).
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-pdp-offer-countdown-phase2.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$fail = 0;
$ok = static function (bool $pass, string $msg) use (&$fail): void {
    echo ($pass ? 'OK' : 'FAIL') . "  {$msg}\n";
    if (!$pass) {
        $fail++;
    }
};

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "Schema not ready — run via scripts/run-in-disposable-db.php\n");
    exit(2);
}

OfferStorefront::resetProductCardIndex();
$pdo = Database::pdo();
$prod = $pdo->query(
    "SELECT p.id AS product_id, p.category_id, p.slug, v.id AS variant_id
     FROM products p
     INNER JOIN product_variants v ON v.product_id = p.id AND v.is_active = 1
     WHERE p.status = 'published' LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$ok($prod !== false, 'fixture product');
if (!$prod) {
    exit(1);
}
$productId = (int) $prod['product_id'];
$categoryId = (int) $prod['category_id'];
$variantId = (int) $prod['variant_id'];
$variantId2 = (int) ($pdo->query(
    'SELECT id FROM product_variants WHERE product_id = ' . $productId . ' AND id != ' . $variantId . ' AND is_active = 1 LIMIT 1'
)->fetchColumn() ?: 0);

$tz = new DateTimeZone(OfferStorefront::DISPLAY_TZ);
$futureLocal = (new DateTimeImmutable('+2 days', $tz))->format('Y-m-d\TH:i');
$pastLocal = (new DateTimeImmutable('-1 day', $tz))->format('Y-m-d\TH:i');

$tok = bin2hex(random_bytes(3));

function saveTimedVariantOffer(array $post): int
{
    $r = OfferAdminService::save(null, $post);

    return (int) ($r['id'] ?? 0);
}

$postTimed = [
    'name' => 'PDP_CD_' . $tok,
    'scope' => 'variant',
    'target_id' => (string) $variantId,
    'discount_type' => 'percent',
    'discount_value' => '11',
    'priority' => '10',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'is_active' => '1',
    'ends_at' => $futureLocal,
];
$timedId = saveTimedVariantOffer($postTimed);

$postOpen = [
    'name' => 'PDP_OPEN_' . $tok,
    'scope' => 'variant',
    'target_id' => (string) ($variantId2 > 0 ? $variantId2 : $variantId),
    'discount_type' => 'percent',
    'discount_value' => '7',
    'priority' => '5',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'is_active' => '1',
];
if ($variantId2 <= 0) {
    $postOpen['scope'] = 'product';
    $postOpen['target_id'] = (string) $productId;
}
$openId = saveTimedVariantOffer($postOpen);

$postExpired = [
    'name' => 'PDP_EXP_' . $tok,
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'percent',
    'discount_value' => '99',
    'priority' => '1',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'is_active' => '1',
    'ends_at' => $pastLocal,
];
$expiredId = saveTimedVariantOffer($postExpired);

OfferStorefront::resetProductCardIndex();
$pdpTimed = OfferStorefront::pdpForVariant($productId, $categoryId, $variantId, null);
$cd = $pdpTimed['pdp']['countdown_end_unix'] ?? null;
$ok($cd !== null && (int) $cd > time(), 'timed variant: countdown_end_unix in future');
$ok(($pdpTimed['pdp']['validity'] ?? '') === '', 'timed variant: validity suppressed when countdown set');
$ok(str_contains((string) ($pdpTimed['pdp']['foot'] ?? ''), 'Automatically applied'), 'conditional foot preserved');

$map = OfferStorefront::pdpVariantClientMap($productId, $categoryId, [$variantId], null);
$mapCd = $map[(string) $variantId]['pdp']['countdown_end_unix'] ?? null;
$ok($mapCd !== null && (int) $mapCd > time(), 'client map includes countdown_end_unix');

if ($variantId2 > 0) {
    OfferStorefront::resetProductCardIndex();
    $pdpOpen = OfferStorefront::pdpForVariant($productId, $categoryId, $variantId2, null);
    $ok(empty($pdpOpen['pdp']['countdown_end_unix']), 'open-ended: no countdown_end_unix');
}

$visExpired = array_column(OfferStorefront::visibleRows(null), 'id');
$ok(!in_array($expiredId, $visExpired, true), 'expired offer not visible on storefront');

ob_start();
$pdpOfferBundle = $pdpTimed;
$pdpOfferMap = $map;
require APNI_TOKRI_ROOT . '/includes/partials/product-pdp-auto-offer.php';
$html = (string) ob_get_clean();
$ok(str_contains($html, 'data-pdp-offer-countdown-wrap'), 'partial: countdown wrap present');
$ok(str_contains($html, 'data-at-offer-countdown'), 'partial: countdown markup present');
$ok(!str_contains($html, 'Valid till'), 'partial: no duplicate Valid till when countdown shown');
$ok(str_contains($html, 'data-countdown-end="' . (int) $cd . '"'), 'partial: countdown end attribute set');

foreach ([$timedId, $openId, $expiredId] as $oid) {
    if ($oid > 0) {
        OfferRepository::deleteForAdmin($oid);
    }
}

echo $fail === 0 ? "\nAll Phase 2 PDP countdown tests passed.\n" : "\n{$fail} check(s) failed.\n";
exit($fail > 0 ? 1 : 0);