<?php

declare(strict_types=1);

/**
 * Deferred exactly-once cart cleanup (CLI only; scripts/.htaccess denies HTTP).
 *
 *   php8.3 scripts/reconcile-deferred-cart-cleanup.php [--dry-run] [--batch-size=100]
 *
 * Requires commerce.cart_cleanup_active=1 (except --dry-run preview).
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(2);
}

$dryRun = false;
$batchSize = 100;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
        continue;
    }
    if (str_starts_with($arg, '--batch-size=')) {
        $batchSize = (int) substr($arg, 13);
    }
}

Install::ensureConnection();
if (!CartActivityService::cleanupColumnsReady()) {
    fwrite(STDERR, "error=schema: cleanup columns missing (migration 1.54 required).\n");
    exit(2);
}
if (!CartActivityService::cleanupPendingColumnReady()) {
    fwrite(STDERR, "error=schema: cart_lines_cleanup_pending column missing.\n");
    exit(2);
}
if (!$dryRun) {
    if (!AppSettings::has('commerce.cart_cleanup_active')) {
        fwrite(STDERR, "error=settings: commerce.cart_cleanup_active missing — run migration 1.54+ before live reconcile.\n");
        exit(2);
    }
    if (!CartService::cartCleanupProcessingEnabled()) {
        fwrite(STDERR, "error=settings: set commerce.cart_cleanup_active=1 before live reconcile.\n");
        exit(2);
    }
}

$total = ['processed' => 0, 'skipped' => 0, 'failed' => 0];
$preview = [];
$cursor = 0;
$batches = 0;
while (true) {
    ++$batches;
    $batch = CartService::reconcilePendingCartCleanupsBatch($batchSize, $dryRun, $cursor);
    $total['processed'] += (int) $batch['processed'];
    $total['skipped'] += (int) $batch['skipped'];
    $total['failed'] += (int) $batch['failed'];
    if ($dryRun) {
        if ($batch['preview_ids'] !== []) {
            $preview = array_merge($preview, $batch['preview_ids']);
        }
        $next = (int) ($batch['last_order_id'] ?? $cursor);
        if ($next <= $cursor || count($batch['preview_ids']) < $batchSize) {
            break;
        }
        $cursor = $next;
        continue;
    }
    $next = (int) ($batch['last_order_id'] ?? $cursor);
    if ($next <= $cursor) {
        break;
    }
    $cursor = $next;
    $touched = (int) $batch['processed'] + (int) $batch['failed'] + (int) $batch['skipped'];
    if ($touched === 0) {
        break;
    }
    if ($batches > 10000) {
        fwrite(STDERR, "error=safety: batch loop guard tripped\n");
        exit(2);
    }
}

echo 'mode=' . ($dryRun ? 'dry_run' : 'live') . PHP_EOL;
echo 'processed=' . $total['processed'] . PHP_EOL;
echo 'skipped=' . $total['skipped'] . PHP_EOL;
echo 'failed=' . $total['failed'] . PHP_EOL;
if ($dryRun) {
    echo 'preview_order_count=' . count($preview) . PHP_EOL;
    if ($preview !== []) {
        echo 'preview_order_ids=' . implode(',', array_slice($preview, 0, 50)) . PHP_EOL;
    }
}

exit($total['failed'] > 0 ? 1 : 0);