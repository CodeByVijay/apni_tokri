<?php

declare(strict_types=1);

/**
 * Synchronous Firebase config for importScripts() in firebase-messaging-sw.js.
 * Public keys only (same surface as push-config.php). Must stay fast and cacheable.
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');

$config = FirebaseProjectManager::publicWebConfig();
if ($config === null) {
    echo "self.__AT_PUSH_BOOTSTRAP=null;\n";

    exit;
}

$payload = [
    'enabled' => true,
    'firebase' => [
        'apiKey' => $config['apiKey'],
        'authDomain' => $config['authDomain'],
        'projectId' => $config['projectId'],
        'storageBucket' => $config['storageBucket'],
        'messagingSenderId' => $config['messagingSenderId'],
        'appId' => $config['appId'],
        'measurementId' => $config['measurementId'],
    ],
    'vapidKey' => $config['vapidKey'],
    'configVersion' => $config['configVersion'],
    'notificationIcon' => PushNotificationService::publicNotificationIconUrl(),
];

$json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($json === false) {
    echo "self.__AT_PUSH_BOOTSTRAP=null;\n";

    exit;
}

echo 'self.__AT_PUSH_BOOTSTRAP=' . $json . ";\n";