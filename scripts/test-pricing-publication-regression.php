<?php

declare(strict_types=1);

/**
 * End-to-end regression: price publication + Save product must not clobber
 * published selling prices (preserve-unless-dirty).
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-publication-regression.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$fail = 0;
function prPubOk(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}
function prPubClose(?float $a, float $b, float $eps = 0.01): bool
{
    return $a !== null && abs($a - $b) <= $eps;
}

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);

foreach (['1.47.0_raw_materials.sql', '1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql', '1.50.0_pricing_bulk_history.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mf) {
    disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mf);
}

stage14_p1_session(
    (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0),
    'admin@apnitokri.local',
    'Super Admin'
);
$superId = (int) AdminAuth::id();
$productIds = array_map('intval', $pdo->query('SELECT id FROM products ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$P1 = $productIds[0];
$P2 = $productIds[1];
$vid = static function (int $pid) use ($pdo): int {
    return (int) $pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $pid . ' ORDER BY id LIMIT 1')->fetchColumn();
};
$V1 = $vid($P1);
$V2 = $vid($P2);
$latestSugForVariant = static function (int $productId, int $variantId) use ($pdo, $superId): int {
    PricingReview::calculateProduct($productId, $superId);
    foreach (PricingReview::forProduct($productId) as $rp) {
        if ((int) $rp['variant_id'] === $variantId) {
            return (int) $rp['id'];
        }
    }

    return 0;
};
$m1 = RawMaterialRepository::save(null, ['name' => 'Tomato', 'code' => 'TOMATO', 'purchase_unit' => 'kg', 'purchase_rate' => '40', 'is_active' => 1]);
$tomato = (int) ($m1['id'] ?? 0);
PricingCostSettings::saveGlobals([
    'labour_rate' => '8', 'labour_basis' => 'per_kg_purchased',
    'cutting_rate' => '0', 'cutting_basis' => 'per_packet',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '10', 'packaging_charge' => '5', 'margin_pct' => '25',
]);
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $tomato, 'qty' => '250', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$V1]);
ProductCosting::saveIngredients($P2, [
    ['raw_material_id' => $tomato, 'qty' => '250', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$V2]);

// --- Scenario 1 & 2: calculate → accept → publish → variants reflect DB ---
PricingReview::calculateProduct($P1, $superId);
$sug = PricingReview::forProduct($P1);
prPubOk($sug !== [], 'suggestions calculated');
$sid = (int) $sug[0]['id'];
PricingReview::decide($sid, 'accept', [], $superId);
$pub = PricingReview::publish([$sid], $superId);
prPubOk(!empty($pub['ok']), 'publish after accept: ' . implode('; ', $pub['errors'] ?? []));
$vAfter = $pdo->query('SELECT price, sale_price, stock_qty, sku FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC);
$row = PricingReview::find($sid);
prPubOk($row !== null && $row['status'] === 'applied', 'suggestion status applied');
$hist = (int) $pdo->query('SELECT COUNT(*) FROM price_history WHERE variant_id = ' . $V1 . ' AND suggestion_id = ' . $sid)->fetchColumn();
prPubOk($hist >= 1, 'price_history row for published variant');
$eff = catalogue_variant_prices($vAfter);
prPubOk(prPubClose((float) $eff['display'], (float) $row['applied_price']), 'storefront effective price matches applied');

// --- Scenario 3: Save product stale POST does not revert (preserve unless dirty) ---
$publishedRegular = (float) $vAfter['price'];
$stockBefore = (int) $vAfter['stock_qty'];
$skuBefore = (string) ($vAfter['sku'] ?? '');
$stale = ProductAdminForm::variantRowsForRepository([[
    'id' => $V1,
    'name' => '500 g',
    'sku' => $skuBefore,
    'price' => '99.99',
    'sale_price' => '',
    'price_dirty' => false,
    'sale_dirty' => false,
    'stock_qty' => $stockBefore,
    'low_stock_threshold' => 5,
    'max_qty_per_order' => '20',
    'min_qty_per_order' => '1',
]]);
ProductRepository::saveVariants($P1, $stale, true);
$v3 = $pdo->query('SELECT price, stock_qty, sku FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC);
prPubOk(prPubClose((float) $v3['price'], $publishedRegular), 'scenario 3: published price preserved on save without dirty flags');
prPubOk((int) $v3['stock_qty'] === $stockBefore && (string) $v3['sku'] === $skuBefore, 'scenario 8: stock and SKU unchanged when only stale prices posted');

// --- Scenario 4: manual regular edit with dirty flag ---
$manual = ProductAdminForm::variantRowsForRepository([[
    'id' => $V1,
    'name' => '500 g',
    'sku' => $skuBefore,
    'price' => '89',
    'sale_price' => '',
    'price_dirty' => true,
    'sale_dirty' => false,
    'stock_qty' => $stockBefore,
    'low_stock_threshold' => 5,
    'max_qty_per_order' => '20',
    'min_qty_per_order' => '1',
]]);
ProductRepository::saveVariants($P1, $manual, true);
prPubOk(prPubClose((float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn(), 89.0), 'scenario 4: intentional regular price edit saved');

// --- Scenario 5: manual sale edit ---
$saleEdit = ProductAdminForm::variantRowsForRepository([[
    'id' => $V1,
    'name' => '500 g',
    'sku' => $skuBefore,
    'price' => '89',
    'sale_price' => '79',
    'price_dirty' => false,
    'sale_dirty' => true,
    'stock_qty' => $stockBefore,
    'low_stock_threshold' => 5,
    'max_qty_per_order' => '20',
    'min_qty_per_order' => '1',
]]);
ProductRepository::saveVariants($P1, $saleEdit, true);
$v5 = $pdo->query('SELECT sale_price FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC);
prPubOk(prPubClose((float) $v5['sale_price'], 79.0), 'scenario 5: intentional sale price saved');
$saleClear = ProductAdminForm::variantRowsForRepository([[
    'id' => $V1,
    'name' => '500 g',
    'sku' => $skuBefore,
    'price' => '89',
    'sale_price' => '',
    'price_dirty' => false,
    'sale_dirty' => true,
    'stock_qty' => $stockBefore,
    'low_stock_threshold' => 5,
    'max_qty_per_order' => '20',
    'min_qty_per_order' => '1',
]]);
ProductRepository::saveVariants($P1, $saleClear, true);
prPubOk($pdo->query('SELECT sale_price FROM product_variants WHERE id = ' . $V1)->fetchColumn() === null, 'scenario 5: sale cleared when dirty field cleared');

// --- Scenario 6: new variant with prices ---
$newRow = ProductAdminForm::variantRowsForRepository([[
    'id' => '',
    'name' => '2 kg',
    'sku' => 'TMP-2KG',
    'price' => '120.00',
    'sale_price' => '110.00',
    'price_dirty' => true,
    'sale_dirty' => true,
    'stock_qty' => 3,
    'low_stock_threshold' => 1,
    'max_qty_per_order' => '5',
    'min_qty_per_order' => '1',
]]);
$existing = ProductRepository::variants($P1);
$allRows = array_merge(
    array_map(static function (array $ev): array {
        return [
            'id' => $ev['id'],
            'name' => $ev['name'],
            'sku' => $ev['sku'] ?? '',
            'price' => $ev['price'],
            'sale_price' => $ev['sale_price'] ?? '',
            'price_dirty' => false,
            'sale_dirty' => false,
            'stock_qty' => (int) $ev['stock_qty'],
            'low_stock_threshold' => (int) ($ev['low_stock_threshold'] ?? 5),
            'max_qty_per_order' => (string) ($ev['max_qty_per_order'] ?? '20'),
            'min_qty_per_order' => (string) ($ev['min_qty_per_order'] ?? '1'),
        ];
    }, $existing),
    [
        [
            'id' => '',
            'name' => '2 kg',
            'sku' => 'TMP-2KG',
            'price' => '120.00',
            'sale_price' => '110.00',
            'price_dirty' => true,
            'sale_dirty' => true,
            'stock_qty' => 3,
            'low_stock_threshold' => 1,
            'max_qty_per_order' => '5',
            'min_qty_per_order' => '1',
        ],
    ]
);
ProductRepository::saveVariants($P1, ProductAdminForm::variantRowsForRepository($allRows), true);
$vNew = $pdo->query("SELECT id, price, sale_price FROM product_variants WHERE product_id = {$P1} AND name = '2 kg' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
prPubOk($vNew !== false && prPubClose((float) $vNew['price'], 120.0) && prPubClose((float) $vNew['sale_price'], 110.0), 'scenario 6: new variant regular and sale saved');

// --- Scenario 7: dual-tab stale overwrite blocked after fresh publish ---
PricingReview::calculateProduct($P1, $superId);
$sug2 = PricingReview::forProduct($P1)[0] ?? null;
prPubOk($sug2 !== null, 'recalc for dual-tab simulation');
$sid2 = (int) $sug2['id'];
PricingReview::decide($sid2, 'accept', [], $superId);
PricingReview::publish([$sid2], $superId);
$live = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn();
ProductRepository::saveVariants($P1, $stale, true);
$still = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn();
prPubOk(abs($still - $live) < 0.01, 'scenario 7: stale tab save cannot revert published price');

// --- Scenario 9: publication writes sale = approved, regular = markup ---
$pdo->prepare('UPDATE product_variants SET price = 50, sale_price = NULL WHERE id = ?')->execute([$V2]);
$v2Sug = $latestSugForVariant($P2, $V2);
prPubOk($v2Sug > 0, 'V2 suggestion exists');
PricingReview::decide($v2Sug, 'accept', [], $superId);
$approvedA = (float) (PricingReview::find($v2Sug)['suggested_price'] ?? 0);
PricingReview::publish([$v2Sug], $superId);
$v2a = $pdo->query('SELECT price, sale_price FROM product_variants WHERE id = ' . $V2)->fetch(PDO::FETCH_ASSOC);
prPubOk(prPubClose((float) $v2a['sale_price'], $approvedA) && prPubClose((float) $v2a['price'], PricingMarginAdmin::regularPriceFromSale($approvedA)), 'no prior sale: both fields set on publish');

$pdo->prepare('UPDATE product_variants SET price = 100, sale_price = 80 WHERE id = ?')->execute([$V2]);
$v2Sug = $latestSugForVariant($P2, $V2);
prPubOk($v2Sug > 0, 'V2 suggestion with active sale');
PricingReview::decide($v2Sug, 'accept', [], $superId);
$approved = (float) (PricingReview::find($v2Sug)['suggested_price'] ?? 0);
prPubOk($approved > 0, 'approved price present');
PricingReview::publish([$v2Sug], $superId);
$v2b = $pdo->query('SELECT price, sale_price FROM product_variants WHERE id = ' . $V2)->fetch(PDO::FETCH_ASSOC);
prPubOk(prPubClose((float) $v2b['sale_price'], $approved) && prPubClose((float) $v2b['price'], PricingMarginAdmin::regularPriceFromSale($approved)), 'prior sale: both fields replaced');

$pdo->prepare('UPDATE product_variants SET price = 20, sale_price = 15 WHERE id = ?')->execute([$V2]);
$v2Sug = $latestSugForVariant($P2, $V2);
prPubOk($v2Sug > 0, 'V2 suggestion after low regular/sale');
PricingReview::decide($v2Sug, 'accept', [], $superId);
$approvedC = (float) (PricingReview::find($v2Sug)['suggested_price'] ?? 0);
$okPub = PricingReview::publish([$v2Sug], $superId);
prPubOk(!empty($okPub['ok']), 'publish without legacy conflict UI');
$v2c = $pdo->query('SELECT price, sale_price FROM product_variants WHERE id = ' . $V2)->fetch(PDO::FETCH_ASSOC);
prPubOk(prPubClose((float) $v2c['sale_price'], $approvedC) && (float) $v2c['price'] > (float) $v2c['sale_price'], 'regular above sale for genuine discount');

// --- Scenario 11: failed publish leaves accepted for retry ---
$priceBeforeFail = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn();
PricingCostSettings::saveProductOverrides($P1, ['margin_pct' => '24'], $superId);
$sidRetry = $latestSugForVariant($P1, $V1);
prPubOk($sidRetry > 0, 'scenario 11: fresh suggestion row for retry test');
PricingReview::decide($sidRetry, 'accept', [], $superId);
$pdo->exec('ALTER TABLE price_history RENAME TO price_history_bak_retry');
$failRetry = PricingReview::publish([$sidRetry], $superId);
prPubOk(empty($failRetry['ok']), 'scenario 11: publish fails when history unavailable');
$rowRetry = PricingReview::find($sidRetry);
prPubOk($rowRetry['status'] === 'accepted', 'scenario 11: suggestion stays accepted after failure');
prPubOk((float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn() === $priceBeforeFail, 'scenario 11: variant price untouched on failed publish');
$pdo->exec('ALTER TABLE price_history_bak_retry RENAME TO price_history');
$retryOk = PricingReview::publish([$sidRetry], $superId);
prPubOk(!empty($retryOk['ok']), 'scenario 11: retry publish succeeds without recalc');

// --- Scenario 10 (cart / storefront): add-to-cart uses published effective price ---
CatalogueGateway::reset();
$productSlug = (string) $pdo->query('SELECT slug FROM products WHERE id = ' . $P1)->fetchColumn();
$vRowStore = $pdo->query('SELECT * FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC);
$expectedDisplay = (float) catalogue_variant_prices($vRowStore)['display'];
$cartRes = CartService::add($productSlug, (string) $V1, 1);
prPubOk(!empty($cartRes['ok']), 'cart add after publish: ' . (string) ($cartRes['message'] ?? 'ok'));
if (AppEnvironment::usePersistedStorefront()) {
    $unitInCart = (float) ($pdo->query(
        'SELECT ci.unit_price FROM cart_items ci ORDER BY ci.id DESC LIMIT 1'
    )->fetchColumn() ?: 0);
    prPubOk(prPubClose($unitInCart, $expectedDisplay), 'cart unit_price matches storefront effective price');
} else {
    prPubOk($expectedDisplay > 0, 'storefront effective price available for session cart backend');
}

$evidenceDir = $root . '/docs/pricing-acceptance/price-publication-regression';
if (!is_dir($evidenceDir)) {
    mkdir($evidenceDir, 0755, true);
}
$beforeSnap = [
    'note' => 'Fixture default variant price before first publish in this script',
    'v1_price_at_start' => 40.0,
];
file_put_contents($evidenceDir . '/db-before-regression.json', json_encode($beforeSnap, JSON_PRETTY_PRINT));
$snap = [
    'generated_at' => gmdate('c'),
    'v1' => $pdo->query('SELECT id, price, sale_price, stock_qty, sku, sort_order FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC),
    'history_v1' => $pdo->query('SELECT id, new_regular_price, new_sale_price, new_effective_price, approval_type FROM price_history WHERE variant_id = ' . $V1 . ' ORDER BY id DESC LIMIT 3')->fetchAll(PDO::FETCH_ASSOC),
];
file_put_contents($evidenceDir . '/db-after-regression.json', json_encode($snap, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

echo PHP_EOL . ($fail === 0 ? 'ALL CHECKS PASSED' : $fail . ' CHECK(S) FAILED') . PHP_EOL;
exit($fail === 0 ? 0 : 1);