<?php

declare(strict_types=1);

/**
 * Renders admin layout start/end fragments and checks printer bar + BLE scripts for each route.
 * CLI: php scripts/run-in-disposable-db.php scripts/verify-admin-label-print-ui-gate.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/includes/stage14_phase1_fixture.php';
require_once __DIR__ . '/lib/test_script_safety.php';
require_once APNI_TOKRI_ROOT . '/includes/admin/label_print_assets.php';
require_once APNI_TOKRI_ROOT . '/includes/layout/admin.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$superId = (int) Database::pdo()->query('SELECT id FROM admin_users ORDER BY id LIMIT 1')->fetchColumn();
if ($superId < 1) {
    fwrite(STDERR, "No admin_users row in disposable DB.\n");
    exit(2);
}
stage14_p1_session($superId, 'admin@apnitokri.local', 'Super Admin');

$fail = 0;
$pages = [
    ['/admin/orders/index.php', false],
    ['/admin/orders/view.php', true],
    ['/admin/invoices/index.php', false],
    ['/admin/invoices/view.php', true],
];

foreach ($pages as [$script, $expectBar]) {
    $_SERVER['SCRIPT_NAME'] = $script;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    layout_admin_start(['pageTitle' => 'Gate test', 'activeAdminNav' => 'orders']);
    echo '<p>content</p>';
    layout_admin_end();
    $html = (string) ob_get_clean();
    $hasBar = str_contains($html, 'id="at-admin-printer-bar"');
    $hasBle = str_contains($html, 'admin-label-print-ble.js');
    $hasSession = str_contains($html, 'admin-label-print-session.js');
    $expectScripts = $expectBar;
    $ok = $hasBar === $expectBar && $hasBle === $expectScripts && $hasSession === $expectScripts;
    echo ($ok ? 'OK' : 'FAIL') . ": $script bar=" . ($hasBar ? 'yes' : 'no')
        . ' ble=' . ($hasBle ? 'yes' : 'no') . ' session=' . ($hasSession ? 'yes' : 'no')
        . ' (expect bar=' . ($expectBar ? 'yes' : 'no') . ')' . PHP_EOL;
    if (!$ok) {
        ++$fail;
    }
}

echo ($fail === 0 ? 'ALL OK' : "FAILURES: $fail") . PHP_EOL;
exit($fail === 0 ? 0 : 1);