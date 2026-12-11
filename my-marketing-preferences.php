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
if ($_SERVER['REQUEST_METHOD'] === 'POST' && CustomerMarketingPreferences::tableReady()) {
    Csrf::requireValid();
    $res = CustomerMarketingPreferences::saveFromCustomerAccount($customerId, $_POST);
    if (!empty($res['ok'])) {
        $message = 'Your preferences have been saved.';
    } else {
        $error = (string) ($res['message'] ?? 'Could not save.');
    }
}
$row = CustomerMarketingPreferences::forCustomer($customerId) ?? [];
$emailIn = ($row['email_status'] ?? '') === CustomerMarketingPreferences::STATUS_OPTED_IN;
$waIn = ($row['whatsapp_status'] ?? '') === CustomerMarketingPreferences::STATUS_OPTED_IN;
$privacyUrl = CmsPageService::publicPageUrl('privacy-policy');

layout_public_start(['pageTitle' => 'Communication preferences — Veggie Tokri', 'activeNav' => 'account']);
$accountActive = 'marketing';
$accountTitle = 'Communication preferences';
$accountSub = 'Choose how you\'d like to hear from Veggie Tokri.';
require APNI_TOKRI_ROOT . '/includes/partials/account-shell-start.php';
?>
<section class="at-card">
    <div class="at-card__body">
        <?php if ($message !== ''): ?><p class="text-green-800 mb-3 text-sm" role="status"><?= Security::escape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="text-red-700 mb-3 text-sm" role="alert"><?= Security::escape($error) ?></p><?php endif; ?>
        <?php if (!CustomerMarketingPreferences::tableReady()): ?>
            <p class="at-muted">Preferences are not available yet.</p>
        <?php else: ?>
        <form method="post" action="<?= Security::escape(url_base()) ?>/my-marketing-preferences" class="max-w-lg">
            <?= Csrf::field() ?>
            <div class="at-consent-cat" style="border-top: none; padding-top: 0;">
                <div class="at-consent-cat__info">
                    <label class="at-consent-cat__name" for="comm-pref-email">Email updates</label>
                    <span class="at-consent-cat__desc">Receive exclusive offers, product updates and cart reminders.</span>
                </div>
                <label class="at-switch">
                    <input type="checkbox" id="comm-pref-email" name="email_recovery_opt_in" value="1"<?= $emailIn ? ' checked' : '' ?>>
                    <span class="at-switch__track" aria-hidden="true"></span>
                    <span class="sr-only">Email updates</span>
                </label>
            </div>
            <div class="at-consent-cat">
                <div class="at-consent-cat__info">
                    <label class="at-consent-cat__name" for="comm-pref-whatsapp">WhatsApp updates</label>
                    <span class="at-consent-cat__desc">Receive special offers and helpful shopping reminders.</span>
                </div>
                <label class="at-switch">
                    <input type="checkbox" id="comm-pref-whatsapp" name="whatsapp_recovery_opt_in" value="1"<?= $waIn ? ' checked' : '' ?>>
                    <span class="at-switch__track" aria-hidden="true"></span>
                    <span class="sr-only">WhatsApp updates</span>
                </label>
            </div>
            <div class="mt-5 pt-4" style="border-top: 1px solid var(--at-line, #e8e2d4);">
                <h2 class="text-sm font-bold text-[var(--at-ink,#1f2b21)] mb-1">Your preferences, your choice</h2>
                <p class="at-consent-cat__desc mb-2">You can update your preferences at any time. Essential order, payment and account updates are managed separately.</p>
                <?php if ($privacyUrl !== ''): ?>
                    <p class="text-xs"><a href="<?= Security::escape($privacyUrl) ?>" class="at-link at-focusable">Privacy Policy</a></p>
                <?php endif; ?>
            </div>
            <div class="mt-5">
                <button type="submit" class="at-btn at-btn--primary at-focusable w-full sm:w-auto">Save preferences</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php
require APNI_TOKRI_ROOT . '/includes/partials/account-shell-end.php';
layout_public_end();