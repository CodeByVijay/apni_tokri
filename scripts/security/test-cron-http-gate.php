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
SecurityAuditLib::ok(!str_contains($gateSrc, '$_GET'), 'cron gate does not read query string secrets');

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
  SecurityAuditLib::ok(str_contains($body, "PHP_SAPI !== 'cli'"), $script . ' rejects non-CLI SAPI');
}

$base = trim((string) (App::config()['app']['base_url'] ?? ''), '/');
if ($base !== '' && preg_match('#^https?://(localhost|127\.0\.0\.1)#i', $base)) {
  $url = $base . '/cron/expire_unpaid_orders.php';
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
  curl_exec($ch);
  $codeNoAuth = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  SecurityAuditLib::ok(in_array($codeNoAuth, [403, 503, 404], true), 'unauthorized HTTP cron returns 403/503 (got ' . $codeNoAuth . ')');
} else {
  SecurityAuditLib::skip('HTTP cron unauthorized probe', 'localhost base_url not configured');
}

SecurityAuditLib::printSummary('test-cron-http-gate');
exit(SecurityAuditLib::exitCode());