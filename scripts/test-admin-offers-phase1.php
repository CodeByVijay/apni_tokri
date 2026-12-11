<?php

declare(strict_types=1);

/**
 * Phase 1 admin offers: validation, persistence, listing helpers (disposable DB).
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$fail = 0;
$ok = static function (bool $pass, string $msg) use (&$fail): void {
    if ($pass) {
        echo "OK  {$msg}\n";
    } else {
        echo "FAIL {$msg}\n";
        $fail++;
    }
};

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "Schema not ready — run via scripts/run-in-disposable-db.php\n");
    exit(2);
}

$pdo = Database::pdo();
$prod = $pdo->query(
    "SELECT p.id AS product_id, p.category_id, v.id AS variant_id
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

$postStore = [
    'name' => 'Test store 10',
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'percent',
    'discount_value' => '10',
    'min_cart_value' => '',
    'max_discount' => '',
    'priority' => '5',
    'starts_at' => '',
    'ends_at' => '',
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'is_active' => '1',
];
$r = OfferAdminService::save(null, $postStore);
$ok(!empty($r['ok']), 'save store offer');
$idStore = (int) ($r['id'] ?? 0);

$postBad = $postStore;
$postBad['scope'] = 'product';
$postBad['target_id'] = '';
$v = OfferAdminService::validateInput($postBad, null);
$ok(empty($v['ok']) && isset($v['errors']['target_id']), 'product scope requires target');

$postProd = $postStore;
$postProd['name'] = 'Test product fixed';
$postProd['scope'] = 'product';
$postProd['target_id'] = (string) $productId;
$postProd['discount_type'] = 'fixed';
$postProd['discount_value'] = '25';
$r2 = OfferAdminService::save(null, $postProd);
$ok(!empty($r2['ok']), 'save product offer');

if ($customerId > 0) {
    $postCust = $postStore;
    $postCust['name'] = 'Private offer';
    $postCust['customer_mode'] = OfferAdminService::CUSTOMERS_SELECTED;
    $postCust['customer_ids'] = [(string) $customerId];
    $r3 = OfferAdminService::save(null, $postCust);
    $ok(!empty($r3['ok']), 'save assigned customers');
    $oid = (int) ($r3['id'] ?? 0);
    $ids = OfferAdminService::assignedCustomerIds($oid);
    $ok(in_array($customerId, $ids, true), 'customer assignment persisted');
    $loaded = OfferRepository::find($oid);
    $r3b = OfferAdminService::save($oid, array_merge($postCust, ['name' => 'Private offer renamed']));
    $ok(!empty($r3b['ok']), 'edit preserves customers');
    $ids2 = OfferAdminService::assignedCustomerIds($oid);
    $ok(count($ids2) === 1, 'customers not wiped on edit');
    unset($loaded);
}

$postVar = $postStore;
$postVar['name'] = 'Variant scoped';
$postVar['scope'] = 'variant';
$postVar['target_id'] = (string) $variantId;
$postVar['variant_product_id'] = (string) $productId;
$r4 = OfferAdminService::save(null, $postVar);
$ok(!empty($r4['ok']), 'save variant offer');

$counts = OfferAdminService::countByStatus();
$ok($counts['total'] >= 3, 'status counts');

$list = OfferRepository::searchForAdmin('', null, 1, 50, 'priority', 'desc', 'product', null);
$ok($list['total'] >= 1, 'scope filter product');

$row = OfferRepository::find($idStore);
$sum = OfferAdminService::targetSummary($row ?: []);
$ok($sum['label'] === 'All products', 'target summary store');

$prev = OfferAdminService::previewPayload([
    'name' => 'Preview',
    'scope' => 'store',
    'discount_type' => 'percent',
    'discount_value' => 10,
]);
$ok(($prev['example_discount'] ?? 0) > 0, 'preview example discount');
$ok(
    abs((float) ($prev['example_full_subtotal'] ?? 0) - 500.0) < 0.01
    && abs((float) ($prev['example_eligible_subtotal'] ?? 0) - 500.0) < 0.01,
    'store preview uses full cart for eligible subtotal'
);
$ok(str_contains((string) ($prev['min_cart_note'] ?? ''), 'whole cart'), 'preview notes min cart uses whole cart');

$prevProd = OfferAdminService::previewPayload([
    'name' => 'Scoped',
    'scope' => 'product',
    'target_id' => $productId,
    'discount_type' => 'percent',
    'discount_value' => 10,
]);
$ok(abs((float) ($prevProd['example_full_subtotal'] ?? 0) - 500.0) < 0.01, 'scoped preview shows full cart example');
$ok(abs((float) ($prevProd['example_eligible_subtotal'] ?? 0) - 300.0) < 0.01, 'scoped preview uses eligible subtotal for discount');
$ok(abs((float) ($prevProd['example_discount'] ?? 0) - 30.0) < 0.01, 'scoped percent discount on eligible subtotal only');

$prevFixed = OfferAdminService::previewPayload([
    'name' => 'Fixed',
    'scope' => 'store',
    'discount_type' => 'fixed',
    'discount_value' => 25,
]);
$ok(abs((float) ($prevFixed['example_discount'] ?? 0) - 25.0) < 0.01, 'fixed discount preview amount');

$postCat = $postStore;
$postCat['name'] = 'Category scoped';
$postCat['scope'] = 'category';
$postCat['target_id'] = (string) $categoryId;
$rCat = OfferAdminService::save(null, $postCat);
$ok(!empty($rCat['ok']), 'save category offer');
$catRow = OfferRepository::find((int) ($rCat['id'] ?? 0));
$ok(($catRow['scope'] ?? '') === 'category' && (int) ($catRow['target_id'] ?? 0) === $categoryId, 'category target persisted');

$postFo = $postStore;
$postFo['name'] = 'First order';
$postFo['scope'] = 'first_order';
$postFo['target_id'] = '99999';
$rFo = OfferAdminService::save(null, $postFo);
$ok(!empty($rFo['ok']), 'save first_order offer');
$foRow = OfferRepository::find((int) ($rFo['id'] ?? 0));
$ok(($foRow['target_id'] ?? 'x') === null || (int) ($foRow['target_id'] ?? 0) === 0, 'first_order clears target_id');

$postSwitch = $postProd;
$postSwitch['scope'] = 'store';
$postSwitch['target_id'] = (string) $productId;
$vSwitch = OfferAdminService::validateInput($postSwitch, null);
$tidSwitch = $vSwitch['data']['target_id'] ?? null;
$ok(!empty($vSwitch['ok']) && ($tidSwitch === null || (int) $tidSwitch === 0), 'switching to store scope ignores stale target_id');

$inactiveVariant = (int) ($pdo->query(
    'SELECT v.id FROM product_variants v INNER JOIN products p ON p.id = v.product_id
     WHERE v.is_active = 1 AND p.status = \'published\' LIMIT 1'
)->fetchColumn() ?: 0);
if ($inactiveVariant > 0) {
    $pdo->prepare('UPDATE product_variants SET is_active = 0 WHERE id = ?')->execute([$inactiveVariant]);
    $vInact = OfferAdminService::validateInput([
        'name' => 'Bad variant',
        'scope' => 'variant',
        'target_id' => (string) $inactiveVariant,
        'discount_type' => 'percent',
        'discount_value' => '5',
        'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    ], null);
    $ok(empty($vInact['ok']) && isset($vInact['errors']['target_id']), 'inactive variant rejected');
    $pdo->prepare('UPDATE product_variants SET is_active = 1 WHERE id = ?')->execute([$inactiveVariant]);
}

$draft = $postStore;
$draft['name'] = 'Inactive status filter';
$draft['is_active'] = '';
$rDraft = OfferAdminService::save(null, $draft);
$ok(!empty($rDraft['ok']), 'save inactive offer');
$listInactive = OfferRepository::searchForAdmin('', null, 1, 50, 'priority', 'desc', null, 'inactive');
$ok($listInactive['total'] >= 1, 'status filter inactive');
$listName = OfferRepository::searchForAdmin('Inactive status filter', null, 1, 50, 'priority', 'desc', null, null);
$ok($listName['total'] >= 1, 'search by name');

if ($customerId > 0) {
    $cust2 = (int) ($pdo->query(
        'SELECT id FROM customers WHERE is_active = 1 AND id != ' . $customerId . ' LIMIT 1'
    )->fetchColumn() ?: 0);
    if ($cust2 > 0) {
        $priv = $postStore;
        $priv['name'] = 'Privacy offer ' . bin2hex(random_bytes(3));
        $priv['customer_mode'] = OfferAdminService::CUSTOMERS_SELECTED;
        $priv['customer_ids'] = [(string) $customerId];
        $rPriv = OfferAdminService::save(null, $priv);
        $privId = (int) ($rPriv['id'] ?? 0);
        $seen = array_column(PromotionService::activeOffers($customerId), 'id');
        $hidden = array_column(PromotionService::activeOffers($cust2), 'id');
        $ok(in_array($privId, $seen, true), 'assigned customer sees private offer');
        $ok(!in_array($privId, $hidden, true), 'other customer does not see private offer');
        $guestIds = array_column(PromotionService::activeOffers(null), 'id');
        $ok(!in_array($privId, $guestIds, true), 'guest does not see private offer');
        OfferRepository::deleteForAdmin($privId);
    }
}

$del = OfferRepository::deleteForAdmin($idStore);
$ok(!empty($del['ok']), 'delete offer');
$ok(OfferRepository::find($idStore) === null, 'deleted offer gone');

$lines = [
    ['qty' => 2, 'unit_price' => 50.0, 'product_id' => $productId, 'category_id' => $categoryId, 'variant_id' => $variantId],
    ['qty' => 1, 'unit_price' => 200.0, 'product_id' => $productId + 1, 'category_id' => $categoryId, 'variant_id' => $variantId],
];
$before = PromotionService::bestAutomaticOffer($lines, $customerId > 0 ? $customerId : null);
$ok(isset($before['discount']) && is_float($before['discount']), 'promotion engine still returns discount shape');

echo $fail === 0 ? "\nAll tests passed.\n" : "\n{$fail} failed.\n";
exit($fail > 0 ? 1 : 0);