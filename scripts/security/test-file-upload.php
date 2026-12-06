<?php

declare(strict_types=1);

/**
 * File upload security regression (static + safe fixtures).
 * CLI: php scripts/security/test-file-upload.php
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
SecurityAuditLib::resetCounters();

$root = SecurityAuditLib::root();
$uploadSrc = (string) file_get_contents($root . '/includes/upload.php');

SecurityAuditLib::section('MIME and extension');
SecurityAuditLib::ok(str_contains($uploadSrc, 'finfo'), 'upload uses finfo MIME detection');
SecurityAuditLib::ok(str_contains($uploadSrc, 'random_bytes'), 'upload uses cryptographically random filenames');
SecurityAuditLib::ok(str_contains($uploadSrc, 'is_uploaded_file'), 'upload validates is_uploaded_file');
SecurityAuditLib::ok(str_contains($uploadSrc, 'verifyRasterDecoded'), 'raster decode verification');

SecurityAuditLib::section('Path traversal');
SecurityAuditLib::ok(str_contains($uploadSrc, 'Invalid upload destination'), 'subdir path validated');

SecurityAuditLib::section('Upload directory hardening');
Upload::ensureUploadsRootSecured();
$ht = $root . '/uploads/.htaccess';
SecurityAuditLib::ok(is_file($ht), 'uploads/.htaccess exists');
$htBody = is_file($ht) ? (string) file_get_contents($ht) : '';
SecurityAuditLib::ok(str_contains($htBody, 'php') && str_contains($htBody, 'denied'), 'uploads blocks PHP execution (Apache)');
SecurityAuditLib::ok(
  preg_match('/phtml|php\[0-9\]/i', $htBody) === 1,
  'uploads blocks alternate PHP extensions'
);
$invHt = $root . '/storage/invoices/.htaccess';
SecurityAuditLib::ok(is_file($invHt), 'storage/invoices/.htaccess exists');

SecurityAuditLib::section('Fixture: reject path traversal subdir');
$fixture = [
  'error' => UPLOAD_ERR_OK,
  'tmp_name' => $root . '/assets/vendor/leaflet/images/marker-icon.png',
  'size' => 100,
  'trusted_internal' => true,
];
if (is_file($fixture['tmp_name'])) {
  $bad = Upload::storeImage($fixture, '../evil');
  SecurityAuditLib::ok(isset($bad['ok']) && $bad['ok'] === false, 'reject traversal in subdir');
} else {
  SecurityAuditLib::skip('traversal fixture', 'placeholder image missing');
}

SecurityAuditLib::section('Fixture: oversize file');
$tmp = tempnam(sys_get_temp_dir(), 'secup');
file_put_contents($tmp, str_repeat('x', 6 * 1024 * 1024));
$f2 = ['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'size' => 6 * 1024 * 1024, 'trusted_internal' => true];
$res = Upload::storeProductImage($f2, 'security-test');
@unlink($tmp);
SecurityAuditLib::ok(isset($res['ok']) && $res['ok'] === false, 'reject >5MB upload');

SecurityAuditLib::printSummary('test-file-upload');
exit(SecurityAuditLib::exitCode());