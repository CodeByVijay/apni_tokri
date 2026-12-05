<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

AdminDemoPerms::denyIfCannot('subscriptions');
$useDb = Install::isSchemaReady() && AdminAuth::check();
$id = isset($_GET['id']) ? (int) $_GET['id'] : null;
if ($id !== null && $id <= 0) {
    $id = null;
}
$plan = ($useDb && $id) ? SubscriptionPlanRepository::find($id) : null;
$errors = [];
$previewDates = [];
$posted = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    if (!$useDb) {
        admin_flash_persistence_blocked('Plan saved (demo UI).');
        header('Location: ' . url_base() . '/admin/subscriptions/index.php', true, 302);
        exit;
    }
    $postId = isset($_POST['id']) && $_POST['id'] !== '' ? (int) $_POST['id'] : null;
    if ($postId !== null && $id !== null && $postId !== $id) {
        $postId = $id;
    }
    $result = SubscriptionPlanRepository::save($postId, $_POST);
    if (!$result['ok']) {
        $errors = $result['errors'] ?? ['Save failed.'];
        $posted = $_POST;
        $plan = $plan ?? [];
    } else {
        admin_flash_set('Subscription plan saved.');
        header('Location: ' . url_base() . '/admin/subscriptions/plan-edit.php?id=' . (int) $result['id'], true, 302);
        exit;
    }
}

/**
 * @param array<string, mixed>|null $planRow
 * @param array<string, mixed>|null $post
 * @return array<string, mixed>
 */
$policyFormFields = static function (?array $planRow, ?array $post): array {
    if ($post !== null) {
        return [
            'delivery_policy_mode' => (string) ($post['delivery_policy_mode'] ?? SubscriptionDeliveryPolicyService::MODE_INCLUDED),
            'delivery_charge_method' => (string) ($post['delivery_charge_method'] ?? SubscriptionDeliveryPolicyService::CHARGE_FIXED),
            'delivery_fixed_charge_inr' => (string) ($post['delivery_fixed_charge_inr'] ?? '0'),
            'delivery_expense_per_delivery_inr' => (string) ($post['delivery_expense_per_delivery_inr'] ?? '0'),
            'smart_target_margin_pct' => (string) ($post['smart_target_margin_pct'] ?? '20'),
            'smart_gateway_fee_pct' => (string) ($post['smart_gateway_fee_pct'] ?? '2'),
            'smart_packaging_per_delivery_inr' => (string) ($post['smart_packaging_per_delivery_inr'] ?? '10'),
            'smart_wastage_pct' => (string) ($post['smart_wastage_pct'] ?? '0'),
            'smart_delivery_expense_inr' => (string) ($post['smart_delivery_expense_inr'] ?? ''),
            'smart_manual_cost_ratio_pct' => (string) ($post['smart_manual_cost_ratio_pct'] ?? ''),
        ];
    }
    $payment = is_array($planRow) ? (json_decode((string) ($planRow['payment_rules_json'] ?? '{}'), true) ?: []) : [];
    $policy = is_array($payment['delivery_policy'] ?? null)
        ? SubscriptionDeliveryPolicyService::normalizeFromInput([
            'delivery_policy_mode' => $payment['delivery_policy']['mode'] ?? SubscriptionDeliveryPolicyService::MODE_INCLUDED,
            'delivery_charge_method' => $payment['delivery_policy']['charge_method'] ?? SubscriptionDeliveryPolicyService::CHARGE_FIXED,
            'delivery_fixed_charge_inr' => $payment['delivery_policy']['fixed_charge_inr'] ?? 0,
            'delivery_expense_per_delivery_inr' => $payment['delivery_policy']['estimated_delivery_expense_inr'] ?? 0,
        ])
        : SubscriptionDeliveryPolicyService::normalizeFromInput([]);
    $smart = is_array($payment['smart_pricing'] ?? null) ? $payment['smart_pricing'] : [];

    return [
        'delivery_policy_mode' => (string) ($policy['mode'] ?? SubscriptionDeliveryPolicyService::MODE_INCLUDED),
        'delivery_charge_method' => (string) ($policy['charge_method'] ?? SubscriptionDeliveryPolicyService::CHARGE_FIXED),
        'delivery_fixed_charge_inr' => (string) ($policy['fixed_charge_inr'] ?? '0'),
        'delivery_expense_per_delivery_inr' => (string) ($policy['estimated_delivery_expense_inr'] ?? '0'),
        'smart_target_margin_pct' => (string) ($smart['target_margin_pct'] ?? '20'),
        'smart_gateway_fee_pct' => (string) ($smart['gateway_fee_pct'] ?? '2'),
        'smart_packaging_per_delivery_inr' => (string) ($smart['packaging_per_delivery_inr'] ?? '10'),
        'smart_wastage_pct' => (string) ($smart['wastage_pct_of_product_cost'] ?? '0'),
        'smart_delivery_expense_inr' => isset($smart['delivery_expense_per_delivery_inr'])
            ? (string) $smart['delivery_expense_per_delivery_inr'] : '',
        'smart_manual_cost_ratio_pct' => isset($smart['manual_product_cost_ratio_pct']) && $smart['manual_product_cost_ratio_pct'] !== null
            ? (string) $smart['manual_product_cost_ratio_pct'] : '',
    ];
};

