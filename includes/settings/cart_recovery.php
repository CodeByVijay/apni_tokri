<?php

declare(strict_types=1);

/** Configurable abandoned-cart recovery settings (`commerce.cart_recovery.*`). */
final class CartRecoverySettings
{
    public const KEY_ENABLED = 'commerce.cart_recovery.enabled';
    public const KEY_INACTIVITY_MINUTES = 'commerce.cart_recovery.inactivity_minutes';
    public const KEY_MIN_MERCHANDISE_INR = 'commerce.cart_recovery.min_merchandise_inr';
    public const KEY_COOLDOWN_EMAIL_HOURS = 'commerce.cart_recovery.cooldown_email_hours';
    public const KEY_COOLDOWN_WHATSAPP_HOURS = 'commerce.cart_recovery.cooldown_whatsapp_hours';
    public const KEY_COMBINED_FREQUENCY_HOURS = 'commerce.cart_recovery.combined_frequency_hours';
    public const KEY_MAX_REMINDERS_EPISODE = 'commerce.cart_recovery.max_reminders_per_episode';
    public const KEY_ATTRIBUTION_DAYS = 'commerce.cart_recovery.attribution_window_days';
    public const KEY_HISTORY_RETENTION_DAYS = 'commerce.cart_recovery.history_retention_days';
    public const KEY_CHANNEL_EMAIL = 'commerce.cart_recovery.channel_email_enabled';
    public const KEY_CHANNEL_WHATSAPP = 'commerce.cart_recovery.channel_whatsapp_enabled';
    public const KEY_SMART_ROTATION = 'commerce.cart_recovery.smart_rotation_enabled';
    public const KEY_DEFAULT_LOCALE = 'commerce.cart_recovery.default_locale';

    public static function enabled(): bool
    {
        return self::ready() && AppSettings::get(self::KEY_ENABLED, '0') === '1';
    }

    public static function ready(): bool
    {
        return CartRecoverySchema::ready();
    }

    public static function inactivityMinutes(): int
    {
        return max(1, (int) (AppSettings::get(self::KEY_INACTIVITY_MINUTES, '60') ?? 60));
    }

    public static function minMerchandiseInr(): float
    {
        return max(0.0, (float) (AppSettings::get(self::KEY_MIN_MERCHANDISE_INR, '0') ?? 0));
    }

    public static function cooldownEmailHours(): int
    {
        return max(0, (int) (AppSettings::get(self::KEY_COOLDOWN_EMAIL_HOURS, '24') ?? 24));
    }

    public static function cooldownWhatsappHours(): int
    {
        return max(0, (int) (AppSettings::get(self::KEY_COOLDOWN_WHATSAPP_HOURS, '24') ?? 24));
    }

    public static function combinedFrequencyHours(): int
    {
        return max(0, (int) (AppSettings::get(self::KEY_COMBINED_FREQUENCY_HOURS, '12') ?? 12));
    }

    public static function maxRemindersPerEpisode(): int
    {
        return max(1, (int) (AppSettings::get(self::KEY_MAX_REMINDERS_EPISODE, '3') ?? 3));
    }

    public static function attributionWindowDays(): int
    {
        return max(1, (int) (AppSettings::get(self::KEY_ATTRIBUTION_DAYS, '7') ?? 7));
    }

    public static function channelEmailEnabled(): bool
    {
        return AppSettings::get(self::KEY_CHANNEL_EMAIL, '1') !== '0';
    }

    public static function channelWhatsappEnabled(): bool
    {
        return AppSettings::get(self::KEY_CHANNEL_WHATSAPP, '1') !== '0';
    }

    public static function smartRotationEnabled(): bool
    {
        return AppSettings::get(self::KEY_SMART_ROTATION, '1') !== '0';
    }

    public static function defaultLocale(): string
    {
        $l = (string) (AppSettings::get(self::KEY_DEFAULT_LOCALE, 'en') ?? 'en');

        return in_array($l, ['en', 'hi', 'hinglish'], true) ? $l : 'en';
    }

