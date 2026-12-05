<?php

declare(strict_types=1);

/**
 * Lets Apache/PHP-FPM HTTP requests use the same disposable MySQL database as CLI tests
 * while scripts/run-in-disposable-db.php is active (localhost only).
 */
final class ApniTokriTestDbPointer
{
    public static function pointerPath(): string
    {
        $dir = defined('APNI_TOKRI_ROOT')
            ? APNI_TOKRI_ROOT . '/.runtime'
            : dirname(__DIR__) . '/.runtime';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir . '/apni_tokri_http_test_db.json';
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function readActive(): ?array
    {
        $path = self::pointerPath();
        if (!is_readable($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        $meta = json_decode($raw, true);
        if (!is_array($meta)) {
            return null;
        }
        $expires = (int) ($meta['expires_at'] ?? 0);
        if ($expires > 0 && time() > $expires) {
            return null;
        }
        $name = (string) ($meta['name'] ?? '');
        if ($name === '' || !preg_match('/^apni_tokri_tmp_/i', $name)) {
            return null;
        }

        return $meta;
    }

    public static function isHttpRequestAllowed(): bool
    {
        if (PHP_SAPI === 'cli') {
            return false;
        }
        if (AppEnvironment::isProduction()) {
            return false;
        }
        $addr = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($addr !== '127.0.0.1' && $addr !== '::1') {
            return false;
        }

        return self::readActive() !== null;
    }

    /** @param array<string, mixed> $dbConfig */
    public static function publish(array $dbConfig, int $ttlSeconds = 7200): void
    {
        $name = (string) ($dbConfig['name'] ?? '');
        if ($name === '' || !preg_match('/^apni_tokri_tmp_/i', $name)) {
            return;
        }
        $payload = [
            'name' => $name,
            'started_at' => time(),
            'expires_at' => time() + max(300, $ttlSeconds),
        ];
        $path = self::pointerPath();
        @file_put_contents($path, json_encode($payload, JSON_UNESCAPED_UNICODE));
        @chmod($path, 0666);
        @chmod(dirname($path), 0777);
    }

    public static function clear(): void
    {
        $path = self::pointerPath();
        if (is_file($path)) {
            @unlink($path);
        }
    }
}