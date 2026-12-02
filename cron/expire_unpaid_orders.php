#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Cancel unpaid storefront orders after the payment window (default 15 minutes).
 *
 * cPanel example (every 5 minutes — replace php path and project root):
 *   /usr/bin/php /home/USER/public_html/cron/expire_unpaid_orders.php
 *
 * HTTP (optional; prefer CLI): POST/GET with header X-Cron-Secret (never ?secret=).
 *   curl -H "X-Cron-Secret: YOUR_CRON_SECRET" https://host/cron/expire_unpaid_orders.php
 */
require_once dirname(__DIR__) . '/includes/cron/http_gate.php';
CronHttpGate::requireCliOrAuthorizedHeader();

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "Schema not ready.\n");
    exit(1);
}

if (!UnpaidOrderExpiryService::acquireCronLock()) {
    echo sprintf("[%s] skipped=lock_busy\n", date('c'));
    exit(0);
}

try {
    $summary = UnpaidOrderExpiryService::runCronBatch();
} finally {
    UnpaidOrderExpiryService::releaseCronLock();
}

echo sprintf(
    "[%s] cancelled=%d skipped=%d deferred=%d paid=%d errors=%d batch=%d notes=%s\n",
    date('c'),
    $summary['cancelled'],
    $summary['skipped'],
    $summary['deferred'],
    $summary['paid'],
    $summary['errors'],
    UnpaidOrderExpiryService::resolveBatchSize(),
    $summary['messages'] !== [] ? implode(',', $summary['messages']) : '-'
);

exit($summary['errors'] > 0 && $summary['cancelled'] === 0 && $summary['paid'] === 0 ? 1 : 0);
