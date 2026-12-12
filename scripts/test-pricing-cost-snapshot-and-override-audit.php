<?php

declare(strict_types=1);

/**
 * Verification tests for:
 *  1. Smart Pricing — Historical Production Cost Snapshot & Admin Cost/Profitability
 *  2. Override Audit — Dynamic Settings & Inheritance
 *
 * CLI: php scripts/run-in-disposable-db.php scripts/test-pricing-cost-snapshot-and-override-audit.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "OK: {$label}\n";
    } else {
        $fail++;
        echo "FAIL: {$label}\n";
    }
}

function closeTo(?float $a, float $b, float $eps = 0.01, string $label = ''): void
{
    $cond = $a !== null && abs($a - $b) <= $eps;
    ok($cond, $label . ($cond ? '' : ' (got ' . var_export($a, true) . ', want ' . $b . ')'));
}

TestScriptSafety::assertDisposableDatabaseOrAbort();
Install::ensureConnection();
$pdo = Database::pdo();

// 1. Apply migration 1.73.0 and verify rollback + re-apply
$migSql = file_get_contents(APNI_TOKRI_ROOT . '/database/migrations/1.73.0_order_item_cost_snapshots.sql');
$rbSql = file_get_contents(APNI_TOKRI_ROOT . '/database/migrations/rollback/1.73.0_order_item_cost_snapshots_rollback.sql');
$pdo->exec((string) $migSql);
OrderCostSnapshotService::resetTableReadyCache();
ok(OrderCostSnapshotService::tableReady($pdo), 'Migration 1.73.0 creates order_item_cost_snapshots');

$pdo->exec((string) $rbSql);
OrderCostSnapshotService::resetTableReadyCache();
ok(!OrderCostSnapshotService::tableReady($pdo), 'Rollback 1.73.0 drops order_item_cost_snapshots');

$pdo->exec((string) $migSql);
OrderCostSnapshotService::resetTableReadyCache();
ok(OrderCostSnapshotService::tableReady($pdo), 'Re-apply Migration 1.73.0 succeeds idempotently');

// Clean pricing/test tables for deterministic assertions
$pdo->exec('DELETE FROM order_item_cost_snapshots');
$pdo->exec('DELETE FROM product_ingredients');
$pdo->exec('DELETE FROM variant_cost_settings');
$pdo->exec('DELETE FROM product_pricing_settings');
$pdo->exec('DELETE FROM category_pricing_settings');
$pdo->exec('DELETE FROM pricing_pack_defaults');
$pdo->exec('DELETE FROM raw_materials');

// 2. Configure dynamic global settings
$saveGlobal = PricingCostSettings::saveGlobals([
    'wastage_pct' => '12',
    'packaging_charge' => '8',
    'labour_rate' => '6',
    'labour_basis' => 'per_packet',
    'cutting_rate' => '0',
    'cutting_basis' => 'per_kg_purchased',
    'washing_rate' => '0',
    'washing_basis' => 'per_kg_finished',
    'utilities_rate' => '0',
    'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0',
    'other_basis' => 'per_packet',
]);
ok(!empty($saveGlobal['ok']), 'Global cost settings saved');
PricingMarginAdmin::saveGlobalMargin(['margin_pct' => '14']);

// Create category + products + variants + raw materials
$pdo->exec("INSERT INTO categories (name, slug, status) VALUES ('Audit Cat', 'audit-cat-test', 'active')");
$catId = (int) $pdo->lastInsertId();

PricingCostSettings::saveCategoryOverrides($catId, [
    'wastage_pct' => '20',
    'packaging_charge' => '',
    'margin_pct' => '18',
    'labour_rate' => '',
    'cutting_rate' => '',
    'washing_rate' => '',
    'utilities_rate' => '',
    'other_rate' => '',
]);

// Raw materials: Tomato ₹40/kg, Onion ₹30/kg
$pdo->exec("INSERT INTO raw_materials (code, name, name_key, purchase_unit, purchase_rate, is_active) VALUES
    ('RM_TOM', 'Tomato Test', 'tomato test', 'kg', 40.00, 1),
    ('RM_ONI', 'Onion Test', 'onion test', 'kg', 30.00, 1)");
$rowsM = $pdo->query("SELECT code, id FROM raw_materials WHERE code IN ('RM_TOM', 'RM_ONI')")->fetchAll(PDO::FETCH_KEY_PAIR);
$tomId = (int) ($rowsM['RM_TOM'] ?? 0);
$oniId = (int) ($rowsM['RM_ONI'] ?? 0);

// Product A: Single-material, inherits category wastage (20%), has 2 variants (250g & 500g)
$pdo->exec("INSERT INTO products (category_id, name, slug, status) VALUES ({$catId}, 'Single Veg Test', 'single-veg-test', 'published')");
$prodA = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active, sort_order) VALUES
    ({$prodA}, '250g Pack', 'SV-250', 45.00, 50, 1, 1),
    ({$prodA}, '500g Pack', 'SV-500', 85.00, 50, 1, 2)");
$vA250 = (int) $pdo->query("SELECT id FROM product_variants WHERE sku = 'SV-250'")->fetchColumn();
$vA500 = (int) $pdo->query("SELECT id FROM product_variants WHERE sku = 'SV-500'")->fetchColumn();

$pdo->exec("INSERT INTO variant_cost_settings (variant_id, qty, qty_unit, recipe_multiplier, packaging_charge, prep_charge, other_charge) VALUES
    ({$vA250}, 250, 'g', 1.0, 8.00, 0.00, 5.00),
    ({$vA500}, 500, 'g', 2.0, NULL, NULL, NULL)");
$pdo->exec("INSERT INTO product_ingredients (product_id, variant_scope, raw_material_id, qty, qty_unit, wastage_pct, sort_order) VALUES
    ({$prodA}, 0, {$tomId}, 250, 'g', NULL, 10)");

// Product B: Combo (Tomato + Onion), explicit 0% wastage at product level (0 vs 20% category)
$pdo->exec("INSERT INTO products (category_id, name, slug, status) VALUES ({$catId}, 'Combo Kit Test', 'combo-kit-test', 'published')");
$prodB = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active, sort_order) VALUES
    ({$prodB}, 'Regular Kit', 'CK-REG', 120.00, 30, 1, 1)");
$vB = (int) $pdo->query("SELECT id FROM product_variants WHERE sku = 'CK-REG'")->fetchColumn();
$pdo->exec("INSERT INTO variant_cost_settings (variant_id, qty, qty_unit, recipe_multiplier, packaging_charge, prep_charge, other_charge) VALUES
    ({$vB}, 500, 'g', 1.0, NULL, 2.00, NULL)");
$pdo->exec("INSERT INTO product_ingredients (product_id, variant_scope, raw_material_id, qty, qty_unit, wastage_pct, sort_order) VALUES
    ({$prodB}, 0, {$tomId}, 300, 'g', NULL, 10),
    ({$prodB}, 0, {$oniId}, 200, 'g', 10.00, 20)");
PricingCostSettings::saveProductOverrides($prodB, [
    'wastage_pct' => '0',
    'packaging_charge' => '',
    'margin_pct' => '18', // matches category 18% -> redundant!
    'labour_rate' => '',
    'cutting_rate' => '',
    'washing_rate' => '',
    'utilities_rate' => '',
    'other_rate' => '',
]);

// Product C: Unconfigured (no ingredients) -> missing/incomplete costing
$pdo->exec("INSERT INTO products (category_id, name, slug, status) VALUES ({$catId}, 'Unconfigured Test', 'unconfigured-test', 'published')");
$prodC = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO product_variants (product_id, name, sku, price, stock_qty, is_active, sort_order) VALUES
    ({$prodC}, '1kg', 'UC-1KG', 99.00, 20, 1, 1)");
$vC = (int) $pdo->query("SELECT id FROM product_variants WHERE sku = 'UC-1KG'")->fetchColumn();

// --- TEST PART 1: Override Audit ---
$audit = PricingOverrideAudit::collect($pdo);
$stdText = implode(' | ', $audit['standard']);
ok(str_contains($stdText, '12% (global)'), 'Override audit standard shows dynamic 12% global wastage');
ok(str_contains($stdText, '₹8.00/packet (global)'), 'Override audit standard shows dynamic ₹8.00 global packaging');
ok(str_contains($stdText, '14% (global)'), 'Override audit standard shows dynamic 14% global margin');
ok(str_contains($stdText, 'Audit Cat margin: 18% (category)'), 'Override audit standard shows dynamic category margin');

$foundVA250 = null;
$foundProdB = null;
$foundIngOni = null;
foreach ($audit['rows'] as $r) {
    if ($r['scope'] === 'variant' && (int) $r['variant_id'] === $vA250) {
        $foundVA250 = $r;
    }
    if ($r['scope'] === 'product' && (int) $r['product_id'] === $prodB) {
        $foundProdB = $r;
    }
    if ($r['scope'] === 'ingredient' && (int) $r['product_id'] === $prodB) {
        $foundIngOni = $r;
    }
}
ok($foundVA250 !== null, 'Override audit includes variant SV-250');
if ($foundVA250 !== null) {
    $byField = [];
    foreach ($foundVA250['notes'] as $n) {
        $byField[$n['field']] = $n;
    }
    ok(($byField['packaging_charge']['verdict'] ?? '') === 'redundant'
        && ($byField['packaging_charge']['inherited_source'] ?? '') === 'global',
        'Variant packaging ₹8.00 vs global ₹8.00 is redundant with source=global (not variant)');
    ok(($byField['prep_charge']['verdict'] ?? '') === 'redundant',
        'Variant explicit prep_charge ₹0.00 is redundant vs default ₹0.00');
    ok(($byField['other_charge']['verdict'] ?? '') === 'review',
        'Variant other_charge ₹5.00 is flagged review (not hardcoded redundant 5.0)');
}

ok($foundProdB !== null, 'Override audit includes product-level overrides for Combo Kit');
if ($foundProdB !== null) {
    $byField = [];
    foreach ($foundProdB['notes'] as $n) {
        $byField[$n['field']] = $n;
    }
    ok(($byField['wastage_pct']['verdict'] ?? '') === 'review'
        && ($byField['wastage_pct']['inherited_source'] ?? '') === 'category',
        'Product explicit 0% wastage vs 20% category is preserved as review (not treated as inherit)');
    ok(($byField['margin_pct']['verdict'] ?? '') === 'redundant'
        && ($byField['margin_pct']['inherited_source'] ?? '') === 'category',
        'Product 18% margin vs 18% category is redundant with source=category');
}

ok($foundIngOni !== null && ($foundIngOni['notes'][0]['verdict'] ?? '') === 'review'
    && ($foundIngOni['notes'][0]['inherited_source'] ?? '') === 'product',
    'Ingredient 10% wastage vs 0% product wastage is review with source=product');

// Change global packaging from ₹8 to ₹10 -> SV-250 packaging ₹8.00 should flip to review!
PricingCostSettings::saveGlobals([
    'wastage_pct' => '12',
    'packaging_charge' => '10',
    'labour_rate' => '6',
    'labour_basis' => 'per_packet',
    'cutting_rate' => '0',
    'cutting_basis' => 'per_kg_purchased',
    'washing_rate' => '0',
    'washing_basis' => 'per_kg_finished',
    'utilities_rate' => '0',
    'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0',
    'other_basis' => 'per_packet',
]);
$auditAfter = PricingOverrideAudit::collect($pdo);
$packVerdictAfter = '';
foreach ($auditAfter['rows'] as $r) {
    if ($r['scope'] === 'variant' && (int) $r['variant_id'] === $vA250) {
        foreach ($r['notes'] as $n) {
            if ($n['field'] === 'packaging_charge') {
                $packVerdictAfter = $n['verdict'];
            }
        }
    }
}
ok($packVerdictAfter === 'review', 'Changing global Cost Settings updates Override Audit verdict to review');

// --- TEST PART 2: Historical Production Cost Snapshot ---
// Expected costing for vA500 (500g = 2x base 250g = 0.5kg usable tomato, 20% cat wastage => 0.5 / 0.8 = 0.625kg * ₹40 = ₹25.00 raw)
// Processing: ₹6/packet labour = ₹6.00; Packaging: ₹10.00 global; Prep/Other: ₹0.00 -> Total/pack = ₹41.00
$calcA500 = PricingCalculator::forVariant($vA500);
ok(($calcA500['status'] ?? '') === 'ok', 'PricingCalculator ok for SV-500');
closeTo((float) $calcA500['raw_material_cost'], 25.00, 0.01, 'SV-500 raw material cost = ₹25.00');
closeTo((float) $calcA500['total_cost'], 41.00, 0.01, 'SV-500 total cost/pack = ₹41.00');

// Expected costing for vB (Combo): Tomato 0.3kg @ 0% wastage = ₹12.00; Onion 0.2kg @ 10% ing wastage = 0.2222kg * ₹30 = ₹6.6667 -> Raw = ₹18.6667
// Processing: ₹6.00; Packaging: ₹10.00; Prep: ₹2.00; Other: ₹0.00 -> Total/pack = ₹36.6667
$calcB = PricingCalculator::forVariant($vB);
ok(($calcB['status'] ?? '') === 'ok', 'PricingCalculator ok for Combo Kit');
closeTo((float) $calcB['total_cost'], 36.6667, 0.01, 'Combo Kit total cost/pack = ₹36.67');

// Create Order 1: SV-500 qty 3 (manually priced at ₹85) + Combo qty 2 (₹120), subtotal = 255 + 240 = 495, discount = 45, delivery = 30
$pdo->exec("INSERT INTO orders (order_number, order_source, status, subtotal, discount_total, offer_discount, coupon_discount, delivery_fee, grand_total, payment_status, placed_at)
    VALUES ('AT-TEST-COST-1', 'storefront', 'confirmed', 495.00, 45.00, 20.00, 25.00, 30.00, 480.00, 'paid', NOW())");
$order1 = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total) VALUES
    ({$order1}, {$vA500}, 'Single Veg Test', '500g Pack', 3, 85.00, 255.00),
    ({$order1}, {$vB}, 'Combo Kit Test', 'Regular Kit', 2, 120.00, 240.00)");

OrderCostSnapshotService::captureForOrder($pdo, $order1);
// Call again to simulate retry/webhook idempotency
OrderCostSnapshotService::captureForOrder($pdo, $order1);

$snapCount1 = (int) $pdo->query("SELECT COUNT(*) FROM order_item_cost_snapshots WHERE order_id = {$order1}")->fetchColumn();
ok($snapCount1 === 2, 'Order 1 has exactly 2 snapshots (no duplicates on retry)');

// Mutate raw material price (Tomato ₹40 -> ₹100) and global wastage (12% -> 50%) AFTER order creation
$pdo->exec("UPDATE raw_materials SET purchase_rate = 100.00 WHERE id = {$tomId}");
PricingCostSettings::saveGlobals([
    'wastage_pct' => '50',
    'packaging_charge' => '25',
    'labour_rate' => '6',
    'labour_basis' => 'per_packet',
    'cutting_rate' => '0',
    'cutting_basis' => 'per_kg_purchased',
    'washing_rate' => '0',
    'washing_basis' => 'per_kg_finished',
    'utilities_rate' => '0',
    'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0',
    'other_basis' => 'per_packet',
]);

// Verify snapshot remained immutable!
$o1Detail = AdminOrderService::findById($order1);
$cp1 = $o1Detail['cost_profitability'] ?? null;
ok($cp1 !== null && $cp1['availability'] === 'complete', 'Order 1 cost_profitability availability is complete');
$expectedCost1 = round(41.00 * 3 + 36.6667 * 2, 2); // 123.00 + 73.33 = 196.33
closeTo($cp1['recorded_production_cost'], $expectedCost1, 0.02, 'Order 1 snapshot cost unchanged after raw material rate hike');
closeTo($cp1['product_sales_amount'], 495.00, 0.01, 'Order 1 product_sales_amount = 495.00');
closeTo($cp1['applicable_product_discounts'], 45.00, 0.01, 'Order 1 applicable_product_discounts = 45.00');
closeTo($cp1['net_product_sales'], 450.00, 0.01, 'Order 1 net_product_sales = 450.00 (excludes ₹30 delivery)');
closeTo($cp1['gross_profit'], round(450.00 - $expectedCost1, 2), 0.02, 'Order 1 gross_profit = 253.67');
closeTo($cp1['gross_margin_pct'], round((450.00 - $expectedCost1) / 450.00 * 100, 2), 0.02, 'Order 1 gross_margin_pct = 56.37%');

// Order 2: Missing/incomplete costing (Unconfigured product) + Cancelled + Refunded
$pdo->exec("INSERT INTO orders (order_number, order_source, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at)
    VALUES ('AT-TEST-COST-2', 'storefront', 'cancelled', 99.00, 0.00, 20.00, 119.00, 'refunded', NOW())");
$order2 = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total) VALUES
    ({$order2}, {$vC}, 'Unconfigured Test', '1kg', 1, 99.00, 99.00)");
$pdo->exec("INSERT INTO payments (order_id, gateway, amount, amount_refunded_inr, currency, status) VALUES
    ({$order2}, 'cashfree', 119.00, 119.00, 'INR', 'captured')");
OrderCostSnapshotService::captureForOrder($pdo, $order2);

$snap2 = $pdo->query("SELECT * FROM order_item_cost_snapshots WHERE order_id = {$order2}")->fetch(PDO::FETCH_ASSOC);
ok($snap2 !== false && $snap2['cost_status'] === 'unavailable' && $snap2['total_cost'] === null,
    'Unconfigured product records cost_status=unavailable and NULL total_cost (never 0)');

$o2Detail = AdminOrderService::findById($order2);
$cp2 = $o2Detail['cost_profitability'];
ok($cp2['availability'] === 'unavailable' && $cp2['recorded_production_cost'] === null && $cp2['gross_profit'] === null,
    'Order 2 summary omits profit/cost when unavailable');
$lim2 = implode(' ', $cp2['limitations']);
ok(str_contains($lim2, 'without item-level allocation') && str_contains($lim2, 'cancelled'),
    'Order 2 displays refund allocation limitation and cancelled preservation note');

// Order 3: Legacy order without snapshots
$pdo->exec("INSERT INTO orders (order_number, order_source, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at)
    VALUES ('AT-TEST-COST-3', 'storefront', 'delivered', 85.00, 0.00, 0.00, 85.00, 'paid', NOW())");
$order3 = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total) VALUES
    ({$order3}, {$vA500}, 'Single Veg Test', '500g Pack', 1, 85.00, 85.00)");

$o3Detail = AdminOrderService::findById($order3);
$cp3 = $o3Detail['cost_profitability'];
ok($cp3['availability'] === 'legacy' && $cp3['recorded_production_cost'] === null && $cp3['gross_profit'] === null,
    'Legacy order without snapshots stays valid with availability=legacy and no fabricated cost');

// Order 4: Partial snapshot (1 available + 1 unavailable item) -> must NOT produce gross profit or margin
$pdo->exec("INSERT INTO orders (order_number, order_source, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at)
    VALUES ('AT-TEST-COST-4', 'admin_assisted', 'confirmed', 184.00, 0.00, 0.00, 184.00, 'paid', NOW())");
$order4 = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total) VALUES
    ({$order4}, {$vA500}, 'Single Veg Test', '500g Pack', 1, 85.00, 85.00),
    ({$order4}, {$vC}, 'Unconfigured Test', '1kg', 1, 99.00, 99.00)");
OrderCostSnapshotService::captureForOrder($pdo, $order4);
$o4Detail = AdminOrderService::findById($order4);
$cp4 = $o4Detail['cost_profitability'];
ok($cp4['availability'] === 'partial' && $cp4['gross_profit'] === null && $cp4['gross_margin_pct'] === null,
    'Partial snapshot order omits gross_profit and gross_margin_pct');

// Order 5: Reliable item-level refund via refund_request_items
$pdo->exec("INSERT INTO customers (name, mobile, email) VALUES ('Refund Test Cust', '9999988888', 'reftest@example.com')");
$custId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO orders (order_number, order_source, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, placed_at)
    VALUES ('AT-TEST-COST-5', 'subscription', {$custId}, 'partially_refunded', 200.00, 20.00, 0.00, 180.00, 'partially_refunded', NOW())");
$order5 = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total) VALUES
    ({$order5}, {$vA500}, 'Single Veg Test', '500g Pack', 2, 100.00, 200.00)");
$oi5 = (int) $pdo->lastInsertId();
OrderCostSnapshotService::captureForOrder($pdo, $order5);
$pdo->exec("INSERT INTO payments (order_id, gateway, amount, amount_refunded_inr, currency, status) VALUES
    ({$order5}, 'razorpay', 180.00, 50.00, 'INR', 'captured')");
$pdo->exec("INSERT INTO refund_requests (request_number, customer_id, order_id, reason_code, status, approved_amount_inr)
    VALUES ('RR-TEST-5', {$custId}, {$order5}, 'damaged', 'refunded', 50.00)");
$rr5 = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO refund_request_items (refund_request_id, order_item_id, quantity, amount_inr)
    VALUES ({$rr5}, {$oi5}, 1, 50.00)");
$o5Detail = AdminOrderService::findById($order5);
$cp5 = $o5Detail['cost_profitability'];
closeTo($cp5['product_refunds_allocated'], 50.00, 0.01, 'Order 5 uses reliable item-level refund allocation = 50.00');
closeTo($cp5['net_product_sales'], 130.00, 0.01, 'Order 5 net_product_sales deducts discount (20) and item refund (50) = 130.00');
ok($cp5['limitations'] === [], 'Order 5 has no refund-allocation limitation when fully allocated via refund_request_items');

// Unexpected capture failure logs order ID and error details without throwing
$tmpErrLog = tempnam(sys_get_temp_dir(), 'oics_log_');
$prevErrLog = ini_set('error_log', (string) $tmpErrLog);
$brokenPdo = new class extends PDO {
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        throw new RuntimeException('Simulated DB failure for log test');
    }
};
OrderCostSnapshotService::captureForOrder($brokenPdo, 987654);
ini_set('error_log', (string) $prevErrLog);
$logContents = (string) file_get_contents((string) $tmpErrLog);
@unlink((string) $tmpErrLog);
ok(str_contains($logContents, '987654') && str_contains($logContents, 'Simulated DB failure'),
    'Unexpected capture failure is logged with order ID and error details');

echo "\nSUMMARY: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
