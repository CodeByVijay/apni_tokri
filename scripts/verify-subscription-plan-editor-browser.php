<?php

declare(strict_types=1);

/**
 * Wrapper: seeds disposable plan fixture + runs Playwright plan editor matrix.
 *
 * php scripts/run-in-disposable-db.php scripts/verify-subscription-plan-editor-browser.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';
require_once __DIR__ . '/lib/plan_id_6_guard.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$fail = 0;
$skipped = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? 'OK  ' : 'FAIL') . ' ' . $msg . PHP_EOL;
    if (!$cond) {
        ++$fail;
    }
};

passthru('php8.3 ' . escapeshellarg(dirname(__DIR__) . '/scripts/seed-subscription-plan-editor-browser-fixture.php'));
$fixturePath = sys_get_temp_dir() . '/at-subscription-plan-editor-browser-fixture.json';
$fx = json_decode((string) file_get_contents($fixturePath), true);
if (!is_array($fx)) {
    fwrite(STDERR, "Fixture missing.\n");
    exit(2);
}
$ok((int) ($fx['plan_id'] ?? 0) !== 6, 'browser fixture avoids plan id 6');

$pdo = Database::pdo();
test_subscription_plan_id_6_untouched($pdo, $ok);

$pwRoot = dirname(__DIR__) . '/storage/acceptance-tools/node_modules/playwright/index.js';
if (!is_file($pwRoot)) {
    $npm = trim((string) shell_exec('command -v npm') ?: '');
    if ($npm !== '') {
        passthru('cd ' . escapeshellarg(dirname(__DIR__) . '/storage/acceptance-tools') . ' && npm ci --omit=dev 2>&1');
    }
}
if (!is_file($pwRoot)) {
    echo "SKIP  Playwright not installed — browser matrix not run.\n";
    ++$skipped;
    $pdo->prepare('DELETE FROM subscription_plans WHERE name LIKE ?')->execute(['P2-BROWSER-%']);
    exit($skipped > 0 && $fail === 0 ? 0 : 1);
}

$adminBase = rtrim((string) (getenv('VT_HTTP_BASE') ?: 'http://localhost/veggie_tokri'), '/');
putenv('AT_PLAN_EDITOR_FIXTURE=' . $fixturePath);
putenv('AT_ADMIN_BASE=' . $adminBase);
putenv('AT_ADMIN_EMAIL=' . trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: 'admin@apnitokri.local')));
putenv('AT_ADMIN_PASS=' . (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: 'Admin12345'));

$node = trim((string) (getenv('APNI_TOKRI_VERIFY_NODE') ?: ''));
if ($node === '' && is_executable('/tmp/at-node-v20/bin/node')) {
    $node = '/tmp/at-node-v20/bin/node';
}
if ($node === '') {
    $node = trim((string) shell_exec('command -v node') ?: 'node');
}

$script = dirname(__DIR__) . '/scripts/verify-subscription-plan-editor-browser.mjs';
$cmd = escapeshellarg($node) . ' ' . escapeshellarg($script);
passthru($cmd, $code);
$ok($code === 0, 'playwright plan editor matrix exit 0');

$pdo->prepare('DELETE FROM subscription_plans WHERE name LIKE ?')->execute(['P2-BROWSER-%']);

exit($fail > 0 ? 1 : 0);