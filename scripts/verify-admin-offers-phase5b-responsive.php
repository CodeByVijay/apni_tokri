<?php

declare(strict_types=1);

/**
 * Admin offers responsive screenshots (authenticated).
 * php8.3 scripts/verify-admin-offers-phase5b-responsive.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . "  {$m}\n";
    if (!$c) {
        $fail++;
    }
};

$adminBase = rtrim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_BASE') ?: 'http://127.0.0.1:8893'), '/');
$email = trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: 'admin@apnitokri.local'));
$pass = (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: 'Admin12345');
$cookie = tempnam(sys_get_temp_dir(), 'atadm5b');
$outDir = sys_get_temp_dir() . '/at-admin-p5b-' . bin2hex(random_bytes(3));
mkdir($outDir, 0755, true);

$curl = static function (string $url, string $method = 'GET', array $post = []) use ($cookie): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 30,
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
$dash = $curl($adminBase . '/admin/index.php');
$ok(!str_contains($dash['body'], 'name="email"'), 'admin session active');

$pdo = Database::pdo();
$editId = (int) ($pdo->query('SELECT id FROM offers ORDER BY id DESC LIMIT 1')->fetchColumn() ?: 0);
$orderId = (int) ($pdo->query("SELECT id FROM orders WHERE payment_status='paid' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 0);

putenv('AT_ADMIN_BASE=' . $adminBase);
putenv('AT_ADMIN_COOKIE=' . $cookie);
putenv('AT_ADMIN_OUT=' . $outDir);
putenv('AT_ADMIN_EDIT_ID=' . (string) $editId);
putenv('AT_ADMIN_ORDER_ID=' . (string) $orderId);

$node = trim((string) shell_exec('command -v node') ?: 'node');
$script = dirname(__DIR__) . '/scripts/verify-admin-offers-phase5b-responsive.mjs';
$cmd = escapeshellarg($node) . ' ' . escapeshellarg($script);
exec($cmd . ' 2>&1', $out, $code);
foreach ($out as $line) {
    echo $line . "\n";
    if (str_starts_with($line, 'FAIL')) {
        $fail++;
    }
}
$ok($code === 0, 'admin responsive playwright exit 0');
echo "Screenshots: {$outDir}\n";
@unlink($cookie);
exit($fail > 0 ? 1 : 0);