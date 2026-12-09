<?php

declare(strict_types=1);

/**
 * Admin push operational settings (database-backed, admin UI editable).
 */
final class PushAdminSettings
{
    public const KEY_ENABLED = 'push.admin.enabled';
    public const KEY_DRY_RUN = 'push.admin.dry_run';
    public const KEY_RECIPIENTS_JSON = 'push.admin.recipients_json';
    public const KEY_EVENTS_JSON = 'push.admin.events_json';
    public const KEY_PAYMENT_PENDING_DELAY = 'notifications.admin.payment_pending_delay_minutes';
    public const MIN_PAYMENT_PENDING_DELAY = 2;
    public const MAX_PAYMENT_PENDING_DELAY = 120;
    public const KEY_PENDING_INTERVAL = 'push.admin.pending_reminder_interval_minutes';
    public const KEY_PENDING_MAX = 'push.admin.pending_reminder_max_count';
    public const KEY_QUEUE_MAX_ATTEMPTS = 'push.admin.queue_max_attempts';
    public const KEY_CRON_LAST_RUN = 'push.admin.cron_last_run_at';
    public const KEY_CRON_LAST_STATS = 'push.admin.cron_last_stats_json';
    public const KEY_CUSTOMER_ENABLED = 'push.customer.enabled';

    /** @var list<string> */
    public const KNOWN_EVENTS = [
        'admin.order.confirmed',
        PushAdminNotificationService::EVENT_PAYMENT_PENDING,
        'admin.order.cancelled',
        'admin.support.ticket_created',
        'admin.support.customer_reply',
        'admin.refund.approval_required',
        'admin.delivery.upcoming',
        'admin.order.pending_processing',
        'admin.test',
    ];

    public static function adminPushEnabled(): bool
    {
        if (!PushSchema::ready()) {
            return false;
        }
        if (AppEnvironment::isProduction()) {
            return trim((string) AppSettings::get(self::KEY_ENABLED, '0')) === '1';
        }

        return trim((string) AppSettings::get(self::KEY_ENABLED, '0')) === '1';
    }

    public static function adminDryRunOnly(): bool
    {
        if (!AppEnvironment::isProduction()) {
            return trim((string) AppSettings::get(self::KEY_DRY_RUN, '1')) !== '0';
        }

        return trim((string) AppSettings::get(self::KEY_DRY_RUN, '0')) === '1';
    }

    public static function customerPushEnabled(): bool
    {
        return trim((string) AppSettings::get(self::KEY_CUSTOMER_ENABLED, '0')) === '1';
    }

    public static function eventEnabled(string $eventType): bool
    {
        if (!self::adminPushEnabled()) {
            return false;
        }
        $map = self::eventsMap();
        if (!array_key_exists($eventType, $map)) {
            return false;
        }

        return !empty($map[$eventType]);
    }

    public static function queueMaxAttempts(): int
    {
        $n = (int) (AppSettings::get(self::KEY_QUEUE_MAX_ATTEMPTS, '5') ?? '5');

        return max(1, min(10, $n));
    }

    public static function paymentPendingDelayMinutes(): int
    {
        $value = (int) AppSettings::get(self::KEY_PAYMENT_PENDING_DELAY, (string) self::MIN_PAYMENT_PENDING_DELAY);

        return max(self::MIN_PAYMENT_PENDING_DELAY, min(self::MAX_PAYMENT_PENDING_DELAY, $value));
    }

    public static function pendingReminderIntervalMinutes(): int
    {
        $n = (int) (AppSettings::get(self::KEY_PENDING_INTERVAL, '60') ?? '60');

        return max(15, min(24 * 60, $n));
    }

    public static function pendingReminderMaxCount(): int
    {
        $n = (int) (AppSettings::get(self::KEY_PENDING_MAX, '3') ?? '3');

        return max(0, min(10, $n));
    }

