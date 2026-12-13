<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/ai/load.php';

try {
    $result = MarketingAiWorker::run();
    echo gmdate('c') . ' ' . MarketingAiStore::json($result) . PHP_EOL;
    exit($result['status'] === 'failed' ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR,"Marketing AI worker could not start. Check database access and the Phase 6 schema.\n");
    exit(1);
}
