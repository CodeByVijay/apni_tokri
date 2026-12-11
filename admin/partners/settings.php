<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_settings');

$base = url_base() . '/admin/partners';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $res = PartnerAdminService::saveSettings(
        (string) ($_POST['registration_status'] ?? 'pending'),
        (string) ($_POST['terms_version'] ?? 'phase-3-v1'),
        (string) ($_POST['support_email'] ?? ''),
        (string) ($_POST['support_phone'] ?? ''),
        AdminAuth::id(),
        (string) ($_POST['storefront_canonical_url'] ?? ''),
        (string) ($_POST['referral_validity_days'] ?? '0'),
        [
            'partner_hub_base_url' => (string) ($_POST['partner_hub_base_url'] ?? ''),
            'reconsideration_wait_days' => (string) ($_POST['reconsideration_wait_days'] ?? '15'),
            'commission_enabled' => !empty($_POST['commission_enabled']),
            'default_commission_percent' => (string) ($_POST['default_commission_percent'] ?? ''),
            'commission_holding_days' => (string) ($_POST['commission_holding_days'] ?? '7'),
            'payout_enabled' => !empty($_POST['payout_enabled']),
            'min_withdrawal_inr' => (string) ($_POST['min_withdrawal_inr'] ?? '200'),
            'auto_coupon_enabled' => !empty($_POST['auto_coupon_enabled']),
            'auto_referral_enabled' => !empty($_POST['auto_referral_enabled']),
            'default_coupon_discount_type' => (string) ($_POST['default_coupon_discount_type'] ?? 'percent'),
            'default_coupon_discount_value' => (string) ($_POST['default_coupon_discount_value'] ?? ''),
            'default_coupon_min_cart' => (string) ($_POST['default_coupon_min_cart'] ?? ''),
            'default_coupon_max_discount' => (string) ($_POST['default_coupon_max_discount'] ?? ''),
            'default_coupon_validity_days' => (string) ($_POST['default_coupon_validity_days'] ?? ''),
            'default_coupon_usage_limit' => (string) ($_POST['default_coupon_usage_limit'] ?? ''),
            'default_coupon_per_customer_limit' => (string) ($_POST['default_coupon_per_customer_limit'] ?? '1'),
        ]
    );
    admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
    header('Location: ' . $base . '/settings.php', true, 302);
    exit;
}

$tablesReady = PartnerAdminService::tablesReady();
$settings = PartnerAdminService::getSettings();
$basicPlan = $settings['basic_plan'] ?? null;

admin_layout_start(['pageTitle' => 'Partner Hub — Settings', 'activeAdminNav' => 'partners_settings']);
$pageHeading = 'Partner Hub Settings';
$pageDescription = 'Configure Partner Hub registration, URLs, referral tracking, commissions, payouts, and support details.';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'settings';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';
admin_flash_render();

