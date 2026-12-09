<?php

declare(strict_types=1);

/**
 * Enqueues due admin reminders (order processing, upcoming subscription deliveries).
 * Run after notification queue worker on the same cPanel cron schedule.
 */

require_once dirname(__DIR__) . '/includes/cron/cli_only.php';
CronCliOnly::rejectHttp();

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (!Install::isSchemaReady() || !NotificationQueueService::tableReady()) {
    fwrite(STDERR, "Notification queue not ready.\n");
    exit(1);
}

$processing = PushAdminNotificationService::processDueProcessingReminders();
$upcoming = PushAdminNotificationService::processUpcomingDeliveries();

echo sprintf("[%s] processing_reminders=%d upcoming_deliveries=%d\n", date('c'), $processing, $upcoming);

exit(0);