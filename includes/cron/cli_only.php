<?php

declare(strict_types=1);

/** Reject web SAPI before bootstrap (cron jobs that must run via CLI only). */
final class CronCliOnly
{
    public static function rejectHttp(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        if (!headers_sent()) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
        }
        echo 'Forbidden';
        exit;
    }
}