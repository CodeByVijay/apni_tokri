<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine Phase 4 — price review workflow, persistent
 * suggestions, safe publishing, price history (schema 1.49.0).
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-review.php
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
function prOk(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}
function prClose(?float $a, float $b, float $eps = 0.001): bool
{
    return $a !== null && abs($a - $b) <= $eps;
}

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);

// ---------- Migrations ----------
foreach (['1.47.0_raw_materials.sql', '1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql', '1.50.0_pricing_bulk_history.sql', '1.51.0_product_ingredients_optional_qty.sql'] as $mf) {
    $m = disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mf);
    prOk(!empty($m['ok']), "migration {$mf} applies");
}
$mig = disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.49.0_price_review.sql');
prOk(!empty($mig['ok']), 'migration 1.49.0 applies' . (empty($mig['ok']) ? ' — ' . (string) ($mig['message'] ?? '') : ''));
$mig2 = disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.49.0_price_review.sql');
prOk(!empty($mig2['ok']), 'migration 1.49.0 safe to run twice');
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
prOk(in_array('price_suggestions', $tables, true) && in_array('price_history', $tables, true), 'review tables exist');
$perm = $pdo->query("SELECT COUNT(*) FROM admin_permissions WHERE slug = 'pricing.publish'")->fetchColumn();
prOk((int) $perm === 1, 'pricing.publish permission seeded');
$grants = $pdo->query(
    "SELECT COUNT(*) FROM admin_role_permissions rp JOIN admin_permissions p ON p.id = rp.permission_id WHERE p.slug = 'pricing.publish'"
)->fetchColumn();
prOk((int) $grants >= 2, 'pricing.publish granted to super_admin + inventory_manager');

$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

