<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed', 405);
}

$raw = file_get_contents('php://input');
$body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $_POST;
if (!is_array($body)) {
    $body = [];
}

$logId = (int) ($body['delivery_log_id'] ?? 0);
$ackToken = trim((string) ($body['ack_token'] ?? ''));
$stage = trim((string) ($body['stage'] ?? ''));

if (AdminAuth::check()) {
    if (!Permission::can('push.admin.receive')) {
        Ajax::error('Forbidden', 403);
    }
}

$result = PushAdminDelivery::recordClientAck($logId, $ackToken, $stage);
if (empty($result['ok'])) {
    Ajax::error((string) ($result['message'] ?? 'Ack failed'), 422);
}

Ajax::success(['recorded' => true], (string) ($result['message'] ?? 'OK'));