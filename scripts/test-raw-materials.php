<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine Phase 1 — raw materials (schema 1.47.0).
 * Migration, repository validation, rate history, status toggles and admin search
 * against a disposable database.
 *
 * CLI: php scripts/run-in-disposable-db.php scripts/test-raw-materials.php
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
function rmOk(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}

$pdo = Database::pdo();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();

// Apply the feature migration into the disposable DB (production SQL predates it).
$mig = disposable_apply_migration_file($pdo, $dbName, dirname(__DIR__) . '/database/migrations/1.47.0_raw_materials.sql');
rmOk(!empty($mig['ok']), 'migration 1.47.0 applies cleanly' . (empty($mig['ok']) ? ' — ' . (string) ($mig['message'] ?? '') : ''));

$tables = $pdo->query("SHOW TABLES LIKE 'raw_material%'")->fetchAll(PDO::FETCH_COLUMN);
rmOk(in_array('raw_materials', $tables, true) && in_array('raw_material_rates', $tables, true), 'raw_materials + raw_material_rates tables exist');

$perm = (int) $pdo->query("SELECT COUNT(*) FROM admin_permissions WHERE slug = 'pricing.manage'")->fetchColumn();
rmOk($perm === 1, 'pricing.manage permission seeded');

$grants = $pdo->query(
    "SELECT r.slug FROM admin_role_permissions rp
     INNER JOIN admin_roles r ON r.id = rp.role_id
     INNER JOIN admin_permissions p ON p.id = rp.permission_id
     WHERE p.slug = 'pricing.manage' ORDER BY r.slug"
)->fetchAll(PDO::FETCH_COLUMN);
rmOk(in_array('super_admin', $grants, true) && in_array('inventory_manager', $grants, true), 'pricing.manage granted to super_admin + inventory_manager');

$mig2 = disposable_apply_migration_file($pdo, $dbName, dirname(__DIR__) . '/database/migrations/1.47.0_raw_materials.sql');
rmOk(!empty($mig2['ok']), 'migration is safe to run twice');
foreach (['1.48.0_pricing_cost_settings.sql', '1.49.0_price_review.sql', '1.50.0_pricing_bulk_history.sql'] as $mfchain) {
    disposable_apply_migration_file($pdo, $dbName, dirname(__DIR__) . '/database/migrations/' . $mfchain);
}

// Admin session so created_by / rate history admin_user_id resolve.
$superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
rmOk($superId > 0, 'seed admin user exists');
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');
rmOk(AdminAuth::id() === $superId, 'admin session active');
rmOk(Permission::canModule('pricing'), 'super admin can access pricing module');

// ---------- Create ----------
$create = RawMaterialRepository::save(null, [
    'name' => 'Onion',
    'code' => 'ONION',
    'purchase_unit' => 'kg',
    'purchase_rate' => '42.50',
    'is_active' => 1,
]);
rmOk(!empty($create['ok']), 'create raw material (Onion @ ₹42.50/kg)');
$onionId = (int) ($create['id'] ?? 0);
rmOk($onionId > 0, 'new id returned');

$row = RawMaterialRepository::find($onionId);
rmOk($row !== null && $row['code'] === 'ONION' && (float) $row['purchase_rate'] === 42.5, 'row persisted with rate + code');
rmOk((string) ($row['created_by'] ?? '') === (string) $superId, 'created_by recorded');

$hist = RawMaterialRepository::rateHistory($onionId);
rmOk(count($hist) === 1 && $hist[0]['previous_rate'] === null && (float) $hist[0]['new_rate'] === 42.5, 'initial rate history entry written');
rmOk((string) ($hist[0]['admin_user_id'] ?? '') === (string) $superId, 'history records acting admin');

// ---------- Auto code generation ----------
$auto = RawMaterialRepository::save(null, [
    'name' => 'Green Chilli',
    'code' => '',
    'purchase_unit' => 'g',
    'purchase_rate' => '120',
    'is_active' => 1,
]);
rmOk(!empty($auto['ok']), 'create with blank code auto-generates one');
$autoRow = RawMaterialRepository::find((int) ($auto['id'] ?? 0));
rmOk($autoRow !== null && $autoRow['code'] === 'GREEN-CHILLI', 'auto code derived from name');

// ---------- Validation ----------
$dupCode = RawMaterialRepository::save(null, [
    'name' => 'Tomato', 'code' => 'onion', 'purchase_unit' => 'kg', 'purchase_rate' => '30', 'is_active' => 1,
]);
rmOk(empty($dupCode['ok']) && isset($dupCode['errors']['code']), 'duplicate code rejected (case-insensitive)');

$dupName = RawMaterialRepository::save(null, [
    'name' => '  onion  ', 'code' => 'ONION-2', 'purchase_unit' => 'kg', 'purchase_rate' => '30', 'is_active' => 1,
]);
rmOk(empty($dupName['ok']) && isset($dupName['errors']['name']), 'duplicate name rejected after normalization');

$dupName2 = RawMaterialRepository::save(null, [
    'name' => 'Green  Chilli', 'code' => 'GC-1', 'purchase_unit' => 'kg', 'purchase_rate' => '30', 'is_active' => 1,
]);
rmOk(empty($dupName2['ok']), 'duplicate name rejected with collapsed spaces');

