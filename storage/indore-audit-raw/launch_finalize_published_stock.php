<?php

declare(strict_types=1);

/**
 * Zero stock on all launch-matrix SKUs under published parent products.
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS
 */

$script = __DIR__ . '/launch_production_configure.php';
$env = [];
foreach (array_merge($_ENV, $_SERVER) as $k => $v) {
    if (is_string($k) && (is_string($v) || is_numeric($v))) {
        $env[$k] = (string) $v;
    }
}
$env['VT_SECURE_PUBLISHED_STOCK'] = '1';
$env['VT_SKIP_PACK'] = '1';
$cmd = [PHP_BINARY, $script];
$desc = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
$proc = proc_open($cmd, $desc, $pipes, null, $env);
if (!is_resource($proc)) {
    fwrite(STDERR, "Failed to start secure stock pass\n");
    exit(1);
}
fclose($pipes[0]);
echo stream_get_contents($pipes[1]);
fwrite(STDERR, stream_get_contents($pipes[2]));
fclose($pipes[1]);
fclose($pipes[2]);
exit(proc_close($proc));