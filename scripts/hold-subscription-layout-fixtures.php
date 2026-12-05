<?php

declare(strict_types=1);

/**
 * Disposable-only plan fixtures for storefront layout checks.
 * Deactivates every plan, then publishes 1–4 copies according to /tmp/veggie-sub-layout-count.
 * Plan 1: included delivery, weekdays frequency
 * Plan 2: upfront delivery ₹25, custom interval (every 3 days)
 * Plan 3: deduct delivery ₹30 from ₹200 allowance, alternate day
 */

$signal = '/tmp/veggie-sub-layout-count';
file_put_contents($signal, '1');

$pdo = Database::pdo();
$activeDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if (!str_starts_with($activeDb, 'apni_tokri_tmp_')) {
    fwrite(STDERR, "Refusing to seed {$activeDb}\n");
    exit(1);
}

$pdo->exec('UPDATE subscription_plans SET is_active = 0');
$source = $pdo->query('SELECT * FROM subscription_plans ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
if (!$source) {
    fwrite(STDERR, "No plan row to copy\n");
    exit(1);
}

$fixtures = [
    [
        'name' => 'Weekly Fresh',
        'price' => 999,
        'compare' => 1250,
        'count' => 7,
        'cal_days' => 10,
        'freq_type' => 'weekdays',
        'freq_config' => json_encode(['weekdays' => [1, 3, 5, 6]]),
        'basket' => json_encode(['daily_allowance_inr' => 170, 'max_line_items' => 10, 'unused_allowance_policy' => 'expire', 'over_allowance_requires_approval' => true, 'never_silent_charge' => true]),
        'payment' => json_encode(['prepaid_percent' => 100, 'delivery_policy' => ['mode' => 'included_in_plan', 'charge_method' => 'fixed_per_delivery', 'fixed_charge_inr' => 0, 'estimated_delivery_expense_inr' => 0]]),
        'skip' => json_encode(['max_skips' => 2, 'skip_cutoff_hours' => 12, 'pause_allowed' => 0, 'carry_forward_skips' => 1, 'preserve_remaining_on_pause' => 0]),
    ],
    [
        'name' => 'Fortnightly Saver',
        'price' => 1799,
        'compare' => 2100,
        'count' => 5,
        'cal_days' => 15,
        'freq_type' => 'custom_interval',
        'freq_config' => json_encode(['interval_days' => 3]),
        'basket' => json_encode(['daily_allowance_inr' => 400, 'max_line_items' => 15, 'unused_allowance_policy' => 'expire', 'over_allowance_requires_approval' => true, 'never_silent_charge' => true]),
        'payment' => json_encode(['prepaid_percent' => 100, 'delivery_policy' => ['mode' => 'collected_upfront', 'charge_method' => 'fixed_per_delivery', 'fixed_charge_inr' => 25, 'estimated_delivery_expense_inr' => 25]]),
        'skip' => json_encode(['max_skips' => 0, 'skip_cutoff_hours' => 18, 'pause_allowed' => 1, 'carry_forward_skips' => 0, 'preserve_remaining_on_pause' => 1]),
    ],
    [
        'name' => 'Monthly Kitchen',
        'price' => 2499,
        'compare' => 2999,
        'count' => 15,
        'cal_days' => 30,
        'freq_type' => 'alternate',
        'freq_config' => json_encode([]),
        'basket' => json_encode(['daily_allowance_inr' => 200, 'max_line_items' => 10, 'unused_allowance_policy' => 'carry_forward', 'over_allowance_requires_approval' => false, 'never_silent_charge' => true]),
        'payment' => json_encode(['prepaid_percent' => 100, 'delivery_policy' => ['mode' => 'deduct_from_allowance', 'charge_method' => 'fixed_per_delivery', 'fixed_charge_inr' => 30, 'estimated_delivery_expense_inr' => 30]]),
        'skip' => json_encode(['max_skips' => 3, 'skip_cutoff_hours' => 6, 'pause_allowed' => 1, 'carry_forward_skips' => 0, 'preserve_remaining_on_pause' => 1]),
    ],
    [
        'name' => 'Quarter Value',
        'price' => 6999,
        'compare' => 8499,
        'count' => 90,
        'cal_days' => 90,
        'freq_type' => 'daily',
        'freq_config' => json_encode([]),
        'basket' => json_encode(['daily_allowance_inr' => 100, 'max_line_items' => 10, 'unused_allowance_policy' => 'expire', 'over_allowance_requires_approval' => true, 'never_silent_charge' => true]),
        'payment' => json_encode(['prepaid_percent' => 100, 'delivery_policy' => ['mode' => 'included_in_plan', 'charge_method' => 'fixed_per_delivery', 'fixed_charge_inr' => 0, 'estimated_delivery_expense_inr' => 0]]),
        'skip' => json_encode(['max_skips' => 5, 'skip_cutoff_hours' => 18, 'pause_allowed' => 0, 'carry_forward_skips' => 0, 'preserve_remaining_on_pause' => 0]),
    ],
];

$ids = [];
foreach ($fixtures as $i => $f) {
    $stmt = $pdo->prepare(
        'INSERT INTO subscription_plans
         (name, description, internal_notes, calendar_duration_days, delivery_count, duration_model,
          frequency_type, frequency_config, basket_rules_json, price, compare_at_price, payment_rules_json,
          skip_pause_policy_json, slot_policy_json, selection_cutoff_hours, is_active, is_default_template,
          template_key, sort_order)
         VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, NULL, ?)'
    );
    $stmt->execute([
        $f['name'],
        'Fresh vegetables on a set schedule.',
        $f['cal_days'],
        $f['count'],
        (string) $source['duration_model'],
        $f['freq_type'],
        $f['freq_config'],
        $f['basket'],
        $f['price'],
        $f['compare'],
        $f['payment'],
        $f['skip'],
        $source['slot_policy_json'],
        (int) $source['selection_cutoff_hours'],
        ($i + 1) * 10,
    ]);
    $ids[] = (int) $pdo->lastInsertId();
}

echo 'fixtures ' . implode(',', $ids) . " db={$activeDb}\n";

$deadline = time() + 300;
$last = '';
while (time() < $deadline) {
    $want = trim((string) @file_get_contents($signal));
    if ($want === 'stop') {
        break;
    }
    $n = max(0, min(4, (int) $want));
    $pdo->exec('UPDATE subscription_plans SET is_active = 0');
    if ($n > 0) {
        $active = array_slice($ids, 0, $n);
        $in = implode(',', $active);
        $pdo->exec('UPDATE subscription_plans SET is_active = 1 WHERE id IN (' . $in . ')');
    }
    if ($last !== (string) $n) {
        echo "published {$n}\n";
        $last = (string) $n;
    }
    sleep(1);
}

echo "hold done\n";
