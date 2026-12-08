<?php

declare(strict_types=1);

/**
 * Per-device admin push delivery acknowledgement (FCM accepted ≠ displayed).
 */
final class PushAdminDelivery
{
    private const STAGE_RECEIVED = 'device_received';
    private const STAGE_DISPLAYED = 'display_ok';

    public static function createPendingLog(
        string $idempotencyKey,
        string $eventType,
        int $adminUserId,
        int $deviceRegId,
        int $queueId,
        int $attemptNum,
        string $title,
        int $firebaseProjectRowId,
        string $platform
    ): ?int {
        if (!PushSchema::tableReady('push_notification_logs')) {
            return null;
        }
        try {
            Install::ensureConnection();
            $ackToken = bin2hex(random_bytes(16));
            $stage = PushSchema::columnReady('push_notification_logs', 'delivery_stage')
                ? 'queued'
                : null;
            if ($stage !== null) {
                Database::pdo()->prepare(
                    'INSERT INTO push_notification_logs
                     (event_id, firebase_project_id, platform, customer_id, admin_user_id, device_registration_id,
                      notification_queue_id, notification_type, status, delivery_stage, provider_message_id,
                      attempt_number, idempotency_key, title_redacted, ack_token)
                     VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?)'
                )->execute([
                    self::uuid(),
                    $firebaseProjectRowId,
                    $platform,
                    $adminUserId,
                    $deviceRegId,
                    $queueId,
                    $eventType,
                    'pending',
                    $stage,
                    $attemptNum,
                    $idempotencyKey,
                    mb_substr($title, 0, 191),
                    $ackToken,
                ]);
            } else {
                Database::pdo()->prepare(
                    'INSERT INTO push_notification_logs
                     (event_id, firebase_project_id, platform, customer_id, admin_user_id, device_registration_id,
                      notification_queue_id, notification_type, status, attempt_number, idempotency_key, title_redacted)
                     VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    self::uuid(),
                    $firebaseProjectRowId,
                    $platform,
                    $adminUserId,
                    $deviceRegId,
                    $queueId,
                    $eventType,
                    'pending',
                    $attemptNum,
                    $idempotencyKey,
                    mb_substr($title, 0, 191),
                ]);
            }

            return (int) Database::pdo()->lastInsertId();
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return null;
            }
            error_log('PushAdminDelivery::createPendingLog');

            return null;
        }
    }

    /**
     * @param array<string, mixed> $result
     */
    public static function finalizeLogAfterFcm(int $logId, array $result): void
    {
        if ($logId <= 0 || !PushSchema::tableReady('push_notification_logs')) {
            return;
        }
        $status = 'failed';
        if (!empty($result['ok'])) {
            $status = 'sent';
        }
        $stage = 'failed';
        if (!empty($result['ok'])) {
            $stage = 'fcm_accepted';
        } elseif (!empty($result['token_invalid'])) {
            $stage = 'failed_permanent';
        } else {
            $stage = 'failed_retryable';
        }
        try {
            Install::ensureConnection();
            if (PushSchema::columnReady('push_notification_logs', 'delivery_stage')) {
                Database::pdo()->prepare(
                    'UPDATE push_notification_logs
                     SET status = ?, delivery_stage = ?, http_status = ?, failure_category = ?,
                         provider_message_id = ?, platform = COALESCE(?, platform)
                     WHERE id = ?'
                )->execute([
                    $status,
                    $stage,
                    $result['http_status'] ?? null,
                    $result['failure_category'] ?? null,
                    $result['provider_message_id'] ?? null,
                    $result['platform'] ?? null,
                    $logId,
                ]);
            } else {
                Database::pdo()->prepare(
                    'UPDATE push_notification_logs
                     SET status = ?, http_status = ?, failure_category = ?, provider_message_id = ?,
                         platform = COALESCE(?, platform)
                     WHERE id = ?'
                )->execute([
                    $status,
                    $result['http_status'] ?? null,
                    $result['failure_category'] ?? null,
                    $result['provider_message_id'] ?? null,
                    $result['platform'] ?? null,
                    $logId,
                ]);
            }
        } catch (Throwable $e) {
            error_log('PushAdminDelivery::finalizeLogAfterFcm');
        }
    }

    public static function ackTokenForLog(int $logId): ?string
    {
        if ($logId <= 0 || !PushSchema::columnReady('push_notification_logs', 'ack_token')) {
            return null;
        }
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare('SELECT ack_token FROM push_notification_logs WHERE id = ? LIMIT 1');
            $stmt->execute([$logId]);

            $t = $stmt->fetchColumn();

            return is_string($t) && $t !== '' ? $t : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @return array{ok: bool, message?: string}
     */
    public static function recordClientAck(int $logId, string $ackToken, string $stage): array
    {
        if ($logId <= 0 || $ackToken === '' || !PushSchema::tableReady('push_notification_logs')) {
            return ['ok' => false, 'message' => 'Invalid acknowledgement.'];
        }
        if (!in_array($stage, [self::STAGE_RECEIVED, self::STAGE_DISPLAYED], true)) {
            return ['ok' => false, 'message' => 'Invalid stage.'];
        }
        if (!PushSchema::columnReady('push_notification_logs', 'ack_token')) {
            return ['ok' => true, 'message' => 'Ack recorded (legacy schema).'];
        }
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                'SELECT id, ack_token, delivery_stage, admin_user_id
                 FROM push_notification_logs WHERE id = ? LIMIT 1'
            );
            $stmt->execute([$logId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || !hash_equals((string) ($row['ack_token'] ?? ''), $ackToken)) {
                return ['ok' => false, 'message' => 'Forbidden.'];
            }
            $adminId = AdminAuth::id();
            if ($adminId !== null && (int) ($row['admin_user_id'] ?? 0) !== (int) $adminId) {
                return ['ok' => false, 'message' => 'Forbidden.'];
            }
            if ($stage === self::STAGE_DISPLAYED) {
                Database::pdo()->prepare(
                    'UPDATE push_notification_logs
                     SET delivery_stage = ?, client_displayed_at = COALESCE(client_displayed_at, NOW()),
                         client_received_at = COALESCE(client_received_at, NOW())
                     WHERE id = ?'
                )->execute([$stage, $logId]);
            } else {
                Database::pdo()->prepare(
                    'UPDATE push_notification_logs
                     SET delivery_stage = IF(delivery_stage = ?, delivery_stage, ?),
                         client_received_at = COALESCE(client_received_at, NOW())
                     WHERE id = ?'
                )->execute([self::STAGE_DISPLAYED, self::STAGE_RECEIVED, $logId]);
            }

            return ['ok' => true, 'message' => 'Acknowledged.'];
        } catch (Throwable $e) {
            error_log('PushAdminDelivery::recordClientAck');

            return ['ok' => false, 'message' => 'Could not record acknowledgement.'];
        }
    }

    private static function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}