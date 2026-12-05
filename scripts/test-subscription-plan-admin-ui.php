<?php

declare(strict_types=1);

/**
 * Subscription plan admin form: validator round-trip (no HTTP). Safe to run on dev DB; uses ZT-PLAN-UI- prefix and cleans up.
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$ok = static function (bool $pass, string $label): void {
    fwrite(STDOUT, ($pass ? 'OK  ' : 'FAIL') . ' ' . $label . PHP_EOL);
    if (!$pass) {
        exit(1);
    }
};

$fields = [
    'name', 'description', 'internal_notes', 'calendar_duration_days', 'delivery_count', 'duration_model',
    'frequency_type', 'interval_days', 'price', 'compare_at_price', 'daily_allowance_inr', 'max_line_items',
    'unused_allowance_policy', 'max_skips', 'skip_cutoff_hours', 'selection_cutoff_hours', 'sort_order',
];
foreach (['weekdays[]', 'over_allowance_requires_approval', 'pause_allowed', 'preserve_remaining_on_pause',
    'carry_forward_skips', 'use_delivery_slots', 'is_active'] as $cb) {
    $fields[] = $cb;
}

$html = is_file(APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-plan-form.php')
    ? file_get_contents(APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-plan-form.php') : '';
foreach (['name', 'frequency_type', 'interval_days', 'weekdays[]', 'daily_allowance_inr', 'max_skips', 'use_delivery_slots', 'is_active'] as $needle) {
    $ok($html !== false && str_contains($html, 'name="' . $needle . '"'), 'partial contains field ' . $needle);
}
$ok(is_file(APNI_TOKRI_ROOT . '/assets/js/admin-subscription-plan-form.js'), 'admin-subscription-plan-form.js exists');
$ok(is_file(APNI_TOKRI_ROOT . '/assets/css/admin-subscription-plan-form.css'), 'admin-subscription-plan-form.css exists');
foreach ([
    'placeholder="e.g. Weekly Fresh Plan"',
    'placeholder="e.g. Enjoy fresh vegetables delivered every day for 7 days."',
    'placeholder="e.g. 7"',
    'placeholder="e.g. 999"',
    'placeholder="e.g. 1120"',
    'placeholder="e.g. 160"',
    'placeholder="e.g. 10"',
    'placeholder="e.g. 18"',
    'placeholder="e.g. 0"',
    'placeholder="e.g. 2"',
    '>Select delivery frequency<',
    '>Select allowance rule<',
    'Create plan',
    'Save changes',
    'data-sp-preview-name',
    'data-sp-summary-per-delivery',
    'data-sp-pricing-url',
    'data-sp-schedule-url',
    'data-sp-schedule-chips',
    'data-sp-summary-frequency',
    'data-sp-financial-panel',
    'data-sp-delivery-group',
    'data-sp-apply-recommended-price',
    'data-sp-summary-compare-pct',
    'data-sp-schedule-frequency',
    'Publish plan on website',
    'at-sub-plan-layout__main',
    'at-sub-plan-layout__aside',
    'All delivery frequency options',
    'data-sp-save-btn',
] as $marker) {
    $ok($html !== false && str_contains($html, $marker), 'partial contains ' . $marker);
}
$js = file_get_contents(APNI_TOKRI_ROOT . '/assets/js/admin-subscription-plan-form.js') ?: '';
$jsNoRec = preg_replace('/function bindRecommendationButtons[\\s\\S]*\\n  \\}/', '', $js) ?? $js;
$jsNoRec = preg_replace('/function bindCompareClear[\\s\\S]*\\n  \\}/', '', $jsNoRec) ?? $jsNoRec;
$ok(!str_contains($jsNoRec, '.value ='), 'preview script does not overwrite input values (except explicit apply buttons)');
$editor = file_get_contents(APNI_TOKRI_ROOT . '/admin/subscriptions/plan-edit.php') ?: '';
foreach ([
    'sp-save-btn-header',
    'data-sp-save-btn',
] as $marker) {
    $ok($editor !== '' && str_contains($editor, $marker), 'plan-edit contains ' . $marker);
}
$ok(preg_match('/new-plan-defaults-start(.*?)new-plan-defaults-end/s', $editor, $defMatch) === 1, 'new-plan defaults block marked');
$defaults = $defMatch[1] ?? '';
foreach ([
    "'calendar_duration_days' => 7",
    "'delivery_count' => 7",
    "'frequency_type' => 'daily'",
    "'interval_days' => 1",
    "'price' => '999'",
    "'compare_at_price' => '1120'",
    "'daily_allowance_inr' => '160'",
    "'max_line_items' => 10",
    "'unused_allowance_policy' => 'expire'",
    "'over_allowance_requires_approval' => 1",
    "'pause_allowed' => 0",
    "'preserve_remaining_on_pause' => 0",
    "'use_delivery_slots' => 1",
    "'selection_cutoff_hours' => 18",
    "'sort_order' => 0",
    "'is_active' => 0",
] as $defaultLine) {
    $ok(str_contains($defaults, $defaultLine), 'new-plan default ' . $defaultLine);
}
$ok(str_contains($editor, "calendar_duration_days' => (int) (\$post['calendar_duration_days'] ?? 14)"), 'failed post still uses submitted validity');
$ok(str_contains($editor, "pause_allowed' => !empty(\$skip['pause_allowed']) ? 1 : 0"), 'edit loads saved pause flag');

$frequencies = [
    'daily' => ['interval_days' => 1],
    'alternate' => ['interval_days' => 2],
    'weekdays' => ['weekdays' => [1, 3, 5]],
    'custom_interval' => ['interval_days' => 3],
];
foreach ($frequencies as $freq => $extra) {
    $payload = array_merge([
        'name' => 'ZT-PLAN-UI ' . $freq,
        'description' => 'UI test',
        'calendar_duration_days' => 14,
        'delivery_count' => 5,
        'frequency_type' => $freq,
        'interval_days' => (int) ($extra['interval_days'] ?? 1),
        'price' => 899,
        'compare_at_price' => 999,
        'daily_allowance_inr' => 400,
        'max_line_items' => 8,
        'unused_allowance_policy' => 'expire',
        'over_allowance_requires_approval' => '1',
        'pause_allowed' => '1',
        'preserve_remaining_on_pause' => '1',
        'carry_forward_skips' => '1',
        'use_delivery_slots' => '1',
        'selection_cutoff_hours' => 18,
        'is_active' => '0',
        'sort_order' => 0,
    ], isset($extra['weekdays']) ? ['weekdays' => $extra['weekdays']] : []);
    $norm = SubscriptionPlanValidator::normalizeInput($payload);
    $ok($norm['frequency_type'] === $freq, 'normalize frequency ' . $freq);
    $valid = SubscriptionPlanValidator::validate($norm);
    $ok(!empty($valid['ok']), 'validate frequency ' . $freq);
}

if (!Install::isSchemaReady()) {
    fwrite(STDOUT, "SKIP DB save (schema not ready)\n");
    exit(0);
}
Install::ensureConnection();
$pdo = Database::pdo();
$created = [];
$post = [
    'name' => 'ZT-PLAN-UI save ' . bin2hex(random_bytes(3)),
    'description' => 'Acceptance',
    'internal_notes' => 'temp',
    'calendar_duration_days' => 10,
    'delivery_count' => 4,
    'frequency_type' => 'alternate',
    'interval_days' => 2,
    'price' => 500,
    'compare_at_price' => '',
    'daily_allowance_inr' => 250,
    'max_line_items' => 5,
    'unused_allowance_policy' => 'carry_forward',
    'max_skips' => 1,
    'skip_cutoff_hours' => 12,
    'selection_cutoff_hours' => 20,
    'sort_order' => 77,
    'is_active' => '0',
    'use_delivery_slots' => '0',
];
$res = SubscriptionPlanRepository::save(null, $post);
$ok(!empty($res['ok']) && !empty($res['id']), 'create plan via repository');
$planId = (int) ($res['id'] ?? 0);
$created[] = $planId;
$row = SubscriptionPlanRepository::find($planId);
$ok($row !== null && (int) $row['delivery_count'] === 4, 'persist delivery_count');
$basket = json_decode((string) ($row['basket_rules_json'] ?? '{}'), true) ?: [];
$ok(($basket['unused_allowance_policy'] ?? '') === 'carry_forward', 'persist unused_allowance_policy');
$slot = json_decode((string) ($row['slot_policy_json'] ?? '{}'), true) ?: [];
$ok(empty($slot['use_delivery_slots']), 'unchecked use_delivery_slots');

$post['name'] = $post['name'] . ' updated';
$post['delivery_count'] = 5;
$post['calendar_duration_days'] = 14;
$post['use_delivery_slots'] = '1';
$post['over_allowance_requires_approval'] = '';
$post['pause_allowed'] = '';
$post['carry_forward_skips'] = '';
$post['preserve_remaining_on_pause'] = '';
$res2 = SubscriptionPlanRepository::save($planId, $post);
$ok(!empty($res2['ok']), 'update plan via repository');
$row2 = SubscriptionPlanRepository::find($planId);
$skip = json_decode((string) ($row2['skip_pause_policy_json'] ?? '{}'), true) ?: [];
$ok(empty($skip['pause_allowed']), 'unchecked pause_allowed on update');
$basket2 = json_decode((string) ($row2['basket_rules_json'] ?? '{}'), true) ?: [];
$ok(empty($basket2['over_allowance_requires_approval']), 'unchecked over_allowance_requires_approval');

foreach ($created as $cid) {
    $refs = SubscriptionPlanRepository::referenceCounts($cid);
    if ($refs['subscriptions'] === 0) {
        $pdo->prepare('DELETE FROM subscription_plans WHERE id = ?')->execute([$cid]);
    }
}
fwrite(STDOUT, "Done.\n");