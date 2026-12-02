<?php

declare(strict_types=1);

/**
 * One-click product pricing workflow: accept valid pending suggestions and
 * publish them with already approved accepted/custom prices atomically.
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-accept-save-all.php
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
function oksa(bool $condition, string $label): void
{
    global $fail;
    echo ($condition ? 'OK' : 'FAIL') . ': ' . $label . PHP_EOL;
    if (!$condition) {
        ++$fail;
    }
}
function oksaClose(?float $actual, float $expected, float $eps = 0.001): bool
{
    return $actual !== null && abs($actual - $expected) <= $eps;
}

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);
foreach (['1.47.0_raw_materials.sql', '1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql', '1.50.0_pricing_bulk_history.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mf) {
    disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mf);
}
$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

$productIds = array_map('intval', $pdo->query('SELECT id FROM products ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$P1 = $productIds[0];
$P2 = $productIds[1];
$variantId = static function (int $pid) use ($pdo): int {
    return (int) $pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $pid . ' ORDER BY id LIMIT 1')->fetchColumn();
};
$insertVariant = static function (int $pid, string $name, string $sku, float $price = 40.0) use ($pdo): int {
    $pdo->prepare('INSERT INTO product_variants (product_id, name, sku, price, sale_price, stock_qty, is_active, sort_order) VALUES (?,?,?,?,NULL,10,1,99)')
        ->execute([$pid, $name, $sku, $price]);
    return (int) $pdo->lastInsertId();
};
$variantRow = static function (int $vid) use ($pdo): array {
    return $pdo->query('SELECT * FROM product_variants WHERE id = ' . $vid)->fetch(PDO::FETCH_ASSOC) ?: [];
};
$suggestionsByVariant = static function (int $pid): array {
    $out = [];
    foreach (PricingReview::forProduct($pid) as $row) {
        $out[(int) $row['variant_id']] = $row;
    }
    return $out;
};

// ---------- Shared costing fixture ----------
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

// ---------- Mixed eligible statuses + explicit skips ----------
$V1 = $variantId($P1);
$Vacc = $insertVariant($P1, 'Accepted pack', 'TMP-ASA-ACC');
$Vcust = $insertVariant($P1, 'Custom pack', 'TMP-ASA-CUSTOM');
$Vrej = $insertVariant($P1, 'Rejected pack', 'TMP-ASA-REJECT');
$Vstale = $insertVariant($P1, 'Stale pack', 'TMP-ASA-STALE');
$Vcfg = $insertVariant($P1, 'Invalid pack', 'TMP-ASA-CONFIG');
$Vapplied = $insertVariant($P1, 'Applied pack', 'TMP-ASA-APPLIED');
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $tomato, 'qty' => '250', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$V1]);
PricingReview::calculateProduct($P1, $superId);
$rows = $suggestionsByVariant($P1);
oksa(count($rows) === 7, 'calculated suggestions for all mixed-status fixture variants');

foreach ([$V1, $Vacc, $Vcust, $Vrej, $Vstale, $Vcfg, $Vapplied] as $vid) {
    oksa(isset($rows[$vid]), 'suggestion exists for fixture variant ' . $vid);
}
$Spending = (int) $rows[$V1]['id'];
$Saccepted = (int) $rows[$Vacc]['id'];
$Scustom = (int) $rows[$Vcust]['id'];
$Srejected = (int) $rows[$Vrej]['id'];
$Sstale = (int) $rows[$Vstale]['id'];
$Sconfig = (int) $rows[$Vcfg]['id'];
$Sapplied = (int) $rows[$Vapplied]['id'];

PricingReview::decide($Saccepted, 'accept', [], $superId);
$custom = PricingReview::decide($Scustom, 'custom', ['custom_price' => '26'], $superId);
oksa(!empty($custom['ok']), 'custom-approved fixture saved without bypassing validation');
PricingReview::decide($Srejected, 'reject', [], $superId);
$pdo->prepare("UPDATE price_suggestions SET status = 'needs_configuration' WHERE id = ?")->execute([$Sconfig]);
$pdo->prepare("UPDATE price_suggestions SET status = 'applied' WHERE id = ?")->execute([$Sapplied]);
// Make only the stale candidate outdated after its original calculation.
$pdo->prepare('UPDATE product_variants SET price = price + 1 WHERE id = ?')->execute([$Vstale]);

$before = [];
foreach ([$V1, $Vacc, $Vcust, $Vrej, $Vstale, $Vcfg, $Vapplied] as $vid) {
    $before[$vid] = $variantRow($vid);
}
$histBefore = (int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn();
$result = PricingReview::acceptAndPublishProduct($P1, $superId);
oksa(!empty($result['ok']), 'one-click accepts and publishes mixed eligible rows: ' . implode('; ', $result['errors'] ?? []));
oksa((int) $result['applied'] === 3 && (int) $result['accepted'] === 1 && (int) $result['eligible'] === 3, 'one-click counts pending auto-accept plus existing accepted/custom rows');
oksa((string) $result['message'] === '3 variant prices accepted and published successfully.', 'success message reports accepted/published count');
oksa(count($result['skipped']) === 4, 'rejected, stale, invalid and already applied rows are reported as skipped');
$skipReasons = [];
foreach ($result['skipped'] as $skip) {
    $skipReasons[(int) $skip['id']] = (string) $skip['reason'];
}
oksa(str_contains($skipReasons[$Srejected] ?? '', 'rejected'), 'skipped rejected row has explicit reason');
oksa(str_contains($skipReasons[$Sstale] ?? '', 'inputs changed'), 'skipped stale row has explicit reason');
oksa(str_contains($skipReasons[$Sconfig] ?? '', 'configuration'), 'skipped invalid row has explicit reason');
oksa(str_contains($skipReasons[$Sapplied] ?? '', 'already applied'), 'skipped applied row has explicit reason');

foreach ([$Spending, $Saccepted, $Scustom] as $sid) {
    $row = PricingReview::find($sid);
    oksa($row !== null && $row['status'] === 'applied' && $row['applied_price'] !== null, 'eligible suggestion marked applied: ' . $sid);
}
oksa(PricingReview::find($Srejected)['status'] === 'rejected', 'rejected suggestion remains rejected');
oksa(PricingReview::find($Sstale)['status'] === 'needs_recalculation', 'stale suggestion marked needs recalculation');
oksa(PricingReview::find($Sconfig)['status'] === 'needs_configuration', 'invalid suggestion remains needs configuration');
oksa(PricingReview::find($Sapplied)['status'] === 'applied', 'already applied suggestion remains applied');

$expectedSuggested = 25.0;
foreach ([$V1, $Vacc] as $vid) {
    $v = $variantRow($vid);
    oksa(oksaClose((float) $v['sale_price'], $expectedSuggested) && oksaClose((float) $v['price'], PricingMarginAdmin::regularPriceFromSale($expectedSuggested)), 'suggested sale + whole-rupee regular published for variant ' . $vid);
}
$vc = $variantRow($Vcust);
oksa(oksaClose((float) $vc['sale_price'], 26.0) && oksaClose((float) $vc['price'], PricingMarginAdmin::regularPriceFromSale(26.0)), 'approved custom sale + whole-rupee regular preserved and published');
foreach ([$Vrej, $Vstale, $Vcfg, $Vapplied] as $vid) {
    $v = $variantRow($vid);
    oksa(oksaClose((float) $v['price'], (float) $before[$vid]['price']) && (($v['sale_price'] === null && $before[$vid]['sale_price'] === null) || oksaClose((float) $v['sale_price'], (float) $before[$vid]['sale_price'])), 'skipped variant live price unchanged: ' . $vid);
}
$histAfter = (int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn();
oksa($histAfter - $histBefore === 3, 'exactly three price history rows written');
$auditCount = (int) $pdo->query("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'pricing.price_published'")->fetchColumn();
oksa($auditCount >= 3, 'audit records written for published prices');
$vStore = $variantRow($Vcust);
oksa(oksaClose((float) catalogue_variant_prices($vStore)['display'], 26.0), 'storefront effective price uses published custom sale price');

// Duplicate submission/call has no remaining eligible rows and writes no more history.
$dupHist = (int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn();
$dup = PricingReview::acceptAndPublishProduct($P1, $superId);
oksa(empty($dup['ok']) && (int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn() === $dupHist, 'duplicate one-click submission is a safe no-op');

// Cart uses the published effective price.
CatalogueGateway::reset();
$slug = (string) $pdo->query('SELECT slug FROM products WHERE id = ' . $P1)->fetchColumn();
$cart = CartService::add($slug, (string) $Vcust, 1);
oksa(!empty($cart['ok']), 'cart accepts published variant');
if (AppEnvironment::usePersistedStorefront()) {
    $unit = (float) ($pdo->query('SELECT ci.unit_price FROM cart_items ci ORDER BY ci.id DESC LIMIT 1')->fetchColumn() ?: 0);
    oksa(oksaClose($unit, 26.0), 'cart unit price matches published sale price');
}
$checkoutTotals = CartService::totals();
oksa(oksaClose((float) ($checkoutTotals['subtotal'] ?? 0), 26.0), 'checkout totals use published sale price');

// ---------- Atomic rollback: publication failure also rolls back acceptance ----------
$V2 = $variantId($P2);
$V2b = $insertVariant($P2, 'Rollback pack', 'TMP-ASA-ROLLBACK');
ProductCosting::saveIngredients($P2, [
    ['raw_material_id' => $tomato, 'qty' => '250', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$V2]);
PricingReview::calculateProduct($P2, $superId);
$rows2 = $suggestionsByVariant($P2);
$S2a = (int) $rows2[$V2]['id'];
$S2b = (int) $rows2[$V2b]['id'];
$p2aBefore = $variantRow($V2);
$p2bBefore = $variantRow($V2b);
$histBeforeRollback = (int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn();
$pdo->exec('RENAME TABLE price_history TO price_history_bak_accept_save_all');
$rollback = PricingReview::acceptAndPublishProduct($P2, $superId);
oksa(empty($rollback['ok']), 'one-click fails when price history write is impossible');
$pdo->exec('RENAME TABLE price_history_bak_accept_save_all TO price_history');
$v2After = $variantRow($V2);
$v2bAfter = $variantRow($V2b);
oksa(oksaClose((float) $v2After['price'], (float) $p2aBefore['price']) && oksaClose((float) $v2bAfter['price'], (float) $p2bBefore['price']), 'rollback leaves every variant price unchanged');
oksa(PricingReview::find($S2a)['status'] === 'pending' && PricingReview::find($S2b)['status'] === 'pending', 'rollback leaves pending rows unaccepted');
oksa((int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn() === $histBeforeRollback, 'rollback writes no partial price history');
$retry = PricingReview::acceptAndPublishProduct($P2, $superId);
oksa(!empty($retry['ok']) && (int) $retry['applied'] === 2, 'one-click retry succeeds after rollback cause is fixed');

// ---------- Permission separation ----------
$pdo->exec("INSERT INTO admin_roles (slug, name) VALUES ('at-asa-manage-only', 'ASA manage only') ON DUPLICATE KEY UPDATE name = name");
$roleId = (int) $pdo->query("SELECT id FROM admin_roles WHERE slug = 'at-asa-manage-only'")->fetchColumn();
$permId = (int) $pdo->query("SELECT id FROM admin_permissions WHERE slug = 'pricing.manage'")->fetchColumn();
$pdo->prepare('INSERT IGNORE INTO admin_role_permissions (role_id, permission_id) VALUES (?, ?)')->execute([$roleId, $permId]);
$manageAdmin = stage14_p1_create_user_with_role($pdo, 'at-asa-manage@apnitokri.local', 'at-asa-manage-only');
stage14_p1_session($manageAdmin, 'at-asa-manage@apnitokri.local');
$denied = PricingReview::acceptAndPublishProduct($P1, $manageAdmin);
oksa(empty($denied['ok']), 'one-click rejected without pricing.publish permission');
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

// Cleanup custom role fixture.
$pdo->exec("DELETE FROM admin_role_permissions WHERE role_id IN (SELECT id FROM admin_roles WHERE slug = 'at-asa-manage-only')");
$pdo->exec("DELETE FROM admin_roles WHERE slug = 'at-asa-manage-only'");
$uid = (int) $pdo->query("SELECT id FROM admin_users WHERE email = 'at-asa-manage@apnitokri.local'")->fetchColumn();
if ($uid > 0) {
    $pdo->prepare('DELETE FROM admin_user_roles WHERE user_id = ?')->execute([$uid]);
    $pdo->prepare('DELETE FROM admin_users WHERE id = ?')->execute([$uid]);
}

echo PHP_EOL . ($fail === 0 ? 'ALL CHECKS PASSED' : $fail . ' CHECK(S) FAILED') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
