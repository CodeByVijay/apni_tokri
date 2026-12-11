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

$fid = trim((string) ($body['fid'] ?? ''));
$count = (int) ($body['count'] ?? 10);
if ($count < 1) {
    $count = 1;
}
if ($count > 10) {
    $count = 10;
}

$sessionId = 'burst-' . time() . '-' . bin2hex(random_bytes(3));
$results = [];
for ($i = 1; $i <= $count; ++$i) {
    $traceId = $sessionId . '-n' . $i;
    $title = 'Veggie Tokri burst ' . $i . '/' . $count;
    $bodyText = 'Delivery trace ' . $traceId;
    $send = PushNotificationService::sendAdminTestToOwnWebDevice($fid, $title, $bodyText, $traceId);
    $results[] = [
        'index' => $i,
        'push_trace_id' => $traceId,
        'ok' => !empty($send['ok']),
        'message' => (string) ($send['message'] ?? ''),
        'provider_message_id' => $send['provider_message_id'] ?? null,
    ];
    if (empty($send['ok'])) {
        break;
    }
    if ($i < $count) {
        usleep(450000);
    }
}

Ajax::success(
    [
        'session_id' => $sessionId,
        'requested' => $count,
        'sent_attempts' => count($results),
        'results' => $results,
    ],
    'Burst test finished (FCM acceptance per row; device receipt is tracked in diagnostics).'
);