/**
 * @param array<string, mixed>|null $planRow
 * @param array<string, mixed>|null $post
 * @return array<string, mixed>
 */
$buildFormState = static function (?array $planRow, ?array $post) use ($policyFormFields): array {
    if ($post !== null) {
        $weekdays = [];
        foreach ((array) ($post['weekdays'] ?? []) as $d) {
            if (ctype_digit((string) $d)) {
                $weekdays[] = (int) $d;
            }
        }
        $weekdays = array_values(array_unique($weekdays));

        return array_merge([
            'name' => trim((string) ($post['name'] ?? '')),
            'description' => trim((string) ($post['description'] ?? '')),
            'internal_notes' => trim((string) ($post['internal_notes'] ?? '')),
            'calendar_duration_days' => (int) ($post['calendar_duration_days'] ?? 14),
            'delivery_count' => (int) ($post['delivery_count'] ?? 7),
            'duration_model' => (string) ($post['duration_model'] ?? 'hybrid'),
            'frequency_type' => (string) ($post['frequency_type'] ?? 'daily'),
            'interval_days' => (int) ($post['interval_days'] ?? 1),
            'weekdays' => $weekdays,
            'price' => (string) ($post['price'] ?? ''),
            'compare_at_price' => (string) ($post['compare_at_price'] ?? ''),
            'daily_allowance_inr' => (string) ($post['daily_allowance_inr'] ?? '499'),
            'max_line_items' => (int) ($post['max_line_items'] ?? 10),
            'unused_allowance_policy' => (string) ($post['unused_allowance_policy'] ?? 'expire'),
            'over_allowance_requires_approval' => !empty($post['over_allowance_requires_approval']) ? 1 : 0,
            'max_skips' => (int) ($post['max_skips'] ?? 2),
            'skip_cutoff_hours' => (int) ($post['skip_cutoff_hours'] ?? 18),
            'pause_allowed' => !empty($post['pause_allowed']) ? 1 : 0,
            'carry_forward_skips' => !empty($post['carry_forward_skips']) ? 1 : 0,
            'preserve_remaining_on_pause' => !empty($post['preserve_remaining_on_pause']) ? 1 : 0,
            'use_delivery_slots' => !empty($post['use_delivery_slots']) ? 1 : 0,
            'selection_cutoff_hours' => (int) ($post['selection_cutoff_hours'] ?? 18),
            'sort_order' => (int) ($post['sort_order'] ?? 0),
            'is_active' => !empty($post['is_active']) ? 1 : 0,
        ], $policyFormFields($planRow, $post));
    }

    $basket = is_array($planRow) ? (json_decode((string) ($planRow['basket_rules_json'] ?? '{}'), true) ?: []) : [];
    $skip = is_array($planRow) ? (json_decode((string) ($planRow['skip_pause_policy_json'] ?? '{}'), true) ?: []) : [];
    $slot = is_array($planRow) ? (json_decode((string) ($planRow['slot_policy_json'] ?? '{}'), true) ?: []) : [];
    $freqConfig = is_array($planRow) ? (json_decode((string) ($planRow['frequency_config'] ?? '{}'), true) ?: []) : [];
    if ($planRow === null || $planRow === []) {
        // new-plan-defaults-start — new plan form only; edit and failed posts do not use this block
        return array_merge([
            'name' => '',
            'description' => '',
            'internal_notes' => '',
            'calendar_duration_days' => 7,
            'delivery_count' => 7,
            'duration_model' => 'hybrid',
            'frequency_type' => 'daily',
            'interval_days' => 1,
            'weekdays' => [1, 2, 3, 4, 5, 6],
            'price' => '999',
            'compare_at_price' => '1120',
            'daily_allowance_inr' => '160',
            'max_line_items' => 10,
            'unused_allowance_policy' => 'expire',
            'over_allowance_requires_approval' => 1,
            'max_skips' => 2,
            'skip_cutoff_hours' => 18,
            'pause_allowed' => 0,
            'carry_forward_skips' => 1,
            'preserve_remaining_on_pause' => 0,
            'use_delivery_slots' => 1,
            'selection_cutoff_hours' => 18,
            'sort_order' => 0,
            'is_active' => 0,
            'delivery_policy_mode' => SubscriptionDeliveryPolicyService::MODE_INCLUDED,
            'delivery_charge_method' => SubscriptionDeliveryPolicyService::CHARGE_FIXED,
            'delivery_fixed_charge_inr' => '30',
            'delivery_expense_per_delivery_inr' => '30',
        ], $policyFormFields(null, null));
        // new-plan-defaults-end
    }

    $weekdays = array_map('intval', (array) ($freqConfig['weekdays'] ?? [1, 2, 3, 4, 5, 6]));

    return array_merge([
        'name' => (string) ($planRow['name'] ?? ''),
        'description' => (string) ($planRow['description'] ?? ''),
        'internal_notes' => (string) ($planRow['internal_notes'] ?? ''),
        'calendar_duration_days' => (int) ($planRow['calendar_duration_days'] ?? 14),
        'delivery_count' => (int) ($planRow['delivery_count'] ?? 7),
        'duration_model' => (string) ($planRow['duration_model'] ?? 'hybrid'),
        'frequency_type' => (string) ($planRow['frequency_type'] ?? 'daily'),
        'interval_days' => (int) ($freqConfig['interval_days'] ?? 1),
        'weekdays' => $weekdays,
        'price' => (string) ($planRow['price'] ?? ''),
        'compare_at_price' => $planRow['compare_at_price'] !== null && $planRow['compare_at_price'] !== ''
            ? (string) $planRow['compare_at_price'] : '',
        'daily_allowance_inr' => (string) ($basket['daily_allowance_inr'] ?? 499),
        'max_line_items' => (int) ($basket['max_line_items'] ?? 10),
        'unused_allowance_policy' => (string) ($basket['unused_allowance_policy'] ?? 'expire'),
        'over_allowance_requires_approval' => !empty($basket['over_allowance_requires_approval']) ? 1 : 0,
        'max_skips' => (int) ($skip['max_skips'] ?? 2),
        'skip_cutoff_hours' => (int) ($skip['skip_cutoff_hours'] ?? 18),
        'pause_allowed' => !empty($skip['pause_allowed']) ? 1 : 0,
        'carry_forward_skips' => !empty($skip['carry_forward_skips']) ? 1 : 0,
        'preserve_remaining_on_pause' => !empty($skip['preserve_remaining_on_pause']) ? 1 : 0,
        'use_delivery_slots' => !empty($slot['use_delivery_slots']) ? 1 : 0,
        'selection_cutoff_hours' => (int) ($planRow['selection_cutoff_hours'] ?? 18),
        'sort_order' => (int) ($planRow['sort_order'] ?? 0),
        'is_active' => !empty($planRow['is_active']) ? 1 : 0,
    ], $policyFormFields($planRow, null));
};

