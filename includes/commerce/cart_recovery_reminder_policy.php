<?php

declare(strict_types=1);

/**
 * Cart recovery reminder lifecycle: cooldown, pending duplicates, and queue reconciliation.
 */
final class CartRecoveryReminderPolicy
{
    /**
     * Count toward cooldown / combined frequency (successful outreach only).
     * `smtp_accepted` is a legacy/transitional DB enum value only — not treated as success here.
     */
    public const SUCCESS_STATUSES = ['sent', 'manually_confirmed'];

    /**
     * In-flight email reminders — block duplicate sends until queue reaches a terminal state.
     * `smtp_accepted` means SMTP accepted the message but the reminder row is not yet `sent` (reconcile promotes it).
     */
    public const PENDING_EMAIL_STATUSES = ['queued', 'smtp_accepted'];

    /** WhatsApp compose opened but not owner-confirmed. */
    public const PENDING_WHATSAPP_STATUSES = ['compose_opened'];

    /** Do not count toward episode or success limits. */
    public const NON_CONSUMING_STATUSES = ['cancelled', 'failed'];

    public static function reminderChannelForSend(string $sendChannel): string
    {
        return $sendChannel === 'whatsapp' ? 'whatsapp_compose' : 'email';
    }

    public static function successStatusesSqlIn(): string
    {
        return "'" . implode("','", self::SUCCESS_STATUSES) . "'";
    }

