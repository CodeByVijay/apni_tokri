<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "schema not ready\n");
    exit(1);
}

$dash = SubscriptionOperationsService::dashboard();
if (!isset($dash['active'], $dash['today_deliveries'], $dash['captured_cash_inr'])) {
    fwrite(STDERR, "dashboard keys missing\n");
    exit(1);
}
$day = SubscriptionOperationsService::daily(SubscriptionOperationsService::todayYmd());
if (!isset($day['counts']['scheduled'], $day['rows'])) {
    fwrite(STDERR, "daily board missing\n");
    exit(1);
}
SubscriptionOperationsService::renewals();
SubscriptionOperationsService::planProfitability();
SubscriptionOperationsService::cronHealth();
SubscriptionBasketService::preparationRequirements(
    SubscriptionOperationsService::todayYmd(),
    SubscriptionOperationsService::tomorrowYmd()
);
$range = ReportDateRange::fromRequest([]);
if (empty($range['ok'])) {
    fwrite(STDERR, "date range failed\n");
    exit(1);
}
SubscriptionOperationsService::finance($range['range']);
echo "operations read ok active=" . (int) $dash['active'] . " today=" . (int) $dash['today_deliveries'] . "\n";
