<?php

declare(strict_types=1);

/**
 * Release expired delivery slot holds (checkout payment timeout).
 * CLI only — Asia/Kolkata expiry timestamps on reservation rows.
 */

require_once dirname(__DIR__) . '/includes/cron/cli_only.php';
CronCliOnly::rejectHttp();

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (!Install::isSchemaReady() || !DeliverySlotReservationService::tableReady()) {
    fwrite(STDERR, "Schema not ready.\n");
    exit(1);
}

Install::ensureConnection();
$n = DeliverySlotReservationService::releaseExpiredHolds();
echo "Released {$n} expired slot hold(s).\n";
