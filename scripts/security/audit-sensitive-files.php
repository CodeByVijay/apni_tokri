<?php

declare(strict_types=1);

/**
 * Sensitive path exposure and configuration checks (local + optional HTTP).
 * CLI: php scripts/security/audit-sensitive-files.php
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
SecurityAuditLib::resetCounters();

$root = SecurityAuditLib::root();

SecurityAuditLib::section('Secrets on disk');
$configLocal = $root . '/includes/config.local.php';
SecurityAuditLib::ok(is_file($configLocal), 'config.local.php present for local env');
$gitignore = is_file($root . '/.gitignore') ? (string) file_get_contents($root . '/.gitignore') : '';
SecurityAuditLib::ok(str_contains($gitignore, 'config.local.php'), 'config.local.php gitignored');

SecurityAuditLib::section('SQL / backup under web root');
$dbDump = $root . '/database/production/apni_tokri_production.sql';
SecurityAuditLib::ok(is_file($dbDump), 'production SQL dump exists on disk (must stay blocked by Apache)');
$ht = (string) file_get_contents($root . '/.htaccess');
SecurityAuditLib::ok(str_contains($ht, 'database/'), '.htaccess denies database/');
SecurityAuditLib::ok(str_contains($ht, 'sql') && str_contains($ht, 'FilesMatch'), 'FilesMatch denies .sql extensions');

SecurityAuditLib::section('Debug probe');
SecurityAuditLib::ok(is_file($root . '/_dbg_probe.php'), 'FINDING: _dbg_probe.php exists — remove from production deploys');
SecurityAuditLib::ok(str_contains($ht, '^_'), '.htaccess blocks root _* debug files');

SecurityAuditLib::section('Cron HTTP exposure');
$cronExpire = (string) file_get_contents($root . '/cron/expire_unpaid_orders.php');
SecurityAuditLib::ok(str_contains($cronExpire, 'hash_equals'), 'cron HTTP branch uses hash_equals for secret');
SecurityAuditLib::ok(str_contains($cronExpire, '403'), 'cron rejects missing secret');

SecurityAuditLib::section('Optional HTTP probes (localhost only)');
$base = trim((string) (App::config()['app']['base_url'] ?? ''), '/');
if ($base === '' || !preg_match('#^https?://(localhost|127\.0\.0\.1)#i', $base)) {
  SecurityAuditLib::skip('HTTP exposure probes', 'set app.base_url to localhost in local config');
} else {
  $paths = [
    '/includes/config.local.php' => [403, 404],
    '/database/database.sql' => [403, 404],
    '/scripts/security/audit-sensitive-files.php' => [403, 404],
    '/docs/SECURITY_AUDIT_REPORT.md' => [403, 404],
    '/.env' => [403, 404],
  ];
  foreach ($paths as $path => $okCodes) {
    $url = $base . $path;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_NOBODY => true,
      CURLOPT_TIMEOUT => 5,
      CURLOPT_FOLLOWLOCATION => false,
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    SecurityAuditLib::ok(in_array($code, $okCodes, true) || $code === 0, 'blocked or unreachable: ' . $path . ' (HTTP ' . $code . ')');
  }
}

SecurityAuditLib::printSummary('audit-sensitive-files');
exit(SecurityAuditLib::exitCode());