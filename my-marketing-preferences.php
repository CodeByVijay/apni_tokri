<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

Security::sendSecurityHeaders(Security::isHttps(), true);

if (!CustomerService::isLoggedIn() || CustomerAuth::id() === null) {
    header('Location: ' . url_base() . '/login?next=' . rawurlencode($_SERVER['REQUEST_URI'] ?? ''), true, 302);
    exit;
}
$customerId = (int) CustomerAuth::id();
$message = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && CartRecoverySchema::ready()) {
    Csrf::requireValid();
    $res = CustomerMarketingPreferences::saveFromCustomerAccount($customerId, $_POST);
    if (!empty($res['ok'])) {
        $message = (string) ($res['message'] ?? 'Saved.');
    } else {
        $error = (string) ($res['message'] ?? 'Could not save.');
    }
}
$row = CustomerMarketingPreferences::forCustomer($customerId) ?? [];
$emailIn = ($row['email_status'] ?? '') === CustomerMarketingPreferences::STATUS_OPTED_IN;
$waIn = ($row['whatsapp_status'] ?? '') === CustomerMarketingPreferences::STATUS_OPTED_IN;

layout_public_start(['pageTitle' => 'Marketing preferences — Veggie Tokri', 'activeNav' => 'account']);
$accountActive = 'marketing';
$accountTitle = 'Marketing preferences';
$accountSub = 'Optional cart reminders by email or WhatsApp. Order and payment updates are always sent when needed.';
require APNI_TOKRI_ROOT . '/includes/partials/account-shell-start.php';
?>
<section class="at-card">
    <div class="at-card__body">
        <?php if ($message !== ''): ?><p class="text-green-800 mb-2" role="status"><?= Security::escape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="text-red-700 mb-2" role="alert"><?= Security::escape($error) ?></p><?php endif; ?>
        <?php if (!CartRecoverySchema::ready()): ?>
            <p class="at-muted">Preferences are not available yet.</p>
        <?php else: ?>
        <form method="post" action="<?= Security::escape(url_base()) ?>/my-marketing-preferences" class="space-y-4 max-w-md">
            <?= Csrf::field() ?>
            <label class="flex gap-3 items-start">
                <input type="checkbox" name="email_recovery_opt_in" class="mt-1"<?= $emailIn ? ' checked' : '' ?>>
                <span><strong>Email cart reminders</strong><br><span class="at-muted text-sm">Saved-cart nudges and exclusive offers you approve as a store owner.</span></span>
            </label>
            <label class="flex gap-3 items-start">
                <input type="checkbox" name="whatsapp_recovery_opt_in" class="mt-1"<?= $waIn ? ' checked' : '' ?>>
                <span><strong>WhatsApp cart reminders</strong><br><span class="at-muted text-sm">We only help you open a chat — delivery is not automatic.</span></span>
            </label>
            <p class="text-xs at-muted">If you have not opted in, we will not send marketing recovery messages. Unchecking a box opts you out for that channel.</p>
            <div><button type="submit" class="at-btn at-btn--primary at-focusable">Save preferences</button></div>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php
require APNI_TOKRI_ROOT . '/includes/partials/account-shell-end.php';
layout_public_end();