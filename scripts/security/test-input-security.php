<?php

declare(strict_types=1);

/**
 * CSRF, XSS helpers, and input endpoint coverage (static).
 * CLI: php scripts/security/test-input-security.php
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
SecurityAuditLib::resetCounters();

$root = SecurityAuditLib::root();

SecurityAuditLib::section('CSRF module');
SecurityAuditLib::ok(is_file($root . '/includes/csrf.php'), 'Csrf class exists');
$csrfSrc = (string) file_get_contents($root . '/includes/csrf.php');
SecurityAuditLib::ok(
  str_contains($csrfSrc, 'hash_equals') || str_contains($csrfSrc, 'validateRequest'),
  'CSRF uses timing-safe validation'
);

SecurityAuditLib::section('Storefront mutating AJAX');
$ajaxFiles = SecurityAuditLib::phpFilesUnder($root, ['ajax']);
$postMutators = [];
foreach ($ajaxFiles as $file) {
  $src = (string) file_get_contents($file);
  if (!str_contains($src, 'REQUEST_METHOD') && !str_contains($src, 'POST')) {
    continue;
  }
  if (str_contains($src, 'REQUEST_METHOD') && str_contains($src, 'POST') && !str_contains($src, 'Csrf::requireValid')) {
    if (str_contains($file, 'support/attachment.php')) {
      continue;
    }
    $postMutators[] = $file;
  }
}
SecurityAuditLib::ok($postMutators === [], 'storefront POST ajax endpoints require CSRF');
foreach ($postMutators as $f) {
  fwrite(STDOUT, '  MISSING CSRF: ' . $f . PHP_EOL);
}

SecurityAuditLib::section('Admin login redirect (open redirect)');
$adminLogin = (string) file_get_contents($root . '/admin/login.php');
SecurityAuditLib::ok(
  str_contains($adminLogin, 'next') && (str_contains($adminLogin, 'url_base') || str_contains($adminLogin, 'validate') || str_contains($adminLogin, 'str_starts_with')),
  'admin login ?next= appears validated'
);

SecurityAuditLib::section('Output escaping helper');
SecurityAuditLib::ok(is_file($root . '/includes/security.php'), 'Security::escape exists');
SecurityAuditLib::ok(
  str_contains((string) file_get_contents($root . '/includes/security.php'), 'htmlspecialchars'),
  'Security::escape uses htmlspecialchars'
);

SecurityAuditLib::section('Security headers');
$secSrc = (string) file_get_contents($root . '/includes/security.php');
foreach (['X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy'] as $hdr) {
  SecurityAuditLib::ok(str_contains($secSrc, $hdr), 'header present: ' . $hdr);
}
SecurityAuditLib::ok(str_contains($secSrc, 'Content-Security-Policy'), 'CSP configured');

SecurityAuditLib::section('Install / health exposure');
$ht = (string) file_get_contents($root . '/.htaccess');
foreach (
  [
    'includes/' => 'includes/',
    'database/' => 'database/',
    'scripts/' => 'scripts(/|$)',
    'storage/' => 'storage/',
    'docs/' => 'docs(/|$)',
  ] as $label => $needle
) {
  SecurityAuditLib::ok(str_contains($ht, $needle), '.htaccess blocks ' . $label);
}

SecurityAuditLib::printSummary('test-input-security');
exit(SecurityAuditLib::exitCode());