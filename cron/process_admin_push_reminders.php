<?php

declare(strict_types=1);

/**
 * Enqueues due admin push reminders (order processing, upcoming subscription deliveries).
 * Run after notification queue worker on the same cPanel cron schedule.
 */

require_once dirname(__DIR__) . '/includes/cron/cli_only.php';
CronCliOnly::rejectHttp();

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (!Install::isSchemaReady() || !PushSchema::ready()) {
    fwrite(STDERR, "Push schema not ready.\n");
    exit(1);
}

define('APNI_TOKRI_PUSH_SYSTEM', true);

$processing = PushAdminNotificationService::processDueProcessingReminders();
$upcoming = PushAdminNotificationService::processUpcomingDeliveries();

echo sprintf("[%s] processing_reminders=%d upcoming_deliveries=%d\n", date('c'), $processing, $upcoming);

exit(0);