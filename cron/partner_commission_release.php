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
    $reportBatch = ['processed' => 0, 'queued' => 0, 'skipped' => 0];
    $repSvc = dirname(__DIR__) . '/includes/admin/partner_report_service.php';
    $csvLib = dirname(__DIR__) . '/includes/reports/csv_export.php';
    if (is_file($csvLib)) {
        require_once $csvLib;
    }
    if (is_file($repSvc)) {
        require_once $repSvc;
        if (class_exists('PartnerReportService') && PartnerReportService::tablesReady($pdo)) {
            $reportBatch = PartnerReportService::runScheduledBatch($pdo, 25);
        }
    }
} finally {
    $pdo->query("SELECT RELEASE_LOCK('partner_commission_release')");
}

echo sprintf(
    "[%s] released=%d reports_processed=%d reports_queued=%d reports_skipped=%d\n",
    date('c'),
    $released,
    (int) ($reportBatch['processed'] ?? 0),
    (int) ($reportBatch['queued'] ?? 0),
    (int) ($reportBatch['skipped'] ?? 0)
);
exit(0);
