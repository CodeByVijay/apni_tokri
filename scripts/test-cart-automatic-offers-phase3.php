<?php

declare(strict_types=1);

/**
 * Phase 3 cart automatic-offer UX (read-only service + totals consistency).
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-cart-automatic-offers-phase3.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();
TestScriptSafety::assertSafeToMutateSettings();

$fail = 0;
$ok = static function (bool $pass, string $msg) use (&$fail): void {
    echo ($pass ? 'OK' : 'FAIL') . "  {$msg}\n";
    if (!$pass) {
        $fail++;
    }
};

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "Schema not ready\n");
    exit(2);
}

OfferStorefront::resetProductCardIndex();

$pdo = Database::pdo();
$fixture = $pdo->query(
    "SELECT p.id AS product_id, p.category_id, v.id AS variant_id, v.price
     FROM products p
     INNER JOIN product_variants v ON v.product_id = p.id AND v.is_active = 1
     WHERE p.status = 'published' LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
$ok($fixture !== false, 'fixture product');
if (!$fixture) {
    exit(1);
}

$productId = (int) $fixture['product_id'];
$categoryId = (int) $fixture['category_id'];
$variantId = (int) $fixture['variant_id'];
$price = (float) $fixture['price'];

$line = static function (int $qty) use ($productId, $categoryId, $variantId, $price): array {
    return [
        'qty' => $qty,
        'unit_price' => $price,
        'regular_price' => $price,
        'on_sale' => false,
        'product_id' => $productId,
        'category_id' => $categoryId,
        'variant_id' => $variantId,
    ];
};

$minCart = 500.0;

// Store-wide 10% with min cart 500
$post = [
    'name' => 'Phase3 store min',
    'scope' => 'store',
    'target_id' => '',
    'discount_type' => 'percent',
    'discount_value' => '10',
    'min_cart_value' => (string) (int) $minCart,
    'customer_mode' => OfferAdminService::CUSTOMERS_ALL,
    'stack_with_coupons' => '1',
    'is_active' => '1',
];
OfferAdminService::save(null, $post);

$qtyForMin = max(1, (int) ceil($minCart / max(0.01, $price)));
$linesApplied = [$line($qtyForMin)];
$totalsApplied = PricingService::totalsFromLines($linesApplied, null);
$ok((float) ($totalsApplied['offer_discount'] ?? 0) > 0, 'totals: automatic discount when min met');
$ctxApplied = CartAutomaticOfferService::forCart($linesApplied, null, $totalsApplied);
$ok(!empty($ctxApplied['applied']) && empty($ctxApplied['unlock']), 'UX: applied block when discount active');
$appliedAmt = is_array($ctxApplied['applied'] ?? null) ? (float) ($ctxApplied['applied']['amount'] ?? 0) : 0.0;
$ok(
    abs($appliedAmt - (float) $totalsApplied['offer_discount']) < 0.01,
    'UX: applied amount matches totals'
);

// Unlock when below min
$linesLow = [$line(1)];
$totalsLow = PricingService::totalsFromLines($linesLow, null);
$ok((float) ($totalsLow['offer_discount'] ?? 0) === 0.0, 'totals: no discount below min cart');
$ctxLow = CartAutomaticOfferService::forCart($linesLow, null, $totalsLow);
$ok(empty($ctxLow['applied']) && !empty($ctxLow['unlock']), 'UX: unlock hint below min');
$ok((float) ($ctxLow['unlock']['shortfall'] ?? 0) > 0, 'UX: positive shortfall');

// Variant offer — no eligible lines → no unlock
$postVar = $post;
$postVar['name'] = 'Phase3 variant only';
$postVar['scope'] = 'variant';
$postVar['target_id'] = (string) ($variantId + 99999);
$postVar['min_cart_value'] = '100';
$postVar['priority'] = '99';
OfferAdminService::save(null, $postVar);

$ctxWrongVar = CartAutomaticOfferService::forCart($linesLow, null, $totalsLow);
$ok(empty($ctxWrongVar['applied']), 'variant-only invalid target: no applied');
// Unlock should still be from store offer, not misleading variant-only
$ok(!empty($ctxLow['unlock']), 'unlock still from eligible store offer');

// Stack flag exposed on totals
$ok(array_key_exists('offer_stack_with_coupons', $totalsApplied), 'totals include offer_stack_with_coupons');
$ok(!empty($totalsApplied['offer_stack_with_coupons']), 'stack flag true for test offer');

$payload = CouponOfferService::cartAjaxPayload($totalsApplied, CouponOfferService::cartPageAjaxOptions());
$ok(array_key_exists('auto_offer_html', $payload), 'ajax payload includes auto_offer_html key');
$post['ends_at'] = (new DateTimeImmutable('+3 days', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d\TH:i');
$post['name'] = 'Phase3 store timed';
OfferAdminService::save(null, $post);
$totalsTimed = PricingService::totalsFromLines($linesApplied, null);
$ctxTimed = CartAutomaticOfferService::forCart($linesApplied, null, $totalsTimed);
$ok(!empty($ctxTimed['applied']['countdown_end_unix']), 'applied context includes countdown_end_unix when offer has ends_at');
ob_start();
$autoOfferCtx = $ctxTimed;
$totals = $totalsTimed;
$autoOfferCountdownInBlock = true;
require APNI_TOKRI_ROOT . '/includes/partials/cart-automatic-offer.php';
$htmlApplied = (string) ob_get_clean();
$ok(str_contains($htmlApplied, 'applied!'), 'partial renders applied confirmation');
$ok(str_contains($htmlApplied, 'data-cart-auto-applied-countdown-wrap'), 'partial renders applied countdown wrap');

// Empty cart → no render
$ctxEmpty = CartAutomaticOfferService::forCart([], null, PricingService::totalsFromLines([], null));
$ok(empty($ctxEmpty['render']), 'empty cart: no block');

// Private offer not in visible rows for unassigned customer
$customerId = (int) ($pdo->query('SELECT id FROM customers WHERE is_active = 1 LIMIT 1')->fetchColumn() ?: 0);
$customer2 = (int) ($pdo->query(
    'SELECT id FROM customers WHERE is_active = 1 AND id != ' . (int) max(0, $customerId) . ' LIMIT 1'
)->fetchColumn() ?: 0);
if ($customerId > 0 && $customer2 > 0) {
    $priv = $post;
    $priv['name'] = 'Phase3 private assigned';
    $priv['customer_mode'] = OfferAdminService::CUSTOMERS_SELECTED;
    $priv['customer_ids'] = [(string) $customerId];
    $priv['min_cart_value'] = '';
    $save = OfferAdminService::save(null, $priv);
    $privId = (int) ($save['id'] ?? 0);
    if ($privId > 0) {
        $guestVisible = array_column(OfferStorefront::visibleRows(null), 'id');
        $ok(!in_array($privId, $guestVisible, true), 'guest cannot see unassigned private offer');
        $otherVisible = array_column(OfferStorefront::visibleRows($customer2), 'id');
        $ok(!in_array($privId, $otherVisible, true), 'unassigned customer cannot see private offer');
        OfferRepository::deleteForAdmin($privId);
    }
}

echo $fail === 0 ? "\nAll Phase 3 cart automatic-offer checks passed.\n" : "\n{$fail} check(s) failed.\n";
exit($fail === 0 ? 0 : 1);