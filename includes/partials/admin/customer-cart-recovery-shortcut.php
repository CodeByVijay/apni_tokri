<?php

declare(strict_types=1);

/**
 * Recover This Cart — compact section on customer detail.
 * Reuses the existing Phase 3 recovery drawer, services, endpoints and templates.
 *
 * @var int   $customerId
 * @var array $cartSnapshot
 * @var string $base
 */

$recoverySchemaOk = CartRecoverySchema::ready();
$recoveryEnabled = CartRecoverySettings::enabled();

$eligibility = null;
$snap = $cartSnapshot;
$merchValue = (float) ($snap['summary']['merchandise_subtotal'] ?? 0);
$customerSavings = (float) ($snap['summary']['total_customer_savings'] ?? 0);
$emailConsent = '—';
$waConsent = '—';
$lastSuccessfulReminder = '—';
$lastAttempt = '—';
$reminderCount = 0;
$eligible = false;
$eligReason = '';

if ($recoverySchemaOk) {
    $prefs = CustomerMarketingPreferences::forCustomer($customerId);
    $emailStatus = (string) ($prefs['email_status'] ?? CustomerMarketingPreferences::STATUS_UNKNOWN);
    $waStatus = (string) ($prefs['whatsapp_status'] ?? CustomerMarketingPreferences::STATUS_UNKNOWN);
    $emailConsent = match ($emailStatus) {
        'opted_in' => 'Opted in',
        'opted_out' => 'Opted out',
        default => 'Unknown',
    };
    $waConsent = match ($waStatus) {
        'opted_in' => 'Opted in',
        'opted_out' => 'Opted out',
        default => 'Unknown',
    };
    $emailConsentColor = match ($emailStatus) {
        'opted_in' => 'var(--at-success, #15803d)',
        'opted_out' => 'var(--at-danger, #dc2626)',
        default => 'var(--at-muted)',
    };
    $waConsentColor = match ($waStatus) {
        'opted_in' => 'var(--at-success, #15803d)',
        'opted_out' => 'var(--at-danger, #dc2626)',
        default => 'var(--at-muted)',
    };

    $summary = CartRecoveryAdminService::customerRecoverySummary($customerId);
    $reminderCount = (int) ($summary['successful_count'] ?? 0);
    if (!empty($summary['last_successful_at'])) {
        $lastSuccessfulReminder = customer_format_datetime((string) $summary['last_successful_at']);
    }
    if (!empty($summary['last_attempt_at'])) {
        $lastAttempt = customer_format_datetime((string) $summary['last_attempt_at']);
    }

    if ($recoveryEnabled) {
        $ctx = AbandonedCartListReadService::enrichmentFromSnapshot($customerId, $snap);
        $class = AbandonedCartEligibilityService::classifyRow($ctx);
        $eligible = !empty($class['eligible']);
        if (!$eligible) {
            $eligReason = implode(' ', $class['reasons'] ?? []) ?: 'Not eligible for recovery.';
        }
    }
}

$customerName = trim((string) ($snap['customer_name'] ?? ''));
$cartId = (int) ($snap['primary_cart_id'] ?? 0);
$recoveryKind = 'merchandise_cart';
?>
<div class="at-card" id="recover-cart"><div class="at-card__body">
    <div class="flex gap-3 items-start mb-3">
        <div class="w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0" style="background:var(--at-surface-2);color:var(--at-primary,#16a34a)"><?= at_icon('mail') ?></div>
        <div>
            <h3 class="font-bold text-base m-0">Recover this cart</h3>
            <p class="text-xs at-muted m-0 mt-0.5">Send a recovery email or WhatsApp reminder to bring this customer back.</p>
        </div>
    </div>

    <?php if (!$recoverySchemaOk): ?>
        <p class="text-sm at-muted">Recovery is not available. Database migration 1.55 is required.</p>
    <?php elseif (!$recoveryEnabled): ?>
        <div class="p-3 rounded-lg bg-[var(--at-surface-2)] text-sm">
            <p class="mb-1"><strong>Recovery is disabled.</strong></p>
            <p class="at-muted text-xs mb-0">Enable it in <a class="underline" href="<?= Security::escape($base) ?>/admin/marketing/index.php#cart-recovery">Marketing settings</a> before sending reminders.</p>
        </div>
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 mt-3 text-xs">
            <div><span class="at-muted">Cart value</span><br><strong><?= Security::escape(catalogue_format_price($merchValue)) ?></strong></div>
            <div><span class="at-muted">Customer savings</span><br><strong><?= $customerSavings > 0 ? Security::escape(catalogue_format_price($customerSavings)) : '—' ?></strong></div>
            <div><span class="at-muted">Email consent</span><br><strong style="color:<?= $emailConsentColor ?? 'inherit' ?>"><?= Security::escape($emailConsent) ?></strong></div>
            <div><span class="at-muted">WhatsApp consent</span><br><strong style="color:<?= $waConsentColor ?? 'inherit' ?>"><?= Security::escape($waConsent) ?></strong></div>
        </div>
    <?php else: ?>
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs mb-3">
            <div><span class="at-muted">Cart value</span><br><strong><?= Security::escape(catalogue_format_price($merchValue)) ?></strong></div>
            <div><span class="at-muted">Savings</span><br><strong><?= $customerSavings > 0 ? Security::escape(catalogue_format_price($customerSavings)) : '—' ?></strong></div>
            <div><span class="at-muted">Last successful</span><br><strong><?= Security::escape($lastSuccessfulReminder) ?></strong></div>
            <div><span class="at-muted">Successful sends</span><br><strong><?= $reminderCount ?></strong></div>
            <div class="col-span-2 sm:col-span-4"><span class="at-muted">Latest attempt</span><br><strong><?= Security::escape($lastAttempt) ?></strong></div>
        </div>
        <div class="grid grid-cols-2 gap-2 text-xs mb-3">
            <div><span class="at-muted">Email consent</span><br><strong style="color:<?= $emailConsentColor ?>"><?= Security::escape($emailConsent) ?></strong></div>
            <div><span class="at-muted">WhatsApp consent</span><br><strong style="color:<?= $waConsentColor ?>"><?= Security::escape($waConsent) ?></strong></div>
        </div>

        <?php if ($eligible && $merchValue > 0): ?>
            <div class="flex flex-col sm:flex-row gap-2"
                 data-customer-id="<?= $customerId ?>"
                 data-cart-id="<?= $cartId ?>"
                 data-order-id="0"
                 data-recovery-kind="<?= Security::escape($recoveryKind) ?>"
                 data-customer-label="<?= Security::escape($customerName ?: ('Customer #' . $customerId)) ?>">
                <button type="button" class="at-btn at-btn--primary at-btn--sm at-focusable js-acr-open flex-1">Send email</button>
                <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable js-acr-open flex-1">Open WhatsApp</button>
            </div>
            <p class="text-xs at-muted mt-2 mb-0">Opens the recovery drawer with preview, template and coupon options.</p>
        <?php else: ?>
            <div class="p-3 rounded-lg bg-[var(--at-surface-2)] text-sm">
                <p class="at-muted mb-0"><?= Security::escape($eligReason !== '' ? $eligReason : ($merchValue <= 0 ? 'Cart is empty or has no purchasable items.' : 'Customer is not eligible for recovery.')) ?></p>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div></div>