<?php

declare(strict_types=1);

/**
 * Responsive browser verification for Admin Customer Cart Activity (Phase 2).
 *
 * php8.3 scripts/verify-admin-customer-cart-activity-responsive.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? 'OK' : 'FAIL') . ': ' . $msg . PHP_EOL;
    if (!$cond) {
        ++$fail;
    }
};

$adminBase = rtrim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_BASE') ?: 'http://localhost/veggie_tokri'), '/');
$email = trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: 'admin@apnitokri.local'));
$pass = (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: 'Admin12345');
$customerId = (int) (getenv('APNI_TOKRI_VERIFY_CUSTOMER_ID') ?: 1);
$cookie = tempnam(sys_get_temp_dir(), 'atcustact');
@unlink($cookie);

$curl = static function (string $url, string $method = 'GET', array $post = []) use ($cookie): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 45,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => $body];
};

$lg = $curl($adminBase . '/admin/login.php');
preg_match('/name="' . preg_quote(Csrf::fieldName(), '/') . '"\s+value="([^"]+)"/', $lg['body'], $m);
$csrf = $m[1] ?? '';
$login = $curl($adminBase . '/admin/login.php', 'POST', [
    Csrf::fieldName() => $csrf,
    'email' => $email,
    'password' => $pass,
]);
$ok($login['code'] < 400, 'admin login');

$page = $curl($adminBase . '/admin/customers/view.php?id=' . $customerId);
$ok($page['code'] === 200, 'customer detail HTTP 200');
$ok(str_contains($page['body'], 'Cart activity'), 'HTML contains Cart activity');
$posCurrent = strpos($page['body'], 'Current cart');
$posActivity = strpos($page['body'], 'Cart activity');
$posHistory = strpos($page['body'], 'Order history');
$ok($posCurrent !== false && $posActivity !== false && $posHistory !== false, 'sections present');
$ok($posCurrent < $posActivity && $posActivity < $posHistory, 'section order: Current cart → Cart activity → Order history');

putenv('AT_ADMIN_BASE=' . $adminBase);
putenv('AT_ADMIN_COOKIE=' . $cookie);
putenv('AT_CUSTOMER_ID=' . (string) $customerId);
putenv('AT_ADMIN_EMAIL=' . $email);
putenv('AT_ADMIN_PASS=' . $pass);

$node = trim((string) (getenv('APNI_TOKRI_VERIFY_NODE') ?: ''));
if ($node === '' && is_executable('/tmp/at-node-v20/bin/node')) {
    $node = '/tmp/at-node-v20/bin/node';
}
if ($node === '') {
    $node = trim((string) shell_exec('command -v node') ?: 'node');
}
$pathEnv = getenv('PATH') ?: '';
if ($node !== 'node' && str_starts_with($node, '/')) {
    putenv('PATH=' . dirname($node) . ':' . $pathEnv);
}
$script = dirname(__DIR__) . '/scripts/verify-admin-customer-cart-activity-responsive.mjs';
$pwDir = trim((string) (getenv('APNI_TOKRI_VERIFY_PW_DIR') ?: '/tmp/at-playwright-phase2-activity'));
$runDir = is_dir($pwDir) ? $pwDir : sys_get_temp_dir();
$runner = $runDir . '/verify-admin-customer-cart-activity-runner.mjs';
copy($script, $runner);
$cmd = 'cd ' . escapeshellarg($runDir) . ' && ' . escapeshellarg($node) . ' '
    . escapeshellarg(basename($runner));
exec($cmd . ' 2>&1', $out, $code);
@unlink($runner);
foreach ($out as $line) {
    echo $line . PHP_EOL;
    if (str_starts_with($line, 'FAIL')) {
        ++$fail;
    }
}
$ok($code === 0, 'playwright activity responsive script exit 0');

@unlink($cookie);

exit($fail > 0 ? 1 : 0);