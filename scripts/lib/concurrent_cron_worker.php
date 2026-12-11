<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

if ($argc < 2) {
    exit(1);
}

$subId = (int) $argv[1];
$tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
SubscriptionAutoConfirmService::resolveDueSubscriptions(new DateTimeImmutable('now', $tz));
SubscriptionCreditScheduleService::resolveSubscription($subId);
echo json_encode(['ok' => true]) . PHP_EOL;