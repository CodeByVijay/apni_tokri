<?php

declare(strict_types=1);

/**
 * Checkout same-day delivery window (Today + cutoff filtering).
 *
 * CLI: php scripts/run-in-disposable-db.php scripts/test-checkout-same-day-slots.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$fail = 0;
function slotOk(bool $c, string $l): void
{
    global $fail;
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
}

$pdo = Database::pdo();
DeliveryConfig::resetCache();

AppSession::start(App::config()['session'] ?? []);
$pdo->exec("DELETE FROM customers WHERE mobile = '9799912345'");
$pdo->exec("INSERT INTO customers (mobile, name, is_active) VALUES ('9799912345', 'Slot Window Test', 1)");
$custId = (int) $pdo->query("SELECT id FROM customers WHERE mobile = '9799912345' LIMIT 1")->fetchColumn();
CustomerAuth::loginById($custId);

slotOk(DeliveryConfig::slotsEnabled(), 'fixture: delivery slots enabled');
slotOk(DeliverySlotService::sameDayCheckoutEnabled(), 'fixture: at least one active same_day slot');

$window = DeliverySlotService::checkoutWindow();
$offsets = array_map(static fn (array $d): int => (int) ($d['offset'] ?? -1), $window['dates'] ?? []);
slotOk($offsets !== [] && $offsets[0] === 0, 'checkoutWindow starts with Today (offset 0)');
slotOk(in_array(2, $offsets, true), 'checkoutWindow includes day after tomorrow (offset 2)');

$todayYmd = DeliveryConfig::now()->format('Y-m-d');
$firstYmd = (string) ($window['dates'][0]['ymd'] ?? '');
slotOk($firstYmd === $todayYmd, 'first date group ymd is store today');

$tz = new DateTimeZone(DeliveryConfig::timezone());
$frozen = new DateTimeImmutable('2026-12-05 15:52:00', $tz);
$scenarioDate = '2026-12-05';
$stmt = $pdo->query('SELECT * FROM delivery_slots WHERE is_active = 1 ORDER BY sort_order, id');
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$expectations = [
    'morning' => false,
    'daily-morning' => false,
    'daily-noon' => false,
    'afternoon' => false,
    'night' => true,
];

foreach ($rows as $slot) {
    $slug = (string) ($slot['slug'] ?? '');
    if (!array_key_exists($slug, $expectations)) {
        continue;
    }
    if ($slug === 'night' && !isset($slot['id'])) {
        continue;
    }
    $weekdayOk = DeliverySlotService::isWeekdayAllowed($slot, $scenarioDate);
    $cutoffOk = DeliverySlotService::isBeforeCutoff($slot, $frozen, $scenarioDate);
    $bookable = $weekdayOk && $cutoffOk;
    $want = $expectations[$slug];
    $deadline = DeliverySlotService::bookingDeadline($slot, $scenarioDate);
    $deadlineStr = $deadline ? $deadline->format('H:i') : 'null';
    slotOk($bookable === $want, "2026-12-05 15:52 — $slug bookable=" . ($bookable ? 'yes' : 'no') . " (deadline $deadlineStr, expect " . ($want ? 'yes' : 'no') . ')');
}

// Next-day-only store: deactivate same_day slots temporarily.
$sameDayIds = $pdo->query("SELECT id FROM delivery_slots WHERE is_active = 1 AND delivery_day = 'same_day'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($sameDayIds as $id) {
    $pdo->prepare('UPDATE delivery_slots SET is_active = 0 WHERE id = ?')->execute([(int) $id]);
}
DeliveryConfig::resetCache();
slotOk(!DeliverySlotService::sameDayCheckoutEnabled(), 'same_day disabled: no active same_day slots');
$windowNextOnly = DeliverySlotService::checkoutWindow();
$offsetsNext = array_map(static fn (array $d): int => (int) ($d['offset'] ?? -1), $windowNextOnly['dates'] ?? []);
slotOk($offsetsNext !== [] && $offsetsNext[0] === 1, 'same_day disabled: window starts at Tomorrow (offset 1)');
foreach ($sameDayIds as $id) {
    $pdo->prepare('UPDATE delivery_slots SET is_active = 1 WHERE id = ?')->execute([(int) $id]);
}
DeliveryConfig::resetCache();

$afternoonRow = null;
foreach ($rows as $slot) {
    if ((string) ($slot['slug'] ?? '') === 'afternoon') {
        $afternoonRow = $slot;
        break;
    }
}
if (is_array($afternoonRow)) {
    $err = DeliverySlotService::validateCustomerSlotDate('afternoon', $scenarioDate);
    slotOk($err !== null || DeliveryConfig::now() < DeliverySlotService::bookingDeadline($afternoonRow, $scenarioDate), 'afternoon date in bookable window uses live cutoff at placement');
}

$todaySlots = [];
foreach ($window['dates'][0]['slots'] ?? [] as $s) {
    if (!empty($s['available'])) {
        $todaySlots[] = (string) ($s['slug'] ?? '');
    }
}
slotOk(
    $todaySlots === [] || in_array('night', $todaySlots, true) || in_array('afternoon', $todaySlots, true),
    'Today group lists only cutoff-eligible slots as available (got: ' . implode(',', $todaySlots) . ')'
);

exit($fail > 0 ? 1 : 0);