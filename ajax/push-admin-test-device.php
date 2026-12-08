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
$title = trim((string) ($body['title'] ?? 'Veggie Tokri diagnostics'));
$bodyText = trim((string) ($body['body'] ?? 'Firebase test to this device only.'));

$result = PushNotificationService::sendAdminTestToOwnWebDevice($fid, $title, $bodyText);
if (empty($result['ok'])) {
    Ajax::error((string) ($result['message'] ?? 'Send failed'), 422);
}

Ajax::success(['sent' => true], (string) ($result['message'] ?? 'Sent.'));