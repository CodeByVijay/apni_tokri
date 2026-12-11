<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$status = isset($_GET['status']) ? (string) $_GET['status'] : 'pending';
$allowed = [
    'pending' => ['created', 'pending'],
    'captured' => ['captured'],
    'failed' => ['failed', 'expired'],
];
if (!isset($allowed[$status])) {
    $status = 'pending';
}
$rows = [];
if (Install::isSchemaReady() && SubscriptionPhase3Schema::allowancePaymentsReady()) {
    Install::ensureConnection();
    $marks = implode(',', array_fill(0, count($allowed[$status]), '?'));
    $stmt = Database::pdo()->prepare(
        "SELECT p.id, p.amount_inr, p.status, p.gateway, p.created_at, cs.subscription_number, c.name AS customer_name
         FROM subscription_allowance_payments p
         INNER JOIN customer_subscriptions cs ON cs.id = p.customer_subscription_id
         INNER JOIN customers c ON c.id = p.customer_id
         WHERE p.status IN ($marks)
         ORDER BY p.id DESC
         LIMIT 100"
    );
    $stmt->execute($allowed[$status]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

admin_layout_start(['pageTitle' => 'Additional payments', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Additional product payments';
$pageDescription = 'Status is the stored payment row. This page does not capture or refund.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
require APNI_TOKRI_ROOT . '/includes/partials/admin/subscription-ops-nav.php';
?>
<div class="flex gap-2 mb-4">
    <?php foreach (['pending' => 'Pending', 'captured' => 'Captured', 'failed' => 'Failed or expired'] as $key => $label): ?>
        <a class="at-btn at-btn--secondary at-btn--sm at-focusable" href="?status=<?= Security::escape($key) ?>"><?= Security::escape($label) ?></a>
    <?php endforeach; ?>
</div>
<?php if (!SubscriptionPhase3Schema::allowancePaymentsReady()): ?>
    <p class="at-alert at-alert--warning">Additional payment records are not in this database.</p>
<?php elseif ($rows === []): ?>
    <p class="at-muted">No payments in this status.</p>
<?php else: ?>
    <div class="at-admin-table-wrap">
        <table class="at-admin-table">
            <thead><tr><th>Customer</th><th>Subscription</th><th>Amount</th><th>Status</th><th>When</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><?= Security::escape((string) $row['customer_name']) ?></td>
                    <td><?= Security::escape((string) $row['subscription_number']) ?></td>
                    <td><?= Security::escape(catalogue_format_price((float) $row['amount_inr'])) ?></td>
                    <td><?= Security::escape((string) $row['status']) ?></td>
                    <td><?= Security::escape((string) $row['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<p class="text-sm at-muted mt-4">If an additional payment is not captured, the prepaid basket fallback in the existing basket service remains the basket that can be confirmed. Refund completion still requires the existing refund service and gateway evidence.</p>
<?php admin_layout_end();