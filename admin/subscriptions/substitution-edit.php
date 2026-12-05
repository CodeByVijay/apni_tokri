<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('subscriptions');

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$message = '';
$messageType = 'info';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : 'propose';
    $subId = (int) ($_POST['substitution_id'] ?? 0);
    $variantId = (int) ($_POST['proposed_variant_id'] ?? 0);
    $qty = (float) ($_POST['proposed_qty'] ?? 1);
    $unit = (float) ($_POST['proposed_unit_price'] ?? 0);
    $note = isset($_POST['admin_note']) && is_string($_POST['admin_note']) ? trim($_POST['admin_note']) : null;

    if ($action === 'apply_within') {
        $result = SubscriptionSubstitutionService::adminApplyWithinAllowance($subId, $variantId, $qty, $unit, $note);
        if ($result['ok']) {
            admin_flash_set('Replacement applied within the vegetable budget. The customer was notified.', 'success');
            header('Location: ' . url_base() . '/admin/subscriptions/stalled-substitutions.php', true, 302);
            exit;
        }
        $message = $result['message'] ?? 'Could not apply replacement.';
        $messageType = 'error';
    } else {
        $result = SubscriptionSubstitutionService::adminPropose($subId, $variantId, $qty, $unit, $note);
        $message = $result['ok']
            ? 'Proposal saved — customer must approve and pay any extra amount.'
            : ($result['message'] ?? 'Failed');
        $messageType = $result['ok'] ? 'info' : 'error';
    }
}

Install::ensureConnection();
$row = null;
if ($id > 0) {
    $stmt = Database::pdo()->prepare('SELECT * FROM subscription_basket_substitutions WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

admin_layout_start(['pageTitle' => 'Resolve substitution', 'activeAdminNav' => 'subscriptions']);
$pageHeading = 'Resolve substitution';
$pageDescription = 'Apply a within-budget replacement immediately, or save a paid proposal that waits for customer approval.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
?>
<div class="at-admin-card">
    <?php if ($message !== ''): ?>
        <div class="at-alert at-alert--<?= $messageType === 'error' ? 'error' : 'info' ?>"><?= Security::escape($message) ?></div>
    <?php endif; ?>
    <?php if ($row === null): ?>
        <p class="at-muted">Substitution #<?= (int) $id ?> not found.</p>
    <?php else: ?>
        <p class="text-sm at-muted mb-4">
            Original variant #<?= (int) $row['original_variant_id'] ?> · qty <?= Security::escape((string) $row['original_qty']) ?>
            · status <?= Security::escape((string) $row['status']) ?>
        </p>
        <form method="post" class="grid gap-3 max-w-lg">
            <?= Csrf::field() ?>
            <input type="hidden" name="substitution_id" value="<?= (int) $row['id'] ?>">
            <label class="at-label">Proposed variant ID</label>
            <input class="at-input" name="proposed_variant_id" type="number" required value="<?= (int) $row['proposed_variant_id'] ?>">
            <label class="at-label">Qty</label>
            <input class="at-input" name="proposed_qty" type="number" step="0.001" value="<?= Security::escape((string) $row['proposed_qty']) ?>">
            <label class="at-label">Unit price (INR)</label>
            <input class="at-input" name="proposed_unit_price" type="number" step="0.01" value="<?= Security::escape((string) $row['proposed_unit_price_inr']) ?>">
            <label class="at-label">Admin note</label>
            <textarea class="at-textarea" name="admin_note" rows="2"><?= Security::escape((string) ($row['admin_note'] ?? '')) ?></textarea>
            <div class="flex flex-wrap gap-2">
                <button type="submit" name="action" value="apply_within" class="at-btn at-btn--primary">
                    Apply within vegetable budget
                </button>
                <button type="submit" name="action" value="propose" class="at-btn at-btn--secondary">
                    Save paid customer proposal
                </button>
            </div>
        </form>
    <?php endif; ?>
</div>
<?php
admin_layout_end();