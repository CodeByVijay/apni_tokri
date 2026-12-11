<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine Phase 5 — daily purchase rates, manual bulk updates,
 * CSV import/export, import + rate history, affected-product calculation,
 * selling price history, restore old price (schema 1.50.0).
 *
 * CLI: php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-bulk-history.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';
require_once __DIR__ . '/lib/test_script_safety.php';

$bhPass = 0;
$bhFail = 0;
function bhOk(bool $cond, string $label): void
{
    global $bhPass, $bhFail;
    if ($cond) {
        $bhPass++;
        echo "OK: {$label}\n";
    } else {
        $bhFail++;
        echo "FAIL: {$label}\n";
    }
}
function bhClose(?float $a, float $b, float $eps = 0.001): bool
{
    return $a !== null && abs($a - $b) <= $eps;
}

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$root = dirname(__DIR__);

// ---------- Migrations ----------
foreach (['1.47.0_raw_materials.sql', '1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql'] as $mf) {
    $m = disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/' . $mf);
    bhOk(!empty($m['ok']), "migration {$mf} applies");
}
$mig = disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.50.0_pricing_bulk_history.sql');
bhOk(!empty($mig['ok']), 'migration 1.50.0 applies' . (empty($mig['ok']) ? ' — ' . (string) ($mig['message'] ?? '') : ''));
$mig2 = disposable_apply_migration_file($pdo, $dbName, $root . '/database/migrations/1.50.0_pricing_bulk_history.sql');
bhOk(!empty($mig2['ok']), 'migration 1.50.0 safe to run twice');
$cols = $pdo->query('SHOW COLUMNS FROM raw_material_rates')->fetchAll(PDO::FETCH_COLUMN);
bhOk(in_array('source', $cols, true) && in_array('import_id', $cols, true), 'rate source/import columns exist');
$phCols = $pdo->query('SHOW COLUMNS FROM price_history')->fetchAll(PDO::FETCH_COLUMN);
bhOk(in_array('restored_from_history_id', $phCols, true), 'restoration reference column exists');
bhOk(in_array('pricing_imports', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true), 'pricing_imports table exists');

$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

