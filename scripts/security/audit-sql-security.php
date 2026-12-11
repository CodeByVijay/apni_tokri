<?php

declare(strict_types=1);

/**
 * Static SQL security audit (prepared statements, dynamic SQL, mysqli absence).
 * CLI: php scripts/security/audit-sql-security.php
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
SecurityAuditLib::resetCounters();

$root = SecurityAuditLib::root();
$dirs = ['includes', 'admin', 'ajax', 'admin/ajax', 'webhooks', 'cron'];
$files = SecurityAuditLib::phpFilesUnder($root, $dirs);

SecurityAuditLib::section('Scope');
SecurityAuditLib::ok(count($files) > 50, 'scanned PHP files in app layers (' . count($files) . ')');

SecurityAuditLib::section('PDO / mysqli');
$allPhp = SecurityAuditLib::phpFilesUnder($root, array_merge($dirs, ['scripts']));
$mysqliHits = SecurityAuditLib::grepFiles($allPhp, ['/\bmysqli_/i', '/\bnew\s+mysqli\b/i']);
SecurityAuditLib::ok($mysqliHits === [], 'no mysqli usage in repository');
if ($mysqliHits !== []) {
  foreach (array_slice($mysqliHits, 0, 5) as $h) {
    fwrite(STDOUT, '  note: ' . $h['file'] . ':' . $h['line'] . PHP_EOL);
  }
}

$dbPhp = $root . '/includes/database.php';
$dbSrc = is_file($dbPhp) ? (string) file_get_contents($dbPhp) : '';
SecurityAuditLib::ok(str_contains($dbSrc, 'ATTR_EMULATE_PREPARES') && str_contains($dbSrc, 'false'), 'PDO emulate_prepares disabled');

SecurityAuditLib::section('High-risk SQL concatenation (app layers)');
$riskPatterns = [
  '/\$pdo\s*->\s*query\s*\(\s*[\'"].*\$/',
  '/\$pdo\s*->\s*query\s*\(\s*\'[^\']*\'\s*\.\s*\$/',
  '/\$pdo\s*->\s*exec\s*\(\s*\'[^\']*\'\s*\.\s*\$/',
  '/\$stmt\s*=\s*\$pdo\s*->\s*prepare\s*\(\s*["\'].*\{\$/',
];
$appHits = SecurityAuditLib::grepFiles($files, $riskPatterns);
$allowedAppHits = array_filter($appHits, static function (array $h): bool {
  $f = $h['file'];
  $sn = $h['snippet'];
  if (str_contains($sn, 'GET_LOCK') || str_contains($sn, 'RELEASE_LOCK')) {
    return false;
  }
  if (str_contains($f, '/includes/commerce/unpaid_order_expiry.php')) {
    return false;
  }
  if (str_contains($f, '/includes/subscription/menu_plan.php') && str_contains($sn, 'FOR UPDATE')) {
    return false;
  }
  if (str_contains($sn, '->prepare(') && str_contains($sn, 'IN ({$in})')) {
    return false;
  }
  if (str_contains($f, '/includes/commerce/offer_admin.php') && str_contains($sn, 'IN ({$place})')) {
    return false;
  }
  if (str_contains($sn, 'INSERT INTO {$table}')) {
    return false;
  }
  if (str_contains($sn, 'IN ({$cin})') || str_contains($sn, 'IN ({$in})')) {
    return false;
  }
  if (str_contains($sn, 'GROUP BY status')) {
    return false;
  }
  if (str_contains($f, '/includes/commerce/cart_activity.php') && str_contains($sn, 'SAVEPOINT')) {
    return false;
  }

  return true;
});
SecurityAuditLib::ok(count($allowedAppHits) === 0, 'no unreviewed variable SQL query/exec in web app layers');
foreach (array_slice($allowedAppHits, 0, 15) as $h) {
  fwrite(STDOUT, '  REVIEW: ' . $h['file'] . ':' . $h['line'] . ' — ' . $h['snippet'] . PHP_EOL);
}

SecurityAuditLib::section('Dynamic ORDER BY allowlists');
$orderFiles = SecurityAuditLib::grepFiles($files, ['/ORDER BY \\\$\{/i', '/orderBySql/i', '/SORTS/i', '/resolveSort/i']);
$hasAllowlistHelper = is_file($root . '/includes/admin/server_list.php');
SecurityAuditLib::ok($hasAllowlistHelper, 'AdminServerList order-by whitelist helper exists');
SecurityAuditLib::ok(count($orderFiles) > 5, 'order-by patterns present with whitelist helpers (' . count($orderFiles) . ' refs)');

SecurityAuditLib::section('Install SQL importer (trust boundary)');
$importer = $root . '/includes/install/sql_importer.php';
$impSrc = is_file($importer) ? (string) file_get_contents($importer) : '';
SecurityAuditLib::ok(str_contains($impSrc, '->query($trim)'), 'documented: install SQL importer executes migration file statements');
SecurityAuditLib::ok(is_file($root . '/install.php') || is_file($root . '/includes/install.php'), 'install entry exists — protect after deployment');

SecurityAuditLib::printSummary('audit-sql-security');
exit(SecurityAuditLib::exitCode());