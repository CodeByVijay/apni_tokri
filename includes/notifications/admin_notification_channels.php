<?php

declare(strict_types=1);

/** Telegram and email settings, recipients, and message content for admin events. */
final class AdminNotificationChannels
{
    public const TELEGRAM = 'telegram_admin';
    public const EMAIL_RECIPIENT_REF = 'admins:email';
    public const TELEGRAM_TIMEOUT = 8;
    private const KEY = 'notifications.admin.';

    public static function eventLabel(string $event): string
    {
        return match ($event) {
            'admin.order.confirmed' => 'Order confirmed',
            PushAdminNotificationService::EVENT_PAYMENT_PENDING => 'Payment pending',
            'admin.order.cancelled' => 'Order cancelled',
            'admin.support.ticket_created' => 'New support ticket',
            'admin.support.customer_reply' => 'Customer reply',
            'admin.refund.approval_required' => 'Refund approval required',
            'admin.delivery.upcoming' => 'Upcoming delivery',
            'admin.order.pending_processing' => 'Pending order processing',
            default => $event,
        };
    }

    public static function events(string $channel): array
    {
        $events = json_decode((string) AppSettings::get(self::KEY . $channel . '.events_json', ''), true);
        return is_array($events) ? $events : [];
    }

    public static function enabled(string $channel): bool
    {
        return AppSettings::get(self::KEY . $channel . '.enabled', '0') === '1';
    }

    public static function eventEnabled(string $channel, string $event): bool
    {
        return self::enabled($channel) && !empty(self::events($channel)[$event]);
    }

    public static function chatId(): string
    {
        return (string) AppSettings::get(self::KEY . 'telegram.chat_id', '');
    }

    private static function botToken(): string
    {
        return (string) AppSettings::getSecret(self::KEY . 'telegram.bot_token', '');
    }

    public static function hasBotToken(): bool
    {
        return self::botToken() !== '';
    }

    public static function emailRecipients(): array
    {
        $recipients = json_decode((string) AppSettings::get(self::KEY . 'email.recipients_json', ''), true);
        return is_array($recipients) ? $recipients : [];
    }