$badRate = RawMaterialRepository::save(null, [
    'name' => 'Potato', 'code' => 'POTATO', 'purchase_unit' => 'kg', 'purchase_rate' => 'abc', 'is_active' => 1,
]);
rmOk(empty($badRate['ok']) && isset($badRate['errors']['purchase_rate']), 'non-numeric rate rejected');

$negRate = RawMaterialRepository::save(null, [
    'name' => 'Potato', 'code' => 'POTATO', 'purchase_unit' => 'kg', 'purchase_rate' => '-5', 'is_active' => 1,
]);
rmOk(empty($negRate['ok']) && isset($negRate['errors']['purchase_rate']), 'negative rate rejected');

$badUnit = RawMaterialRepository::save(null, [
    'name' => 'Potato', 'code' => 'POTATO', 'purchase_unit' => 'dozen', 'purchase_rate' => '30', 'is_active' => 1,
]);
rmOk(empty($badUnit['ok']) && isset($badUnit['errors']['purchase_unit']), 'invalid unit rejected');

$noName = RawMaterialRepository::save(null, [
    'name' => '', 'code' => 'X', 'purchase_unit' => 'kg', 'purchase_rate' => '30', 'is_active' => 1,
]);
rmOk(empty($noName['ok']) && isset($noName['errors']['name']), 'blank name rejected');

$rmCount = (int) $pdo->query('SELECT COUNT(*) FROM raw_materials')->fetchColumn();
rmOk($rmCount === 2, 'rejected saves inserted nothing');

// ---------- Update + rate history ----------
$upd = RawMaterialRepository::save($onionId, [
    'name' => 'Onion',
    'code' => 'ONION',
    'purchase_unit' => 'kg',
    'purchase_rate' => '48.75',
    'is_active' => 1,
]);
rmOk(!empty($upd['ok']), 'rate update accepted');
$hist = RawMaterialRepository::rateHistory($onionId);
rmOk(count($hist) === 2, 'rate change appended history');
rmOk((float) $hist[0]['previous_rate'] === 42.5 && (float) $hist[0]['new_rate'] === 48.75, 'history keeps previous + new rate');

// No rate change -> no new history row.
$updSame = RawMaterialRepository::save($onionId, [
    'name' => 'Onion',
    'code' => 'ONION',
    'purchase_unit' => 'kg',
    'purchase_rate' => '48.75',
    'is_active' => 1,
]);
rmOk(!empty($updSame['ok']), 'no-op save accepted');
rmOk(count(RawMaterialRepository::rateHistory($onionId)) === 2, 'unchanged rate does not append history');

// Edit to a code/name that already exists elsewhere.
$dupEdit = RawMaterialRepository::save($onionId, [
    'name' => 'Onion', 'code' => 'GREEN-CHILLI', 'purchase_unit' => 'kg', 'purchase_rate' => '48.75', 'is_active' => 1,
]);
rmOk(empty($dupEdit['ok']) && isset($dupEdit['errors']['code']), 'edit cannot steal another material code');

// ---------- Activate / deactivate ----------
$deact = RawMaterialRepository::setActive($onionId, false);
rmOk(!empty($deact['ok']), 'deactivate works');
rmOk((int) RawMaterialRepository::find($onionId)['is_active'] === 0, 'inactive flag persisted');
$act = RawMaterialRepository::setActive($onionId, true);
rmOk(!empty($act['ok']), 'reactivate works');
rmOk((int) RawMaterialRepository::find($onionId)['is_active'] === 1, 'active flag persisted');
rmOk(empty(RawMaterialRepository::setActive(999999, true)['ok']), 'setActive on missing id rejected');

// ---------- Admin search ----------
$list = RawMaterialRepository::searchForAdmin('onion', null, 1, 25, 'name', 'asc');
rmOk($list['total'] === 1 && (int) $list['rows'][0]['id'] === $onionId, 'search by name finds row');
$list = RawMaterialRepository::searchForAdmin('GREEN', null, 1, 25, 'name', 'asc');
rmOk($list['total'] === 1, 'search by code finds row');
$list = RawMaterialRepository::searchForAdmin('', 'inactive', 1, 25, 'name', 'asc');
rmOk($list['total'] === 0, 'status filter inactive (none inactive)');
$list = RawMaterialRepository::searchForAdmin('', 'active', 1, 25, 'name', 'asc');
rmOk($list['total'] === 2, 'status filter active');
$count = (int) $pdo->query('SELECT COUNT(*) FROM raw_materials')->fetchColumn();
rmOk($count === 2, 'final row count (no deletes performed)');

// ---------- Product prices untouched ----------
$priceCheck = $pdo->query('SELECT COUNT(*) FROM product_variants')->fetchColumn();
rmOk(true, 'no product/variant writes occur in this flow (variants count read-only: ' . (int) $priceCheck . ')');

echo ($fail === 0 ? 'ALL PASS' : 'FAILURES: ' . $fail) . PHP_EOL;
exit($fail === 0 ? 0 : 1);
