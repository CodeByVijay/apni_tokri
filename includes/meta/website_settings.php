<?php

declare(strict_types=1);

final class WebsiteAnalyticsSettings
{
    public const SWITCHES = ['analytics_enabled', 'attribution_enabled', 'diagnostics_enabled', 'referrer_enabled'];
    public const DAYS = ['attribution_days' => [1, 90, 30], 'event_days' => [7, 365, 90], 'analytics_days' => [7, 730, 180]];

    public static function enabled(string $name): bool
    {
        return AppSettings::get('website.' . $name, '0') === '1';
    }

    public static function days(string $name): int
    {
        [$min, $max, $default] = self::DAYS[$name];
        return max($min, min($max, (int) AppSettings::get('website.' . $name, (string) $default)));
    }

    public static function save(array $post): bool
    {
        $settings = [];
        foreach (self::SWITCHES as $name) {
            $settings[$name] = ($post[$name] ?? '') === '1' ? '1' : '0';
        }
        foreach (self::DAYS as $name => [$min, $max]) {
            $value = filter_var($post[$name] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            if ($value === false) {
                return false;
            }
            $settings[$name] = (string) $value;
        }
        if ((int) $settings['event_days'] > (int) $settings['analytics_days']
            || (int) $settings['attribution_days'] > (int) $settings['analytics_days']) {
            return false;
        }

        Database::transaction(static function () use ($settings): void {
            foreach ($settings as $name => $value) {
                AppSettings::set('website.' . $name, $value);
            }
        });
        AuditLog::write('website.analytics.settings', 'settings', null, $settings);
        return true;
    }
}
