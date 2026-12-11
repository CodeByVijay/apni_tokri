<?php

declare(strict_types=1);

/**
 * Optional HTTP entry for cron scripts when CLI is unavailable (e.g. some panel schedulers).
 * Secrets must be sent via header only — never query string (avoids access-log leakage).
 */
final class CronHttpGate
{
    public const HEADER_NAME = 'X-Cron-Secret';

    private const MIN_SECRET_LENGTH = 32;

    public static function isCli(): bool
    {
        return PHP_SAPI === 'cli';
    }

    /** Abort with 403 unless running in CLI or presenting a valid cron secret header. */
    public static function requireCliOrAuthorizedHeader(): void
    {
        if (self::isCli()) {
            return;
        }

        if (self::rejectQueryStringSecret()) {
            return;
        }

        try {
            require_once dirname(__DIR__) . '/bootstrap.php';

            $secret = trim((string) (AppSettings::getSecret('cron.secret', '') ?? ''));
            if ($secret === '') {
                $secret = trim((string) (AppSettings::get('cron.secret', '') ?? ''));
            }
            if ($secret === '' || strlen($secret) < self::MIN_SECRET_LENGTH) {
                self::respond(503, 'Cron HTTP is not configured.');
            }

            $provided = $_SERVER['HTTP_X_CRON_SECRET'] ?? '';
            if (!is_string($provided) || $provided === '' || !hash_equals($secret, $provided)) {
                self::respond(403, 'Forbidden');
            }
        } catch (Throwable $e) {
            error_log('CronHttpGate: ' . $e->getMessage());
            self::respond(503, 'Cron HTTP is not available.');
        }
    }

    private static function rejectQueryStringSecret(): bool
    {
        if (!is_array($_GET ?? null)) {
            return false;
        }
        foreach (array_keys($_GET) as $key) {
            if (!is_string($key)) {
                continue;
            }
            if (strcasecmp($key, 'secret') === 0 || strcasecmp($key, 'cron_secret') === 0) {
                self::respond(403, 'Forbidden');
            }
        }

        return false;
    }

    private static function respond(int $code, string $body): void
    {
        if (!headers_sent()) {
            http_response_code($code);
            header('Content-Type: text/plain; charset=UTF-8');
        }
        echo $body;
        exit;
    }
}