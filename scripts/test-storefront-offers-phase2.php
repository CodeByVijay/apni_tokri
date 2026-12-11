<?php

declare(strict_types=1);

/**
 * Phase 2 storefront offers: visibility, cards, PDP map, variant CTA (disposable DB).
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
$customerId = (int) ($pdo->query('SELECT id FROM customers WHERE is_active = 1 LIMIT 1')->fetchColumn() ?: 0);
$customer2 = (int) ($pdo->query(
    'SELECT id FROM customers WHERE is_active = 1 AND id != ' . $customerId . ' LIMIT 1'
)->fetchColumn() ?: 0);

$post = [
    'name' => 'Storewide',
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'percent',
    'discount_value' => '5',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'is_active' => '1',
];
OfferAdminService::save(null, $post);

$postStoreWide = $post;
$postStoreWide['name'] = 'Store wide low pri';
$postStoreWide['priority'] = '50';
$postStoreWide['discount_value'] = '5';
OfferAdminService::save(null, $postStoreWide);

$postVar = $post;
$postVar['name'] = 'Pack offer';
$postVar['scope'] = 'variant';
$postVar['target_id'] = (string) $variantId;
$postVar['discount_value'] = '12';
$postVar['priority'] = '1';
$rVar = OfferAdminService::save(null, $postVar);
$varOfferId = (int) ($rVar['id'] ?? 0);

$card = OfferStorefront::cardFromRow(OfferRepository::find($varOfferId) ?: [], null);
$ok($card !== null && str_starts_with((string) ($card['headline'] ?? ''), 'Extra '), 'card headline Extra prefix');
$ok(str_contains((string) ($card['foot_line'] ?? ''), 'Automatically applied'), 'card auto-apply foot');
$cta = (string) ($card['cta_url'] ?? '');
$ok(str_contains($cta, 'variant_id=' . $variantId), 'variant CTA includes variant_id');

$guestCards = OfferStorefront::activeCards(null);
$ok($guestCards !== [], 'guest sees public offers');

if ($customerId > 0 && $customer2 > 0) {
    $priv = $post;
    $priv['name'] = 'Private storefront';
    $priv['customer_mode'] = OfferAdminService::CUSTOMERS_SELECTED;
    $priv['customer_ids'] = [(string) $customerId];
    $rPriv = OfferAdminService::save(null, $priv);
    $privId = (int) ($rPriv['id'] ?? 0);
    $guestIds = array_column(OfferStorefront::visibleRows(null), 'id');
    $ok(!in_array($privId, $guestIds, true), 'visibleRows excludes private for guest');
    $assigned = array_column(OfferStorefront::visibleRows($customerId), 'id');
    $ok(in_array($privId, $assigned, true), 'visibleRows includes private for assignee');
    OfferRepository::deleteForAdmin($privId);
}

$map = OfferStorefront::pdpVariantClientMap($productId, $categoryId, [$variantId], null);
$ok(isset($map[(string) $variantId]['pdp']), 'PDP map has variant entry');
$pdpPick = OfferStorefront::pdpForVariant($productId, $categoryId, $variantId, null);
$ok(str_contains((string) ($pdpPick['pdp']['headline'] ?? ''), '12'), 'PDP prefers variant-scoped display over store-wide');

$slugProduct = [
    'slug' => (string) $prod['slug'],
    'category_slug' => '',
    'variants' => [['id' => (string) $variantId]],
];
OfferStorefront::beginProductCardContext(null);
$badge = OfferStorefront::productCardBadge($slugProduct, $variantId, null);
$ok($badge !== null && ($badge['headline'] ?? '') !== '', 'product card badge for variant');

$inactive = $pdo->query(
    'SELECT v.id FROM product_variants v WHERE v.is_active = 1 LIMIT 1'
)->fetchColumn();
if ($inactive) {
    $pdo->prepare('UPDATE product_variants SET is_active = 0 WHERE id = ?')->execute([(int) $inactive]);
    $bad = $postVar;
    $bad['name'] = 'Bad target';
    $bad['target_id'] = (string) $inactive;
    $rb = OfferAdminService::save(null, $bad);
    $badId = (int) ($rb['id'] ?? 0);
    $cards = OfferStorefront::activeCards(null);
    $ids = array_column($cards, 'offer_id');
    $ok(!in_array($badId, $ids, true), 'inactive target not advertised');
    OfferRepository::deleteForAdmin($badId);
    $pdo->prepare('UPDATE product_variants SET is_active = 1 WHERE id = ?')->execute([(int) $inactive]);
}

echo $fail === 0 ? "\nAll Phase 2 storefront tests passed.\n" : "\n{$fail} failed.\n";
exit($fail > 0 ? 1 : 0);