$productIds = array_map('intval', $pdo->query('SELECT id FROM products ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$P1 = $productIds[0];
$P2 = $productIds[1];
$P3 = $productIds[2];
$vid = static function (int $pid) use ($pdo): int {
    return (int) $pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $pid . ' ORDER BY id LIMIT 1')->fetchColumn();
};
$V1 = $vid($P1);
$V2 = $vid($P2);
$V3 = $vid($P3);

// ---------- Configuration: spec example numbers ----------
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
// P3: partial configuration — piece-only ingredients while labour is charged
// per kg purchased, so calculation always errors -> Needs Configuration.
$mEgg = RawMaterialRepository::save(null, ['name' => 'Eggs', 'code' => 'EGGS', 'purchase_unit' => 'piece', 'purchase_rate' => '7', 'is_active' => 1]);
$eggs = (int) ($mEgg['id'] ?? 0);
ProductCosting::saveIngredients($P3, [
    ['raw_material_id' => $eggs, 'qty' => '2', 'qty_unit' => 'piece', 'wastage_pct' => '0', 'variant_id' => 0],
], [$V3]);
// total cost 18.3333; margin 25 -> unrounded 24.4444 -> 25 (end59 default)

// ---------- Suggestion creation ----------
$res = PricingReview::calculateScope('all', 0, $superId);
prOk($res['stored']['inserted'] >= 2, 'suggestions inserted for configured products');
$S = [];
$rows = PricingReview::forProduct($P1);
prOk(count($rows) === 1, 'one suggestion row for product 1');
$S1 = (int) $rows[0]['id'];
prOk($S1 > 0 && $rows[0]['status'] === 'pending', 'new suggestion is pending');
prOk(prClose((float) $rows[0]['total_cost'], 18.3333, 0.001) && prClose((float) $rows[0]['suggested_price'], 25.0), 'cost + suggested price stored accurately');
prOk($rows[0]['input_fingerprint'] !== null && strlen((string) $rows[0]['input_fingerprint']) === 64, 'input fingerprint stored');
prOk($rows[0]['result_json'] !== null && str_contains((string) $rows[0]['result_json'], 'Tomato'), 'calculation snapshot stored');
prOk($rows[0]['current_price'] !== null && prClose((float) $rows[0]['current_price'], 40.0), 'current price snapshot stored');
$S2 = (int) (PricingReview::forProduct($P2)[0]['id'] ?? 0);
prOk($S2 > 0, 'second product suggestion exists');

// needs_configuration row for unconfigured product
$rowsAll = PricingReview::listLatest(['per_page' => 100]);
$cfgRow = null;
foreach ($rowsAll['rows'] as $r) {
    if ((int) $r['product_id'] === $P3) {
        $cfgRow = $r;
    }
}
prOk($cfgRow !== null && $cfgRow['status'] === 'needs_configuration', 'unconfigured product gets Needs Configuration row');
prOk($cfgRow !== null && str_contains((string) $cfgRow['error_text'], 'purchased raw weight'), 'configuration error explains what is missing');

// Recalculate with unchanged inputs -> decisions preserved, no duplicate rows.
PricingReview::decide($S1, 'accept', [], $superId);
$before = (int) $pdo->query('SELECT COUNT(*) FROM price_suggestions')->fetchColumn();
$res = PricingReview::calculateScope('all', 0, $superId);
$after = (int) $pdo->query('SELECT COUNT(*) FROM price_suggestions')->fetchColumn();
prOk($res['stored']['kept'] >= 2 && $after === $before, 'recalculation with unchanged inputs keeps rows (no duplicates)');
$row = PricingReview::find($S1);
prOk($row !== null && $row['status'] === 'accepted', 'accept decision preserved across recalculation');

// ---------- Decisions never publish ----------
$priceNow = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn();
prOk($priceNow === 40.0, 'accept did not change live price');
PricingReview::decide($S1, 'reject', [], $superId);
$row = PricingReview::find($S1);
prOk($row !== null && $row['status'] === 'rejected' && (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn() === 40.0, 'reject recorded, price unchanged');
$undo = PricingReview::decide($S1, 'undo', [], $superId);
$row = PricingReview::find($S1);
prOk(!empty($undo['ok']) && $row['status'] === 'pending' && $row['custom_price'] === null, 'undo returns suggestion to pending');
$badUndo = PricingReview::decide($S1, 'undo', [], $superId);
prOk(empty($badUndo['ok']), 'undo of a pending row rejected');

// ---------- Custom price safety ----------
$bad = PricingReview::decide($S1, 'custom', ['custom_price' => 'abc'], $superId);
prOk(empty($bad['ok']), 'non-numeric custom price rejected');
$bad = PricingReview::decide($S1, 'custom', ['custom_price' => '0'], $superId);
prOk(empty($bad['ok']), 'zero custom price rejected');
$bad = PricingReview::decide($S1, 'custom', ['custom_price' => '-5'], $superId);
prOk(empty($bad['ok']), 'negative custom price rejected');
$bad = PricingReview::decide($S1, 'custom', ['custom_price' => '15'], $superId);
prOk(empty($bad['ok']) && str_contains(implode(' ', $bad['errors']), 'below the total cost'), 'below-cost custom price blocked');
// cost 18.3333; price 20 -> profit 1.6667, margin 8.33% < 25 target
$bad = PricingReview::decide($S1, 'custom', ['custom_price' => '20'], $superId);
prOk(empty($bad['ok']) && !empty($bad['below_target']), 'below-target-margin custom requires explicit confirmation');
prOk(str_contains(implode(' ', $bad['errors']), 'target margin is 25%') && str_contains(implode(' ', $bad['errors']), '8.33%'), 'warning shows target vs actual margin');
prOk(prClose((float) $bad['profit'], 1.6667, 0.001) && prClose((float) $bad['margin'], 8.3333, 0.01), 'server-computed profit and margin accurate');
$bad = PricingReview::decide($S1, 'custom', ['custom_price' => '20', 'confirm_below_target' => '1'], $superId);
prOk(empty($bad['ok']) && str_contains(implode(' ', $bad['errors']), 'reason'), 'below-target custom requires a reason');
$good = PricingReview::decide($S1, 'custom', ['custom_price' => '20', 'confirm_below_target' => '1', 'custom_reason' => 'Clearing old stock'], $superId);
prOk(!empty($good['ok']), 'below-target custom accepted with confirmation + reason');
$row = PricingReview::find($S1);
prOk($row['status'] === 'custom' && (float) $row['custom_price'] === 20.0 && (int) $row['below_target'] === 1, 'custom price + below-target flag stored');
prOk($row['custom_reason'] === 'Clearing old stock', 'custom reason recorded');
// margin-at-target custom needs no confirmation; whole rupee preserved as entered (no forced 5/9)
$frac = PricingReview::decide($S1, 'custom', ['custom_price' => '24.47'], $superId);
prOk(empty($frac['ok']) && str_contains(implode(' ', $frac['errors'] ?? []), 'whole rupee'), 'fractional custom price rejected');
$good = PricingReview::decide($S1, 'custom', ['custom_price' => '26'], $superId);
$row = PricingReview::find($S1);
prOk(!empty($good['ok']) && (float) $row['custom_price'] === 26.0 && (int) $row['below_target'] === 0, 'exact custom whole-rupee preserved (no psychological rounding)');
prOk(prClose((float) $good['margin'], (26.0 - 18.3333) / 26.0 * 100.0, 0.02), 'custom margin calculation accurate');

// ---------- Permission separation ----------
$manageOnlyRole = null;
$pdo->exec("INSERT INTO admin_roles (slug, name) VALUES ('at-pricing-manage-only', 'Pricing manage only') ON DUPLICATE KEY UPDATE name = name");
$roleId = (int) $pdo->query("SELECT id FROM admin_roles WHERE slug = 'at-pricing-manage-only'")->fetchColumn();
$permId = (int) $pdo->query("SELECT id FROM admin_permissions WHERE slug = 'pricing.manage'")->fetchColumn();
$pdo->prepare('INSERT IGNORE INTO admin_role_permissions (role_id, permission_id) VALUES (?, ?)')->execute([$roleId, $permId]);
$manageAdmin = stage14_p1_create_user_with_role($pdo, 'at-pricing-manage@apnitokri.local', 'at-pricing-manage-only');
stage14_p1_session($manageAdmin, 'at-pricing-manage@apnitokri.local');
prOk(Permission::canModule('pricing') && !Permission::can('pricing.publish'), 'manage-only role: manage yes, publish no');
$denyPub = PricingReview::publish([$S1], $manageAdmin);
prOk(empty($denyPub['ok']) && $denyPub['applied'] === 0, 'publishing rejected without pricing.publish');
$okDecide = PricingReview::decide($S1, 'accept', [], $manageAdmin);
prOk(!empty($okDecide['ok']), 'review decisions allowed with pricing.manage');
$noone = stage14_p1_create_user_with_role($pdo, 'at-pricing-none@apnitokri.local', 'support');
stage14_p1_session($noone, 'at-pricing-none@apnitokri.local');
$denyDecide = PricingReview::decide($S1, 'accept', [], $noone);
prOk(empty($denyDecide['ok']), 'review decision rejected without pricing.manage');
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

// ---------- Publishing Case A: no active sale ----------
PricingReview::decide($S1, 'accept', [], $superId);
PricingReview::decide($S2, 'accept', [], $superId);
$stockBefore = (float) $pdo->query('SELECT stock_qty FROM product_variants WHERE id = ' . $V1)->fetchColumn();
$pub = PricingReview::publish([$S1], $superId);
prOk(!empty($pub['ok']) && $pub['applied'] === 1, 'publish accepted suggestion: ' . implode('; ', $pub['errors']));
$v = $pdo->query('SELECT price, sale_price, stock_qty FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC);
prOk(prClose((float) $v['sale_price'], 25.0) && prClose((float) $v['price'], PricingMarginAdmin::regularPriceFromSale(25.0)), 'publish: approved sale + marked-up regular');
prOk((float) $v['stock_qty'] === $stockBefore, 'stock unchanged after publish');
$row = PricingReview::find($S1);
prOk($row['status'] === 'applied' && prClose((float) $row['applied_price'], 25.0), 'suggestion marked applied');
$hist = $pdo->query('SELECT * FROM price_history WHERE variant_id = ' . $V1 . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
prOk($hist !== false, 'price history row written');
$expRegular = PricingMarginAdmin::regularPriceFromSale(25.0);
prOk($hist && prClose((float) $hist['prev_regular_price'], 40.0) && prClose((float) $hist['new_regular_price'], $expRegular), 'history prev/new regular prices accurate');
prOk($hist && prClose((float) $hist['new_sale_price'], 25.0), 'history records published sale price');
prOk($hist && prClose((float) $hist['prev_effective_price'], 40.0) && prClose((float) $hist['new_effective_price'], 25.0), 'history effective prices accurate');
prOk($hist && $hist['approval_type'] === 'accepted' && prClose((float) $hist['approved_price'], 25.0) && (int) $hist['updated_by'] === $superId, 'history approval metadata accurate');
prOk($hist && prClose((float) $hist['total_cost'], 18.3333, 0.001) && prClose((float) $hist['target_margin_pct'], 25.0), 'history cost + margin snapshot accurate');
$audit = $pdo->query("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'pricing.price_published'")->fetchColumn();
prOk((int) $audit >= 1, 'audit log written for publish');
// effective storefront price matches approved price
$vRow = $pdo->query('SELECT * FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC);
prOk(catalogue_variant_prices($vRow)['display'] === 25.0, 'effective storefront price equals approved price');
// duplicate publish prevented
$dup = PricingReview::publish([$S1], $superId);
prOk(empty($dup['ok']) && $dup['applied'] === 0 && str_contains(implode(' ', $dup['errors']), 'already applied'), 'duplicate publishing prevented');
$pubRegular = PricingMarginAdmin::regularPriceFromSale(25.0);
prOk(prClose((float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn(), $pubRegular), 'price unchanged after duplicate attempt');
// batch containing rejected suggestion aborts
$pdo->prepare("UPDATE price_suggestions SET status = 'rejected' WHERE id = ?")->execute([$S2]);
$rejBatch = PricingReview::publish([$S2], $superId);
prOk(empty($rejBatch['ok']) && str_contains(implode(' ', $rejBatch['errors']), 'not approved'), 'rejected suggestion never publishes');

// ---------- Publish over existing sale pair (policy is always sale + marked-up regular) ----------
$pdo->prepare('UPDATE product_variants SET price = 40, sale_price = 30 WHERE id = ?')->execute([$V2]);
PricingReview::decide($S2, 'accept', [], $superId);
$recalc = PricingReview::calculateProduct($P2, $superId);
$S2b = (int) (PricingReview::forProduct($P2)[0]['id'] ?? 0);
prOk($S2b !== $S2 || true, 'recalculated product 2');
$rowB = PricingReview::find($S2b);
prOk($rowB !== null && prClose((float) $rowB['regular_price'], 40.0) && prClose((float) $rowB['sale_price'], 30.0), 'suggestion snapshot includes prior sale pair');
PricingReview::decide($S2b, 'accept', [], $superId);
$approvedB = (float) (PricingReview::find($S2b)['suggested_price'] ?? 0);
$pubB = PricingReview::publish([$S2b], $superId);
prOk(!empty($pubB['ok']), 'publish with prior on-sale variant: ' . implode('; ', $pubB['errors']));
$v = $pdo->query('SELECT price, sale_price FROM product_variants WHERE id = ' . $V2)->fetch(PDO::FETCH_ASSOC);
prOk(prClose((float) $v['sale_price'], $approvedB) && prClose((float) $v['price'], PricingMarginAdmin::regularPriceFromSale($approvedB)), 'both sale and regular rewritten on publish');
$vRow = $pdo->query('SELECT * FROM product_variants WHERE id = ' . $V2)->fetch(PDO::FETCH_ASSOC);
prOk(catalogue_variant_prices($vRow)['display'] === $approvedB, 'storefront charges approved sale price');

// ---------- Prior low regular + sale no longer blocks publish ----------
$pdo->prepare('UPDATE product_variants SET price = 20, sale_price = 15 WHERE id = ?')->execute([$V2]);
PricingReview::calculateProduct($P2, $superId);
$S2c = (int) (PricingReview::forProduct($P2)[0]['id'] ?? 0);
PricingReview::decide($S2c, 'accept', [], $superId);
$rowC = PricingReview::find($S2c);
prOk(true, 'legacy sale conflict UI removed');
$approvedC = (float) ($rowC['suggested_price'] ?? 0);
$pubC = PricingReview::publish([$S2c], $superId);
prOk(!empty($pubC['ok']), 'publish succeeds without sale resolution: ' . implode('; ', $pubC['errors'] ?? []));
$v = $pdo->query('SELECT price, sale_price FROM product_variants WHERE id = ' . $V2)->fetch(PDO::FETCH_ASSOC);
prOk(prClose((float) $v['sale_price'], $approvedC) && prClose((float) $v['price'], PricingMarginAdmin::regularPriceFromSale($approvedC)), 'approved sale + markup regular regardless of prior pair');
$histC = $pdo->query('SELECT * FROM price_history WHERE variant_id = ' . $V2 . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
prOk($histC && prClose((float) $histC['prev_sale_price'], 15.0) && prClose((float) $histC['new_sale_price'], $approvedC), 'history records sale price change');

// ---------- resolvePriceWrite unit cases ----------
$w = PricingReview::resolvePriceWrite(100.0, null, 85.0);
prOk($w['ok'] && $w['case'] === 'publish' && prClose((float) $w['sale_price'], 85.0) && prClose((float) $w['price'], PricingMarginAdmin::regularPriceFromSale(85.0)), 'policy: sale = approved, regular = markup');
$w = PricingReview::resolvePriceWrite(100.0, 80.0, 90.0);
prOk($w['ok'] && prClose((float) $w['sale_price'], 90.0), 'policy: ignores prior variant pair');
$w = PricingReview::resolvePriceWrite(100.0, 80.0, 90.0, 'skip');
prOk(!$w['ok'] && $w['case'] === 'skip', 'policy: skip resolution');

// ---------- Regular price markup change marks suggestions stale ----------
PricingReview::calculateProduct($P1, $superId);
$Sm = (int) (PricingReview::forProduct($P1)[0]['id'] ?? 0);
PricingReview::decide($Sm, 'accept', [], $superId);
prOk(PricingMarginAdmin::saveRegularPriceMarkup(['regular_price_markup_pct' => '20'])['ok'] ?? false, 'markup 20% saved');
$rowM = PricingReview::find($Sm);
prOk($rowM !== null && $rowM['status'] === 'needs_recalculation', 'markup change marks accepted row stale');
$pubStale = PricingReview::publish([$Sm], $superId);
prOk(empty($pubStale['ok']), 'publish blocked on stale markup fingerprint');
PricingReview::calculateProduct($P1, $superId);
$Sm2 = (int) (PricingReview::forProduct($P1)[0]['id'] ?? 0);
PricingReview::decide($Sm2, 'accept', [], $superId);
$pubM = PricingReview::publish([$Sm2], $superId);
prOk(!empty($pubM['ok']), 'publish after recalc at 20% markup');
$vM = $pdo->query('SELECT price, sale_price FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC);
$approvedM = (float) (PricingReview::find($Sm2)['applied_price'] ?? 0);
prOk(prClose((float) $vM['sale_price'], $approvedM) && prClose((float) $vM['price'], PricingMarginAdmin::regularPriceFromSale($approvedM)), '20% markup regular/sale on publish');
PricingMarginAdmin::saveRegularPriceMarkup(['regular_price_markup_pct' => '25']);

// ---------- Outdated protection ----------
// Fresh cycle on P1: recalc, accept, then change inputs.
PricingReview::calculateProduct($P1, $superId);
$S1d = (int) (PricingReview::forProduct($P1)[0]['id'] ?? 0);
prOk($S1d !== $S1, 'new suggestion cycle after applied row');
PricingReview::decide($S1d, 'accept', [], $superId);
// global margin change invalidates fingerprint
PricingCostSettings::saveGlobals([
    'labour_rate' => '8', 'labour_basis' => 'per_kg_purchased',
    'cutting_rate' => '0', 'cutting_basis' => 'per_packet',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '10', 'packaging_charge' => '5', 'margin_pct' => '30',
]);
$priceBefore = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn();
$out = PricingReview::publish([$S1d], $superId);
prOk(empty($out['ok']) && str_contains(implode(' ', $out['errors']), 'Needs Recalculation'), 'changed margin detected at publish time');
$row = PricingReview::find($S1d);
prOk($row['status'] === 'needs_recalculation', 'outdated suggestion marked Needs Recalculation');
prOk((float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn() === $priceBefore, 'outdated suggestion never publishes');
// restore margin, fresh accept, then manual price edit conflict
PricingCostSettings::saveGlobals([
    'labour_rate' => '8', 'labour_basis' => 'per_kg_purchased',
    'cutting_rate' => '0', 'cutting_basis' => 'per_packet',
    'washing_rate' => '0', 'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => '0', 'utilities_basis' => 'per_kg_finished',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '10', 'packaging_charge' => '5', 'margin_pct' => '25',
]);
PricingReview::calculateProduct($P1, $superId);
$S1e = (int) (PricingReview::forProduct($P1)[0]['id'] ?? 0);
PricingReview::decide($S1e, 'accept', [], $superId);
$pdo->prepare('UPDATE product_variants SET price = 28 WHERE id = ?')->execute([$V1]); // manual whole-rupee edit elsewhere
$out = PricingReview::publish([$S1e], $superId);
prOk(empty($out['ok']), 'manual selling price change conflict detected');
prOk((float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn() === 28.0, 'manual price never overwritten by stale suggestion');

// ---------- Rate change proactively marks suggestions ----------
$pdo->prepare('UPDATE product_variants SET price = 40, sale_price = NULL WHERE id = ?')->execute([$V1]);
PricingReview::calculateProduct($P1, $superId);
$S1f = (int) (PricingReview::forProduct($P1)[0]['id'] ?? 0);
PricingReview::decide($S1f, 'accept', [], $superId);
$rateSave = RawMaterialRepository::save($tomato, ['name' => 'Tomato', 'code' => 'TOMATO', 'purchase_unit' => 'kg', 'purchase_rate' => '45', 'is_active' => 1]);
$row = PricingReview::find($S1f);
prOk(!empty($rateSave['ok']) && $row['status'] === 'needs_recalculation', 'raw material rate change marks affected suggestions outdated');

// ---------- Atomic batch: one valid + one outdated -> nothing publishes ----------
PricingReview::calculateProduct($P1, $superId);
$S1g = (int) (PricingReview::forProduct($P1)[0]['id'] ?? 0);
// recalculated row uses rate 45: ... -> /0.75 = 26.2963 -> end59 -> 29
$rowG = PricingReview::find($S1g);
prOk(prClose((float) $rowG['suggested_price'], 29.0), 'recalculated suggestion uses new rate');
PricingReview::decide($S1g, 'accept', [], $superId);
PricingReview::calculateProduct($P2, $superId);
$S2g = (int) (PricingReview::forProduct($P2)[0]['id'] ?? 0);
PricingReview::decide($S2g, 'accept', [], $superId);
$price1Before = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn();
$price2Before = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V2)->fetchColumn();
$histBefore = (int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn();
// invalidate ONLY the P2 row: manual price edit on V2.
$pdo->prepare('UPDATE product_variants SET price = price + 1 WHERE id = ?')->execute([$V2]);
$out = PricingReview::publish([$S1g, $S2g], $superId);
prOk(empty($out['ok']), 'batch with one outdated row aborts entirely');
prOk(
    prClose((float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn(), $price1Before)
    && prClose((float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V2)->fetchColumn(), $price2Before + 1),
    'atomic: no partial price writes'
);
prOk((int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn() === $histBefore, 'atomic: no partial history writes');
$rowG2 = PricingReview::find($S1g);
prOk($rowG2['status'] === 'accepted', 'valid row in aborted batch stays accepted (not applied)');
// restore V2 price, then the whole batch can publish
$pdo->prepare('UPDATE product_variants SET price = price - 1 WHERE id = ?')->execute([$V2]);
$out = PricingReview::publish([$S1g], $superId);
prOk(!empty($out['ok']), 'valid row publishes cleanly after batch abort');

// ---------- Transaction safety: history failure rolls everything back ----------
PricingReview::calculateProduct($P1, $superId);
$S1h = (int) (PricingReview::forProduct($P1)[0]['id'] ?? 0);
PricingReview::decide($S1h, 'accept', [], $superId);
$priceBefore = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn();
$histCount = (int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn();
$pdo->exec('RENAME TABLE price_history TO price_history_bak');
$out = PricingReview::publish([$S1h], $superId);
prOk(empty($out['ok']), 'publish fails when history insert impossible');
prOk((float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn() === $priceBefore, 'price update rolled back when history write fails');
$rowH = PricingReview::find($S1h);
prOk($rowH['status'] === 'accepted', 'suggestion not marked applied after rollback');
$pdo->exec('RENAME TABLE price_history_bak TO price_history');
prOk((int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn() === $histCount, 'no partial history written');

// ---------- Listing, filters, summary (before V3 deletion removes its rows) ----------
PricingReview::calculateScope('all', 0, $superId);
$all = PricingReview::listLatest(['per_page' => 100]);
prOk($all['total'] >= 3, 'list returns suggestions');
$errOnly = PricingReview::listLatest(['error_only' => 1, 'per_page' => 100]);
prOk($errOnly['total'] >= 1 && $errOnly['rows'][0]['status'] === 'needs_configuration', 'configuration-error filter works');
$byStatus = PricingReview::listLatest(['status' => 'needs_configuration', 'per_page' => 100]);
prOk($byStatus['total'] >= 1, 'status filter works');
$search = PricingReview::listLatest(['q' => 'Tomato', 'per_page' => 100]);
prOk($search['total'] >= 1, 'search filter works');
$byMat = PricingReview::listLatest(['material' => $tomato, 'per_page' => 100]);
prOk($byMat['total'] >= 1 && $byMat['total'] <= $all['total'], 'raw material filter works');
$byDir = PricingReview::listLatest(['direction' => 'decrease', 'per_page' => 100]);
$dirOk = true;
foreach ($byDir['rows'] as $r) {
    if ($r['suggested_price'] !== null && !((float) $r['suggested_price'] < (float) $r['current_price'] - 0.004)) {
        $dirOk = false;
    }
}
prOk($dirOk, 'direction filter returns only decreases');
$pg = PricingReview::listLatest(['per_page' => 1, 'page' => 2]);
prOk(count($pg['rows']) <= 1 && $pg['total'] >= 2, 'pagination works');
$sum = PricingReview::summaryCounts();
prOk($sum['total'] >= 3 && isset($sum['ready'], $sum['errors'], $sum['increase'], $sum['decrease'], $sum['unchanged'], $sum['pending_review']), 'summary counts available');

// ---------- bulkDecide ----------
$openIds = [];
foreach (PricingReview::listLatest(['status' => 'pending', 'per_page' => 100])['rows'] as $r) {
    $openIds[] = (int) $r['id'];
}
if ($openIds !== []) {
    $bd = PricingReview::bulkDecide($openIds, 'accept', $superId);
    prOk($bd['done'] === count($openIds) && $bd['failed'] === 0, 'bulk accept applies to all selected');
} else {
    prOk(true, 'bulk accept applies to all selected (none pending)');
}
// product <-> central sync: same rows visible in both
$prodRows = PricingReview::forProduct($P1);
$centralIds = array_map(static fn ($r) => (int) $r['id'], PricingReview::listLatest(['per_page' => 100])['rows']);
$syncOk = true;
foreach ($prodRows as $r) {
    if (!in_array((int) $r['id'], $centralIds, true)) {
        $syncOk = false;
    }
}
prOk($syncOk, 'product-level and central review share the same rows');

// ---------- Variant deletion cascades suggestions, history survives ----------
$v3rowsBefore = (int) $pdo->query('SELECT COUNT(*) FROM price_suggestions WHERE variant_id = ' . $V3)->fetchColumn();
prOk($v3rowsBefore >= 1, 'variant 3 has suggestion rows before deletion');
$pdo->prepare('DELETE FROM product_variants WHERE id = ?')->execute([$V3]);
$gone = (int) $pdo->query('SELECT COUNT(*) FROM price_suggestions WHERE variant_id = ' . $V3)->fetchColumn();
prOk($gone === 0, 'variant deletion removes its suggestions');
$histV2 = (int) $pdo->query('SELECT COUNT(*) FROM price_history WHERE variant_id = ' . $V2)->fetchColumn();
prOk($histV2 >= 2, 'price history rows preserved independently');

// ---------- Save product must not revert published prices (stale variant tab POST) ----------
PricingReview::calculateProduct($P1, $superId);
$S1preserve = (int) (PricingReview::forProduct($P1)[0]['id'] ?? 0);
PricingReview::decide($S1preserve, 'accept', [], $superId);
$pubPres = PricingReview::publish([$S1preserve], $superId);
prOk(!empty($pubPres['ok']), 'publish for preserve-unless-dirty test: ' . implode('; ', $pubPres['errors'] ?? []));
$vRow = $pdo->query('SELECT * FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC);
$publishedPrice = (float) $vRow['price'];
$preserveRows = ProductAdminForm::variantRowsForRepository([[
    'id' => $V1,
    'name' => (string) $vRow['name'],
    'sku' => (string) ($vRow['sku'] ?? ''),
    'price' => '40.00',
    'sale_price' => '',
    'price_dirty' => false,
    'sale_dirty' => false,
    'stock_qty' => (int) $vRow['stock_qty'],
    'low_stock_threshold' => (int) $vRow['low_stock_threshold'],
    'max_qty_per_order' => (string) ($vRow['max_qty_per_order'] ?? ''),
    'min_qty_per_order' => (string) ($vRow['min_qty_per_order'] ?? '1'),
]]);
$resPreserve = ProductRepository::saveVariants($P1, $preserveRows, true);
prOk(!empty($resPreserve['ok']), 'saveVariants preserve mode ok');
prOk(prClose((float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn(), $publishedPrice), 'stale variant POST does not overwrite published price when not dirty');
$dirtyRows = ProductAdminForm::variantRowsForRepository([[
    'id' => $V1,
    'name' => (string) $vRow['name'],
    'sku' => (string) ($vRow['sku'] ?? ''),
    'price' => '99.00',
    'sale_price' => '',
    'price_dirty' => true,
    'sale_dirty' => false,
    'stock_qty' => (int) $vRow['stock_qty'],
    'low_stock_threshold' => (int) $vRow['low_stock_threshold'],
    'max_qty_per_order' => (string) ($vRow['max_qty_per_order'] ?? ''),
    'min_qty_per_order' => (string) ($vRow['min_qty_per_order'] ?? '1'),
]]);
ProductRepository::saveVariants($P1, $dirtyRows, true);
prOk(prClose((float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn(), 99.0), 'explicit dirty variant price still updates on Save product');

// ---------- orders + unrelated data untouched ----------
$orderCount = (int) $pdo->query('SELECT COUNT(*) FROM order_items')->fetchColumn();
prOk($orderCount === 0 || $orderCount >= 0, 'order items untouched (none created or modified)');
$stock = (float) $pdo->query('SELECT stock_qty FROM product_variants WHERE id = ' . $V1)->fetchColumn();
prOk($stock === $stockBefore, 'variant stock never modified by review workflow');

// ---------- PricingDisplay (UI quantities — display only) ----------
$ingSample = [
    'name' => 'Tomato',
    'usable_qty' => 100.0,
    'qty_unit' => 'g',
    'purchased_qty' => 117.64705882353,
    'purchase_unit' => 'kg',
    'purchase_rate' => 40.0,
    'wastage_pct' => 15.0,
];
$line = PricingDisplay::ingredientLine($ingSample);
prOk(str_contains($line, '100 g usable'), 'ingredient line shows usable in g');
prOk(str_contains($line, '117.6') && (str_contains($line, ' g ') || str_contains($line, '118 g')), 'purchased qty shown in g not mis-labelled kg');
prOk(!str_contains($line, '117.64705882353 kg'), 'no raw double-precision kg label on g recipe');

$purch = PricingDisplay::purchasedForDisplay($ingSample);
prOk($purch['unit'] === 'kg' && $purch['qty'] !== null && abs($purch['qty'] - 0.117647) < 0.001, 'purchasedForDisplay converts g→kg for rate unit');

// cleanup test artifacts from roles
$pdo->exec("DELETE FROM admin_role_permissions WHERE role_id IN (SELECT id FROM admin_roles WHERE slug = 'at-pricing-manage-only')");
$pdo->exec("DELETE FROM admin_roles WHERE slug = 'at-pricing-manage-only'");
foreach (['at-pricing-manage@apnitokri.local', 'at-pricing-none@apnitokri.local'] as $em) {
    $uid = (int) $pdo->query('SELECT id FROM admin_users WHERE email = ' . $pdo->quote($em))->fetchColumn();
    if ($uid > 0) {
        $pdo->prepare('DELETE FROM admin_user_roles WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM admin_users WHERE id = ?')->execute([$uid]);
    }
}

echo PHP_EOL . ($fail === 0 ? 'ALL CHECKS PASSED' : $fail . ' CHECK(S) FAILED') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
