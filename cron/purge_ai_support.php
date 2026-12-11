<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/cron/cli_only.php';
CronCliOnly::rejectHttp();
require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (AiSupportSettings::ready()) {
    AiSupportStore::purge();
}
