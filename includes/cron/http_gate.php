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
        return PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server';
    }

    /** Abort with 403 unless running in CLI or presenting a valid cron secret header. */
    public static function requireCliOrAuthorizedHeader(): void
    {
        if (self::isCli()) {
            return;
        }

        require_once dirname(__DIR__) . '/bootstrap.php';

        $secret = trim((string) (AppSettings::get('cron.secret', '') ?? ''));
        if ($secret === '' || strlen($secret) < self::MIN_SECRET_LENGTH) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Cron HTTP is not configured.';
            exit;
        }

        $provided = $_SERVER['HTTP_X_CRON_SECRET'] ?? '';
        if (!is_string($provided) || $provided === '' || !hash_equals($secret, $provided)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Forbidden';
            exit;
        }
    }
}