<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/marketing/load.php';

try {
    $result = MetaMarketingWorker::run();
    echo gmdate('c') . ' ' . json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($result['status'] === 'failed' ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "Marketing synchronization could not complete. Check the migration and worker diagnostics.\n");
    exit(1);
}
