<?php

declare(strict_types=1);

/**
 * Regression: admin/pricing/raw-materials.php must route bulk_add to saveBulk(),
 * not the activate/deactivate handler (production bug fixed 2026-12-01).
 *
 * CLI: php scripts/test-raw-materials-bulk-post-routing.php
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$path = dirname(__DIR__) . '/admin/pricing/raw-materials.php';
$src = (string) file_get_contents($path);
$fail = 0;
function routeOk(bool $c, string $m): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $m . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}

routeOk(str_contains($src, "=== 'bulk_add'"), 'bulk_add handler present in raw-materials.php');
routeOk(
    str_contains($src, "if (\$action === 'activate' || \$action === 'deactivate')"),
    'activate/deactivate handler is guarded (does not capture bulk_add)'
);
$activatePos = strpos($src, "if (\$action === 'activate' || \$action === 'deactivate')");
$bulkPos = strpos($src, "=== 'bulk_add'");
routeOk($activatePos !== false && $bulkPos !== false && $bulkPos > $activatePos, 'bulk_add block follows guarded activate/deactivate block');

// Must not unconditionally exit on every POST before bulk_add (legacy bug pattern).
routeOk(
    !preg_match(
        '/if \(\$_SERVER\[\'REQUEST_METHOD\'\] === \'POST\'.*?admin_flash_set\(\s*\n\s*\(string\) \(\$result\[\'message\'\].*?\);\s*header\(\'Location\'.*?exit;\s*\}\s*\}\s*\$bulkErrors/s',
        $src
    ),
    'no unconditional POST exit before bulk_add branch'
);

echo ($fail === 0 ? 'ALL PASS' : 'FAILURES: ' . $fail) . PHP_EOL;
exit($fail === 0 ? 0 : 1);