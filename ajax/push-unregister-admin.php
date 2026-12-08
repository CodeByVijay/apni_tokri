<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/admin/guard.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed', 405);
}

AdminGuard::requireAuthentication();
Csrf::requireValid();
$raw = file_get_contents('php://input');
$body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $_POST;
if (!is_array($body)) {
    $body = [];
}

$adminId = (int) AdminAuth::id();
$platform = strtolower(trim((string) ($body['platform'] ?? 'web')));
$fcmToken = trim((string) ($body['fid'] ?? $body['token'] ?? ''));

if ($adminId <= 0 || $fcmToken === '') {
    Ajax::error('Invalid request.', 422);
}

PushTokenService::revokeAdminDevicesForUser($adminId, $fcmToken);
Ajax::success(null, 'Unregistered');