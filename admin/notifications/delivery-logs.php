<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('notifications');

$statusFilter = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
$channelFilter = isset($_GET['channel']) ? trim((string) $_GET['channel']) : '';
$eventFilter = isset($_GET['event']) ? trim((string) $_GET['event']) : '';
$page = max(1, (int) ($_GET['page'] ?? 1));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Install::isSchemaReady()) {
    Csrf::requireValid();
    $action = (string) ($_POST['action'] ?? '');
    $jobId = (int) ($_POST['job_id'] ?? 0);
    $flashOk = false;
    $flashMsg = 'Invalid action.';
    if ($jobId > 0 && NotificationQueueService::tableReady()) {
        if ($action === 'retry') {
            $flashOk = NotificationQueueService::adminRetry($jobId);
            $flashMsg = $flashOk ? 'Notification queued for retry.' : 'Could not retry (only failed jobs are eligible).';
            if ($flashOk) {
                AuditLog::write('notification.retry', 'notification_queue', (string) $jobId);
            }
        } elseif ($action === 'cancel') {
            $flashOk = NotificationQueueService::adminCancel($jobId);
            $flashMsg = $flashOk ? 'Pending notification cancelled.' : 'Could not cancel (only pending jobs can be cancelled).';
            if ($flashOk) {
                AuditLog::write('notification.cancel', 'notification_queue', (string) $jobId);
            }
        }
    }
    admin_flash_set($flashMsg, $flashOk ? 'success' : 'error');
    $qs = http_build_query(array_filter([
        'status' => $statusFilter !== '' ? $statusFilter : null,
        'channel' => $channelFilter !== '' ? $channelFilter : null,
        'event' => $eventFilter !== '' ? $eventFilter : null,
        'page' => $page > 1 ? (string) $page : null,
    ]));
    header('Location: ' . url_base() . '/admin/notifications/delivery-logs.php' . ($qs !== '' ? '?' . $qs : ''));
    exit;
}

admin_layout_start(['pageTitle' => 'Notification delivery logs', 'activeAdminNav' => 'notifications']);

$pageHeading = 'Notification delivery logs';
$pageDescription = 'Track admin and customer notifications. Telegram and email show provider acceptance. Firebase job details show dry-run, acceptance, and device display.';
$breadcrumbs = [
    ['label' => 'Notifications', 'href' => url_base() . '/admin/notifications/index.php'],
    ['label' => 'Delivery logs'],
];
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

if (!Install::isSchemaReady() || !NotificationQueueService::tableReady()) {
    echo '<div class="at-alert at-alert--error">Apply migration <code>1.13.0_stage14_notifications_phase4.sql</code> to enable the notification queue.</div>';
    admin_layout_end();
    exit;
}

$counts = NotificationQueueService::countsByStatus();
$channels = [
    'push_admin' => 'Firebase Push',
    'telegram_admin' => 'Telegram',
    'admin_email' => 'Admin Email',
    'email' => 'All email',
    'sms' => 'SMS',
    'in_app' => 'In-app',
];
?>
<div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-5 gap-3 mb-5">
    <?php
    $statuses = ['pending', 'processing', 'sent', 'failed', 'cancelled'];
    foreach ($statuses as $st):
        $total = 0;
        foreach (['email', 'sms', 'in_app', 'push_admin', 'telegram_admin'] as $ch) {
            $total += (int) ($counts[$st . ':' . $ch] ?? 0);
        }
        ?>
    <div class="at-card"><div class="at-card__body">
        <p class="text-xs at-muted uppercase"><?= Security::escape($st) ?></p>
        <p class="text-2xl font-semibold"><?= (int) $total ?></p>
    </div></div>
    <?php endforeach; ?>
</div>