    /**
     * @param array<string, mixed> $post
     * @return array{ok: bool, errors?: array<string, string>, message?: string}
     */
    public static function saveFromPost(array $post): array
    {
        if (!self::ready()) {
            return ['ok' => false, 'message' => 'Cart recovery schema is not installed.'];
        }
        $errors = [];
        $enabled = !empty($post['recovery_enabled']) ? '1' : '0';
        $inactivity = (int) ($post['recovery_inactivity_minutes'] ?? 60);
        if ($inactivity < 1 || $inactivity > 10080) {
            $errors['recovery_inactivity_minutes'] = 'Inactivity must be between 1 minute and 7 days.';
        }
        $minMerch = trim((string) ($post['recovery_min_merchandise_inr'] ?? '0'));
        if ($minMerch !== '' && (!is_numeric($minMerch) || (float) $minMerch < 0)) {
            $errors['recovery_min_merchandise_inr'] = 'Enter a valid minimum merchandise amount (0 or more).';
        }
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'message' => 'Please fix the highlighted fields.'];
        }
        AppSettings::set(self::KEY_ENABLED, $enabled);
        AppSettings::set(self::KEY_INACTIVITY_MINUTES, (string) $inactivity);
        AppSettings::set(self::KEY_MIN_MERCHANDISE_INR, $minMerch === '' ? '0' : (string) round((float) $minMerch, 2));
        AppSettings::set(self::KEY_COOLDOWN_EMAIL_HOURS, (string) max(0, (int) ($post['recovery_cooldown_email_hours'] ?? 24)));
        AppSettings::set(self::KEY_COOLDOWN_WHATSAPP_HOURS, (string) max(0, (int) ($post['recovery_cooldown_whatsapp_hours'] ?? 24)));
        AppSettings::set(self::KEY_COMBINED_FREQUENCY_HOURS, (string) max(0, (int) ($post['recovery_combined_frequency_hours'] ?? 12)));
        AppSettings::set(self::KEY_MAX_REMINDERS_EPISODE, (string) max(1, (int) ($post['recovery_max_reminders'] ?? 3)));
        AppSettings::set(self::KEY_ATTRIBUTION_DAYS, (string) max(1, (int) ($post['recovery_attribution_days'] ?? 7)));
        AppSettings::set(self::KEY_HISTORY_RETENTION_DAYS, (string) max(30, (int) ($post['recovery_history_retention_days'] ?? 365)));
        AppSettings::set(self::KEY_CHANNEL_EMAIL, !empty($post['recovery_channel_email']) ? '1' : '0');
        AppSettings::set(self::KEY_CHANNEL_WHATSAPP, !empty($post['recovery_channel_whatsapp']) ? '1' : '0');
        AppSettings::set(self::KEY_SMART_ROTATION, !empty($post['recovery_smart_rotation']) ? '1' : '0');
        $locale = (string) ($post['recovery_default_locale'] ?? 'en');
        if (!in_array($locale, ['en', 'hi', 'hinglish'], true)) {
            $locale = 'en';
        }
        AppSettings::set(self::KEY_DEFAULT_LOCALE, $locale);

        return ['ok' => true, 'message' => 'Abandoned cart recovery settings saved.'];
    }

    /** @return array<string, mixed> */
    public static function adminFormState(): array
    {
        return [
            'recovery_enabled' => self::enabled(),
            'recovery_inactivity_minutes' => self::inactivityMinutes(),
            'recovery_min_merchandise_inr' => (string) self::minMerchandiseInr(),
            'recovery_cooldown_email_hours' => self::cooldownEmailHours(),
            'recovery_cooldown_whatsapp_hours' => self::cooldownWhatsappHours(),
            'recovery_combined_frequency_hours' => self::combinedFrequencyHours(),
            'recovery_max_reminders' => self::maxRemindersPerEpisode(),
            'recovery_attribution_days' => self::attributionWindowDays(),
            'recovery_history_retention_days' => (int) (AppSettings::get(self::KEY_HISTORY_RETENTION_DAYS, '365') ?? 365),
            'recovery_channel_email' => self::channelEmailEnabled(),
            'recovery_channel_whatsapp' => self::channelWhatsappEnabled(),
            'recovery_smart_rotation' => self::smartRotationEnabled(),
            'recovery_default_locale' => self::defaultLocale(),
        ];
    }
}