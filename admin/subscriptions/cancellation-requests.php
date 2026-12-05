<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$base = url_base();
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $requestId = (int) ($_POST['request_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    $note = trim((string) ($_POST['admin_note'] ?? ''));
    $adminId = AdminAuth::id() ?? 0;
    if ($requestId > 0 && $adminId > 0) {
        if ($action === 'approve') {
            $res = SubscriptionCancellationService::adminApprove($requestId, $adminId, $note);
            $message = $res['ok'] ? 'Cancellation approved.' : ($res['message'] ?? 'Could not approve.');
            if (!$res['ok']) {
                $error = $message;
                $message = '';
            }
        } elseif ($action === 'reject') {
            $res = SubscriptionCancellationService::adminReject($requestId, $adminId, $note);
            $message = $res['ok'] ? 'Request rejected.' : ($res['message'] ?? 'Could not reject.');
            if (!$res['ok']) {
                $error = $message;
                $message = '';
            }
        }
    }
}

$filter = isset($_GET['status']) ? (string) $_GET['status'] : SubscriptionCancellationService::STATUS_REQUESTED;
$queue = SubscriptionPhase3Schema::cancellationRequestsReady()
    ? SubscriptionCancellationService::adminListByStatus($filter, 100)
    : [];

admin_layout_start([
    'pageTitle' => 'Subscription cancellation requests',
    'activeAdminNav' => 'subscriptions',
]);
?>
<div class="at-admin-content">
    <h1 class="at-h1">Cancellation requests</h1>
    <?php if (!SubscriptionPhase3Schema::cancellationRequestsReady()): ?>
        <p class="at-alert at-alert--warning">Phase 3 schema not applied. Run proposed migration on test databases only.</p>
    <?php endif; ?>
    <div class="flex gap-2 mb-4">
    <?php foreach ([
        SubscriptionCancellationService::STATUS_REQUESTED => 'Pending',
        SubscriptionCancellationService::STATUS_APPROVED => 'Approved',
        SubscriptionCancellationService::STATUS_REJECTED => 'Rejected',
        SubscriptionCancellationService::STATUS_COMPLETED => 'Completed',
    ] as $key => $label): ?>
        <a class="at-btn at-btn--secondary at-btn--sm" href="?status=<?= Security::escape($key) ?>"><?= Security::escape($label) ?></a>
    <?php endforeach; ?>
</div>
<?php if ($message !== ''): ?><p class="at-alert at-alert--success"><?= Security::escape($message) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="at-alert at-alert--danger"><?= Security::escape($error) ?></p><?php endif; ?>
    <?php if ($queue === []): ?>
        <p class="at-muted">No pending requests.</p>
    <?php else: ?>
        <table class="at-table mt-4">
            <thead>
            <tr>
                <th>Subscription</th>
                <th>Customer</th>
                <th>Estimated refund</th>
                <th>Reason</th>
                <th>Requested</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($queue as $row): ?>
                <tr>
                    <td><?= Security::escape((string) $row['subscription_number']) ?></td>
                    <td><?= Security::escape((string) $row['customer_email']) ?></td>
                    <td><?= Security::escape(catalogue_format_price((float) ($row['estimated_refund_inr'] ?? 0))) ?></td>
                    <td><?= Security::escape((string) ($row['reason_text'] ?? '')) ?></td>
                    <td><?= Security::escape((string) $row['requested_at']) ?></td>
                    <td><?= Security::escape((string) ($row['status'] ?? '')) ?></td>
                    <td>
                        <?php if ((string) ($row['status'] ?? '') === SubscriptionCancellationService::STATUS_REQUESTED): ?>
                        <form method="post" class="inline-flex gap-2">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="request_id" value="<?= (int) $row['id'] ?>">
                            <input type="text" name="admin_note" class="at-input at-input--sm" placeholder="Note">
                            <button type="submit" name="action" value="approve" class="at-btn at-btn--primary at-btn--sm" onclick="return confirm('Approve this cancellation with the existing refund calculation?');">Approve</button>
                            <button type="submit" name="action" value="reject" class="at-btn at-btn--secondary at-btn--sm" onclick="return confirm('Reject this cancellation request?');">Reject</button>
                        </form>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
<?php admin_layout_end(); ?>