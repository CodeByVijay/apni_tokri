<?php

declare(strict_types=1);

/**
 * Test scripts change SMS test-mode settings. Include this right after the bootstrap require:
 * the current values are captured and put back when the script ends (success, failure or exit).
 */
(static function (): void {
    $keys = ['sms.operation_mode', 'sms.test.fixed_otp'];
    $before = [];
    foreach ($keys as $key) {
        $before[$key] = AppSettings::has($key) ? AppSettings::get($key) : null;
    }
    register_shutdown_function(static function () use ($before): void {
        try {
            foreach ($before as $key => $value) {
                AppSettings::set($key, $value);
            }
            AppSettings::resetCache();
        } catch (Throwable $e) {
            fwrite(STDERR, 'Could not restore SMS settings: ' . $e->getMessage() . PHP_EOL);
        }
    });
})();
