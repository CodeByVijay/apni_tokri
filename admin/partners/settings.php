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
        (string) ($_POST['referral_validity_days'] ?? '0')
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
$pageDescription = 'Configure supported Step A registration and support settings. Commercial rules await Step B/C owner approval.';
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
            <div class="at-admin-card__head"><h3 class="font-bold">Supported MVP Settings</h3></div>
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
                    <p class="at-muted">Basic Plan row not found in <code>partner_membership_plans</code>. Apply migration <code>1.66.0_partner_hub_admin_mvp.sql</code>.</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="at-admin-card">
            <div class="at-admin-card__head"><h3 class="font-bold">Pending Owner Approval (Step B &amp; C)</h3></div>
            <div class="at-admin-card__body text-sm space-y-2 at-muted">
                <p><strong>Partner Coupon Rules:</strong> Discount type/value, min cart, usage limits (Step B).</p>
                <p><strong>Referral Eligibility:</strong> Attribution window, self-referral rules (Step B).</p>
                <p><strong>Commission Rules:</strong> Rate, basis, holding period, tax/GST handling (Step C).</p>
                <p><strong>Payout Rules:</strong> Minimum payout threshold, payout schedule, manual settlement workflow (Step C).</p>
            </div>
        </div>
    </div>
</div>
<?php
admin_layout_end();