$productIds = array_map('intval', $pdo->query('SELECT id FROM products ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$P1 = $productIds[0];
$P2 = $productIds[1];
$V1 = (int) $pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $P1 . ' ORDER BY id LIMIT 1')->fetchColumn();
$V2 = (int) $pdo->query('SELECT id FROM product_variants WHERE product_id = ' . $P2 . ' ORDER BY id LIMIT 1')->fetchColumn();

// ---------- Fixtures: materials + configuration ----------
$mOnion = RawMaterialRepository::save(null, ['name' => 'Onion', 'code' => 'ONION', 'purchase_unit' => 'kg', 'purchase_rate' => '30', 'is_active' => 1]);
$onion = (int) $mOnion['id'];
$mTomato = RawMaterialRepository::save(null, ['name' => 'Tomato', 'code' => 'TOMATO', 'purchase_unit' => 'kg', 'purchase_rate' => '40', 'is_active' => 1]);
$tomato = (int) $mTomato['id'];
$mBhindi = RawMaterialRepository::save(null, ['name' => 'Bhindi', 'code' => 'BHINDI', 'purchase_unit' => 'kg', 'purchase_rate' => '50', 'is_active' => 1]);
$bhindi = (int) $mBhindi['id'];
$mInact = RawMaterialRepository::save(null, ['name' => 'Old Spice', 'code' => 'OLDSPICE', 'purchase_unit' => 'kg', 'purchase_rate' => '60', 'is_active' => 0]);
$inactive = (int) $mInact['id'];

PricingCostSettings::saveGlobals([
    'labour_rate' => '0', 'labour_basis' => 'per_packet',
    'cutting_rate' => '0', 'cutting_basis' => 'per_packet',
    'washing_rate' => '0', 'washing_basis' => 'per_packet',
    'utilities_rate' => '0', 'utilities_basis' => 'per_packet',
    'other_rate' => '0', 'other_basis' => 'per_packet',
    'wastage_pct' => '0', 'packaging_charge' => '0', 'margin_pct' => '20',
]);
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $onion, 'qty' => '200', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$V1]);
ProductCosting::saveIngredients($P2, [
    ['raw_material_id' => $tomato, 'qty' => '200', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$V2]);

// cost P1: 0.2kg × 30 = 6.00; margin 20% → 7.5 → 7.90 end90. price snapshot 40.00 (P1V1 price)

// ---------- Manual bulk rate updates ----------
$rates = [$onion => 35.0, $tomato => 32.0];
$expected = [$onion => 30.0, $tomato => 40.0];
$save = PricingRateUpdates::bulkSave($rates, $expected, $superId, 'manual');
bhOk(!empty($save['ok']) && $save['updated'] === 2, 'manual bulk save updates both rates');
$liveOnion = (float) $pdo->query('SELECT purchase_rate FROM raw_materials WHERE id = ' . $onion)->fetchColumn();
$liveTomato = (float) $pdo->query('SELECT purchase_rate FROM raw_materials WHERE id = ' . $tomato)->fetchColumn();
bhOk(bhClose($liveOnion, 35.0) && bhClose($liveTomato, 32.0), 'live rates updated');
$histRows = $pdo->query('SELECT * FROM raw_material_rates WHERE raw_material_id = ' . $onion . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$last = end($histRows);
bhOk(bhClose((float) $last['previous_rate'], 30.0) && bhClose((float) $last['new_rate'], 35.0) && $last['source'] === 'manual', 'rate history row with manual source');

// Unchanged rate → nothing written
$before = (int) $pdo->query('SELECT COUNT(*) FROM raw_material_rates')->fetchColumn();
$noop = PricingRateUpdates::bulkSave([$onion => 35.0], [$onion => 35.0], $superId, 'manual');
bhOk(!empty($noop['ok']) && $noop['updated'] === 0, 'unchanged rate is a no-op');
bhOk((int) $pdo->query('SELECT COUNT(*) FROM raw_material_rates')->fetchColumn() === $before, 'no-op writes no history');

// Invalid rate rejected before any write
$bad = PricingRateUpdates::validateRateValue('abc');
bhOk($bad['rate'] === null && $bad['error'] !== null, 'non-numeric rate rejected');
$neg = PricingRateUpdates::validateRateValue('-5');
bhOk($neg['rate'] === null, 'negative rate rejected');
$blank = PricingRateUpdates::validateRateValue('');
bhOk($blank['rate'] === null, 'blank rate rejected (never coerced to zero)');

// Stale protection: expected rate mismatch aborts the whole batch
$histBefore = (int) $pdo->query('SELECT COUNT(*) FROM raw_material_rates')->fetchColumn();
$stale = PricingRateUpdates::bulkSave([$onion => 38.0, $tomato => 28.0], [$onion => 30.0, $tomato => 40.0], $superId, 'manual');
bhOk(empty($stale['ok']) && $stale['conflicts'] !== [], 'stale expected rates block the batch');
$stillOnion = (float) $pdo->query('SELECT purchase_rate FROM raw_materials WHERE id = ' . $onion)->fetchColumn();
bhOk(bhClose($stillOnion, 35.0), 'stale batch rolled back — onion unchanged');
bhOk((int) $pdo->query('SELECT COUNT(*) FROM raw_material_rates')->fetchColumn() === $histBefore, 'stale batch wrote no history (atomic)');

// Unknown material aborts batch atomically
$unk = PricingRateUpdates::bulkSave([$onion => 36.0, 99999 => 10.0], [$onion => 35.0, 99999 => 10.0], $superId, 'manual');
bhOk(empty($unk['ok']), 'unknown material aborts batch');
bhOk(bhClose((float) $pdo->query('SELECT purchase_rate FROM raw_materials WHERE id = ' . $onion)->fetchColumn(), 35.0), 'atomic rollback on unknown material');

// ---------- Outdated suggestion marking on rate change ----------
PricingReview::calculateScope('all', 0, $superId);
$row1 = PricingReview::forProduct($P1)[0] ?? null;
bhOk($row1 !== null && $row1['status'] === 'pending', 'suggestion pending before rate change');
PricingReview::decide((int) $row1['id'], 'accept', [], $superId);
PricingRateUpdates::bulkSave([$onion => 36.0], [$onion => 35.0], $superId, 'manual');
$after = PricingReview::find((int) $row1['id']);
bhOk((string) $after['status'] === 'needs_recalculation', 'accepted suggestion marked outdated after rate change');

// ---------- CSV export correctness ----------
$materials = RawMaterialRepository::listAll();
$expRows = PricingRateUpdates::exportRows($materials);
$onionRow = null;
foreach ($expRows as $er) {
    if ($er[0] === 'ONION') {
        $onionRow = $er;
    }
}
bhOk(PricingRateUpdates::REQUIRED_HEADERS === ['raw_material_code', 'raw_material_name', 'purchase_unit', 'current_rate', 'new_rate'], 'CSV export headers match spec');
bhOk($onionRow !== null && $onionRow[1] === 'Onion' && $onionRow[2] === 'kg' && $onionRow[3] === '36.00' && $onionRow[4] === '', 'CSV export rows use code+unit+current rate with blank new_rate');

// Formula injection protection (unit-level on the shared helper)
bhOk(ReportCsvExport::sanitizeCell('=cmd') === "'=cmd", 'CSV formula injection escaped');

// ---------- CSV import parsing + validation ----------
function bhCsv(array $lines): string
{
    $path = tempnam(sys_get_temp_dir(), 'bhcsv') . '.csv';
    file_put_contents($path, implode("\r\n", $lines) . "\r\n");
    return $path;
}
$header = 'raw_material_code,raw_material_name,purchase_unit,current_rate,new_rate';

// BOM + quoted values
$p1 = bhCsv(["\xEF\xBB\xBF" . $header, 'ONION,"Onion",kg,36.00,38.00', 'TOMATO,Tomato,kg,32.00,']);
$parsed = PricingRateUpdates::parseCsvFile($p1);
bhOk(!empty($parsed['ok']) && count($parsed['rows']) === 2, 'CSV parses BOM + quoted values');
$val = PricingRateUpdates::validateImportRows($parsed['rows']);
bhOk(!$val['blocked'] && $val['counts']['changed'] === 1 && $val['counts']['blank'] === 1, 'changed + blank rows counted');
bhOk($val['rows'][0]['status'] === 'changed' && bhClose((float) $val['rows'][0]['imported_rate'], 38.0), 'valid changed row parsed');

// unknown code blocked
$p2 = bhCsv([$header, 'NOSUCH,Nope,kg,10.00,12.00']);
$v2 = PricingRateUpdates::validateImportRows(PricingRateUpdates::parseCsvFile($p2)['rows']);
bhOk($v2['blocked'] && str_contains($v2['rows'][0]['reason'], 'Unknown raw material code'), 'unknown code blocked with reason');

// duplicate code
$p3 = bhCsv([$header, 'ONION,Onion,kg,36.00,38.00', 'ONION,Onion,kg,36.00,39.00']);
$v3 = PricingRateUpdates::validateImportRows(PricingRateUpdates::parseCsvFile($p3)['rows']);
bhOk($v3['blocked'] && str_contains($v3['rows'][1]['reason'], 'Duplicate'), 'duplicate code rejected');

// unit mismatch
$p4 = bhCsv([$header, 'ONION,Onion,g,36.00,38.00']);
$v4 = PricingRateUpdates::validateImportRows(PricingRateUpdates::parseCsvFile($p4)['rows']);
bhOk($v4['blocked'] && str_contains($v4['rows'][0]['reason'], 'unit does not match'), 'unit mismatch rejected');

// inactive material
$p5 = bhCsv([$header, 'OLDSPICE,Old Spice,kg,60.00,65.00']);
$v5 = PricingRateUpdates::validateImportRows(PricingRateUpdates::parseCsvFile($p5)['rows']);
bhOk($v5['blocked'] && str_contains($v5['rows'][0]['reason'], 'inactive'), 'inactive material rejected');

// invalid rate
$p6 = bhCsv([$header, 'ONION,Onion,kg,36.00,abc']);
$v6 = PricingRateUpdates::validateImportRows(PricingRateUpdates::parseCsvFile($p6)['rows']);
bhOk($v6['blocked'] && str_contains($v6['rows'][0]['reason'], 'Invalid purchase rate'), 'invalid rate rejected');

// stale exported current_rate
$p7 = bhCsv([$header, 'ONION,Onion,kg,99.00,38.00']);
$v7 = PricingRateUpdates::validateImportRows(PricingRateUpdates::parseCsvFile($p7)['rows']);
bhOk($v7['blocked'] && $v7['rows'][0]['status'] === 'stale', 'stale exported rate detected');

// unchanged rate row
$p8 = bhCsv([$header, 'ONION,Onion,kg,36.00,36.00']);
$v8 = PricingRateUpdates::validateImportRows(PricingRateUpdates::parseCsvFile($p8)['rows']);
bhOk(!$v8['blocked'] && $v8['counts']['unchanged'] === 1 && $v8['counts']['changed'] === 0, 'unchanged row counted, not imported');

// missing headers
$p9 = bhCsv(['code,name', 'ONION,Onion']);
$parse9 = PricingRateUpdates::parseCsvFile($p9);
bhOk(empty($parse9['ok']) && str_contains((string) $parse9['error'], 'Missing required column'), 'missing headers rejected');

// empty file
$p10 = bhCsv([]);
$parse10 = PricingRateUpdates::parseCsvFile($p10);
bhOk(empty($parse10['ok']), 'empty file rejected');
foreach ([$p1, $p2, $p3, $p4, $p5, $p6, $p7, $p8, $p9, $p10] as $tmp) {
    @unlink($tmp);
}

// ---------- Import commit: no automatic selling price change ----------
$priceBefore = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn();
$rowsForCommit = $val['rows']; // ONION 36 → 38 changed, TOMATO blank
$commit = PricingRateUpdates::commitImport($rowsForCommit, 'rates-test.csv', $superId);
bhOk(!empty($commit['ok']) && $commit['updated'] === 1 && ($commit['import_id'] ?? 0) > 0, 'import commit succeeds');
bhOk(bhClose((float) $pdo->query('SELECT purchase_rate FROM raw_materials WHERE id = ' . $onion)->fetchColumn(), 38.0), 'imported rate live');
$priceAfter = (float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn();
bhOk(bhClose($priceAfter, $priceBefore), 'import does NOT change selling prices automatically');
$impRow = $pdo->query('SELECT * FROM pricing_imports WHERE id = ' . (int) $commit['import_id'])->fetch(PDO::FETCH_ASSOC);
bhOk($impRow !== false && (int) $impRow['changed_rows'] === 1 && (int) $impRow['total_rows'] === 2 && $impRow['filename'] === 'rates-test.csv', 'import log row accurate');
$csvHist = $pdo->query("SELECT * FROM raw_material_rates WHERE raw_material_id = {$onion} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
bhOk($csvHist['source'] === 'csv' && (int) $csvHist['import_id'] === (int) $commit['import_id'], 'rate history linked to import');

// duplicate confirm of the same preview: the file's exported rates no longer
// match live rates → revalidation blocks it. Nothing is applied twice.
$histBeforeDup = (int) $pdo->query('SELECT COUNT(*) FROM raw_material_rates')->fetchColumn();
$dup = PricingRateUpdates::commitImport($rowsForCommit, 'rates-test.csv', $superId);
bhOk(empty($dup['ok']) && (int) $pdo->query('SELECT COUNT(*) FROM raw_material_rates')->fetchColumn() === $histBeforeDup, 'duplicate import confirmation blocked — nothing applied twice');

// revalidation blocks when validation errors appear after preview
$pdo->exec('UPDATE raw_materials SET purchase_rate = 99.00 WHERE id = ' . $onion);
$staleCommit = PricingRateUpdates::commitImport($rowsForCommit, 'rates-test.csv', $superId);
bhOk(empty($staleCommit['ok']), 'commit revalidation blocks stale import');
$pdo->exec('UPDATE raw_materials SET purchase_rate = 38.00 WHERE id = ' . $onion);

// ---------- Affected product calculation ----------
$aff = PricingRateUpdates::affectedProductIds([$onion, $tomato, $onion]);
sort($aff);
$expectAff = [$P1, $P2];
sort($expectAff);
bhOk($aff === $expectAff, 'affected products deduplicated across materials');
$calc = PricingRateUpdates::calculateAffected([$onion], $superId);
bhOk($calc['products'] === 1 && $calc['variants'] >= 1, 'calculate affected runs once per product');
$none = PricingRateUpdates::affectedProductIds([$inactive]);
bhOk($none === [], 'materials with no products yield empty affected list');

// ---------- Selling price history + restore ----------
// Publish a price so history exists: accept the current pending suggestion.
PricingReview::calculateProduct($P1, $superId);
$rowsP1 = PricingReview::forProduct($P1);
$openRow = null;
foreach ($rowsP1 as $rr) {
    if ($rr['status'] === 'pending') {
        $openRow = $rr;
    }
}
bhOk($openRow !== null, 'fresh pending suggestion exists for publish');
PricingReview::decide((int) $openRow['id'], 'accept', [], $superId);
$pub = PricingReview::publish([(int) $openRow['id']], $superId);
bhOk(!empty($pub['ok']), 'suggestion published for history fixture' . (empty($pub['ok']) ? ' — ' . json_encode($pub) : ''));
$histCount = (int) $pdo->query('SELECT COUNT(*) FROM price_history WHERE variant_id = ' . $V1)->fetchColumn();
bhOk($histCount === 1, 'history row written for publish');
$histRow = $pdo->query('SELECT * FROM price_history WHERE variant_id = ' . $V1 . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);

// historyList filters
$list = PricingPriceRestore::historyList(['per_page' => 50]);
bhOk($list['total'] >= 1, 'history list returns rows');
$qList = PricingPriceRestore::historyList(['q' => (string) $histRow['sku'], 'per_page' => 50]);
bhOk($qList['total'] >= 1, 'history search filter works');
$dirList = PricingPriceRestore::historyList(['direction' => 'increase', 'per_page' => 50]);
$dirOk = true;
foreach ($dirList['rows'] as $dr) {
    if (!((float) $dr['new_effective_price'] > (float) $dr['prev_effective_price'])) {
        $dirOk = false;
    }
}
bhOk($dirOk, 'direction filter returns increases only');

// ---------- Restore preview ----------
$H1 = (int) $histRow['id'];
$prev = PricingPriceRestore::preview($H1);
bhOk(!empty($prev['ok']), 'restore preview loads for eligible record');
bhOk(bhClose((float) $prev['restore_regular'], (float) $histRow['prev_regular_price']), 'preview restores exact previous regular price');
bhOk(array_key_exists('cost', $prev) && $prev['cost'] !== null && $prev['cost'] > 0, 'preview recalculates current cost');

// ---------- Restore validation: below cost blocked ----------
// Cost P1 now: onion 0.2kg × 38 = 7.60. prev_effective was 40.00 → above cost, so normal path OK.
// Force a huge cost by raising onion massively, then restore must block.
$pdo->exec('UPDATE raw_materials SET purchase_rate = 300.00 WHERE id = ' . $onion);
$prevBlocked = PricingPriceRestore::preview($H1);
bhOk(!empty($prevBlocked['below_cost']), 'below-cost restoration detected in preview');
$restoreBlocked = PricingPriceRestore::restore($H1, [
    'expected_regular' => $prevBlocked['current_regular'],
    'expected_sale' => $prevBlocked['current_sale'] !== null ? number_format((float) $prevBlocked['current_sale'], 2, '.', '') : '',
], $superId);
bhOk(empty($restoreBlocked['ok']) && str_contains($restoreBlocked['message'], 'below the current total cost'), 'below-cost restoration blocked');
$pdo->exec('UPDATE raw_materials SET purchase_rate = 38.00 WHERE id = ' . $onion);

// stale preview detection
$staleRestore = PricingPriceRestore::restore($H1, [
    'expected_regular' => 1.00,
    'expected_sale' => '',
], $superId);
bhOk(empty($staleRestore['ok']) && str_contains($staleRestore['message'], 'changed since the restore preview'), 'stale restore preview rejected');

// unauthorized restoration (no pricing.publish)
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');
// simulate a limited admin by clearing permission cache with a fake user: use roleless user
$pdo->exec("INSERT INTO admin_users (email, password_hash, name, is_active) VALUES ('noperm@x.test', 'x', 'No Perm', 1)");
$noPermId = (int) $pdo->lastInsertId();
stage14_p1_session($noPermId, 'noperm@x.test', 'No Perm');
$unauth = PricingPriceRestore::restore($H1, ['expected_regular' => 0, 'expected_sale' => ''], $noPermId);
bhOk(empty($unauth['ok']) && str_contains($unauth['message'], 'permission'), 'unauthorized restoration rejected');
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

// ---------- Successful restore ----------
// publish changed effective price to suggested (e.g. 9.90); history H1 prev = 40.00 regular.
$liveBefore = $pdo->query('SELECT price, sale_price FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC);
$prevNow = PricingPriceRestore::preview($H1);
$histBefore = (int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn();
$restored = PricingPriceRestore::restore($H1, [
    'expected_regular' => number_format((float) $prevNow['current_regular'], 2, '.', ''),
    'expected_sale' => $prevNow['current_sale'] !== null ? number_format((float) $prevNow['current_sale'], 2, '.', '') : '',
], $superId);
bhOk(!empty($restored['ok']), 'restore succeeds for eligible record');
$liveNow = $pdo->query('SELECT price, sale_price FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC);
bhOk(bhClose((float) $liveNow['price'], (float) $histRow['prev_regular_price']), 'regular price exactly restored');
$expectSale = $histRow['prev_sale_price'];
if ($expectSale === null) {
    bhOk($liveNow['sale_price'] === null, 'null sale price restored exactly');
} else {
    bhOk(bhClose((float) $liveNow['sale_price'], (float) $expectSale), 'sale price exactly restored');
}
// effective price parity
$effRow = $pdo->query('SELECT * FROM product_variants WHERE id = ' . $V1)->fetch(PDO::FETCH_ASSOC);
$eff = catalogue_variant_prices($effRow);
bhOk(bhClose((float) $eff['display'], (float) $histRow['prev_effective_price']), 'effective price parity after restoration');
// new history row, original untouched
bhOk((int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn() === $histBefore + 1, 'restoration appends new history row');
$newHist = $pdo->query('SELECT * FROM price_history ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
bhOk($newHist['approval_type'] === 'restored' && (int) $newHist['restored_from_history_id'] === $H1, 'restored approval type + source reference');
$orig = $pdo->query('SELECT * FROM price_history WHERE id = ' . $H1)->fetch(PDO::FETCH_ASSOC);
bhOk($orig !== false && (float) $orig['new_effective_price'] === (float) $histRow['new_effective_price'], 'original history record unmodified');
// open suggestions for the variant marked outdated
$openStale = (int) $pdo->query("SELECT COUNT(*) FROM price_suggestions WHERE variant_id = {$V1} AND status IN ('pending','accepted','custom')")->fetchColumn();
bhOk($openStale === 0, 'open suggestions marked outdated by restoration');

// ---------- Restore below-target policy (crafted history: prev price 8.50, cost 7.60, target 20%) ----------
// Current cost P1 = 0.2kg onion × 38 = 7.60. A restore to 8.50 gives margin ~10.6% — below target.
$pdo->prepare('INSERT INTO price_history (product_id, variant_id, suggestion_id, product_name, variant_name, sku, prev_regular_price, prev_sale_price, prev_effective_price, new_regular_price, new_sale_price, new_effective_price, total_cost, target_margin_pct, approved_margin_pct, suggested_price, approved_price, approval_type, custom_reason, updated_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$P1, $V1, null, 'P1', 'V1', null, 8.50, null, 8.50, 40, null, 40, 7.60, 20, 10.59, null, 8.50, 'custom', 'test', $superId]);
$lowHistId = (int) $pdo->lastInsertId();
// move live price away from 8.50 so restore is meaningful
$pdo->exec('UPDATE product_variants SET price = 40.00, sale_price = NULL WHERE id = ' . $V1);
$lowPrev = PricingPriceRestore::preview($lowHistId);
bhOk(!empty($lowPrev['ok']) && !empty($lowPrev['below_target']) && empty($lowPrev['below_cost']), 'below-target restoration detected in preview');
$exp = ['expected_regular' => '40.00', 'expected_sale' => ''];
$noConfirm = PricingPriceRestore::restore($lowHistId, $exp, $superId);
bhOk(empty($noConfirm['ok']) && str_contains($noConfirm['message'], 'Confirm below target'), 'below-target restore requires confirmation');
$noReason = PricingPriceRestore::restore($lowHistId, $exp + ['confirm_below_target' => 1], $superId);
bhOk(empty($noReason['ok']) && str_contains($noReason['message'], 'reason'), 'below-target restore requires a reason');
$lowOk = PricingPriceRestore::restore($lowHistId, $exp + ['confirm_below_target' => 1, 'reason' => 'Promo repeat'], $superId);
bhOk(!empty($lowOk['ok']), 'below-target restore succeeds with confirmation + reason');
bhOk(bhClose((float) $pdo->query('SELECT price FROM product_variants WHERE id = ' . $V1)->fetchColumn(), 8.50), 'below-target restore applied exact price');
$lowNew = $pdo->query('SELECT * FROM price_history ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
bhOk($lowNew['approval_type'] === 'restored' && str_contains((string) $lowNew['custom_reason'], 'Promo repeat'), 'restore reason recorded in history');

// ---------- Missing costing configuration blocks restore ----------
$pdo->exec('DELETE FROM product_ingredients WHERE product_id = ' . $P1);
$pdo->exec('UPDATE product_variants SET price = 40.00, sale_price = NULL WHERE id = ' . $V1);
$noCfg = PricingPriceRestore::preview($lowHistId);
bhOk(!empty($noCfg['calc_error']), 'missing costing configuration surfaces in preview');
$noCfgRestore = PricingPriceRestore::restore($lowHistId, ['expected_regular' => '40.00', 'expected_sale' => '', 'confirm_below_target' => 1, 'reason' => 'x'], $superId);
bhOk(empty($noCfgRestore['ok']) && str_contains($noCfgRestore['message'], 'costing configuration'), 'missing costing configuration blocks restore');
$pdo->exec('DELETE FROM price_suggestions WHERE product_id = ' . $P1);
ProductCosting::saveIngredients($P1, [
    ['raw_material_id' => $onion, 'qty' => '200', 'qty_unit' => 'g', 'wastage_pct' => '', 'variant_id' => 0],
], [$V1]);

// restore again → already-matches rejection
$again = PricingPriceRestore::restore($H1, [
    'expected_regular' => number_format((float) $liveNow['price'], 2, '.', ''),
    'expected_sale' => $liveNow['sale_price'] !== null ? number_format((float) $liveNow['sale_price'], 2, '.', '') : '',
], $superId);
bhOk(empty($again['ok']) && str_contains($again['message'], 'already matches'), 'double restore rejected as already matching');

// deleted variant cannot be restored
$V2hist = $histRow; // reuse: craft a history row for a variant we then delete
$pdo->prepare('INSERT INTO price_history (product_id, variant_id, suggestion_id, product_name, variant_name, sku, prev_regular_price, prev_sale_price, prev_effective_price, new_regular_price, new_sale_price, new_effective_price, total_cost, target_margin_pct, approved_margin_pct, suggested_price, approved_price, approval_type, custom_reason, updated_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$P2, $V2, null, 'Tmp', 'TmpV', null, 50, null, 50, 60, null, 60, 10, 20, 40, null, 60, 'accepted', null, $superId]);
$delHistId = (int) $pdo->lastInsertId();
$pdo->prepare('DELETE FROM product_variants WHERE id = ?')->execute([$V2]);
$delPrev = PricingPriceRestore::preview($delHistId);
bhOk(empty($delPrev['ok']) && !empty($delPrev['deleted']), 'deleted variant preview reports unavailable');
$delRestore = PricingPriceRestore::restore($delHistId, ['expected_regular' => 0, 'expected_sale' => ''], $superId);
bhOk(empty($delRestore['ok']), 'deleted variant restoration rejected');
$stillThere = (int) $pdo->query('SELECT COUNT(*) FROM price_history WHERE id = ' . $delHistId)->fetchColumn();
bhOk($stillThere === 1, 'deleted variant history row preserved');

// ---------- Rate history + import history queries ----------
$rh = PricingRateUpdates::rateHistory(['per_page' => 100]);
bhOk($rh['total'] >= 3, 'rate history query returns rows');
$rhCsv = PricingRateUpdates::rateHistory(['source' => 'csv', 'per_page' => 100]);
$csvOnly = true;
foreach ($rhCsv['rows'] as $r) {
    if ($r['source'] !== 'csv') {
        $csvOnly = false;
    }
}
bhOk($csvOnly && $rhCsv['total'] >= 1, 'source filter returns csv rows only');
$rhMat = PricingRateUpdates::rateHistory(['material' => $onion, 'per_page' => 100]);
$matOnly = true;
foreach ($rhMat['rows'] as $r) {
    if ((int) $r['raw_material_id'] !== $onion) {
        $matOnly = false;
    }
}
bhOk($matOnly, 'material filter works');
$ih = PricingRateUpdates::importHistory(1, 20);
bhOk($ih['total'] >= 1, 'import history returns rows');
$impRates = PricingRateUpdates::ratesForImport((int) $commit['import_id']);
bhOk(count($impRates) === 1 && (int) $impRates[0]['raw_material_id'] === $onion, 'import detail rates linked');

// ---------- Configuration coverage ----------
$cov = PricingCalculator::configurationCoverage(1, 50);
bhOk($cov['total'] >= 1, 'coverage finds eligible products');
bhOk($cov['configured'] + $cov['not_configured'] === $cov['total'], 'configured + unconfigured = total eligible');
$wlIds = array_map(static fn ($r): int => (int) $r['id'], (array) $cov['worklist']);
$P3 = $productIds[2];
$hasP3Ingredients = (int) $pdo->query('SELECT COUNT(*) FROM product_ingredients WHERE product_id = ' . $P3)->fetchColumn();
if ($hasP3Ingredients === 0) {
    bhOk(in_array($P3, $wlIds, true), 'unconfigured product appears in worklist');
} else {
    bhOk(!in_array($P3, $wlIds, true), 'configured product absent from worklist');
}
bhOk(!in_array($P1, $wlIds, true), 'configured product P1 not in unconfigured worklist');
foreach ((array) $cov['worklist'] as $wr) {
    bhOk((int) $wr['variant_count'] > 0, 'worklist rows carry variant counts');
    break;
}

// ---------- Stock + orders unchanged ----------
$stockRow = $pdo->query('SELECT stock_qty FROM product_variants WHERE id = ' . $V1)->fetchColumn();
bhOk($stockRow !== false, 'variant row intact after all operations');

echo ($bhFail === 0 ? 'ALL CHECKS PASSED' : 'FAILURES: ' . $bhFail) . " ({$bhPass} passed)\n";
exit($bhFail === 0 ? 0 : 1);
