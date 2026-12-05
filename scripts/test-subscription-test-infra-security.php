<?php

declare(strict_types=1);

/**
 * Test DB HTTP pointer + identity endpoint must not be usable like production backdoors.
 *
 * php scripts/run-in-disposable-db.php scripts/test-subscription-test-infra-security.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/scripts/lib/guest-location-http.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$passed = 0;
$failed = 0;
$ok = static function (bool $pass, string $label) use (&$passed, &$failed): void {
    echo ($pass ? 'OK  ' : 'FAIL') . ' ' . $label . PHP_EOL;
    $pass ? ++$passed : ++$failed;
};

$base = rtrim((string) (getenv('VT_HTTP_BASE') ?: 'http://localhost/veggie_tokri'), '/');
$configPhp = (string) file_get_contents(APNI_TOKRI_ROOT . '/includes/config.php');
$pointerPhp = (string) file_get_contents(APNI_TOKRI_ROOT . '/includes/test_db_pointer.php');

$ok(str_contains($configPhp, '$localApp = in_array($appEnv'), 'config.php gates HTTP pointer on non-production app env');
$ok(str_contains($pointerPhp, 'AppEnvironment::isProduction()'), 'test_db_pointer denies production HTTP');
$ok(str_contains($pointerPhp, '127.0.0.1'), 'test_db_pointer restricts to localhost');

$ok(!ApniTokriTestDbPointer::isHttpRequestAllowed(), 'identity endpoint disallowed in CLI SAPI');

$probeActive = glHttp($base . '/ajax/health/test-db-identity.php', 'GET', [], '', '', false);
$ok($probeActive['code'] === 200, 'identity endpoint reachable on localhost while disposable pointer active');

$expectedDb = (string) getenv('APNI_TOKRI_TEST_DB_NAME');
$cfg = App::config();

ApniTokriTestDbPointer::clear();
$probeCleared = glHttp($base . '/ajax/health/test-db-identity.php', 'GET', [], '', '', false);
$ok($probeCleared['code'] === 404, 'identity endpoint 404 when pointer cleared');

$cfgProd = array_replace_recursive($cfg, ['app' => ['env' => 'production']]);
App::setConfig($cfgProd);
if ($expectedDb !== '') {
    ApniTokriTestDbPointer::publish(array_merge($cfg['database'], ['name' => $expectedDb]));
}
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$ok(!ApniTokriTestDbPointer::isHttpRequestAllowed(), 'simulated production env blocks HTTP identity even on localhost');
App::setConfig($cfg);
if ($expectedDb !== '') {
    ApniTokriTestDbPointer::publish(array_merge($cfg['database'], ['name' => $expectedDb]));
}

$badName = ApniTokriTestDbPointer::readActive();
$ok(is_array($badName) && preg_match('/^apni_tokri_tmp_/i', (string) ($badName['name'] ?? '')) === 1, 'pointer only exposes apni_tokri_tmp_* names');

echo ($failed === 0 ? 'Test infra security checks passed (' . $passed . ').' : $failed . ' failed, ' . $passed . ' passed.') . PHP_EOL;
exit($failed === 0 ? 0 : 1);