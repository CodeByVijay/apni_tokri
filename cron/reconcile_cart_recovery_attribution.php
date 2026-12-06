<?php

declare(strict_types=1);

/**
 * CLI: reconcile cart recovery attribution for paid orders missed by the post-payment hook.
 * php8.3 cron/reconcile_cart_recovery_attribution.php
 */
require_once dirname(__DIR__) . '/includes/cron/cli_only.php';
CronCliOnly::rejectHttp();

require_once dirname(__DIR__) . '/includes/bootstrap.php';
$n = CartRecoveryAttributionService::reconcilePending(100);
echo "reconciled={$n}\n";
exit(0);