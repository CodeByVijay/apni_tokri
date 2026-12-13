<?php

declare(strict_types=1);

// No HTTP trigger. Learn the scheduled exit status from the cron log.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';

try {
    $counts = MetaCapi::processDue();
    echo date('c') . ' ' . json_encode($counts, JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, "Meta tracking worker could not complete. Check the database and tracking migration.\n");
    exit(1);
}
