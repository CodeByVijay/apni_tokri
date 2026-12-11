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

$adminId = (int) AdminAuth::id();
$platform = strtolower(trim((string) ($body['platform'] ?? 'web')));
$permission = (string) ($body['permission'] ?? 'unknown');
$appVersion = isset($body['app_version']) ? (string) $body['app_version'] : null;

if ($platform === 'web') {
    $fid = trim((string) ($body['fid'] ?? $body['installation_id'] ?? ''));
    if ($fid === '') {
        Ajax::error('Firebase Installation ID (fid) is required for web.', 422, 'missing_fid');
    }
    $result = PushTokenService::registerAdmin($platform, $fid, $permission, $adminId, $appVersion, 'fid');
} elseif ($platform === 'android') {
    $token = trim((string) ($body['token'] ?? ''));
    if ($token === '') {
        Ajax::error('FCM token is required for Android.', 422, 'missing_token');
    }
    $result = PushTokenService::registerAdmin($platform, $token, $permission, $adminId, $appVersion, 'fcm_token');
} else {
    Ajax::error('Invalid platform.', 422);
}

if (empty($result['ok'])) {
    Ajax::error((string) ($result['message'] ?? 'Registration failed'), 422);
}

Ajax::success(['registration_id' => $result['registration_id'] ?? null], 'Registered');