if (!$tablesReady) {
    partner_admin_render_schema_notice();
}
?>
<div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
    <div class="lg:col-span-2">
        <form method="post" class="at-admin-card">
            <div class="at-admin-card__head"><h3 class="font-bold">Program Settings</h3></div>
            <div class="at-admin-card__body space-y-4">
                <?= Csrf::field() ?>
                <div>
                    <label class="at-label" for="registration_status">Registration Approval Mode</label>
                    <select id="registration_status" name="registration_status" class="at-select at-focusable">
                        <option value="pending"<?= $settings['registration_status'] === 'pending' ? ' selected' : '' ?>>Manual Review (Pending) — Recommended</option>
                        <option value="active"<?= $settings['registration_status'] === 'active' ? ' selected' : '' ?>>Automatic Approval (Active)</option>
                    </select>
                    <p class="text-xs at-muted mt-1">Controls the initial status assigned to new Partner Hub registrations.</p>
                </div>
                <div>
                    <label class="at-label" for="terms_version">Terms Version</label>
                    <input id="terms_version" name="terms_version" class="at-input at-focusable" required maxlength="40"
                           value="<?= Security::escape($settings['terms_version']) ?>" placeholder="phase-3-v1">
                    <p class="text-xs at-muted mt-1">Recorded on every new partner registration (<code>partner_creators.terms_version</code>).</p>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="at-label" for="support_email">Partner Support Email</label>
                        <input id="support_email" type="email" name="support_email" class="at-input at-focusable" maxlength="254"
                               value="<?= Security::escape($settings['support_email']) ?>" placeholder="partners@example.com">
                    </div>
                    <div>
                        <label class="at-label" for="support_phone">Partner Support Phone</label>
                        <input id="support_phone" name="support_phone" class="at-input at-focusable" maxlength="30"
                               value="<?= Security::escape($settings['support_phone']) ?>" placeholder="+91 ...">
                    </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 border-t border-black/10 pt-4">
                    <div>
                        <label class="at-label" for="partner_hub_base_url">Partner Hub Base URL</label>
                        <input id="partner_hub_base_url" type="url" name="partner_hub_base_url" class="at-input at-focusable" maxlength="255"
                               value="<?= Security::escape($settings['partner_hub_base_url'] ?? '') ?>" placeholder="https://veggietokri.com/Partner_Hub">
                        <p class="text-xs at-muted mt-1">Used for dashboard, login, application status, and email CTA links. Must use HTTPS in production.</p>
                    </div>
                    <div>
                        <label class="at-label" for="reconsideration_wait_days">Default Reconsideration Wait (Days)</label>
                        <input id="reconsideration_wait_days" type="number" min="-1" max="365" name="reconsideration_wait_days" class="at-input at-focusable"
                               value="<?= Security::escape($settings['reconsideration_wait_days'] ?? '15') ?>">
                        <p class="text-xs at-muted mt-1">Default days before rejected partners can request reconsideration (<code>0</code> = immediate, <code>-1</code> = disallow).</p>
                    </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 border-t border-black/10 pt-4">
                    <div>
                        <label class="at-label" for="storefront_canonical_url">Canonical Storefront URL</label>
                        <input id="storefront_canonical_url" type="url" name="storefront_canonical_url" class="at-input at-focusable" maxlength="255"
                               value="<?= Security::escape($settings['storefront_canonical_url'] ?? '') ?>" placeholder="https://veggietokri.com">
                        <p class="text-xs at-muted mt-1">Used to build partner referral links. Leave blank to fall back to app config base URL.</p>
                    </div>
                    <div>
                        <label class="at-label" for="referral_validity_days">Referral Validity Window (Days)</label>
                        <input id="referral_validity_days" type="number" min="0" max="365" name="referral_validity_days" class="at-input at-focusable"
                               value="<?= Security::escape($settings['referral_validity_days'] ?? '0') ?>">
                        <p class="text-xs at-muted mt-1">Set to <code>0</code> to keep referral tracking inactive, or e.g. <code>30</code> once approved.</p>
                    </div>
                </div>
                <div class="border-t border-black/10 pt-4 space-y-4">
                    <h4 class="font-bold text-sm">Commission &amp; Payout Rules</h4>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" name="commission_enabled" value="1" class="at-checkbox"<?= ($settings['commission_enabled'] ?? '0') === '1' ? ' checked' : '' ?>>
                            <span>Enable Partner Commissions</span>
                        </label>
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" name="payout_enabled" value="1" class="at-checkbox"<?= ($settings['payout_enabled'] ?? '0') === '1' ? ' checked' : '' ?>>
                            <span>Enable Partner Payout Requests</span>
                        </label>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label class="at-label" for="default_commission_percent">Default Commission (%)</label>
                            <input id="default_commission_percent" type="number" step="0.01" min="0" max="100" name="default_commission_percent" class="at-input at-focusable"
                                   value="<?= Security::escape($settings['default_commission_percent'] ?? '') ?>" placeholder="e.g. 5.00">
                        </div>
                        <div>
                            <label class="at-label" for="commission_holding_days">Holding Period (Days)</label>
                            <input id="commission_holding_days" type="number" min="0" max="90" name="commission_holding_days" class="at-input at-focusable"
                                   value="<?= Security::escape($settings['commission_holding_days'] ?? '7') ?>">
                        </div>
                        <div>
                            <label class="at-label" for="min_withdrawal_inr">Minimum Withdrawal (₹)</label>
                            <input id="min_withdrawal_inr" type="number" step="1" min="1" name="min_withdrawal_inr" class="at-input at-focusable"
                                   value="<?= Security::escape($settings['min_withdrawal_inr'] ?? '200') ?>">
                        </div>
                    </div>
                    <p class="text-xs at-muted">Note: TDS / GST compliance rules must be reviewed and configured with your finance team before enabling live payouts.</p>
                </div>
                <div class="border-t border-black/10 pt-4 space-y-4">
                    <h4 class="font-bold text-sm">Auto-Provisioning &amp; Default Coupon Rules</h4>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" name="auto_coupon_enabled" value="1" class="at-checkbox"<?= ($settings['auto_coupon_enabled'] ?? '1') !== '0' ? ' checked' : '' ?>>
                            <span>Auto-create Draft Coupon on Approval</span>
                        </label>
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" name="auto_referral_enabled" value="1" class="at-checkbox"<?= ($settings['auto_referral_enabled'] ?? '1') !== '0' ? ' checked' : '' ?>>
                            <span>Auto-create Referral Link on Approval</span>
                        </label>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
                        <div>
                            <label class="at-label" for="default_coupon_discount_type">Discount Type</label>
                            <select id="default_coupon_discount_type" name="default_coupon_discount_type" class="at-select at-focusable">
                                <option value="percent"<?= ($settings['default_coupon_discount_type'] ?? 'percent') === 'percent' ? ' selected' : '' ?>>Percentage (%)</option>
                                <option value="fixed"<?= ($settings['default_coupon_discount_type'] ?? '') === 'fixed' ? ' selected' : '' ?>>Fixed (₹)</option>
                            </select>
                        </div>
                        <div>
                            <label class="at-label" for="default_coupon_discount_value">Discount Value</label>
                            <input id="default_coupon_discount_value" type="number" step="0.01" min="0" name="default_coupon_discount_value" class="at-input at-focusable"
                                   value="<?= Security::escape($settings['default_coupon_discount_value'] ?? '') ?>" placeholder="Leave blank until set">
                        </div>
                        <div>
                            <label class="at-label" for="default_coupon_min_cart">Min Order (₹)</label>
                            <input id="default_coupon_min_cart" type="number" step="0.01" min="0" name="default_coupon_min_cart" class="at-input at-focusable"
                                   value="<?= Security::escape($settings['default_coupon_min_cart'] ?? '') ?>">
                        </div>
                        <div>
                            <label class="at-label" for="default_coupon_max_discount">Max Discount (₹)</label>
                            <input id="default_coupon_max_discount" type="number" step="0.01" min="0" name="default_coupon_max_discount" class="at-input at-focusable"
                                   value="<?= Security::escape($settings['default_coupon_max_discount'] ?? '') ?>">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label class="at-label" for="default_coupon_validity_days">Validity (Days, optional)</label>
                            <input id="default_coupon_validity_days" type="number" min="0" name="default_coupon_validity_days" class="at-input at-focusable"
                                   value="<?= Security::escape($settings['default_coupon_validity_days'] ?? '') ?>">
                        </div>
                        <div>
                            <label class="at-label" for="default_coupon_usage_limit">Total Usage Limit</label>
                            <input id="default_coupon_usage_limit" type="number" min="0" name="default_coupon_usage_limit" class="at-input at-focusable"
                                   value="<?= Security::escape($settings['default_coupon_usage_limit'] ?? '') ?>">
                        </div>
                        <div>
                            <label class="at-label" for="default_coupon_per_customer_limit">Per Customer Limit</label>
                            <input id="default_coupon_per_customer_limit" type="number" min="0" name="default_coupon_per_customer_limit" class="at-input at-focusable"
                                   value="<?= Security::escape($settings['default_coupon_per_customer_limit'] ?? '1') ?>">
                        </div>
                    </div>
                </div>
                <div class="pt-2">
                    <button type="submit" class="at-btn at-btn--primary at-focusable"<?= !$tablesReady ? ' disabled' : '' ?>>Save Settings</button>
                </div>
            </div>
        </form>
    </div>

    <div class="space-y-5">
        <div class="at-admin-card">
            <div class="at-admin-card__head"><h3 class="font-bold">Basic Membership Foundation</h3></div>
            <div class="at-admin-card__body text-sm space-y-2">
                <?php if (is_array($basicPlan)): ?>
                    <p>Plan: <strong><?= Security::escape((string) $basicPlan['name']) ?></strong> (<code><?= Security::escape((string) $basicPlan['plan_key']) ?></code>)</p>
                    <p>Type: <strong><?= Security::escape(ucfirst((string) $basicPlan['plan_type'])) ?></strong> (Free to join)</p>
                    <p>Status: <?= !empty($basicPlan['is_enabled']) ? admin_status_badge('active', 'Enabled') : admin_status_badge('disabled', 'Disabled') ?></p>
                <?php else: ?>
                    <p class="at-muted">Basic Plan configuration not found in <code>partner_membership_plans</code>. Please run the Partner Hub database setup.</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="at-admin-card">
            <div class="at-admin-card__head"><h3 class="font-bold">Program Rules Overview</h3></div>
            <div class="at-admin-card__body text-sm space-y-2 at-muted">
                <p><strong>Partner Coupon Rules:</strong> Discount type/value, minimum order, and usage limits.</p>
                <p><strong>Referral Eligibility:</strong> Attribution window and self-referral protection.</p>
                <p><strong>Commission Rules:</strong> Default rate, partner overrides, holding period, and tax/GST review.</p>
                <p><strong>Payout Rules:</strong> Minimum withdrawal threshold and manual settlement workflow.</p>
            </div>
        </div>
    </div>
</div>
<?php
admin_layout_end();
