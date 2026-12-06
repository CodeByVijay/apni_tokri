<?php

declare(strict_types=1);

/**
 * Remove temporary owner-test cleanup tooling from production docroot (CLI only).
 *
 *   php scripts/remove-owner-test-cleanup-artifacts.php --dry-run
 *   APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1 php scripts/remove-owner-test-cleanup-artifacts.php --execute
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/owner_test_customer_cleanup_lib.php';

owner_test_assert_cli_only();

$execute = in_array('--execute', $argv ?? [], true);
$dryRun = !$execute;

$root = dirname(__DIR__);
/** @var list<string> */
$paths = [
    $root . '/scripts/audit-owner-test-customers-readonly.php',
    $root . '/scripts/execute-owner-test-customers-cleanup.php',
    $root . '/scripts/includes/owner_test_customer_cleanup_lib.php',
    $root . '/scripts/includes/owner_test_gateway_verify_lib.php',
    $root . '/scripts/verify-owner-test-customers-gateway-readonly.php',
    $root . '/scripts/remove-owner-test-cleanup-artifacts.php',
    $root . '/storage/owner-test-customers-cleanup-dry-run.json',
    $root . '/storage/owner-test-customers-gateway-verify.json',
    $root . '/docs/OWNER_TEST_CUSTOMERS_CLEANUP_DRY_RUN_2026-12-06.md',
    $root . '/docs/OWNER_TEST_CUSTOMERS_CLEANUP_DEPLOYMENT_MANIFEST.md',
    $root . '/scripts/sql/owner-test-customers-audit-readonly.sql',
];

foreach ($paths as $path) {
    $rel = str_replace($root . '/', '', $path);
    if (!is_file($path)) {
        fwrite(STDOUT, ($dryRun ? '[dry-run] ' : '') . "skip missing {$rel}\n");
        continue;
    }
    if ($dryRun) {
        fwrite(STDOUT, "[dry-run] would remove {$rel}\n");
        continue;
    }
    if (getenv('APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE') !== '1') {
        fwrite(STDERR, "Set APNI_TOKRI_OWNER_TEST_CLEANUP_EXECUTE=1 for --execute\n");
        exit(1);
    }
    if (!unlink($path)) {
        fwrite(STDERR, "Failed to unlink {$rel}\n");
        exit(1);
    }
    fwrite(STDOUT, "removed {$rel}\n");
}

exit(0);