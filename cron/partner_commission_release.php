<?php

declare(strict_types=1);

/**
 * CLI: release mature Partner Hub on_hold commissions to available.
 * php8.3 cron/partner_commission_release.php
 */
require_once dirname(__DIR__) . '/includes/cron/cli_only.php';
CronCliOnly::rejectHttp();

require_once dirname(__DIR__) . '/includes/bootstrap.php';
$released = PartnerCommissionService::releaseMatureHolds();
echo "released={$released}\n";
exit(0);
