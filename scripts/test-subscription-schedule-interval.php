<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$plan = SubscriptionPlanValidator::normalizeInput([
    'name' => 'Interval check',
    'calendar_duration_days' => 30,
    'delivery_count' => 7,
    'frequency_type' => 'custom_interval',
    'interval_days' => 3,
    'daily_allowance_inr' => 170,
    'price' => 999,
    'is_active' => 1,
]);
$preview = SubscriptionScheduleGenerator::buildAdminPreview($plan, '2026-12-06');
$expected = ['2026-12-06', '2026-12-09', '2026-12-12', '2026-12-15', '2026-12-18', '2026-12-21', '2026-12-24'];
$actual = array_map(static fn (array $row): string => (string) $row['ymd'], $preview['dates'] ?? []);
if ($actual !== $expected || empty($preview['schedule_ok'])) {
    fwrite(STDERR, "Preview dates:\n" . implode(', ', $actual) . "\n");
    exit(1);
}
$generated = SubscriptionScheduleGenerator::generateDeliveryDates($plan, '2026-12-06');
$genDates = $generated['dates'] ?? [];
if (empty($generated['ok']) || $genDates !== $expected) {
    fwrite(STDERR, "Activation dates:\n" . implode(', ', $genDates) . "\n");
    exit(1);
}
echo "custom interval preview matches activation\n";