    /** @return array<string, int> */
    public static function eventsMap(): array
    {
        $defaults = [];
        foreach (self::KNOWN_EVENTS as $ev) {
            $defaults[$ev] = 0;
        }
        $defaults['admin.order.confirmed'] = 1;
        $defaults['admin.support.ticket_created'] = 1;
        $raw = trim((string) (AppSettings::get(self::KEY_EVENTS_JSON, '') ?? ''));
        if ($raw === '') {
            return $defaults;
        }
        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            return $defaults;
        }
        if (!is_array($decoded)) {
            return $defaults;
        }
        $out = $defaults;
        foreach (self::KNOWN_EVENTS as $ev) {
            if (array_key_exists($ev, $decoded)) {
                $out[$ev] = !empty($decoded[$ev]) ? 1 : 0;
            }
        }

        return $out;
    }

    /**
     * @return array{mode: string, permission_slugs: list<string>, role_ids: list<int>, admin_user_ids: list<int>}
     */
    public static function recipientsConfig(): array
    {
        $default = [
            'mode' => 'permission',
            'permission_slugs' => ['push.admin.receive', 'orders.manage'],
            'role_ids' => [],
            'admin_user_ids' => [],
        ];
        $raw = trim((string) (AppSettings::get(self::KEY_RECIPIENTS_JSON, '') ?? ''));
        if ($raw === '') {
            return $default;
        }
        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            return $default;
        }
        if (!is_array($decoded)) {
            return $default;
        }
        $mode = (string) ($decoded['mode'] ?? 'permission');
        if (!in_array($mode, ['permission', 'roles', 'admins', 'all_receive_permission'], true)) {
            $mode = 'permission';
        }
        $perms = [];
        foreach ((array) ($decoded['permission_slugs'] ?? []) as $p) {
            $p = trim((string) $p);
            if ($p !== '' && preg_match('/^[a-z0-9_.]+$/', $p) === 1) {
                $perms[] = $p;
            }
        }
        if ($perms === []) {
            $perms = $default['permission_slugs'];
        }
        $roleIds = [];
        foreach ((array) ($decoded['role_ids'] ?? []) as $rid) {
            $rid = (int) $rid;
            if ($rid > 0) {
                $roleIds[] = $rid;
            }
        }
        $adminIds = [];
        foreach ((array) ($decoded['admin_user_ids'] ?? []) as $aid) {
            $aid = (int) $aid;
            if ($aid > 0) {
                $adminIds[] = $aid;
            }
        }

        return [
            'mode' => $mode,
            'permission_slugs' => $perms,
            'role_ids' => $roleIds,
            'admin_user_ids' => $adminIds,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function adminFormValues(): array
    {
        $events = self::eventsMap();
        $recipients = self::recipientsConfig();
        $pendingPush = 0;
        if (NotificationQueueService::tableReady()) {
            try {
                Install::ensureConnection();
                $pendingPush = (int) Database::pdo()->query(
                    "SELECT COUNT(*) FROM notification_queue WHERE channel = 'push_admin' AND status = 'pending'"
                )->fetchColumn();
            } catch (Throwable $e) {
                $pendingPush = 0;
            }
        }

        return [
            'admin_enabled' => trim((string) (AppSettings::get(self::KEY_ENABLED, '0') ?? '')),
            'admin_dry_run' => trim((string) (AppSettings::get(self::KEY_DRY_RUN, AppEnvironment::isProduction() ? '0' : '1') ?? '')),
            'customer_enabled' => trim((string) (AppSettings::get(self::KEY_CUSTOMER_ENABLED, '0') ?? '')),
            'global_push_enabled' => trim((string) (AppSettings::get(PushSettings::KEY_ENABLED, AppEnvironment::isProduction() ? '0' : '1') ?? '')),
            'global_dry_run' => trim((string) (AppSettings::get(PushSettings::KEY_DRY_RUN, AppEnvironment::isProduction() ? '0' : '1') ?? '')),
            'events' => $events,
            'recipients' => $recipients,
            'pending_interval' => (string) self::pendingReminderIntervalMinutes(),
            'pending_max' => (string) self::pendingReminderMaxCount(),
            'queue_max_attempts' => (string) self::queueMaxAttempts(),
            'cron_last_run' => trim((string) (AppSettings::get(self::KEY_CRON_LAST_RUN, '') ?? '')),
            'cron_last_stats' => trim((string) (AppSettings::get(self::KEY_CRON_LAST_STATS, '') ?? '')),
            'pending_push_queue' => $pendingPush,
            'environment' => AppEnvironment::env(),
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array{ok: bool, message?: string, errors?: list<string>}
     */
    public static function saveFromRequest(array $post): array
    {
        $adminEnabled = !empty($post['push_admin_enabled']) ? '1' : '0';
        $adminDryRun = !empty($post['push_admin_dry_run']) ? '1' : '0';
        $customerEnabled = !empty($post['push_customer_enabled']) ? '1' : '0';
        AppSettings::set(self::KEY_CUSTOMER_ENABLED, $customerEnabled);

        if (AppEnvironment::isProduction() && $adminEnabled === '1' && $adminDryRun === '0') {
            $active = FirebaseProjectManager::activeProject(false);
            if ($active === null || (string) ($active['last_test_status'] ?? '') !== 'passed') {
                return [
                    'ok' => false,
                    'errors' => ['Enable live admin push only after an active Firebase project passes credential test.'],
                ];
            }
        }

        $events = [];
        foreach (self::KNOWN_EVENTS as $ev) {
            if ($ev === 'admin.test') {
                continue;
            }
            $key = 'event_' . str_replace('.', '_', $ev);
            $events[$ev] = !empty($post[$key]) ? 1 : 0;
        }
        $mode = (string) ($post['recipient_mode'] ?? 'permission');
        if (!in_array($mode, ['permission', 'roles', 'admins', 'all_receive_permission'], true)) {
            $mode = 'permission';
        }
        $permSlugs = [];
        if (isset($post['recipient_permission_slugs']) && is_string($post['recipient_permission_slugs'])) {
            foreach (preg_split('/[\s,]+/', $post['recipient_permission_slugs']) as $p) {
                $p = trim((string) $p);
                if ($p !== '' && preg_match('/^[a-z0-9_.]+$/', $p) === 1) {
                    $permSlugs[] = $p;
                }
            }
        }
        $roleIds = [];
        if (isset($post['recipient_role_ids']) && is_array($post['recipient_role_ids'])) {
            foreach ($post['recipient_role_ids'] as $rid) {
                $rid = (int) $rid;
                if ($rid > 0) {
                    $roleIds[] = $rid;
                }
            }
        }
        $adminIds = [];
        if (isset($post['recipient_admin_ids']) && is_array($post['recipient_admin_ids'])) {
            foreach ($post['recipient_admin_ids'] as $aid) {
                $aid = (int) $aid;
                if ($aid > 0) {
                    $adminIds[] = $aid;
                }
            }
        }
        $recipientsJson = json_encode([
            'mode' => $mode,
            'permission_slugs' => $permSlugs !== [] ? $permSlugs : ['push.admin.receive', 'orders.manage'],
            'role_ids' => $roleIds,
            'admin_user_ids' => $adminIds,
        ], JSON_THROW_ON_ERROR);

        $interval = max(15, min(24 * 60, (int) ($post['pending_reminder_interval'] ?? 60)));
        $pendingMax = max(0, min(10, (int) ($post['pending_reminder_max'] ?? 3)));
        $maxAttempts = max(1, min(10, (int) ($post['queue_max_attempts'] ?? 5)));

        AppSettings::set(self::KEY_ENABLED, $adminEnabled);
        AppSettings::set(self::KEY_DRY_RUN, $adminDryRun);
        AppSettings::set(self::KEY_EVENTS_JSON, json_encode($events, JSON_THROW_ON_ERROR));
        AppSettings::set(self::KEY_RECIPIENTS_JSON, $recipientsJson);
        AppSettings::set(self::KEY_PENDING_INTERVAL, (string) $interval);
        AppSettings::set(self::KEY_PENDING_MAX, (string) $pendingMax);
        AppSettings::set(self::KEY_QUEUE_MAX_ATTEMPTS, (string) $maxAttempts);

        return ['ok' => true, 'message' => 'Admin push settings saved.'];
    }

    public static function recordCronRun(array $stats): void
    {
        AppSettings::set(self::KEY_CRON_LAST_RUN, date('Y-m-d H:i:s'));
        AppSettings::set(self::KEY_CRON_LAST_STATS, json_encode($stats, JSON_UNESCAPED_UNICODE) ?: '{}');
    }
}