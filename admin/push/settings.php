<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/partials/admin/firebase-ui.php';

AdminDemoPerms::denyIfCannot('firebase');

$notificationSettingsUrl = url_base() . '/admin/push/settings.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $channel = (string) ($_POST['notification_channel'] ?? '');
    if ($channel === 'payment_pending_delay') {
        AdminDemoPerms::denyIfCannot('settings');
        $delay = filter_var($_POST['payment_pending_delay_minutes'] ?? null, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => PushAdminSettings::MIN_PAYMENT_PENDING_DELAY,
                'max_range' => PushAdminSettings::MAX_PAYMENT_PENDING_DELAY,
            ],
        ]);
        if ($delay === false) {
            admin_flash_set('Enter a payment pending delay between 2 and 120 minutes.', 'error');
        } else {
            AppSettings::set(PushAdminSettings::KEY_PAYMENT_PENDING_DELAY, (string) $delay);
            admin_flash_set('Payment pending delay saved.', 'success');
        }
        header('Location: ' . $notificationSettingsUrl, true, 303);
        exit;
    }

    if (in_array($channel, ['telegram', 'email'], true)) {
        AdminDemoPerms::denyIfCannot('settings');
        $ok = false;
        $message = 'Invalid notification settings action.';
        $action = (string) ($_POST['notification_action'] ?? '');
        try {
            if ($action === 'save') {
                $error = AdminNotificationChannels::save($channel, $_POST);
                $ok = $error === null;
                $message = $error ?? 'Notification settings saved.';
            } elseif ($action === 'test') {
                $nonce = (string) ($_SESSION['admin_notification_test_nonce'][$channel] ?? '');
                $submitted = (string) ($_POST['test_nonce'] ?? '');
                if ($nonce === '' || !hash_equals($nonce, $submitted)
                    || (int) ($_SESSION['admin_notification_test_after'][$channel] ?? 0) > time()) {
                    $message = 'Wait a moment before sending another test.';
                } else {
                    unset($_SESSION['admin_notification_test_nonce'][$channel]);
                    $_SESSION['admin_notification_test_after'][$channel] = time() + 15;
                    $sample = NotificationTemplateVariables::samplePreviewPayload('admin.order.confirmed');
                    if ($channel === 'telegram') {
                        $sample['title'] = 'Test notification';
                        $test = AdminNotificationChannels::sendTelegram(
                            AdminNotificationChannels::chatId(), AdminNotificationChannels::telegramText($sample)
                        );
                        $ok = !empty($test['ok']);
                        if (!empty($test['retry_after'])) {
                            $_SESSION['admin_notification_test_after'][$channel] = time() + max(15, (int) $test['retry_after']);
                        }
                        $message = $ok
                            ? 'Telegram accepted the test message. Check the configured chat.'
                            : NotificationQueueService::publicErrorMessage((string) ($test['error'] ?? 'send_failed'));
                    } else {
                        $recipient = (string) ($_POST['test_recipient'] ?? '');
                        $message = 'Choose a saved admin email recipient.';
                        if (in_array($recipient, AdminNotificationChannels::emailRecipients(), true)) {
                            $test = NotificationTemplateAdminService::sendTestEmail(
                                'admin.order.confirmed.email', $recipient, null, null, $sample
                            );
                            $ok = !empty($test['ok']);
                            $message = $ok
                                ? 'The SMTP server accepted the test email. Check the recipient inbox.'
                                : (string) ($test['message'] ?? 'Test email failed.');
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('Admin notification settings action failed');
            $message = 'The notification settings action could not be completed.';
        }
        $_SESSION['admin_notification_channel_flash'][$channel] = ['ok' => $ok, 'message' => $message];
        header('Location: ' . $notificationSettingsUrl . '#' . $channel, true, 303);
        exit;
    }
    if ($channel !== '') {
        http_response_code(400);
        exit;
    }

    $global = PushSettings::saveFromRequest($_POST);
    $admin = PushAdminSettings::saveFromRequest($_POST);
    $ok = !empty($global['ok']) && !empty($admin['ok']);
    $errors = array_merge($global['errors'] ?? [], $admin['errors'] ?? []);
    $message = $ok
        ? 'Push settings saved.'
        : implode(' ', $errors !== [] ? $errors : [(string) ($admin['message'] ?? $global['message'] ?? 'Could not save.')]);
    admin_flash_set($message, $ok ? 'success' : 'error');
    header('Location: ' . $notificationSettingsUrl, true, 302);
    exit;
}

$canManageChannels = AdminDemoPerms::can('settings');
$eventTypes = array_diff(PushAdminSettings::KNOWN_EVENTS, ['admin.test']);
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

admin_layout_start(['pageTitle' => 'Notification settings', 'activeAdminNav' => 'firebase']);
$pageHeading = 'Notification settings';
$pageDescription = 'Choose how Veggie Tokri sends admin alerts and which events each channel receives.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
firebase_admin_subnav('settings');
?>
<nav aria-label="Notification channels" class="flex flex-wrap gap-2 mb-5">
    <a class="at-btn at-btn--secondary at-btn--sm at-focusable" href="#firebase">Firebase Push</a>
    <?php if ($canManageChannels): ?>
        <a class="at-btn at-btn--secondary at-btn--sm at-focusable" href="#telegram">Telegram</a>
        <a class="at-btn at-btn--secondary at-btn--sm at-focusable" href="#email">Admin Email</a>
    <?php endif; ?>
</nav>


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

<details id="at-admin-push-diagnostics" class="at-admin-card mb-6 max-w-3xl">
    <summary class="at-admin-card__body cursor-pointer font-bold list-none flex items-center justify-between gap-2">
        <span>Notification diagnostics</span>
        <span class="text-xs font-normal at-muted">Browser, service worker &amp; delivery trace</span>
    </summary>
    <div class="at-admin-card__body border-t border-gray-200 space-y-4 text-sm">
        <p class="text-xs at-muted">Use on the device that is not receiving pushes. FIDs and endpoints are masked. No credentials are shown.</p>
        <dl class="grid gap-3 sm:grid-cols-2">
            <div><dt class="font-semibold text-xs at-muted">OS / form factor</dt><dd id="at-diag-os" class="whitespace-pre-wrap break-words">—</dd></div>
            <div><dt class="font-semibold text-xs at-muted">Browser</dt><dd id="at-diag-browser" class="break-words">—</dd></div>
            <div class="sm:col-span-2"><dt class="font-semibold text-xs at-muted">User-Agent (trimmed)</dt><dd id="at-diag-ua" class="text-xs break-all">—</dd></div>
            <div><dt class="font-semibold text-xs at-muted">Notification permission</dt><dd id="at-diag-permission">—</dd></div>
            <div><dt class="font-semibold text-xs at-muted">Capability checks</dt><dd id="at-diag-capabilities" class="whitespace-pre-wrap text-xs">—</dd></div>
            <div class="sm:col-span-2"><dt class="font-semibold text-xs at-muted">Firebase (page)</dt><dd id="at-diag-firebase" class="whitespace-pre-wrap text-xs">—</dd></div>
            <div class="sm:col-span-2"><dt class="font-semibold text-xs at-muted">Service worker</dt><dd id="at-diag-sw" class="whitespace-pre-wrap text-xs font-mono">—</dd></div>
            <div class="sm:col-span-2"><dt class="font-semibold text-xs at-muted">Firebase (service worker)</dt><dd id="at-diag-sw-firebase" class="whitespace-pre-wrap text-xs">—</dd></div>
            <div class="sm:col-span-2"><dt class="font-semibold text-xs at-muted">Push subscription</dt><dd id="at-diag-push-sub" class="text-xs break-all">—</dd></div>
            <div><dt class="font-semibold text-xs at-muted">Registration (masked FID)</dt><dd id="at-diag-fid">—</dd></div>
            <div><dt class="font-semibold text-xs at-muted">Last foreground message</dt><dd id="at-diag-last-fg" class="text-xs whitespace-pre-wrap">—</dd></div>
            <div><dt class="font-semibold text-xs at-muted">Last background / push event</dt><dd id="at-diag-last-bg" class="text-xs whitespace-pre-wrap">—</dd></div>
            <div class="sm:col-span-2"><dt class="font-semibold text-xs at-muted">Last display attempt</dt><dd id="at-diag-last-display" class="text-xs whitespace-pre-wrap">—</dd></div>
            <div class="sm:col-span-2"><dt class="font-semibold text-xs at-muted">Recent errors / skips</dt><dd id="at-diag-errors" class="text-xs whitespace-pre-wrap text-amber-900">—</dd></div>
        </dl>
        <div class="flex flex-wrap gap-2">
            <button type="button" id="at-push-diag-test-local" class="at-btn at-btn--secondary at-btn--sm at-focusable">Test Local Notification</button>
            <button type="button" id="at-push-diag-test-firebase" class="at-btn at-btn--secondary at-btn--sm at-focusable">Test Firebase Notification</button>
            <button type="button" id="at-push-diag-burst" class="at-btn at-btn--secondary at-btn--sm at-focusable">Run 10× Firebase Burst Test</button>
            <button type="button" id="at-push-diag-queue-burst" class="at-btn at-btn--secondary at-btn--sm at-focusable">Run 10× Queue Burst Test</button>
            <button type="button" id="at-push-diag-refresh" class="at-btn at-btn--primary at-btn--sm at-focusable">Refresh Diagnostics</button>
        </div>
        <p class="text-xs at-muted">Burst test sends ten FCM messages to <strong>this device only</strong>, each with a unique <code>job_id</code> / trace (450ms apart). Compare FCM accepted vs message received vs display — not the same as “Sent” in admin logs alone.</p>
        <p id="at-push-diag-action-result" class="text-xs at-muted" role="status"></p>
        <div class="overflow-x-auto border rounded">
            <table class="min-w-full text-xs" id="at-push-diag-matrix">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="p-2 text-left">#</th>
                        <th class="p-2 text-left">Job / trace</th>
                        <th class="p-2 text-left">FCM accepted</th>
                        <th class="p-2 text-left">Received (fg/bg)</th>
                        <th class="p-2 text-left">Displayed</th>
                        <th class="p-2 text-left">Errors</th>
                    </tr>
                </thead>
                <tbody id="at-push-diag-matrix-body">
                    <tr><td class="p-2 text-at-muted" colspan="6">Run a burst test or refresh after queue/cron sends.</td></tr>
                </tbody>
            </table>
        </div>
        <p id="at-push-diag-matrix-summary" class="text-xs font-semibold"></p>
        <div>
            <h4 class="font-semibold text-xs mb-1">Event log (page + service worker)</h4>
            <pre id="at-push-diag-log" class="text-xs at-muted bg-gray-50 border rounded p-2 overflow-auto max-h-56 whitespace-pre-wrap">Open this panel and tap Refresh Diagnostics.</pre>
        </div>
    </div>
</details>
<?php endif; ?>

<?php if ($canManageChannels): ?>
<section class="at-admin-card at-firebase-form-wrap max-w-3xl" style="margin-bottom: 1.25rem" aria-labelledby="payment-pending-settings-title">
    <div class="at-admin-card__body">
        <h2 class="font-bold mb-2" id="payment-pending-settings-title">Payment pending alerts</h2>
        <p class="text-sm at-muted mb-3">This delay applies to the admin inbox and to every channel with the Payment pending event enabled.</p>
        <form method="post" class="flex flex-wrap items-end gap-3">
            <?= Csrf::field() ?>
            <input type="hidden" name="notification_channel" value="payment_pending_delay">
            <div>
                <label class="at-label" for="payment_pending_delay_minutes">Delay after order creation (minutes)</label>
                <input class="at-input at-focusable w-full" type="number" id="payment_pending_delay_minutes"
                       name="payment_pending_delay_minutes" min="<?= PushAdminSettings::MIN_PAYMENT_PENDING_DELAY ?>"
                       max="<?= PushAdminSettings::MAX_PAYMENT_PENDING_DELAY ?>" step="1"
                       value="<?= PushAdminSettings::paymentPendingDelayMinutes() ?>" required>
            </div>
            <button type="submit" class="at-btn at-btn--secondary at-focusable">Save delay</button>
        </form>
    </div>
</section>
<?php endif; ?>

<form method="post" id="firebase" class="at-admin-card at-firebase-form-wrap max-w-3xl space-y-6">
    <div class="at-admin-card__body space-y-6">
        <?= Csrf::field() ?>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-lg font-bold">Firebase Push</h2>
            <a class="at-btn at-btn--secondary at-btn--sm at-focusable" href="<?= Security::escape(url_base() . '/admin/push/send.php') ?>">Test Firebase notification</a>
        </div>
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
                <?php foreach ($eventTypes as $ev):
                    $field = 'event_' . str_replace('.', '_', $ev);
                    ?>
                <label class="flex items-center gap-2">
                    <input type="checkbox" name="<?= Security::escape($field) ?>" value="1"
                        <?= !empty($adminForm['events'][$ev]) ? 'checked' : '' ?>>
                    <span><?= Security::escape(AdminNotificationChannels::eventLabel($ev)) ?></span>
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

        <button type="submit" class="at-btn at-btn--primary">Save Firebase settings</button>
    </div>
</form>

<?php if ($canManageChannels): ?>
<div class="space-y-5 mt-5 max-w-3xl mx-auto">
    <?php foreach (['telegram' => 'Telegram', 'email' => 'Admin Email'] as $channel => $label):
        $telegram = $channel === 'telegram';
        $enabled = AdminNotificationChannels::enabled($channel);
        $events = AdminNotificationChannels::events($channel);
        $chat = $telegram ? AdminNotificationChannels::chatId() : '';
        $hasToken = $telegram && AdminNotificationChannels::hasBotToken();
        $recipients = $telegram ? [] : AdminNotificationChannels::emailRecipients();
        $configured = $telegram ? $hasToken && $chat !== '' : $recipients !== [] && SmtpSettingsService::readinessError() === null;
        $nonce = $_SESSION['admin_notification_test_nonce'][$channel] ??= Security::randomToken(16);
        $flash = $_SESSION['admin_notification_channel_flash'][$channel] ?? null;
        unset($_SESSION['admin_notification_channel_flash'][$channel]);
        ?>
        <section class="at-admin-card" id="<?= $channel ?>" aria-labelledby="<?= $channel ?>-heading">
            <div class="at-admin-card__body space-y-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="<?= $channel ?>-heading" class="text-lg font-bold"><?= $label ?></h2>
                    <span class="text-sm at-muted"><?= $configured ? 'Configured' : 'Setup required' ?> · <?= $enabled ? 'Enabled' : 'Disabled' ?></span>
                </div>
                <?php if ($flash !== null): ?>
                    <p class="at-alert <?= $flash['ok'] ? 'at-alert--success' : 'at-alert--error' ?>" role="status"><?= Security::escape($flash['message']) ?></p>
                <?php endif; ?>
                <form method="post" class="space-y-4">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="notification_channel" value="<?= $channel ?>">
                    <input type="hidden" name="notification_action" value="save">
                    <label class="flex items-center gap-2">
                        <input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
                        <span>Enable <?= $label ?> notifications</span>
                    </label>
                    <?php if ($telegram): ?>
                        <div class="grid sm:grid-cols-2 gap-4">
                            <div>
                                <label class="at-label" for="telegram-bot-token">Bot Token</label>
                                <input class="at-input at-focusable w-full" id="telegram-bot-token" type="password" name="bot_token"
                                       autocomplete="new-password" maxlength="150" placeholder="<?= $hasToken ? '••••••••••••' : 'Enter a Bot Token' ?>"
                                       aria-describedby="telegram-token-help">
                                <p id="telegram-token-help" class="text-xs at-muted mt-1"><?= $hasToken ? 'Leave blank to keep the saved token.' : 'Use the token issued to your Telegram bot.' ?></p>
                            </div>
                            <div>
                                <label class="at-label" for="telegram-chat">Chat ID or Group ID</label>
                                <input class="at-input at-focusable w-full" id="telegram-chat" name="chat_id"
                                       pattern="-?[0-9]{1,16}" maxlength="17" value="<?= Security::escape($chat) ?>">
                            </div>
                        </div>
                    <?php else: ?>
                        <div>
                            <label class="at-label" for="admin-email-recipients">Recipient email addresses</label>
                            <textarea class="at-input at-focusable w-full" id="admin-email-recipients" name="recipients" rows="3"
                                      aria-describedby="admin-email-help"><?= Security::escape(implode("
", $recipients)) ?></textarea>
                            <p id="admin-email-help" class="text-xs at-muted mt-1">Enter one address per line. Sends use the shared <a class="at-link" href="<?= Security::escape(url_base() . '/admin/settings/smtp.php') ?>">SMTP settings</a>.</p>
                        </div>
                    <?php endif; ?>
                    <fieldset>
                        <legend class="font-semibold mb-2">Events</legend>
                        <div class="grid sm:grid-cols-2 gap-2 text-sm">
                            <?php foreach ($eventTypes as $event): ?>
                                <label class="flex items-center gap-2">
                                    <input type="checkbox" name="events[<?= Security::escape($event) ?>]" value="1" <?= !empty($events[$event]) ? 'checked' : '' ?>>
                                    <span><?= Security::escape(AdminNotificationChannels::eventLabel($event)) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <button type="submit" class="at-btn at-btn--primary at-focusable">Save <?= $label ?> settings</button>
                </form>
                <form method="post" class="flex flex-wrap items-end gap-3 border-t pt-4" data-notification-test>
                    <?= Csrf::field() ?>
                    <input type="hidden" name="notification_channel" value="<?= $channel ?>">
                    <input type="hidden" name="notification_action" value="test">
                    <input type="hidden" name="test_nonce" value="<?= Security::escape($nonce) ?>">
                    <?php if (!$telegram && $recipients !== []): ?>
                        <div class="min-w-0">
                            <label class="at-label" for="admin-email-test-recipient">Test recipient</label>
                            <select id="admin-email-test-recipient" name="test_recipient" class="at-input at-focusable w-full">
                                <?php foreach ($recipients as $address): ?>
                                    <option value="<?= Security::escape($address) ?>"><?= Security::escape($address) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <button type="submit" class="at-btn at-btn--secondary at-focusable" <?= $configured ? '' : 'disabled' ?>>Test <?= $telegram ? 'Telegram' : 'Email' ?> notification</button>
                </form>
            </div>
        </section>
    <?php endforeach; ?>
</div>
<script>
    document.querySelectorAll('[data-notification-test]').forEach((form) => {
        form.addEventListener('submit', () => {
            const button = form.querySelector('button[type="submit"]');
            button.disabled = true;
            button.textContent = 'Sending test…';
            form.setAttribute('aria-busy', 'true');
        });
    });
</script>
<?php endif; ?>

<?php
if (Permission::can('push.admin.receive') && FirebaseProjectManager::publicWebConfig() !== null) {
    echo '<script type="module" src="' . Security::escape(asset_url('assets/js/admin-push-diagnostics.mjs')) . '"></script>';
}
admin_layout_end();