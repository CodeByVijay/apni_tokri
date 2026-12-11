<?php

declare(strict_types=1);

/**
 * MySQL-backed notification queue (Stage 14.4).
 *
 * External delivery is at-least-once: if SMTP/SMS accepts a message and the worker
 * crashes before marking the row sent, lease recovery may retry and duplicate delivery
 * until idempotency or provider-side dedupe applies. We do not claim exactly-once delivery.
 */
final class NotificationQueueService
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    private const CHANNELS = ['email', 'sms', 'in_app', 'push_admin', AdminNotificationChannels::TELEGRAM];

    /** Lease must exceed worst-case transport time plus recovery margin (see recommendedLeaseSeconds). */
    public const LEASE_SECONDS = 180;
    public const DEFAULT_MAX_ATTEMPTS = 5;
    public const DEFAULT_BATCH = 10;
    public const MAX_BATCH = 20;
    public const MAX_WORKER_RUNTIME_SECONDS = 45;

    public static function tableReady(): bool
    {
        if (!Install::isSchemaReady()) {
            return false;
        }
        try {
            Install::ensureConnection();
            $n = (int) Database::pdo()->query(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_queue'"
            )->fetchColumn();

            return $n > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, created?: bool, id?: int, duplicate?: bool}
     */
    public static function enqueue(
        string $eventType,
        string $channel,
        string $recipient,
        ?string $recipientRef,
        string $templateKey,
        array $payload,
        string $idempotencyKey,
        ?string $scheduledAt = null,
        ?int $maxAttempts = null
    ): array {
        if (!self::tableReady()) {
            return ['ok' => false];
        }
        if (!in_array($channel, self::CHANNELS, true)) {
            return ['ok' => false];
        }
        if ($recipient === '' || $templateKey === '' || $idempotencyKey === '') {
            return ['ok' => false];
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return ['ok' => false];
        }

        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                'INSERT INTO notification_queue
                 (event_type, channel, recipient, recipient_ref, template_key, payload_json, status,
                  idempotency_key, max_attempts, scheduled_at, next_retry_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $eventType,
                $channel,
                $recipient,
                $recipientRef,
                $templateKey,
                $json,
                self::STATUS_PENDING,
                $idempotencyKey,
                $maxAttempts ?? self::DEFAULT_MAX_ATTEMPTS,
                $scheduledAt,
                $scheduledAt,
            ]);

            return ['ok' => true, 'created' => true, 'id' => (int) Database::pdo()->lastInsertId()];
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return ['ok' => true, 'created' => false, 'duplicate' => true];
            }
            error_log('NotificationQueueService::enqueue failed');

            return ['ok' => false];
        }
    }

    public static function recoverStaleProcessing(): int
    {
        if (!self::tableReady()) {
            return 0;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "UPDATE notification_queue SET status = ?, lease_token = NULL, lease_expires_at = NULL, processing_started_at = NULL
             WHERE status = ? AND lease_expires_at IS NOT NULL AND lease_expires_at < NOW()"
        );
        $stmt->execute([self::STATUS_PENDING, self::STATUS_PROCESSING]);

        return $stmt->rowCount();
    }

    /**
     * @return list<int>
     */
    public static function claimBatch(int $limit = self::DEFAULT_BATCH): array
    {
        if (!self::tableReady()) {
            return [];
        }

        self::recoverStaleProcessing();
        $pdo = Database::pdo();
        $candidates = $pdo->prepare(
            "SELECT id FROM notification_queue
             WHERE status = ?
               AND (scheduled_at IS NULL OR scheduled_at <= NOW())
               AND (next_retry_at IS NULL OR next_retry_at <= NOW())
             ORDER BY CASE WHEN channel = 'push_admin'
                              OR COALESCE(next_retry_at, scheduled_at, created_at) <= NOW() - INTERVAL 1 MINUTE
                         THEN 0 ELSE 1 END,
                      COALESCE(next_retry_at, scheduled_at, created_at), id
             LIMIT " . max(1, min(self::MAX_BATCH, $limit))
        );
        $ids = [];
        // Concurrent workers may select the same row. The conditional update lets only one claim it.
        for ($pass = 0; $pass < 3 && count($ids) < $limit; ++$pass) {
            $candidates->execute([self::STATUS_PENDING]);
            $dueIds = $candidates->fetchAll(PDO::FETCH_COLUMN);
            if ($dueIds === []) {
                break;
            }
            foreach ($dueIds as $id) {
                if (self::claimPendingJob((int) $id)) {
                    $ids[] = (int) $id;
                    if (count($ids) >= $limit) {
                        break;
                    }
                }
            }
        }

        return $ids;
    }

    private static function claimPendingJob(int $id): bool
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE notification_queue
             SET status = ?, lease_token = ?, lease_expires_at = ?, processing_started_at = NOW()
             WHERE id = ? AND status = ?
               AND (scheduled_at IS NULL OR scheduled_at <= NOW())
               AND (next_retry_at IS NULL OR next_retry_at <= NOW())'
        );
        $stmt->execute([
            self::STATUS_PROCESSING,
            Security::randomToken(16),
            date('Y-m-d H:i:s', time() + self::recommendedLeaseSeconds()),
            $id,
            self::STATUS_PENDING,
        ]);

        return $stmt->rowCount() === 1;
    }

    public static function resolveBatchSize(?int $override = null): int
    {
        $raw = $override;
        if ($raw === null) {
            $env = getenv('NOTIFICATION_QUEUE_BATCH');
            $raw = $env !== false && $env !== '' ? (int) $env : self::DEFAULT_BATCH;
        }
        if ($raw < 1) {
            $raw = self::DEFAULT_BATCH;
        }

        return min(self::MAX_BATCH, $raw);
    }

    public static function resolveMaxRuntimeSeconds(?int $override = null): int
    {
        $raw = $override;
        if ($raw === null) {
            $env = getenv('NOTIFICATION_QUEUE_MAX_RUNTIME');
            $raw = $env !== false && $env !== '' ? (int) $env : self::MAX_WORKER_RUNTIME_SECONDS;
        }
        if ($raw < 10) {
            $raw = self::MAX_WORKER_RUNTIME_SECONDS;
        }

        return min(120, $raw);
    }

    /** Upper bound for a single SMTP or HTTP SMS call (seconds). */
    public static function maxTransportTimeoutSeconds(): int
    {
        $smtp = (int) (AppSettings::get(SmtpSettingsService::KEY_TIMEOUT, '15') ?? '15');
        if ($smtp < 1) {
            $smtp = 15;
        }
        if ($smtp > 120) {
            $smtp = 120;
        }

        return max($smtp, SmsHttpResponsePolicy::timeoutSeconds(), AdminNotificationChannels::TELEGRAM_TIMEOUT);
    }

    /** Do not start another job unless at least this many seconds remain in the worker budget. */
    public static function minSecondsRequiredToStartJob(): int
    {
        $transport = self::maxTransportTimeoutSeconds();
        $cap = max(1, self::MAX_WORKER_RUNTIME_SECONDS - 3);

        return min($cap, $transport + 2);
    }

    public static function recommendedLeaseSeconds(): int
    {
        return max(self::LEASE_SECONDS, self::maxTransportTimeoutSeconds() + 60);
    }

    /**
     * One-shot worker pass for cron (no persistent loop). Claims at most $batchLimit jobs,
     * respecting $maxRuntimeSeconds checked between claims and between jobs.
     *
     * @return array{
     *   recovered: int,
     *   claimed: int,
     *   sent: int,
     *   failed: int,
     *   retry_scheduled: int,
     *   stop_reason: string
     * }
     */
    public static function runWorker(int $batchLimit, int $maxRuntimeSeconds, ?float $startedAt = null): array
    {
        $startedAt = $startedAt ?? microtime(true);
        $deadline = $startedAt + $maxRuntimeSeconds;
        $recovered = self::recoverStaleProcessing();
        $claimed = 0;
        $sent = 0;
        $failed = 0;
        $retryScheduled = 0;
        $stopReason = 'empty_queue';

        while ($claimed < $batchLimit) {
            $remainingBudget = $deadline - microtime(true);
            if ($remainingBudget < self::minSecondsRequiredToStartJob()) {
                $stopReason = $claimed > 0 ? 'budget_after_processing' : 'budget_before_claim';
                break;
            }

            $ids = self::claimBatch(1);
            if ($ids === []) {
                $stopReason = $claimed > 0 ? 'batch_complete' : 'empty_queue';
                break;
            }

            foreach ($ids as $id) {
                $claimed++;
                $result = self::processJob((int) $id);
                if (empty($result['skipped'])) {
                    if (!empty($result['ok'])) {
                        $sent++;
                    } elseif (!empty($result['permanent'])) {
                        $failed++;
                    } else {
                        $retryScheduled++;
                    }
                }

                if ($claimed >= $batchLimit) {
                    $stopReason = 'batch_limit';
                    break 2;
                }

                if ($deadline - microtime(true) < self::minSecondsRequiredToStartJob()) {
                    $stopReason = 'budget_after_processing';
                    break 2;
                }
            }
        }

        if ($claimed >= $batchLimit && $stopReason === 'empty_queue') {
            $stopReason = 'batch_limit';
        }

        return [
            'recovered' => $recovered,
            'claimed' => $claimed,
            'sent' => $sent,
            'failed' => $failed,
            'retry_scheduled' => $retryScheduled,
            'stop_reason' => $stopReason,
        ];
    }

    /**
     * Claim and process a single pending job by idempotency key (does not touch other queue rows).
     *
     * @return array{ok: bool, processed?: bool, duplicate?: bool, error?: string, permanent?: bool}
     */
    public static function claimAndProcessByIdempotencyKey(string $channel, string $idempotencyKey): array
    {
        if (!self::tableReady() || $idempotencyKey === '' || !in_array($channel, self::CHANNELS, true)) {
            return ['ok' => false, 'error' => 'invalid_request'];
        }

        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                'SELECT id FROM notification_queue WHERE channel = ? AND idempotency_key = ? AND status = ? LIMIT 1'
            );
            $stmt->execute([$channel, $idempotencyKey, self::STATUS_PENDING]);
            $jobId = (int) $stmt->fetchColumn();
            if ($jobId <= 0 || !self::claimPendingJob($jobId)) {
                return ['ok' => true, 'processed' => false, 'duplicate' => true];
            }

            $result = self::processJob($jobId);

            return array_merge(['processed' => !empty($result['ok'])], $result);
        } catch (Throwable $e) {
            error_log('NotificationQueueService::claimAndProcessByIdempotencyKey');

            return ['ok' => false, 'error' => 'claim_failed'];
        }
    }

    /**
     * @return array{ok: bool, permanent?: bool, error?: string}
     */
    public static function processJob(int $jobId): array
    {
        if (!self::tableReady()) {
            return ['ok' => false, 'error' => 'queue_unavailable'];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM notification_queue WHERE id = ? LIMIT 1');
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job || (string) ($job['status'] ?? '') !== self::STATUS_PROCESSING) {
            return ['ok' => false, 'error' => 'not_claimed'];
        }

        $leaseToken = (string) ($job['lease_token'] ?? '');
        $eventType = (string) ($job['event_type'] ?? '');
        $templateKey = (string) ($job['template_key'] ?? '');
        if ($eventType === 'order.placed' || $templateKey === 'order.placed.email') {
            $orderId = OrderEmailContext::orderIdFromPlacedEmailIdempotencyKey((string) ($job['idempotency_key'] ?? ''));
            if ($orderId !== null && !OrderEmailContext::shouldSendPendingPaymentEmail($orderId)) {
                self::markCancelledWithLease($jobId, $leaseToken, 'order_already_paid', 'Pending payment email no longer applicable.');

                return ['ok' => true, 'skipped' => true];
            }
        }
        if ($eventType === 'payment.failed' || $templateKey === 'payment.failed.email') {
            $orderId = OrderEmailContext::orderIdFromPaymentFailedEmailIdempotencyKey((string) ($job['idempotency_key'] ?? ''));
            if ($orderId !== null && !OrderEmailContext::shouldSendPaymentFailedEmail($orderId)) {
                self::markCancelledWithLease($jobId, $leaseToken, 'payment_retry_unavailable', 'Payment failure email no longer applicable.');

                return ['ok' => true, 'skipped' => true];
            }
        }

        $channelEarly = (string) ($job['channel'] ?? '');
        $channel = $channelEarly;
        if ($channelEarly === 'push_admin') {
            try {
                $pushResult = PushAdminQueueProcessor::processJob($job);
            } catch (Throwable $e) {
                error_log('NotificationQueueService::processJob Firebase transport error');
                $pushResult = ['ok' => false, 'error' => 'fcm_failed', 'retryable' => true];
            }
            if (!empty($pushResult['ok'])) {
                return $pushResult;
            }
            if (empty($pushResult['permanent']) && !empty($pushResult['retryable'])) {
                $pushResult['permanent'] = self::markFailed(
                    $jobId,
                    $leaseToken,
                    (string) ($pushResult['error'] ?? 'push_failed'),
                    self::publicErrorMessage((string) ($pushResult['error'] ?? '')),
                    false
                );
            } elseif (!empty($pushResult['permanent'])) {
                self::markFailed(
                    $jobId,
                    $leaseToken,
                    (string) ($pushResult['error'] ?? 'push_failed'),
                    self::publicErrorMessage((string) ($pushResult['error'] ?? '')),
                    true
                );
            }

            return $pushResult;
        }

        $payload = [];
        if (!empty($job['payload_json'])) {
            try {
                $decoded = json_decode((string) $job['payload_json'], true, 512, JSON_THROW_ON_ERROR);
                $payload = is_array($decoded) ? $decoded : [];
            } catch (Throwable $e) {
                self::markFailed($jobId, $leaseToken, 'malformed_payload', 'Notification payload is invalid.', true);

                return ['ok' => false, 'permanent' => true];
            }
        }

        $telegram = $channelEarly === AdminNotificationChannels::TELEGRAM;
        $adminEmail = $channelEarly === 'email' && ($job['recipient_ref'] ?? '') === AdminNotificationChannels::EMAIL_RECIPIENT_REF;
        if ($telegram || $adminEmail) {
            AppSettings::resetCache();
            if (!AdminNotificationChannels::permitsRecipient($telegram ? 'telegram' : 'email', $eventType, (string) $job['recipient'])) {
                self::markCancelledWithLease($jobId, $leaseToken, 'admin_delivery_disabled', self::publicErrorMessage('admin_delivery_disabled'));
                return ['ok' => true, 'skipped' => true];
            }
            if ($eventType === PushAdminNotificationService::EVENT_PENDING_PROCESSING
                && !PushAdminNotificationService::orderStillNeedsProcessingReminder((int) ($payload['order_id'] ?? 0))) {
                self::markCancelledWithLease($jobId, $leaseToken, 'order_no_longer_pending', 'Order no longer needs processing.');
                return ['ok' => true, 'skipped' => true];
            }
        }

        try {
            if ($telegram) {
                if (!isset($payload['title'], $payload['reference'], $payload['details'], $payload['event_date'], $payload['details_url'])) {
                    self::markFailed($jobId, $leaseToken, 'malformed_payload', self::publicErrorMessage('malformed_payload'), true);
                    return ['ok' => false, 'permanent' => true];
                }
                $rendered = ['text' => AdminNotificationChannels::telegramText($payload)];
            } elseif ($eventType === 'cart.recovery' && !empty($payload['recovery_html'])) {
                $reminderId = (int) ($payload['reminder_id'] ?? 0);
                if ($reminderId > 0 && !self::revalidateCartRecoveryBeforeSend($reminderId, $job, $jobId, $leaseToken)) {
                    return ['ok' => true, 'skipped' => true];
                }
                $customerId = self::customerIdFromRecipientRef((string) ($job['recipient_ref'] ?? ''));
                $unsub = CustomerMarketingPreferences::requireMarketingUnsubscribeUrl((int) $customerId, 'email');
                if (empty($unsub['ok'])) {
                    $msg = (string) ($unsub['message'] ?? 'Unsubscribe link is required for marketing email.');
                    self::markFailed($jobId, $leaseToken, 'missing_unsubscribe', $msg, true);
                    if ($reminderId > 0) {
                        CartRecoveryReminderPolicy::syncReminderAfterQueueFailure($reminderId, $msg, true);
                    }

                    return ['ok' => false, 'permanent' => true];
                }
                $unsubUrl = (string) ($unsub['url'] ?? '');
                $rendered = CartRecoveryEmailCompliance::apply([
                    'subject' => (string) ($payload['recovery_subject'] ?? ''),
                    'html' => (string) ($payload['recovery_html'] ?? ''),
                    'text' => (string) ($payload['recovery_text'] ?? ''),
                    'whatsapp' => '',
                ], $unsubUrl);
            } elseif ($channel === 'email' && class_exists('PartnerEmailRenderer')
                && (strpos($eventType, 'partner.') === 0 || $eventType === PartnerEmailRenderer::EVENT_ADMIN_RECONSIDERATION)) {
                $rendered = PartnerEmailRenderer::renderByEventType($eventType, $payload);
                if ($rendered === null) {
                    self::markFailed($jobId, $leaseToken, 'render_failed', 'Could not render Partner Hub email.', true);

                    return ['ok' => false, 'permanent' => true];
                }
            } else {
                $template = NotificationTemplateRepository::findByKey($templateKey);
                if ($template === null) {
                    self::markFailed($jobId, $leaseToken, 'missing_template', 'Template not found or inactive.', true);

                    return ['ok' => false, 'permanent' => true];
                }

                $rendered = NotificationTemplateRenderer::renderForChannel($template, $payload);
            }
        } catch (Throwable $e) {
            error_log('NotificationQueueService::processJob render error: ' . $e->getMessage());
            $terminal = self::markFailed($jobId, $leaseToken, 'render_error', 'Could not render notification.', false);

            return ['ok' => false, 'permanent' => $terminal];
        }

        try {
            if (($telegram || $adminEmail) && $eventType === PushAdminNotificationService::EVENT_PAYMENT_PENDING
                && !PushAdminNotificationService::orderStillAwaitsPayment((int) ($payload['order_id'] ?? 0))) {
                self::markCancelledWithLease(
                    $jobId, $leaseToken, 'payment_no_longer_pending', self::publicErrorMessage('payment_no_longer_pending')
                );

                return ['ok' => true, 'skipped' => true];
            }
            if ($telegram) {
                $result = AdminNotificationChannels::sendTelegram((string) $job['recipient'], $rendered['text']);
            } elseif ($channel === 'email') {
                $result = self::sendEmail($job, $rendered);
            } elseif ($channel === 'sms') {
                $result = self::sendSms($job, $rendered);
            } elseif ($channel === 'in_app') {
                $result = self::sendInApp($job, $rendered);
            } else {
                self::markFailed($jobId, $leaseToken, 'bad_channel', 'Unsupported channel.', true);

                return ['ok' => false, 'permanent' => true];
            }
        } catch (Throwable $e) {
            error_log('NotificationQueueService::processJob transport error');
            $result = ['ok' => false, 'error' => 'transport_error', 'retryable' => true];
        }

        if (!empty($result['ok'])) {
            if (self::markSentWithLease($jobId, $leaseToken, $telegram || $adminEmail)) {
                if ($eventType === 'cart.recovery') {
                    self::markCartRecoveryReminderSent($payload, $jobId);
                }

                return ['ok' => true];
            }

            return ['ok' => false, 'error' => 'lease_lost'];
        }

        $retryable = !empty($result['retryable']);
        $permanent = !empty($result['permanent']) || !$retryable;
        $terminal = self::markFailed(
            $jobId,
            $leaseToken,
            (string) ($result['error'] ?? 'send_failed'),
            self::publicErrorMessage((string) ($result['error'] ?? '')),
            $permanent,
            (int) ($result['retry_after'] ?? 0)
        );
        if ($eventType === 'cart.recovery' && $permanent) {
            CartRecoveryReminderPolicy::syncReminderAfterQueueFailure(
                (int) ($payload['reminder_id'] ?? 0),
                self::publicErrorMessage((string) ($result['error'] ?? '')),
                true
            );
        }

        return ['ok' => false, 'permanent' => $terminal];
    }

    /** Fence completion so a stale worker cannot overwrite a newer claim. */
    public static function markSentWithLease(int $jobId, string $leaseToken, bool $countAttempt = false): bool
    {
        if ($leaseToken === '') {
            return false;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "UPDATE notification_queue SET status = ?, sent_at = NOW(), processed_at = NOW(), attempts = LEAST(255, attempts + ?),
             error_code = NULL, error_message = NULL, lease_token = NULL, lease_expires_at = NULL, processing_started_at = NULL
             WHERE id = ? AND status = ? AND lease_token = ?"
        );
        $stmt->execute([self::STATUS_SENT, (int) $countAttempt, $jobId, self::STATUS_PROCESSING, $leaseToken]);

        return $stmt->rowCount() === 1;
    }

    public static function markCancelledWithLease(
        int $jobId,
        string $leaseToken,
        string $errorCode,
        string $errorMessage
    ): bool {
        if ($leaseToken === '') {
            return false;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "UPDATE notification_queue SET status = ?, processed_at = NOW(),
             error_code = ?, error_message = ?, lease_token = NULL, lease_expires_at = NULL, processing_started_at = NULL
             WHERE id = ? AND status = ? AND lease_token = ?"
        );
        $stmt->execute([
            self::STATUS_CANCELLED,
            mb_substr($errorCode, 0, 64),
            mb_substr($errorMessage, 0, 255),
            $jobId,
            self::STATUS_PROCESSING,
            $leaseToken,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Drop stale pending-payment email when payment captured (idempotent).
     */
    public static function cancelPendingByIdempotencyKey(string $idempotencyKey, string $reasonCode = 'superseded'): bool
    {
        if (!self::tableReady() || $idempotencyKey === '') {
            return false;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "UPDATE notification_queue SET status = ?, processed_at = NOW(), error_code = ?,
             error_message = 'Cancelled before send.', lease_token = NULL, lease_expires_at = NULL, processing_started_at = NULL
             WHERE idempotency_key = ? AND status IN (?, ?)"
        );
        $stmt->execute([
            self::STATUS_CANCELLED,
            mb_substr($reasonCode, 0, 64),
            $idempotencyKey,
            self::STATUS_PENDING,
            self::STATUS_PROCESSING,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $rendered
     * @return array{ok: bool, error?: string, retryable?: bool, permanent?: bool}
     */
    private static function sendEmail(array $job, array $rendered): array
    {
        $adminEmail = ($job['recipient_ref'] ?? '') === AdminNotificationChannels::EMAIL_RECIPIENT_REF;
        if (SmtpSettingsService::readinessError() !== null) {
            return $adminEmail
                ? ['ok' => false, 'error' => 'admin_smtp_not_ready']
                : ['ok' => false, 'error' => 'smtp_disabled', 'retryable' => true];
        }
        $to = trim((string) ($job['recipient'] ?? ''));
        if (!Validation::email($to)) {
            return ['ok' => false, 'error' => 'invalid_recipient', 'permanent' => true];
        }
        $subject = trim((string) ($rendered['subject'] ?? ''));
        $text = trim((string) ($rendered['text'] ?? ''));
        $html = trim((string) ($rendered['html'] ?? ''));
        if ($subject === '' || ($text === '' && $html === '')) {
            return ['ok' => false, 'error' => 'empty_content', 'permanent' => true];
        }
        $extraHeaders = [];
        $unsub = trim((string) ($rendered['list_unsubscribe'] ?? ''));
        if ($unsub !== '' && filter_var($unsub, FILTER_VALIDATE_URL)) {
            $extraHeaders[] = 'List-Unsubscribe: <' . $unsub . '>';
            $extraHeaders[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        }
        $mailer = new SmtpMailer();
        $attachments = is_array($rendered['attachments'] ?? null) ? $rendered['attachments'] : [];
        $send = $mailer->send(
            $to,
            $subject,
            $text !== '' ? $text : strip_tags($html),
            $html !== '' ? $html : null,
            $attachments,
            $extraHeaders
        );
        if (empty($send['ok'])) {
            $error = (string) ($send['error'] ?? 'smtp_failed');
            if ($adminEmail) {
                if ($error === 'auth_failed') {
                    return ['ok' => false, 'error' => 'admin_smtp_auth'];
                }
                if (preg_match('/^smtp_rejected_5[0-9]{2}$/D', $error) === 1) {
                    return ['ok' => false, 'error' => 'admin_smtp_rejected'];
                }
                return ['ok' => false, 'error' => 'admin_smtp_unavailable', 'retryable' => true];
            }
            return ['ok' => false, 'error' => $error, 'retryable' => true];
        }

        return ['ok' => true];
    }

    /** @param array<string, mixed> $job @param array<string, mixed> $rendered */
    private static function sendSms(array $job, array $rendered): array
    {
        if (!OtpSmsService::isOutboundAllowed()) {
            return ['ok' => false, 'error' => 'sms_disabled', 'retryable' => true];
        }
        if (SmsSettingsService::readinessErrorForSend() !== null && (AppSettings::get('sms.provider', 'simulate') ?? 'simulate') !== 'simulate') {
            return ['ok' => false, 'error' => 'sms_not_configured', 'retryable' => true];
        }
        $mobile = Validation::normalizeMobileIndia((string) ($job['recipient'] ?? ''));
        if ($mobile === null) {
            return ['ok' => false, 'error' => 'invalid_recipient', 'permanent' => true];
        }
        $body = trim((string) ($rendered['sms'] ?? ''));
        if ($body === '') {
            return ['ok' => false, 'error' => 'empty_content', 'permanent' => true];
        }
        $sender = trim(AppSettings::get('sms.sender_id', '') ?? '');
        $result = SmsGatewayFactory::adapter()->send($mobile, $body, $sender, null);
        if (empty($result['ok']) || trim((string) ($result['message_id'] ?? '')) === '') {
            return ['ok' => false, 'error' => 'sms_rejected', 'retryable' => true];
        }

        return ['ok' => true];
    }

    /** @param array<string, mixed> $job @param array<string, mixed> $rendered */
    private static function sendInApp(array $job, array $rendered): array
    {
        $ref = (string) ($job['recipient_ref'] ?? '');
        if (!preg_match('/^customer:(\d+)$/', $ref, $m)) {
            return ['ok' => false, 'error' => 'invalid_recipient_ref', 'permanent' => true];
        }
        $customerId = (int) $m[1];
        $title = trim((string) ($rendered['in_app_title'] ?? ''));
        $body = trim((string) ($rendered['in_app_body'] ?? ''));
        if ($title === '' || $body === '') {
            return ['ok' => false, 'error' => 'empty_content', 'permanent' => true];
        }
        CustomerNotificationService::notify($customerId, $title, $body, ['event' => (string) ($job['event_type'] ?? '')]);

        return ['ok' => true];
    }

    private static function markFailed(int $jobId, string $leaseToken, string $code, string $message, bool $permanent, int $retryAfter = 0): bool
    {
        if ($leaseToken === '') {
            return false;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT attempts, max_attempts FROM notification_queue WHERE id = ? AND status = ? AND lease_token = ? LIMIT 1'
        );
        $stmt->execute([$jobId, self::STATUS_PROCESSING, $leaseToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $attempts = min(255, (int) ($row['attempts'] ?? 0) + 1);
        $max = (int) ($row['max_attempts'] ?? self::DEFAULT_MAX_ATTEMPTS);
        $sanitized = mb_substr($message, 0, 255);

        if (!$permanent && $attempts < $max) {
            $delaySec = max($retryAfter, min(3600, (2 ** min(6, $attempts)) * 60));
            $next = date('Y-m-d H:i:s', time() + min($delaySec, max(0, 2147483647 - time())));
            $upd = $pdo->prepare(
                "UPDATE notification_queue SET status = ?, attempts = ?, next_retry_at = ?, scheduled_at = ?,
                 error_code = ?, error_message = ?, lease_token = NULL, lease_expires_at = NULL, processing_started_at = NULL
                 WHERE id = ? AND status = ? AND lease_token = ?"
            );
            $upd->execute([
                self::STATUS_PENDING,
                $attempts,
                $next,
                $next,
                $code,
                $sanitized,
                $jobId,
                self::STATUS_PROCESSING,
                $leaseToken,
            ]);

            return false;
        }

        $pdo->prepare(
            "UPDATE notification_queue SET status = ?, attempts = ?, processed_at = NOW(), next_retry_at = NULL,
             error_code = ?, error_message = ?, lease_token = NULL, lease_expires_at = NULL, processing_started_at = NULL
             WHERE id = ? AND status = ? AND lease_token = ?"
        )->execute([self::STATUS_FAILED, $attempts, $code, $sanitized, $jobId, self::STATUS_PROCESSING, $leaseToken]);

        return true;
    }

    public static function publicErrorMessage(string $code): string
    {
        return match ($code) {
            'missing_template' => 'Template missing.',
            'malformed_payload' => 'Invalid payload.',
            'missing_unsubscribe' => 'Unsubscribe link could not be generated.',
            'telegram_credentials' => 'Telegram rejected the Bot Token. Update the saved token.',
            'telegram_chat' => 'Telegram could not post to this chat. Check the Chat ID and bot access.',
            'telegram_rate_limited' => 'Telegram rate limit reached. The next attempt follows the provider wait time.',
            'telegram_unavailable' => 'Telegram could not be reached or could not process the message.',
            'admin_smtp_not_ready' => 'Check the shared SMTP settings before retrying.',
            'admin_smtp_auth' => 'The SMTP server rejected authentication.',
            'admin_smtp_rejected' => 'The SMTP server permanently rejected the recipient or message.',
            'admin_smtp_unavailable' => 'The SMTP server is temporarily unavailable.',
            'admin_delivery_disabled' => 'The channel, event, or recipient is disabled or no longer configured.',
            'payment_no_longer_pending' => 'This order no longer has a pending online payment.',
            'order_no_longer_pending' => 'The order no longer needs a processing reminder.',
            'admin_push_disabled' => 'Admin push was disabled before delivery.',
            'event_disabled' => 'The event was disabled before delivery.',
            'no_devices' => 'There are no active devices for eligible admins.',
            'fcm_failed' => 'Firebase delivery failed for at least one device.',
            'fcm_rejected' => 'Firebase rejected delivery to all eligible devices.',
            default => 'Delivery failed.',
        };
    }

    private static function customerIdFromRecipientRef(string $recipientRef): int
    {
        if (preg_match('/^customer:(\d+)$/', $recipientRef, $m)) {
            return (int) $m[1];
        }

        return 0;
    }

    /** @return array<string, int> */
    public static function countsByStatus(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        Install::ensureConnection();
        $out = [];
        $stmt = Database::pdo()->query(
            'SELECT status, channel, COUNT(*) AS c FROM notification_queue GROUP BY status, channel'
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (string) $row['status'] . ':' . (string) $row['channel'];
            $out[$key] = (int) $row['c'];
        }

        return $out;
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function adminList(?string $status, ?string $channel, ?string $event, int $page, int $perPage): array
    {
        if (!self::tableReady()) {
            return ['rows' => [], 'total' => 0];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $where = [];
        $params = [];
        if ($status !== null && $status !== '') {
            $where[] = 'status = ?';
            $params[] = $status;
        }
        if ($channel === 'admin_email') {
            $where[] = 'channel = ? AND recipient_ref = ?';
            $params[] = 'email';
            $params[] = AdminNotificationChannels::EMAIL_RECIPIENT_REF;
        } elseif ($channel !== null && $channel !== '') {
            $where[] = 'channel = ?';
            $params[] = $channel;
        }
        if ($event !== null && $event !== '') {
            $where[] = 'event_type LIKE ?';
            $params[] = '%' . $event . '%';
        }
        $sqlWhere = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM notification_queue {$sqlWhere}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $offset = max(0, ($page - 1) * $perPage);
        $listStmt = $pdo->prepare(
            "SELECT id, event_type, channel, recipient, recipient_ref, template_key, status, attempts, max_attempts,
                    error_code, error_message, created_at, updated_at, sent_at, processed_at, next_retry_at
             FROM notification_queue {$sqlWhere} ORDER BY id DESC LIMIT " . (int) $perPage . ' OFFSET ' . (int) $offset
        );
        $listStmt->execute($params);
        $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$row) {
            unset($row['payload_json']);
        }

        return ['rows' => $rows, 'total' => $total];
    }

    public static function adminRetry(int $id): bool
    {
        if (!self::tableReady()) {
            return false;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "UPDATE notification_queue SET status = ?, next_retry_at = NOW(), scheduled_at = NOW(),
             error_code = NULL, error_message = NULL, lease_token = NULL, lease_expires_at = NULL
             WHERE id = ? AND status = ?"
        );
        $stmt->execute([self::STATUS_PENDING, $id, self::STATUS_FAILED]);

        return $stmt->rowCount() === 1;
    }

    public static function adminCancel(int $id): bool
    {
        if (!self::tableReady()) {
            return false;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "UPDATE notification_queue SET status = ?, processed_at = NOW(), lease_token = NULL, lease_expires_at = NULL
             WHERE id = ? AND status = ?"
        );
        $stmt->execute([self::STATUS_CANCELLED, $id, self::STATUS_PENDING]);

        return $stmt->rowCount() === 1;
    }

    /** @return array<string, mixed>|null Sanitized row for admin detail. */
    public static function adminRow(int $id): ?array
    {
        if (!self::tableReady()) {
            return null;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT id, event_type, channel, recipient, recipient_ref, template_key, status, attempts, max_attempts,
                    error_code, error_message, created_at, sent_at, processed_at
             FROM notification_queue WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @param array<string, mixed> $job */
    private static function revalidateCartRecoveryBeforeSend(
        int $reminderId,
        array $job,
        int $jobId,
        string $leaseToken
    ): bool {
        if (!class_exists('CartRecoverySchema', false) || !CartRecoverySchema::ready()) {
            return true;
        }
        try {
            $stmt = Database::pdo()->prepare(
                'SELECT customer_id, recovery_kind, order_id FROM cart_recovery_reminders WHERE id = ? LIMIT 1'
            );
            $stmt->execute([$reminderId]);
            $rem = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$rem) {
                self::markCancelledWithLease($jobId, $leaseToken, 'stale_recovery', 'Reminder missing.');

                return false;
            }
            $customerId = (int) ($rem['customer_id'] ?? 0);
            if (!CustomerMarketingPreferences::channelAllowed($customerId, 'email')) {
                self::markCancelledWithLease($jobId, $leaseToken, 'consent_revoked', 'Marketing consent no longer allows email.');
                Database::pdo()->prepare(
                    "UPDATE cart_recovery_reminders SET status = 'cancelled' WHERE id = ? AND status IN ('queued', 'smtp_accepted')"
                )->execute([$reminderId]);

                return false;
            }
            $check = AbandonedCartEligibilityService::validateAtQueueSend(
                $customerId,
                (string) ($rem['recovery_kind'] ?? 'merchandise_cart'),
                isset($rem['order_id']) ? (int) $rem['order_id'] : null
            );
            if (empty($check['ok'])) {
                self::markCancelledWithLease($jobId, $leaseToken, 'stale_recovery', 'No longer eligible.');
                Database::pdo()->prepare(
                    "UPDATE cart_recovery_reminders SET status = 'cancelled' WHERE id = ? AND status IN ('queued', 'smtp_accepted')"
                )->execute([$reminderId]);

                return false;
            }
        } catch (Throwable $e) {
            error_log('NotificationQueueService::revalidateCartRecoveryBeforeSend');

            return true;
        }

        return true;
    }

    /** @param array<string, mixed> $payload */
    private static function markCartRecoveryReminderSent(array $payload, int $queueId): void
    {
        if (!class_exists('CartRecoverySchema', false) || !CartRecoverySchema::ready()) {
            return;
        }
        $reminderId = (int) ($payload['reminder_id'] ?? 0);
        if ($reminderId <= 0) {
            return;
        }
        try {
            Database::pdo()->prepare(
                "UPDATE cart_recovery_reminders SET status = 'sent', sent_at = NOW(), notification_queue_id = ?
                 WHERE id = ? AND status IN ('queued','smtp_accepted')"
            )->execute([$queueId, $reminderId]);
        } catch (Throwable $e) {
            error_log('NotificationQueueService::markCartRecoveryReminderSent');
        }
    }
}
