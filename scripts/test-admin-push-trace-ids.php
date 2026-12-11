<?php

declare(strict_types=1);

/**
 * Verifies admin diagnostic FCM payloads include unique job_id / push_trace_id for tracing.
 * Run: php scripts/test-admin-push-trace-ids.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$ref = new ReflectionClass(PushNotificationService::class);
$method = $ref->getMethod('buildMessage');
$method->setAccessible(true);

$trace = 'burst-test-trace-001';
/** @var array<string, mixed> $msg */
$msg = $method->invoke(null, 'fake-fid', 'web', 'fid', 'T', 'B', 'https://example.test/admin', [
    'notification_type' => 'admin.test',
    'push_trace_id' => $trace,
    'job_id' => $trace,
]);

$ok = true;
if (($msg['data']['job_id'] ?? '') !== $trace) {
    echo "FAIL job_id missing in data\n";
    $ok = false;
}
if (($msg['data']['push_trace_id'] ?? '') !== $trace) {
    echo "FAIL push_trace_id missing in data\n";
    $ok = false;
}

echo $ok ? "OK admin push trace ids in FCM data payload\n" : "Summary: FAILED\n";
exit($ok ? 0 : 1);