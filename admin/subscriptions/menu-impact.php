<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$planId = isset($_GET['plan_id']) ? (int) $_GET['plan_id'] : 0;
$date = isset($_GET['date']) && is_string($_GET['date']) ? $_GET['date'] : SubscriptionOperationsService::todayYmd();
$plans = [];
if (Install::isSchemaReady()) {
    Install::ensureConnection();
    $plans = Database::pdo()->query('SELECT id, name, is_active FROM subscription_plans ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
$impact = $planId > 0 ? SubscriptionOperationsService::menuImpact($planId, $date) : ['rows' => [], 'groups' => []];

admin_layout_start(['pageTitle' => 'Menu impact', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Menu impact';
$pageDescription = 'Who would be affected on this date. Saving a menu plan still uses the existing planner and does not overwrite confirmed or customized baskets.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-ops-nav.php';
?>
<form method="get" class="flex flex-wrap gap-3 items-end mb-4">
    <div>
        <label class="at-label" for="plan_id">Plan</label>
        <select id="plan_id" name="plan_id" class="at-input at-focusable">
            <option value="0">Choose a plan</option>
            <?php foreach ($plans as $plan): ?>
                <option value="<?= (int) $plan['id'] ?>"<?= $planId === (int) $plan['id'] ? ' selected' : '' ?>><?= Security::escape((string) $plan['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div>
        <label class="at-label" for="date">Delivery date</label>
        <input id="date" type="date" name="date" class="at-input at-focusable" value="<?= Security::escape($date) ?>">
    </div>
    <button class="at-btn at-btn--secondary at-focusable" type="submit">Preview</button>
</form>
<?php if ($planId > 0): ?>
    <p class="text-sm mb-3"><?= count($impact['rows']) ?> scheduled deliveries on this date for this purchased plan.</p>
    <?php if ($impact['groups'] !== []): ?>
        <p class="text-sm mb-3">Purchased net allowances on this date:
            <?php foreach ($impact['groups'] as $allowance => $count): ?>
                <?= Security::escape(catalogue_format_price((float) $allowance)) ?> × <?= (int) $count ?>;
            <?php endforeach; ?>
        </p>
    <?php endif; ?>
    <div class="at-admin-table-wrap">
        <table class="at-admin-table">
            <thead><tr><th>Customer</th><th>Subscription</th><th>Purchased allowance</th><th>Basket</th><th>Fulfilment</th></tr></thead>
            <tbody>
            <?php foreach ($impact['rows'] as $row): ?>
                <tr>
                    <td><?= Security::escape((string) $row['customer_name']) ?></td>
                    <td><?= Security::escape((string) $row['subscription_number']) ?></td>
                    <td><?= Security::escape(catalogue_format_price((float) $row['net_allowance'])) ?></td>
                    <td><?= Security::escape((string) (($row['basket_row_status'] ?? '') !== '' ? $row['basket_row_status'] . ' / ' . ($row['source_type'] ?? '') : 'none')) ?></td>
                    <td><?= Security::escape((string) ($row['fulfilment_status'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="text-sm at-muted mt-3">A reusable menu template is not the same as this date’s baskets. Confirmed baskets, customized baskets and packed orders stay as they are unless an existing authorised workflow changes them.</p>
<?php endif; ?>
<?php admin_layout_end();