<form method="get" class="at-admin-toolbar">
    <div class="contents">
        <label class="text-sm">Status
            <select name="status" class="at-select at-focusable">
                <option value="">All</option>
                <?php foreach ($statuses as $st): ?>
                    <option value="<?= Security::escape($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= Security::escape($st) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="text-sm">Channel
            <select name="channel" class="at-select at-focusable">
                <option value="">All</option>
                <?php foreach ($channels as $ch => $label): ?>
                    <option value="<?= Security::escape($ch) ?>" <?= $channelFilter === $ch ? 'selected' : '' ?>><?= Security::escape($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="text-sm">Event contains
            <input type="text" name="event" class="at-input at-focusable" value="<?= Security::escape($eventFilter) ?>" placeholder="payment.success">
        </label>
        <button type="submit" class="at-btn at-btn--secondary at-focusable">Filter</button>
    </div>
</form>

<?php
$listQueryBase = array_filter([
    'status' => $statusFilter !== '' ? $statusFilter : null,
    'channel' => $channelFilter !== '' ? $channelFilter : null,
    'event' => $eventFilter !== '' ? $eventFilter : null,
    'page' => $page > 1 ? (string) $page : null,
]);
$list = NotificationQueueService::adminList(
    $statusFilter !== '' ? $statusFilter : null,
    $channelFilter !== '' ? $channelFilter : null,
    $eventFilter !== '' ? $eventFilter : null,
    $page,
    50
);
$rows = [];
foreach ($list['rows'] as $job) {
    $jobId = (int) ($job['id'] ?? 0);
    $viewQs = http_build_query(array_merge($listQueryBase, ['id' => (string) $jobId]));
    $viewHref = url_base() . '/admin/notifications/delivery-view.php?' . $viewQs;
    $action = '—';
    if (($job['status'] ?? '') === NotificationQueueService::STATUS_FAILED) {
        $action = 'retry';
    } elseif (($job['status'] ?? '') === NotificationQueueService::STATUS_PENDING) {
        $action = 'cancel';
    }
    $rows[] = [
        'id' => (string) ($job['id'] ?? ''),
        'event' => (string) ($job['event_type'] ?? ''),
        'channel' => NotificationQueueAdminDetailService::channelLabel($job),
        'recipient' => Security::escape((string) ($job['recipient'] ?? '')),
        'status' => $job['channel'] === 'push_admin' && $job['status'] === 'sent' ? 'completed' : (string) $job['status'],
        'attempts' => (string) (($job['attempts'] ?? 0) . '/' . ($job['max_attempts'] ?? 0)),
        'error' => ($job['error_code'] ?? '') !== '' ? NotificationQueueService::publicErrorMessage((string) $job['error_code']) : '',
        'created' => customer_format_datetime($job['created_at']),
        'processed' => $job['processed_at'] !== null ? customer_format_datetime($job['processed_at']) : '',
        'next_retry' => $job['status'] === 'pending' && $job['next_retry_at'] !== null
            ? customer_format_datetime($job['next_retry_at']) : '',
        '_job_id' => $jobId,
        '_action' => $action,
        '_view_href' => $viewHref,
    ];
}
?>
<div class="at-admin-table-wrap">
    <table class="at-admin-table at-admin-table--dense">
        <thead>
            <tr>
                <th>ID</th><th>Event</th><th>Channel</th><th>Recipient</th><th>Status</th><th class="is-num">Attempts</th><th>Error</th><th>Created</th><th>Processed</th><th>Next retry</th><th class="is-actions">Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td class="is-id"><?= Security::escape($r['id']) ?></td>
                <td><?= Security::escape($r['event']) ?></td>
                <td><?= Security::escape($r['channel']) ?></td>
                <td><?= $r['recipient'] ?></td>
                <td><?= admin_status_badge($r['status']) ?></td>
                <td class="is-num"><?= Security::escape($r['attempts']) ?></td>
                <td><?= Security::escape($r['error']) ?></td>
                <td class="is-nowrap"><?= Security::escape($r['created']) ?></td>
                <td class="is-nowrap"><?= Security::escape($r['processed'] ?: '—') ?></td>
                <td class="is-nowrap"><?= Security::escape($r['next_retry'] ?: '—') ?></td>
                <td class="is-actions">
                    <section class="flex flex-wrap gap-2 items-center justify-end">
                        <a href="<?= Security::escape((string) ($r['_view_href'] ?? '#')) ?>" class="at-btn at-btn--sm at-btn--ghost at-focusable">View</a>
                        <?php if ($r['_action'] === 'retry'): ?>
                            <form method="post" class="inline">
                                <?= Csrf::field() ?>
                                <input type="hidden" name="action" value="retry">
                                <input type="hidden" name="job_id" value="<?= (int) $r['_job_id'] ?>">
                                <button type="submit" class="at-btn at-btn--sm at-btn--secondary at-focusable">Retry</button>
                            </form>
                        <?php elseif ($r['_action'] === 'cancel'): ?>
                            <form method="post" class="inline">
                                <?= Csrf::field() ?>
                                <input type="hidden" name="action" value="cancel">
                                <input type="hidden" name="job_id" value="<?= (int) $r['_job_id'] ?>">
                                <button type="submit" class="at-btn at-btn--sm at-btn--danger at-focusable">Cancel</button>
                            </form>
                        <?php endif; ?>
                    </section>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($rows === []): ?>
            <tr><td colspan="11" class="at-muted p-4">No delivery jobs match this filter.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>
<p class="at-admin-pager">Showing page <?= (int) $page ?> · <?= (int) $list['total'] ?> total (payloads and secrets are never shown here).</p>
<?php
admin_layout_end();