$f = $buildFormState($plan, $posted);
$smartSummary = [];
if ($useDb) {
    $normalized = SubscriptionPlanValidator::normalizeInput(array_merge($f, ['id' => (int) ($id ?? 0)]));
    $smartSummary = SubscriptionSmartPricingService::summarizePlan($normalized);
}

if ($useDb && $posted === null && $plan !== null) {
    $mergedForPreview = array_merge($plan, [
        'daily_allowance_inr' => $f['daily_allowance_inr'],
        'max_line_items' => $f['max_line_items'],
        'unused_allowance_policy' => $f['unused_allowance_policy'],
        'over_allowance_requires_approval' => $f['over_allowance_requires_approval'],
        'max_skips' => $f['max_skips'],
        'skip_cutoff_hours' => $f['skip_cutoff_hours'],
        'pause_allowed' => $f['pause_allowed'],
        'carry_forward_skips' => $f['carry_forward_skips'],
        'preserve_remaining_on_pause' => $f['preserve_remaining_on_pause'],
        'use_delivery_slots' => $f['use_delivery_slots'],
        'interval_days' => $f['interval_days'],
        'weekdays' => $f['weekdays'],
        'frequency_type' => $f['frequency_type'],
    ]);
    $valid = SubscriptionPlanValidator::validate(SubscriptionPlanValidator::normalizeInput($mergedForPreview));
    $previewDates = $valid['preview_dates'] ?? [];
}

$esc = static fn ($v): string => Security::escape((string) $v);

admin_layout_start(['pageTitle' => $id ? 'Edit plan' : 'New plan', 'activeAdminNav' => 'subscriptions']);
$pageHeading = $id ? 'Edit subscription plan' : 'New subscription plan';
$pageDescription = 'Name the plan, choose how often vegetables arrive, and set what customers can select. A new plan stays off the website until you publish it.';
$saveLabel = $id ? 'Save changes' : 'Create plan';
$pageActionsHtml = '<button type="submit" form="at-sub-plan-form" class="at-btn at-btn--primary at-btn--sm at-focusable" id="sp-save-btn-header"'
    . ' data-sp-save-btn data-sp-save-default="' . $esc($saveLabel) . '">'
    . '<span data-sp-save-label>' . $esc($saveLabel) . '</span></button>'
    . ' <a href="' . $esc(url_base()) . '/admin/subscriptions/index.php" class="at-btn at-btn--secondary at-btn--sm at-focusable">Back to plans</a>';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';

if ($errors !== []): ?>
    <div class="at-alert at-alert--error mb-4" role="alert">
        <p class="font-semibold">Please fix the following before saving:</p>
        <ul class="list-disc pl-5 mt-1"><?php foreach ($errors as $e): ?><li><?= $esc($e) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif;

?>
<link rel="stylesheet" href="<?= $esc(asset_url('assets/css/admin-subscription-plan-form.css')) ?>">
<?php
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-plan-form.php';
?>
<script src="<?= $esc(asset_url('assets/js/admin-subscription-plan-form.js')) ?>"></script>
<?php admin_layout_end(); ?>