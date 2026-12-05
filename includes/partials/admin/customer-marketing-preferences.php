<?php

declare(strict_types=1);

/**
 * Marketing recovery preferences on admin customer detail.
 *
 * @var int $customerId
 */

if (!CustomerMarketingPreferences::tableReady()) {
    return;
}

$canEditMarketing = Permission::can('marketing');
$row = CustomerMarketingPreferences::forCustomer($customerId) ?? [];
$emailIn = ($row['email_status'] ?? '') === CustomerMarketingPreferences::STATUS_OPTED_IN;
$waIn = ($row['whatsapp_status'] ?? '') === CustomerMarketingPreferences::STATUS_OPTED_IN;
$emailSrc = (string) ($row['email_status_source'] ?? '');
$waSrc = (string) ($row['whatsapp_status_source'] ?? '');
$emailAt = (string) ($row['email_status_at'] ?? '');
$waAt = (string) ($row['whatsapp_status_at'] ?? '');
?>
<div class="at-card"><div class="at-card__body text-sm">
    <h3 class="font-bold mb-2">Marketing preferences</h3>
    <p class="text-xs at-muted mb-3">Cart recovery and promotional messages per channel. Only change when the customer has authorized it.</p>
    <?php if ($canEditMarketing): ?>
    <form method="post" class="space-y-3">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="save_marketing_preferences">
        <label class="flex gap-2 items-start text-sm">
            <input type="checkbox" name="email_recovery_opt_in" value="1" class="mt-1 at-focusable"<?= $emailIn ? ' checked' : '' ?>>
            <span>Email recovery &amp; offers</span>
        </label>
        <label class="flex gap-2 items-start text-sm">
            <input type="checkbox" name="whatsapp_recovery_opt_in" value="1" class="mt-1 at-focusable"<?= $waIn ? ' checked' : '' ?>>
            <span>WhatsApp recovery &amp; offers</span>
        </label>
        <button type="submit" class="at-btn at-btn--secondary at-btn--sm at-btn--block at-focusable">Save marketing preferences</button>
    </form>
    <?php else: ?>
    <ul class="text-sm space-y-1 m-0 p-0 list-none">
        <li>Email: <strong><?= $emailIn ? 'Opted in' : (($row['email_status'] ?? '') === CustomerMarketingPreferences::STATUS_OPTED_OUT ? 'Opted out' : 'Unknown') ?></strong></li>
        <li>WhatsApp: <strong><?= $waIn ? 'Opted in' : (($row['whatsapp_status'] ?? '') === CustomerMarketingPreferences::STATUS_OPTED_OUT ? 'Opted out' : 'Unknown') ?></strong></li>
    </ul>
    <p class="text-xs at-muted mt-2 mb-0">Requires marketing permission to edit.</p>
    <?php endif; ?>
    <?php if ($emailAt !== '' || $waAt !== ''): ?>
    <div class="text-xs at-muted mt-3 space-y-1">
        <?php if ($emailAt !== ''): ?>
        <p class="m-0">Email updated <?= Security::escape(customer_format_datetime($emailAt)) ?><?= $emailSrc !== '' ? ' · ' . Security::escape($emailSrc) : '' ?></p>
        <?php endif; ?>
        <?php if ($waAt !== ''): ?>
        <p class="m-0">WhatsApp updated <?= Security::escape(customer_format_datetime($waAt)) ?><?= $waSrc !== '' ? ' · ' . Security::escape($waSrc) : '' ?></p>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div></div>