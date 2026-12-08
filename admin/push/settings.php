<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/firebase-ui.php';

AdminDemoPerms::denyIfCannot('firebase');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $global = PushSettings::saveFromRequest($_POST);
    $admin = PushAdminSettings::saveFromRequest($_POST);
    $ok = !empty($global['ok']) && !empty($admin['ok']);
    $errors = array_merge($global['errors'] ?? [], $admin['errors'] ?? []);
    $message = $ok
        ? 'Push settings saved.'
        : implode(' ', $errors !== [] ? $errors : [(string) ($admin['message'] ?? $global['message'] ?? 'Could not save.')]);
    admin_flash_set($message, $ok ? 'success' : 'error');
    header('Location: ' . url_base() . '/admin/push/settings.php', true, 302);
    exit;
}

$form = PushSettings::adminFormValues();
$adminForm = PushAdminSettings::adminFormValues();
$rollbackName = '';
if ($form['rollback_project_id'] > 0) {
    $rb = FirebaseProjectManager::findById((int) $form['rollback_project_id']);
    $rollbackName = $rb ? (string) $rb['name'] : '';
}

$roles = [];
$admins = [];
if (Install::isSchemaReady()) {
    Install::ensureConnection();
    $roles = Database::pdo()->query('SELECT id, name FROM admin_roles ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $admins = Database::pdo()->query('SELECT id, name, email FROM admin_users WHERE is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

admin_layout_start(['pageTitle' => 'Push settings', 'activeAdminNav' => 'firebase']);
$pageHeading = 'Push notification settings';
$pageDescription = 'Admin and customer push controls, events, recipients, and queue health.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
firebase_admin_subnav('settings');
?>

<?php if (Permission::can('push.admin.receive') && FirebaseProjectManager::publicWebConfig() !== null): ?>
<div class="at-admin-card mb-6 max-w-3xl">
    <div class="at-admin-card__body space-y-3">
        <h3 class="font-bold">This device</h3>
        <p class="text-sm at-muted">Enable browser notifications for this phone, tablet, or desktop. Requires HTTPS (or localhost).</p>
        <div class="flex flex-wrap gap-2">
            <button type="button" id="at-admin-push-enable" class="at-btn at-btn--primary at-btn--sm at-focusable">Enable notifications on this device</button>
            <button type="button" id="at-admin-push-disable" class="at-btn at-btn--secondary at-btn--sm at-focusable">Disable on this device</button>
        </div>
        <p id="at-admin-push-capability" class="text-xs text-amber-800" hidden role="status"></p>
        <p id="at-admin-push-status" class="text-xs at-muted"></p>
        <p class="text-xs at-muted">Supported environments: Chromium-based desktop/mobile browsers, Firefox, and installed (Home Screen) web apps where the browser exposes Push. Delivery when the browser is fully closed depends on the OS.</p>
    </div>
</div>
<?php endif; ?>

<form method="post" class="at-admin-card at-firebase-form-wrap max-w-3xl space-y-6">
    <div class="at-admin-card__body space-y-6">
        <?= Csrf::field() ?>
        <section>
            <h3 class="font-bold mb-2">Queue health</h3>
            <p class="text-sm">Environment: <strong><?= Security::escape($adminForm['environment']) ?></strong></p>
            <p class="text-sm">Pending admin push jobs: <strong><?= (int) $adminForm['pending_push_queue'] ?></strong>
                <?php if (NotificationQueueService::tableReady()): ?>
                    · <a class="at-link text-sm" href="<?= Security::escape(url_base() . '/admin/notifications/delivery-logs.php?channel=push_admin') ?>">Retry failed queue jobs</a>
                <?php endif; ?>
            </p>
            <p class="text-sm text-xs at-muted">Last cron run: <?= $adminForm['cron_last_run'] !== '' ? Security::escape($adminForm['cron_last_run']) : '—' ?></p>
            <?php if ($adminForm['cron_last_stats'] !== ''): ?>
                <pre class="text-xs at-muted overflow-auto"><?= Security::escape($adminForm['cron_last_stats']) ?></pre>
            <?php endif; ?>
        </section>

        <section>
            <h3 class="font-bold mb-2">Customer push (phase 2)</h3>
            <label class="flex items-center gap-2">
                <input type="checkbox" name="push_customer_enabled" value="1" <?= $adminForm['customer_enabled'] === '1' ? 'checked' : '' ?>>
                <span>Enable customer push sending</span>
            </label>
            <p class="text-xs at-muted ml-6">Leave off until customer notifications are launched. Does not affect admin push.</p>
        </section>

        <section>
            <h3 class="font-bold mb-2">Global FCM flags (customer path)</h3>
            <label class="flex items-center gap-2">
                <input type="checkbox" name="push_enabled" value="1" <?= $form['enabled'] === '1' ? 'checked' : '' ?>>
                <span>Enable push sending (customer pipeline)</span>
            </label>
            <label class="flex items-center gap-2 mt-2">
                <input type="checkbox" name="push_dry_run" value="1" <?= $form['dry_run'] === '1' ? 'checked' : '' ?>>
                <span>Customer dry-run</span>
            </label>
        </section>

        <section>
            <h3 class="font-bold mb-2">Admin push</h3>
            <label class="flex items-center gap-2">
                <input type="checkbox" name="push_admin_enabled" value="1" <?= $adminForm['admin_enabled'] === '1' ? 'checked' : '' ?>>
                <span>Enable admin push notifications</span>
            </label>
            <label class="flex items-center gap-2 mt-2">
                <input type="checkbox" name="push_admin_dry_run" value="1" <?= $adminForm['admin_dry_run'] === '1' ? 'checked' : '' ?>>
                <span>Admin dry-run (log only, no FCM HTTP)</span>
            </label>
        </section>

        <section>
            <h3 class="font-bold mb-2">Admin events</h3>
            <div class="grid sm:grid-cols-2 gap-2 text-sm">
                <?php foreach (PushAdminSettings::KNOWN_EVENTS as $ev):
                    if ($ev === 'admin.test') {
                        continue;
                    }
                    $field = 'event_' . str_replace('.', '_', $ev);
                    ?>
                <label class="flex items-center gap-2">
                    <input type="checkbox" name="<?= Security::escape($field) ?>" value="1"
                        <?= !empty($adminForm['events'][$ev]) ? 'checked' : '' ?>>
                    <span><?= Security::escape($ev) ?></span>
                </label>
                <?php endforeach; ?>
            </div>
        </section>

        <section>
            <h3 class="font-bold mb-2">Admin recipients</h3>
            <?php $rec = $adminForm['recipients']; ?>
            <label class="at-label" for="recipient_mode">Selection mode</label>
            <select id="recipient_mode" name="recipient_mode" class="at-input at-focusable mb-2">
                <option value="permission" <?= $rec['mode'] === 'permission' ? 'selected' : '' ?>>By permission slugs</option>
                <option value="all_receive_permission" <?= $rec['mode'] === 'all_receive_permission' ? 'selected' : '' ?>>All with push.admin.receive</option>
                <option value="roles" <?= $rec['mode'] === 'roles' ? 'selected' : '' ?>>By role</option>
                <option value="admins" <?= $rec['mode'] === 'admins' ? 'selected' : '' ?>>Specific admin users</option>
            </select>
            <label class="at-label" for="recipient_permission_slugs">Permission slugs (comma-separated)</label>
            <input class="at-input at-focusable w-full mb-2" id="recipient_permission_slugs" name="recipient_permission_slugs"
                   value="<?= Security::escape(implode(', ', $rec['permission_slugs'])) ?>">
            <label class="at-label">Roles</label>
            <div class="max-h-32 overflow-y-auto border rounded p-2 mb-2 space-y-1">
                <?php foreach ($roles as $role): ?>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="recipient_role_ids[]" value="<?= (int) $role['id'] ?>"
                        <?= in_array((int) $role['id'], $rec['role_ids'], true) ? 'checked' : '' ?>>
                    <?= Security::escape((string) $role['name']) ?>
                </label>
                <?php endforeach; ?>
            </div>
            <label class="at-label">Admin users</label>
            <div class="max-h-40 overflow-y-auto border rounded p-2 space-y-1">
                <?php foreach ($admins as $a): ?>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="recipient_admin_ids[]" value="<?= (int) $a['id'] ?>"
                        <?= in_array((int) $a['id'], $rec['admin_user_ids'], true) ? 'checked' : '' ?>>
                    <?= Security::escape((string) $a['name']) ?> — <?= Security::escape((string) $a['email']) ?>
                </label>
                <?php endforeach; ?>
            </div>
            <p class="text-xs at-muted mt-1">Devices must still belong to an admin with <code>push.admin.receive</code>.</p>
        </section>

        <section class="grid sm:grid-cols-3 gap-4">
            <div>
                <label class="at-label" for="pending_reminder_interval">Pending processing reminder (minutes)</label>
                <input class="at-input at-focusable w-full" type="number" min="15" id="pending_reminder_interval" name="pending_reminder_interval"
                       value="<?= Security::escape($adminForm['pending_interval']) ?>">
            </div>
            <div>
                <label class="at-label" for="pending_reminder_max">Max reminders per order</label>
                <input class="at-input at-focusable w-full" type="number" min="0" max="10" id="pending_reminder_max" name="pending_reminder_max"
                       value="<?= Security::escape($adminForm['pending_max']) ?>">
            </div>
            <div>
                <label class="at-label" for="queue_max_attempts">Queue max attempts</label>
                <input class="at-input at-focusable w-full" type="number" min="1" max="10" id="queue_max_attempts" name="queue_max_attempts"
                       value="<?= Security::escape($adminForm['queue_max_attempts']) ?>">
            </div>
        </section>

        <?php if ($form['rollback_project_id'] > 0 && $rollbackName !== ''): ?>
            <p class="text-sm at-muted">Rollback target: <strong><?= Security::escape($rollbackName) ?></strong></p>
        <?php endif; ?>

        <button type="submit" class="at-btn at-btn--primary">Save settings</button>
    </div>
</form>

<?php admin_layout_end();