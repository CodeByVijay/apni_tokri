<?php

declare(strict_types=1);

/**
 * Cron HTTP gate unit tests + optional localhost HTTP probe.
 * CLI: php scripts/security/test-cron-http-gate.php
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
SecurityAuditLib::resetCounters();

$root = SecurityAuditLib::root();
$gateSrc = (string) file_get_contents($root . '/includes/cron/http_gate.php');
SecurityAuditLib::ok(str_contains($gateSrc, 'HTTP_X_CRON_SECRET'), 'cron accepts header secret only');
SecurityAuditLib::ok(str_contains($gateSrc, 'rejectQueryStringSecret'), 'cron gate rejects query-string secret params');
SecurityAuditLib::ok(!preg_match('/\$_GET\s*\[\s*[\'"]secret[\'"]\s*\]/', $gateSrc), 'cron gate does not read ?secret= from query');

foreach (['expire_unpaid_orders.php', 'refund_status_reconciliation.php'] as $script) {
  $body = (string) file_get_contents($root . '/cron/' . $script);
  SecurityAuditLib::ok(str_contains($body, 'CronHttpGate::requireCliOrAuthorizedHeader'), $script . ' uses CronHttpGate');
  SecurityAuditLib::ok(!str_contains($body, "\$_GET['secret']"), $script . ' has no GET secret');
}

$cliOnly = [
  'generate_invoices.php',
  'process_notification_queue.php',
  'subscription_generate_deliveries.php',
  'subscription_recover_reservations.php',
  'subscription_auto_confirm_baskets.php',
  'delivery_slot_release_expired.php',
];
foreach ($cliOnly as $script) {
  $body = (string) file_get_contents($root . '/cron/' . $script);
  SecurityAuditLib::ok(
    str_contains($body, 'CronCliOnly::rejectHttp') || str_contains($body, "PHP_SAPI !== 'cli'"),
    $script . ' rejects non-CLI SAPI'
  );
}

$cronPhp = glob($root . '/cron/*.php') ?: [];
foreach ($cronPhp as $file) {
  $base = basename($file);
  if ($base === '.' || $base === '..') {
    continue;
  }
  $body = (string) file_get_contents($file);
  SecurityAuditLib::ok(!str_starts_with($body, "#!/usr/bin/env php"), $base . ' has no shebang before strict_types');
}

$probeCronHttp = static function (string $url): int {
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
  curl_exec($ch);
  $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  return $code;
};

$base = trim((string) (App::config()['app']['base_url'] ?? ''), '/');
if ($base !== '' && preg_match('#^https?://(localhost|127\.0\.0\.1)#i', $base)) {
  $codeNoAuth = $probeCronHttp($base . '/cron/expire_unpaid_orders.php');
  SecurityAuditLib::ok(in_array($codeNoAuth, [403, 503, 404], true), 'unauthorized HTTP cron returns 403/503 (got ' . $codeNoAuth . ')');
} else {
  $port = 19876;
  $cmd = 'php -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root) . ' 2>/dev/null';
  $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
  if (is_resource($proc)) {
  usleep(300000);
  $codeBuiltIn = $probeCronHttp('http://127.0.0.1:' . $port . '/cron/expire_unpaid_orders.php');
  $codeCliOnly = $probeCronHttp('http://127.0.0.1:' . $port . '/cron/generate_invoices.php');
  proc_terminate($proc);
  SecurityAuditLib::ok(in_array($codeBuiltIn, [403, 503], true), 'builtin server unauthorized HTTP cron (got ' . $codeBuiltIn . ')');
  SecurityAuditLib::ok($codeCliOnly === 403, 'builtin server CLI-only cron returns 403 (got ' . $codeCliOnly . ')');
  } else {
  SecurityAuditLib::skip('HTTP cron unauthorized probe', 'could not start built-in server');
  }
}

SecurityAuditLib::printSummary('test-cron-http-gate');
exit(SecurityAuditLib::exitCode());