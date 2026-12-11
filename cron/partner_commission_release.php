<?php

declare(strict_types=1);

/**
 * CLI: release mature Partner Hub on_hold commissions to available.
 *
 * cPanel example (hourly — replace php path and project root):
 *   0 * * * * /usr/bin/php /home/USER/public_html/cron/partner_commission_release.php
 */
require_once dirname(__DIR__) . '/includes/cron/cli_only.php';
CronCliOnly::rejectHttp();

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "Schema not ready.\n");
    exit(1);
}

Install::ensureConnection();
$pdo = Database::pdo();
$lockAcquired = (int) ($pdo->query("SELECT GET_LOCK('partner_commission_release', 0)")->fetchColumn() ?: 0) === 1;
if (!$lockAcquired) {
    echo sprintf("[%s] skipped=lock_busy\n", date('c'));
    exit(0);
}

try {
    $released = PartnerCommissionService::releaseMatureHolds($pdo);
} finally {
    $pdo->query("SELECT RELEASE_LOCK('partner_commission_release')");
}

echo sprintf("[%s] released=%d\n", date('c'), $released);
exit(0);
