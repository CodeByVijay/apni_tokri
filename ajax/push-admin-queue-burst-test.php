<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/admin/guard.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed', 405);
}

AdminGuard::requireAuthentication();
if (!Permission::can('push.admin.receive')) {
    Ajax::error('Forbidden', 403);
}

Csrf::requireValid();
$raw = file_get_contents('php://input');
$body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $_POST;
if (!is_array($body)) {
    $body = [];
}

$count = (int) ($body['count'] ?? 10);
if ($count < 1) {
    $count = 1;
}
if ($count > 10) {
    $count = 10;
}

if (!PushAdminSettings::adminPushEnabled()) {
    Ajax::error('Admin push is disabled in settings.', 422);
}
if (PushAdminSettings::adminDryRunOnly()) {
    Ajax::error('Disable dry-run mode to send real queue notifications.', 422);
}

$sessionId = 'qburst-' . time() . '-' . bin2hex(random_bytes(3));
$results = [];

for ($i = 1; $i <= $count; ++$i) {
    $label = 'Queue burst ' . $i . '/' . $count . ' · ' . $sessionId;
    $idem = 'push_admin:test:queue_burst:' . $sessionId . ':n' . $i;
    PushAdminNotificationService::enqueue(
        'admin.test',
        'admin.test.push',
        [
            'test_label' => $label,
            'order_number' => 'QB-' . $i,
        ],
        $idem
    );
    $proc = NotificationQueueService::claimAndProcessByIdempotencyKey('push_admin', $idem);
    $jobId = 0;
    try {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT id, status FROM notification_queue WHERE idempotency_key = ? LIMIT 1'
        );
        $stmt->execute([$idem]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $jobId = (int) ($row['id'] ?? 0);
        }
    } catch (Throwable $e) {
        // ignore
    }
    $results[] = [
        'index' => $i,
        'job_id' => $jobId > 0 ? (string) $jobId : null,
        'idempotency_key' => $idem,
        'queue_ok' => !empty($proc['ok']),
        'processed' => !empty($proc['processed']),
        'error' => (string) ($proc['error'] ?? ''),
    ];
    if (empty($proc['ok'])) {
        break;
    }
    if ($i < $count) {
        usleep(350000);
    }
}

Ajax::success(
    [
        'session_id' => $sessionId,
        'requested' => $count,
        'results' => $results,
    ],
    'Queue burst finished. Track each job_id in the delivery matrix on this device.'
);