    public static function save(string $channel, array $input): ?string
    {
        if (!in_array($channel, ['telegram', 'email'], true)) {
            return 'Choose Telegram or Admin Email.';
        }
        $enabled = !empty($input['enabled']);
        $events = array_fill_keys(array_diff(PushAdminSettings::KNOWN_EVENTS, ['admin.test']), 0);
        foreach ($events as $event => $checked) {
            $events[$event] = empty($input['events'][$event]) ? 0 : 1;
        }
        $prefix = self::KEY . $channel;
        $updates = [
            $prefix . '.enabled' => ['value' => $enabled ? '1' : '0'],
            $prefix . '.events_json' => ['value' => json_encode($events, JSON_THROW_ON_ERROR)],
        ];
        if ($channel === 'telegram') {
            $chat = trim((string) ($input['chat_id'] ?? ''));
            $token = trim((string) ($input['bot_token'] ?? ''));
            if ($chat !== '' && !self::validChatId($chat)) {
                return 'Enter a numeric Telegram Chat ID or Group ID. Group IDs can start with a minus sign.';
            }
            if ($token !== '' && !self::validBotToken($token)) {
                return 'Enter a valid Telegram Bot Token.';
            }
            if ($enabled && ($chat === '' || ($token === '' && !self::hasBotToken()))) {
                return 'Save a Bot Token and Chat ID before enabling Telegram.';
            }
            $updates[$prefix . '.chat_id'] = ['value' => $chat];
            if ($token !== '') {
                $updates[$prefix . '.bot_token'] = ['value' => $token, 'encrypt' => true];
            }
        } else {
            $recipients = preg_split('/[\s,;]+/', (string) ($input['recipients'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $seen = [];
            foreach ($recipients as $recipient) {
                if (!Validation::email($recipient) || strlen($recipient) > 191) {
                    return 'Enter valid email addresses of up to 191 characters.';
                }
                $key = strtolower($recipient);
                if (isset($seen[$key])) {
                    return 'Remove duplicate email addresses.';
                }
                $seen[$key] = $recipient;
            }
            if ($enabled && $seen === []) {
                return 'Add at least one email recipient before enabling Admin Email.';
            }
            $updates[$prefix . '.recipients_json'] = ['value' => json_encode(array_values($seen), JSON_THROW_ON_ERROR)];
        }

        Database::transaction(static function () use ($updates): void {
            AppSettings::setMany($updates);
        });
        AuditLog::write('settings.admin_notification_channels', null, null, ['channel' => $channel, 'enabled' => $enabled]);

        return null;
    }

    public static function permitsRecipient(string $channel, string $event, string $recipient): bool
    {
        if (!self::eventEnabled($channel, $event)) {
            return false;
        }
        return $channel === 'telegram'
            ? $recipient !== '' && $recipient === self::chatId()
            : in_array(strtolower($recipient), array_map('strtolower', self::emailRecipients()), true);
    }

    /**
     * Queue one row for the chat and one for each configured email address.
     * A false result lets the reminder transaction roll back and try the same occurrence again.
     */
    public static function enqueue(string $event, array $vars, string $occurrenceKey): bool
    {
        $telegram = self::eventEnabled('telegram', $event);
        $email = self::eventEnabled('email', $event);
        if (!$telegram && !$email) {
            return true;
        }
        $payload = self::messagePayload($event, $vars);
        $template = $event . '.email';
        $ok = true;
        if ($telegram && self::chatId() !== '') {
            $chat = self::chatId();
            $job = NotificationQueueService::enqueue(
                $event, self::TELEGRAM, $chat, null, $event . '.telegram', $payload,
                'telegram:' . $occurrenceKey . ':' . $chat
            );
            $ok = !empty($job['ok']);
        }
        if ($email) {
            foreach (self::emailRecipients() as $address) {
                $job = NotificationQueueService::enqueue(
                    $event, 'email', $address, self::EMAIL_RECIPIENT_REF, $template, $payload,
                    'admin_email:' . $occurrenceKey . ':' . hash('sha256', strtolower($address))
                );
                $ok = !empty($job['ok']) && $ok;
            }
        }
        return $ok;
    }

    /** Build the shared email and Telegram payload from operational fields only. */
    private static function messagePayload(string $event, array $vars): array
    {
        $reference = '';
        $details = '';
        $orderPath = '/admin/orders/view.php?id=' . (int) ($vars['order_id'] ?? 0);
        $ticketPath = '/admin/support/index.php?id=' . (int) ($vars['ticket_id'] ?? 0);
        if ($event === PushAdminNotificationService::EVENT_PAYMENT_PENDING) {
            return [
                'title' => PushAdminNotificationService::PAYMENT_PENDING_TITLE,
                'reference' => (string) $vars['order_number'],
                'order_id' => (int) $vars['order_id'],
                'details' => sprintf(
                    'Amount %s · Payment mode %s · Payment status %s · Order status %s',
                    $vars['order_total'], $vars['payment_mode'], $vars['payment_label'], $vars['order_status']
                ),
                'event_date' => (string) $vars['order_created_at'],
                'warning' => PushAdminNotificationService::PAYMENT_PENDING_WARNING,
                'details_url' => SeoUrl::absolute($orderPath),
            ];
        }
        switch ($event) {
            case 'admin.order.confirmed':
            case 'admin.order.cancelled':
            case 'admin.order.pending_processing':
                $reference = (string) $vars['order_number'];
                $details = 'Order total ₹' . $vars['order_total']
                    . ' · ' . $vars['item_count'] . ' line item(s)'
                    . ' · ' . $vars['payment_mode'] . ' (' . $vars['payment_label'] . ')'
                    . ' · Status ' . $vars['order_status'];
                $path = $orderPath;
                break;
            case 'admin.support.ticket_created':
            case 'admin.support.customer_reply':
                $reference = (string) $vars['ticket_number'];
                $details = $vars['category_label'] . ' · Status ' . $vars['ticket_status'];
                $path = $ticketPath;
                break;
            case 'admin.refund.approval_required':
                $reference = (string) $vars['request_number'];
                $details = 'Order ' . $vars['order_number'] . ' · Refund ₹' . $vars['refund_amount'] . ' · Awaiting approval';
                $path = '/admin/refunds/index.php?id=' . (int) $vars['refund_request_id'];
                break;
            default:
                $reference = 'Delivery #' . $vars['delivery_day_id'];
                $details = 'Scheduled for ' . $vars['delivery_date'];
                $path = '/admin/subscriptions/deliveries.php';
                break;
        }

        return [
            'title' => self::eventLabel($event),
            'reference' => $reference,
            'order_id' => (int) ($vars['order_id'] ?? 0),
            'details' => $details,
            'event_date' => date('d M Y, h:i A T'),
            'details_url' => SeoUrl::absolute($path),
        ];
    }

    public static function telegramText(array $payload): string
    {
        if (isset($payload['warning'])) {
            return '⚠️ ' . $payload['title'] . "\n"
                . $payload['warning'] . "\n\n"
                . 'Order ' . $payload['reference'] . "\n" . $payload['details'] . "\n"
                . 'Order created: ' . $payload['event_date'] . "\n\n"
                . 'View Pending Order: ' . $payload['details_url'];
        }

        return 'Veggie Tokri · ' . $payload['title'] . "\n"
            . $payload['reference'] . "\n" . $payload['details'] . "\n" . $payload['event_date']
            . "\n\nView details: " . $payload['details_url'];
    }

    public static function sendTelegram(string $chat, string $text): array
    {
        $token = self::botToken();
        if (!self::validBotToken($token)) {
            return ['ok' => false, 'error' => 'telegram_credentials'];
        }
        if (!self::validChatId($chat)) {
            return ['ok' => false, 'error' => 'telegram_chat'];
        }

        $response = PaymentHttp::request('POST', 'https://api.telegram.org/bot' . $token . '/sendMessage', [
            'chat_id' => $chat,
            'text' => $text,
            'link_preview_options' => ['is_disabled' => true],
        ], [], null, null, self::TELEGRAM_TIMEOUT);
        $json = $response['json'] ?? [];
        if (!empty($response['ok']) && ($json['ok'] ?? false) === true) {
            return ['ok' => true];
        }
        $code = (int) ($json['error_code'] ?? $response['status'] ?? 0);
        if ($code === 429) {
            return [
                'ok' => false, 'error' => 'telegram_rate_limited', 'retryable' => true,
                'retry_after' => max(0, (int) ($json['parameters']['retry_after'] ?? 0)),
            ];
        }
        if ($code === 401 || $code === 404) {
            return ['ok' => false, 'error' => 'telegram_credentials'];
        }
        if ($code === 400 || $code === 403) {
            return ['ok' => false, 'error' => 'telegram_chat'];
        }
        return ['ok' => false, 'error' => 'telegram_unavailable', 'retryable' => $code === 0 || $code >= 500 || $code === 408];
    }

    private static function validBotToken(string $token): bool
    {
        return preg_match('/^[0-9]{1,20}:[A-Za-z0-9_-]{20,128}$/D', $token) === 1;
    }

    private static function validChatId(string $chat): bool
    {
        return preg_match('/^-?[1-9][0-9]{0,15}$/D', $chat) === 1 && abs((int) $chat) <= 4503599627370495;
    }
}
