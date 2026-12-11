<?php

declare(strict_types=1);

final class PushAdminQueueProcessor
{
    /**
     * @param array<string, mixed> $job
     * @return array{ok: bool, error?: string, retryable?: bool, permanent?: bool, skipped?: bool}
     */
    public static function processJob(array $job): array
    {
        $jobId = (int) ($job['id'] ?? 0);
        $leaseToken = (string) ($job['lease_token'] ?? '');
        $eventType = (string) ($job['event_type'] ?? '');
        $templateKey = (string) ($job['template_key'] ?? '');

        if ($jobId <= 0 || $leaseToken === '') {
            return ['ok' => false, 'error' => 'invalid_job', 'permanent' => true];
        }

        AppSettings::resetCache();
        if ($eventType === PushAdminNotificationService::EVENT_PENDING_PROCESSING) {
            $orderId = (int) (json_decode((string) ($job['payload_json'] ?? '{}'), true)['meta']['order_id'] ?? 0);
            if ($orderId > 0 && !PushAdminNotificationService::orderStillNeedsProcessingReminder($orderId)) {
                NotificationQueueService::markCancelledWithLease(
                    $jobId,
                    $leaseToken,
                    'order_no_longer_pending',
                    'Order no longer needs processing reminder.'
                );

                return ['ok' => true, 'skipped' => true];
            }
        }

        if (!PushAdminSettings::adminPushEnabled()) {
            NotificationQueueService::markCancelledWithLease(
                $jobId,
                $leaseToken,
                'admin_push_disabled',
                'Admin push disabled.'
            );

            return ['ok' => true, 'skipped' => true];
        }

        if ($eventType !== 'admin.test' && !PushAdminSettings::eventEnabled($eventType)) {
            NotificationQueueService::markCancelledWithLease(
                $jobId,
                $leaseToken,
                'event_disabled',
                'Event disabled in settings.'
            );

            return ['ok' => true, 'skipped' => true];
        }

        $payload = [];
        try {
            $decoded = json_decode((string) ($job['payload_json'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
            $payload = is_array($decoded) ? $decoded : [];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'malformed_payload', 'permanent' => true];
        }

        /** @var array<string, string|int|float|null> $vars */
        $vars = is_array($payload['vars'] ?? null) ? $payload['vars'] : [];
        $orderId = (int) ($payload['meta']['order_id'] ?? ($vars['order_id'] ?? 0));
        $paymentPending = $eventType === PushAdminNotificationService::EVENT_PAYMENT_PENDING;
        if ($paymentPending && !PushAdminNotificationService::orderStillAwaitsPayment($orderId)) {
            return self::cancelPaymentPendingJob($jobId, $leaseToken);
        }

        $tplKey = $templateKey !== '' ? $templateKey : (string) ($payload['template_key'] ?? '');
        $tpl = PushTemplateRepository::findActive($tplKey);
        if ($tpl === null) {
            return ['ok' => false, 'error' => 'missing_template', 'permanent' => true];
        }

        $adminIds = PushAdminRecipients::eligibleAdminUserIds($eventType);
        $devices = PushAdminRecipients::activeDevicesForAdmins($adminIds);
        $accepted = self::acceptedDeviceIds($jobId);
        $devices = array_filter($devices, static fn (array $device): bool => !isset($accepted[(int) $device['id']]));
        if ($devices === []) {
            if ($accepted !== []) {
                return NotificationQueueService::markSentWithLease($jobId, $leaseToken)
                    ? ['ok' => true] : ['ok' => false, 'error' => 'lease_lost'];
            }
            NotificationQueueService::markCancelledWithLease(
                $jobId,
                $leaseToken,
                'no_devices',
                'No active admin devices.'
            );

            return ['ok' => true, 'skipped' => true];
        }

        if (PushAdminSettings::adminDryRunOnly()) {
            self::logDryRunSummary($jobId, $eventType, $tplKey, $devices);

            return NotificationQueueService::markSentWithLease($jobId, $leaseToken)
                ? ['ok' => true, 'skipped' => true]
                : ['ok' => false, 'error' => 'lease_lost'];
        }

        $title = PushTemplateRepository::renderField((string) $tpl['title_template'], $vars);
        $body = PushTemplateRepository::renderField((string) $tpl['body_template'], $vars);
        $body = str_replace('\n', "\n", $body);
        $clickUrl = PushUrlValidator::resolveClickUrl((string) ($tpl['click_url_template'] ?? ''), $vars);
        if ($clickUrl !== null && str_starts_with($clickUrl, '/admin')) {
            $clickUrl = url_base() . $clickUrl;
        } elseif ($clickUrl !== null && !str_contains($clickUrl, '/admin/')) {
            $adminPath = (string) ($vars['click_url_admin'] ?? '');
            if ($adminPath !== '' && str_starts_with($adminPath, '/admin')) {
                $clickUrl = url_base() . $adminPath;
            }
        }

        $project = FirebaseProjectManager::activeProject(true);
        if ($project === null) {
            return ['ok' => false, 'error' => 'no_firebase_project', 'retryable' => true];
        }
        $sa = FirebaseCredentialManager::decryptStored($project['service_account_encrypted'] ?? null);
        if ($sa === null) {
            return ['ok' => false, 'error' => 'missing_credentials', 'retryable' => true];
        }
        $oauth = FirebaseOAuth::obtainAccessToken($sa, (int) $project['id']);
        if (empty($oauth['access_token'])) {
            return ['ok' => false, 'error' => 'oauth_failed', 'retryable' => true];
        }
        $accessToken = (string) $oauth['access_token'];
        $firebaseProjectId = (string) $project['firebase_project_id'];
        $attemptNum = (int) ($job['attempts'] ?? 0) + 1;
        $fcmAccepted = count($accepted);
        $retryableFailures = 0;

        foreach ($devices as $dev) {
            // Payment can change during OAuth or between device sends.
            if ($paymentPending && !PushAdminNotificationService::orderStillAwaitsPayment($orderId)) {
                return self::cancelPaymentPendingJob($jobId, $leaseToken);
            }
            $regId = (int) $dev['id'];
            $adminId = (int) $dev['admin_user_id'];
            $idem = 'push_admin:job:' . $jobId . ':dev:' . $regId . ':try:' . $attemptNum;
            $platform = (string) ($dev['platform'] ?? 'web');
            $logId = PushAdminDelivery::createPendingLog(
                $idem,
                $eventType,
                $adminId,
                $regId,
                $jobId,
                $attemptNum,
                $title,
                (int) $project['id'],
                $platform
            );
            $dataPayload = [
                'notification_type' => $eventType,
                'job_id' => (string) $jobId,
                'push_trace_id' => (string) $jobId,
            ];
            if ($orderId > 0) {
                $dataPayload['order_id'] = (string) $orderId;
                $dataPayload['business_event_id'] = $eventType . ':order:' . $orderId;
            } else {
                $dataPayload['business_event_id'] = $eventType . ':queue:' . $jobId;
            }
            if ($logId !== null && $logId > 0) {
                $dataPayload['delivery_log_id'] = (string) $logId;
                $ackToken = PushAdminDelivery::ackTokenForLog($logId);
                if ($ackToken !== null) {
                    $dataPayload['ack_token'] = $ackToken;
                }
            }

            $result = PushNotificationService::sendRawToDevice(
                $dev,
                $title,
                $body,
                $clickUrl,
                $dataPayload,
                $accessToken,
                $firebaseProjectId,
                (int) $project['id']
            );
            if ($logId !== null && $logId > 0) {
                PushAdminDelivery::finalizeLogAfterFcm($logId, $result);
            } else {
                self::logDeviceAttempt($idem, $eventType, $adminId, $regId, $jobId, $attemptNum, $title, $result);
            }
            if (!empty($result['ok'])) {
                ++$fcmAccepted;
            } elseif (!empty($result['retryable'])) {
                ++$retryableFailures;
            }
        }

        if ($retryableFailures > 0) {
            return ['ok' => false, 'error' => 'fcm_failed', 'retryable' => true];
        }
        if ($fcmAccepted === 0) {
            return ['ok' => false, 'error' => 'fcm_rejected', 'permanent' => true];
        }

        return NotificationQueueService::markSentWithLease($jobId, $leaseToken, true)
            ? ['ok' => true]
            : ['ok' => false, 'error' => 'lease_lost'];
    }

    private static function cancelPaymentPendingJob(int $jobId, string $leaseToken): array
    {
        NotificationQueueService::markCancelledWithLease(
            $jobId, $leaseToken, 'payment_no_longer_pending', NotificationQueueService::publicErrorMessage('payment_no_longer_pending')
        );

        return ['ok' => true, 'skipped' => true];
    }

    /**
     * @param list<array<string, mixed>> $devices
     */
    private static function logDryRunSummary(int $jobId, string $eventType, string $tplKey, array $devices): void
    {
        $idem = 'push_admin:dry_run:job:' . $jobId;
        $tplRow = PushTemplateRepository::findActive($tplKey);
        $dryTitle = is_array($tplRow) ? (string) ($tplRow['title_template'] ?? 'dry_run') : 'dry_run';
        self::logDeviceAttempt(
            $idem,
            $eventType,
            null,
            null,
            $jobId,
            1,
            $dryTitle,
            ['ok' => true, 'dry_run' => true, 'platform' => 'web', 'devices' => count($devices)]
        );
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function logDeviceAttempt(
        string $idempotencyKey,
        string $eventType,
        ?int $adminUserId,
        ?int $deviceRegId,
        int $queueId,
        int $attemptNum,
        string $title,
        array $result
    ): void {
        if (!PushSchema::tableReady('push_notification_logs')) {
            return;
        }
        $status = 'failed';
        if (!empty($result['dry_run'])) {
            $status = 'dry_run';
        } elseif (!empty($result['ok'])) {
            $status = 'sent';
        } elseif (!empty($result['skipped'])) {
            $status = 'skipped';
        }
        try {
            Install::ensureConnection();
            Database::pdo()->prepare(
                'INSERT INTO push_notification_logs
                 (event_id, firebase_project_id, platform, customer_id, admin_user_id, device_registration_id,
                  notification_queue_id, notification_type, status, http_status, failure_category,
                  provider_message_id, attempt_number, idempotency_key, title_redacted)
                 VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE status = VALUES(status), http_status = VALUES(http_status),
                    failure_category = VALUES(failure_category), provider_message_id = VALUES(provider_message_id)'
            )->execute([
                self::uuid(),
                $result['firebase_project_id'] ?? null,
                $result['platform'] ?? 'mixed',
                $adminUserId,
                $deviceRegId,
                $queueId,
                $eventType,
                $status,
                $result['http_status'] ?? null,
                $result['failure_category'] ?? null,
                $result['provider_message_id'] ?? null,
                $attemptNum,
                $idempotencyKey,
                mb_substr($title, 0, 191),
            ]);
        } catch (Throwable $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                error_log('PushAdminQueueProcessor::logDeviceAttempt');
            }
        }
    }

    /** IDs already accepted by Firebase for this occurrence, across all its attempts. */
    private static function acceptedDeviceIds(int $jobId): array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "SELECT device_registration_id FROM push_notification_logs WHERE notification_queue_id = ? AND status = 'sent'"
        );
        $stmt->execute([$jobId]);

        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    private static function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}