    /**
     * Align reminder rows with notification_queue when the worker updated the queue but not the reminder.
     */
    public static function reconcileCustomer(int $customerId): void
    {
        if ($customerId <= 0 || !CartRecoverySchema::ready() || !NotificationQueueService::tableReady()) {
            return;
        }
        try {
            Install::ensureConnection();
            $pdo = Database::pdo();
            $stmt = $pdo->prepare(
                "SELECT id, status, notification_queue_id FROM cart_recovery_reminders
                 WHERE customer_id = ? AND status IN ('queued', 'smtp_accepted')"
            );
            $stmt->execute([$customerId]);
            $qStmt = $pdo->prepare(
                'SELECT status, error_message FROM notification_queue WHERE id = ? LIMIT 1'
            );
            $updSent = $pdo->prepare(
                "UPDATE cart_recovery_reminders SET status = 'sent', sent_at = COALESCE(sent_at, NOW())
                 WHERE id = ? AND status IN ('queued', 'smtp_accepted')"
            );
            $updFailed = $pdo->prepare(
                "UPDATE cart_recovery_reminders SET status = 'failed', error_message = ?
                 WHERE id = ? AND status IN ('queued', 'smtp_accepted')"
            );
            $updCancelled = $pdo->prepare(
                "UPDATE cart_recovery_reminders SET status = 'cancelled'
                 WHERE id = ? AND status IN ('queued', 'smtp_accepted')"
            );
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $queueId = (int) ($row['notification_queue_id'] ?? 0);
                if ($queueId <= 0) {
                    continue;
                }
                $qStmt->execute([$queueId]);
                $q = $qStmt->fetch(PDO::FETCH_ASSOC);
                if (!$q) {
                    continue;
                }
                $qStatus = (string) ($q['status'] ?? '');
                $reminderId = (int) ($row['id'] ?? 0);
                if ($qStatus === NotificationQueueService::STATUS_SENT) {
                    $updSent->execute([$reminderId]);
                } elseif ($qStatus === NotificationQueueService::STATUS_PROCESSING) {
                    if ((string) ($row['status'] ?? '') === 'queued') {
                        $pdo->prepare(
                            "UPDATE cart_recovery_reminders SET status = 'smtp_accepted' WHERE id = ? AND status = 'queued'"
                        )->execute([$reminderId]);
                    }
                } elseif ($qStatus === NotificationQueueService::STATUS_FAILED) {
                    $msg = mb_substr((string) ($q['error_message'] ?? 'Delivery failed.'), 0, 255);
                    $updFailed->execute([$msg, $reminderId]);
                } elseif ($qStatus === NotificationQueueService::STATUS_CANCELLED) {
                    $updCancelled->execute([$reminderId]);
                }
            }
        } catch (Throwable $e) {
            error_log('CartRecoveryReminderPolicy::reconcileCustomer');
        }
    }

    /**
     * @return array{ok: bool, code?: string, message?: string, retry_reminder_id?: int, next_available_at?: string}
     */
    public static function sendGate(int $customerId, string $sendChannel): array
    {
        self::reconcileCustomer($customerId);
        $reminderCh = self::reminderChannelForSend($sendChannel);

        $pending = self::findPendingReminder($customerId, $reminderCh);
        if ($pending !== null) {
            $id = (int) ($pending['id'] ?? 0);
            if ($reminderCh === 'email') {
                return [
                    'ok' => false,
                    'code' => 'pending_email',
                    'message' => 'Email queued. Waiting to be sent.',
                ];
            }

            return [
                'ok' => false,
                'code' => 'pending_whatsapp',
                'message' => 'WhatsApp reminder is awaiting “Mark WhatsApp sent” confirmation.',
            ];
        }

        $failed = self::findRetryableFailed($customerId, $reminderCh);
        if ($failed !== null) {
            return [
                'ok' => false,
                'code' => 'failed_retry',
                'message' => 'Email sending failed. Use Retry on the failed reminder below.',
                'retry_reminder_id' => (int) ($failed['id'] ?? 0),
            ];
        }

        $cooldown = self::cooldownBlock($customerId, $sendChannel);
        if ($cooldown !== null) {
            return array_merge(['ok' => false], $cooldown);
        }

        return ['ok' => true];
    }

    /**
     * @return array{code: string, message: string, next_available_at?: string}|null
     */
    public static function cooldownBlock(int $customerId, string $sendChannel): ?array
    {
        $pdo = Database::pdo();
        $combinedH = CartRecoverySettings::combinedFrequencyHours();
        if ($combinedH > 0) {
            $lastCombined = self::lastSuccessTimestamp($pdo, $customerId, null);
            if ($lastCombined !== null) {
                $until = self::addHours($lastCombined, $combinedH);
                if ($until > time()) {
                    return [
                        'code' => 'combined_frequency',
                        'message' => $combinedH >= 24
                            ? 'Daily reminder limit reached.'
                            : 'Combined email and WhatsApp frequency limit reached.',
                        'next_available_at' => date('Y-m-d H:i:s', $until),
                    ];
                }
            }
        }

        $hours = $sendChannel === 'whatsapp'
            ? CartRecoverySettings::cooldownWhatsappHours()
            : CartRecoverySettings::cooldownEmailHours();
        if ($hours <= 0) {
            return null;
        }
        $reminderCh = self::reminderChannelForSend($sendChannel);
        $lastCh = self::lastSuccessTimestamp($pdo, $customerId, $reminderCh);
        if ($lastCh === null) {
            return null;
        }
        $until = self::addHours($lastCh, $hours);
        if ($until <= time()) {
            return null;
        }

        return [
            'code' => 'channel_cooldown',
            'message' => 'Next reminder available at ' . self::formatLocalTime($until) . '.',
            'next_available_at' => date('Y-m-d H:i:s', $until),
        ];
    }

    public static function episodeAllows(string $episodeKey): bool
    {
        $max = CartRecoverySettings::maxRemindersPerEpisode();
        $stmt = Database::pdo()->prepare(
            "SELECT COUNT(*) FROM cart_recovery_reminders
             WHERE episode_key = ? AND status NOT IN ('cancelled', 'failed')"
        );
        $stmt->execute([$episodeKey]);

        return (int) $stmt->fetchColumn() < $max;
    }

    public static function successfulCount(int $customerId): int
    {
        if (!CartRecoverySchema::ready() || $customerId <= 0) {
            return 0;
        }
        $in = self::successStatusesSqlIn();
        $stmt = Database::pdo()->prepare(
            "SELECT COUNT(*) FROM cart_recovery_reminders WHERE customer_id = ? AND status IN ({$in})"
        );
        $stmt->execute([$customerId]);

        return (int) $stmt->fetchColumn();
    }

    public static function lastSuccessfulAt(int $customerId): ?string
    {
        if (!CartRecoverySchema::ready() || $customerId <= 0) {
            return null;
        }
        $ts = self::lastSuccessTimestamp(Database::pdo(), $customerId, null);

        return $ts !== null ? date('Y-m-d H:i:s', $ts) : null;
    }

    public static function lastAttemptAt(int $customerId): ?string
    {
        if (!CartRecoverySchema::ready() || $customerId <= 0) {
            return null;
        }
        $stmt = Database::pdo()->prepare(
            'SELECT MAX(created_at) FROM cart_recovery_reminders WHERE customer_id = ?'
        );
        $stmt->execute([$customerId]);
        $v = $stmt->fetchColumn();

        return is_string($v) && $v !== '' ? $v : null;
    }

    /** Whether list eligibility should treat the customer as within contact limits (pending or success cooldown). */
    public static function isRecentlyLimited(PDO $pdo, int $customerId): bool
    {
        if (!CartRecoverySchema::ready()) {
            return false;
        }
        if (self::findPendingReminder($customerId, 'email') !== null) {
            return true;
        }
        if (self::findPendingReminder($customerId, 'whatsapp_compose') !== null) {
            return true;
        }
        if (self::cooldownBlock($customerId, 'email') !== null) {
            return true;
        }
        if (CartRecoverySettings::channelWhatsappEnabled() && self::cooldownBlock($customerId, 'whatsapp') !== null) {
            return true;
        }
        $combinedH = CartRecoverySettings::combinedFrequencyHours();
        if ($combinedH > 0 && self::lastSuccessTimestamp($pdo, $customerId, null) !== null) {
            $last = self::lastSuccessTimestamp($pdo, $customerId, null);
            if ($last !== null && self::addHours($last, $combinedH) > time()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function findPendingReminder(int $customerId, string $reminderChannel): ?array
    {
        if (!CartRecoverySchema::ready()) {
            return null;
        }
        $statuses = $reminderChannel === 'whatsapp_compose'
            ? self::PENDING_WHATSAPP_STATUSES
            : self::PENDING_EMAIL_STATUSES;
        $in = "'" . implode("','", $statuses) . "'";
        $stmt = Database::pdo()->prepare(
            "SELECT id, status, notification_queue_id, created_at FROM cart_recovery_reminders
             WHERE customer_id = ? AND channel = ? AND status IN ({$in})
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$customerId, $reminderChannel]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        if ($reminderChannel === 'email' && NotificationQueueService::tableReady()) {
            $queueId = (int) ($row['notification_queue_id'] ?? 0);
            if ($queueId > 0) {
                $q = Database::pdo()->prepare('SELECT status FROM notification_queue WHERE id = ? LIMIT 1');
                $q->execute([$queueId]);
                $qStatus = (string) ($q->fetchColumn() ?: '');
                if ($qStatus === NotificationQueueService::STATUS_FAILED) {
                    return null;
                }
                if ($qStatus === NotificationQueueService::STATUS_SENT) {
                    return null;
                }
            }
        }

        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function findRetryableFailed(int $customerId, string $reminderChannel): ?array
    {
        if ($reminderChannel !== 'email' || !CartRecoverySchema::ready() || !NotificationQueueService::tableReady()) {
            return null;
        }
        $stmt = Database::pdo()->prepare(
            "SELECT r.id, r.notification_queue_id FROM cart_recovery_reminders r
             WHERE r.customer_id = ? AND r.channel = 'email' AND r.status = 'failed'
               AND r.notification_queue_id IS NOT NULL
             ORDER BY r.id DESC LIMIT 1"
        );
        $stmt->execute([$customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $q = Database::pdo()->prepare(
            'SELECT status FROM notification_queue WHERE id = ? AND status = ? LIMIT 1'
        );
        $q->execute([(int) $row['notification_queue_id'], NotificationQueueService::STATUS_FAILED]);
        if (!$q->fetchColumn()) {
            return null;
        }

        return $row;
    }

    public static function syncReminderAfterQueueFailure(
        int $reminderId,
        string $errorMessage,
        bool $permanent
    ): void {
        if ($reminderId <= 0 || !CartRecoverySchema::ready() || !$permanent) {
            return;
        }
        try {
            Database::pdo()->prepare(
                "UPDATE cart_recovery_reminders SET status = 'failed', error_message = ?
                 WHERE id = ? AND status IN ('queued', 'smtp_accepted')"
            )->execute([mb_substr($errorMessage, 0, 255), $reminderId]);
        } catch (Throwable $e) {
            error_log('CartRecoveryReminderPolicy::syncReminderAfterQueueFailure');
        }
    }

    /**
     * @param array<string, mixed> $reminderRow
     * @param array<string, mixed>|null $queueRow
     */
    public static function adminStatusLabel(array $reminderRow, ?array $queueRow): string
    {
        $status = (string) ($reminderRow['status'] ?? '');
        $channel = (string) ($reminderRow['channel'] ?? '');
        $qStatus = (string) ($queueRow['status'] ?? '');

        if ($status === 'sent' || ($status === 'smtp_accepted' && $qStatus === NotificationQueueService::STATUS_SENT)) {
            return 'Reminder sent successfully.';
        }
        if ($status === 'smtp_accepted' && $qStatus === NotificationQueueService::STATUS_PROCESSING) {
            return 'Email sending in progress.';
        }
        if ($status === 'queued' && $qStatus === NotificationQueueService::STATUS_SENT) {
            return 'Reminder sent successfully.';
        }
        if ($status === 'failed' || ($status === 'queued' && $qStatus === NotificationQueueService::STATUS_FAILED)) {
            return 'Email sending failed.';
        }
        if ($status === 'queued' && in_array($qStatus, [NotificationQueueService::STATUS_PENDING, NotificationQueueService::STATUS_PROCESSING, ''], true)) {
            return $qStatus === NotificationQueueService::STATUS_PROCESSING
                ? 'Email sending in progress.'
                : 'Email queued. Waiting to be sent.';
        }
        if ($status === 'manually_confirmed') {
            return 'WhatsApp reminder confirmed sent.';
        }
        if ($status === 'compose_opened') {
            return 'WhatsApp compose opened — confirm when sent.';
        }
        if ($status === 'cancelled') {
            return 'Reminder cancelled (no longer eligible or opted out).';
        }

        return $status !== '' ? ucfirst(str_replace('_', ' ', $status)) : '—';
    }

    /**
     * @return int|null Unix timestamp of last successful reminder for channel (null = all channels).
     */
    private static function lastSuccessTimestamp(PDO $pdo, int $customerId, ?string $reminderChannel): ?int
    {
        $in = self::successStatusesSqlIn();
        $sql = "SELECT status, sent_at, manually_confirmed_at, compose_opened_at, created_at
                FROM cart_recovery_reminders
                WHERE customer_id = ? AND status IN ({$in})";
        $params = [$customerId];
        if ($reminderChannel !== null) {
            $sql .= ' AND channel = ?';
            $params[] = $reminderChannel;
        }
        $sql .= ' ORDER BY id DESC LIMIT 20';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $best = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ts = self::successInstantForRow($row);
            if ($ts !== null && ($best === null || $ts > $best)) {
                $best = $ts;
            }
        }

        return $best;
    }

    /** @param array<string, mixed> $row */
    private static function successInstantForRow(array $row): ?int
    {
        $status = (string) ($row['status'] ?? '');
        $raw = null;
        if ($status === 'manually_confirmed') {
            $raw = (string) ($row['manually_confirmed_at'] ?? $row['created_at'] ?? '');
        } else {
            $raw = (string) ($row['sent_at'] ?? $row['created_at'] ?? '');
        }
        if ($raw === '') {
            return null;
        }
        $t = strtotime($raw);

        return $t !== false ? $t : null;
    }

    private static function addHours(int $unixFrom, int $hours): int
    {
        return $unixFrom + ($hours * 3600);
    }

    private static function formatLocalTime(int $unix): string
    {
        if (function_exists('customer_format_datetime')) {
            return customer_format_datetime(date('Y-m-d H:i:s', $unix));
        }

        return date('g:i A', $unix);
    }
}