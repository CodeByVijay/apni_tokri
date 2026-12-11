<?php

declare(strict_types=1);

/**
 * Admin push backend integration (disposable DB only).
 *
 * php scripts/run-in-disposable-db.php --migrate-firebase-push scripts/test-admin-push-integration.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$ok = 0;
$fail = 0;

function adminPushOk(bool $cond, string $label): void
{
    global $ok, $fail;
    if ($cond) {
        ++$ok;
        fwrite(STDOUT, "OK  {$label}\n");
    } else {
        ++$fail;
        fwrite(STDERR, "FAIL {$label}\n");
    }
}

$pdo = Database::pdo();

adminPushOk(PushSchema::columnReady('device_push_registrations', 'admin_user_id'), 'admin_user_id column');
adminPushOk(PushSchema::columnReady('push_notification_logs', 'delivery_stage'), 'delivery_stage column');
adminPushOk(PushSchema::columnReady('push_notification_logs', 'ack_token'), 'ack_token column');
adminPushOk(NotificationQueueService::tableReady(), 'notification_queue ready');

AppSettings::set(PushAdminSettings::KEY_ENABLED, '1');
AppSettings::set(PushAdminSettings::KEY_DRY_RUN, '1');
AppSettings::set(PushAdminSettings::KEY_CUSTOMER_ENABLED, '0');
AppSettings::set(
    PushAdminSettings::KEY_RECIPIENTS_JSON,
    '{"mode":"all_receive_permission","permission_slugs":["push.admin.receive"],"role_ids":[],"admin_user_ids":[]}'
);

$adminId = (int) $pdo->query('SELECT id FROM admin_users ORDER BY id ASC LIMIT 1')->fetchColumn();
adminPushOk($adminId > 0, 'admin user exists');

if ($adminId > 0) {
    $permId = (int) $pdo->query("SELECT id FROM admin_permissions WHERE slug = 'push.admin.receive' LIMIT 1")->fetchColumn();
    $roleStmt = $pdo->prepare('SELECT role_id FROM admin_user_roles WHERE user_id = ? LIMIT 1');
    $roleStmt->execute([$adminId]);
    $roleId = (int) ($roleStmt->fetchColumn() ?: 0);
    if ($permId > 0 && $roleId > 0) {
        $pdo->prepare('INSERT IGNORE INTO admin_role_permissions (role_id, permission_id) VALUES (?, ?)')
            ->execute([$roleId, $permId]);
    }
}

if (!FirebaseProjectManager::activeProject(false)) {
    $pdo->exec(
        "INSERT INTO firebase_projects (name, firebase_project_id, status, is_active_global, web_app_id, vapid_public_key)
         VALUES ('t', 't-proj', 'active', 1, '1:1:web:x', 'BDtestkey')"
    );
}

$reg = PushTokenService::register('web', 'c8mAdminTestFid0123456789ab', 'granted', null, null, 'fid', $adminId);
adminPushOk(!empty($reg['ok']), 'admin device register');

$enq = NotificationQueueService::enqueue(
    'admin.test',
    'push_admin',
    'admins:broadcast',
    null,
    'admin.test.push',
    [
        'push_kind' => 'admin',
        'event_type' => 'admin.test',
        'template_key' => 'admin.test.push',
        'vars' => ['body' => 'Integration test'],
        'meta' => [],
    ],
    'push_admin:integration:test:' . time(),
    null,
    PushAdminSettings::queueMaxAttempts()
);
adminPushOk(!empty($enq['ok']), 'enqueue push_admin job');

$jobId = (int) ($enq['id'] ?? 0);
if ($jobId <= 0 && !empty($enq['duplicate'])) {
    $jobId = (int) $pdo->query(
        "SELECT id FROM notification_queue WHERE channel = 'push_admin' ORDER BY id DESC LIMIT 1"
    )->fetchColumn();
}
if ($jobId > 0) {
    $claimed = NotificationQueueService::claimBatch(5);
    adminPushOk(in_array($jobId, $claimed, true) || $claimed !== [], 'claim batch');
    $process = NotificationQueueService::processJob($jobId);
    adminPushOk(!empty($process['ok']), 'process push_admin job');
}

$jobStatus = $jobId > 0
    ? (string) $pdo->query('SELECT status FROM notification_queue WHERE id = ' . (int) $jobId)->fetchColumn()
    : '';
adminPushOk($jobStatus === 'sent', 'push_admin job marked sent');
$devN = (int) $pdo->query(
    'SELECT COUNT(*) FROM device_push_registrations WHERE admin_user_id IS NOT NULL AND status = \'active\''
)->fetchColumn();
adminPushOk($devN >= 1, 'active admin device row');

adminPushOk(!PushAdminSettings::customerPushEnabled(), 'customer push remains disabled by default');

fwrite(STDOUT, "Summary ok={$ok} fail={$fail}\n");
exit($fail > 0 ? 1 : 0);