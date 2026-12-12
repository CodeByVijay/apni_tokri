<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_settings');

$base = url_base() . '/admin/partners';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $postAction = trim((string) ($_POST['settings_action'] ?? 'program'));
    if ($postAction === 'portal_branding') {
        $res = PartnerBrandingService::saveFromRequest($_POST, $_FILES, AdminAuth::id());
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        header('Location: ' . $base . '/settings.php#portalBranding', true, 302);
        exit;
    }
    if ($postAction === 'storefront_visibility') {
        $res = PartnerStorefrontVisibility::saveFromRequest($_POST, AdminAuth::id());
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        header('Location: ' . $base . '/settings.php#storefrontVisibility', true, 302);
        exit;
    }
    if ($postAction === 'auto_reports') {
        $res = PartnerReportService::saveConfig($_POST, AdminAuth::id());
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        header('Location: ' . $base . '/settings.php#autoReports', true, 302);
        exit;
    }
    if ($postAction === 'manual_report') {
        $mCreatorId = (int) ($_POST['manual_creator_id'] ?? 0);
        $mStart = trim((string) ($_POST['manual_start_ist'] ?? ''));
        $mEnd = trim((string) ($_POST['manual_end_ist'] ?? ''));
        if (!empty($_POST['download_csv'])) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $mStart) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $mEnd) !== 1 || $mStart > $mEnd || $mCreatorId <= 0) {
                admin_flash_set('Select a valid partner and IST date range for CSV download.', 'error');
                header('Location: ' . $base . '/settings.php#manualReports', true, 302);
                exit;
            }
            $att = PartnerReportService::buildCsvAttachment(Database::pdo(), $mCreatorId, $mStart, $mEnd, true);
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $att['filename'] . '"');
            header('Cache-Control: no-store');
            echo $att['content'];
            exit;
        }
        $res = PartnerReportService::enqueueManualReport($mCreatorId, $mStart, $mEnd, AdminAuth::id());
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        header('Location: ' . $base . '/settings.php#manualReports', true, 302);
        exit;
    }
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
            'payout_processing_days' => (string) ($_POST['payout_processing_days'] ?? ''),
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

$portalBrand = PartnerBrandingService::getBranding();
$phPublicBase = PartnerBrandingService::resolvePortalPublicBaseUrl(Database::pdo());
$phHubRoot = PartnerBrandingService::partnerHubRoot();
?>
<div class="at-admin-card mb-6" id="portalBranding">
    <div class="at-admin-card__head"><h3 class="font-bold">Portal Branding (Independent from Main Storefront)</h3></div>
    <form method="post" enctype="multipart/form-data" class="at-admin-card__body space-y-4">
        <?= Csrf::field() ?>
        <input type="hidden" name="settings_action" value="portal_branding">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label class="at-label" for="portal_brand_name">Portal Name</label>
                <input id="portal_brand_name" name="portal_brand_name" class="at-input at-focusable" maxlength="80"
                       value="<?= Security::escape($portalBrand['brand_name']) ?>" placeholder="Partner Hub">
                <p class="text-xs at-muted mt-1">Displayed in Partner Hub headers, navigation, footer, and page titles.</p>
            </div>
            <div>
                <label class="at-label" for="portal_email_use_portal_branding">Use Partner Portal branding in emails</label>
                <select id="portal_email_use_portal_branding" name="portal_email_use_portal_branding" class="at-select at-focusable">
                    <option value="1"<?= !empty($portalBrand['email_use_portal']) ? ' selected' : '' ?>>Yes — Use Partner Portal name &amp; logo</option>
                    <option value="0"<?= empty($portalBrand['email_use_portal']) ? ' selected' : '' ?>>No — Use Main Storefront branding</option>
                </select>
                <p class="text-xs at-muted mt-1">Controls whether partner emails display Partner Portal or Main Storefront branding.</p>
            </div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 border-t border-black/10 pt-4">
            <div>
                <label class="at-label" for="portal_logo">Portal Logo (PNG, JPG, WebP, GIF — max 2MB)</label>
                <input id="portal_logo" type="file" name="portal_logo" accept="image/png,image/jpeg,image/webp,image/gif" class="at-input at-focusable">
                <?php
                $logoRel = ltrim((string) $portalBrand['logo_path'], '/');
                $logoExists = $logoRel !== '' && is_file($phHubRoot . '/' . $logoRel);
                $logoVer = $logoExists ? PartnerBrandingService::assetVersion($logoRel) : '';
                $logoUrl = ($logoExists && $phPublicBase !== '') ? ($phPublicBase . '/' . $logoRel . ($logoVer !== '' ? '?v=' . $logoVer : '')) : '';
                ?>
                <div class="mt-2 flex items-center gap-3" id="portalLogoPreviewWrap">
                    <img id="portalLogoPreviewImg" src="<?= Security::escape($logoUrl) ?>" alt="Portal Logo" style="max-height:36px;width:auto;<?= $logoUrl === '' ? 'display:none;' : '' ?>">
                    <span id="portalLogoEmptyText" class="text-xs at-muted"<?= $logoUrl !== '' ? ' style="display:none;"' : '' ?>>
                        <?= $logoRel !== '' && !$logoExists ? 'Saved logo file not found (' . Security::escape($logoRel) . '). Upload a new logo to restore.' : 'Default Partner Hub emblem is active.' ?>
                    </span>
                    <?php if ($logoRel !== ''): ?>
                        <label class="flex items-center gap-1.5 text-xs text-red-700">
                            <input type="checkbox" name="remove_portal_logo" value="1" class="at-checkbox">
                            <span>Remove custom logo</span>
                        </label>
                    <?php endif; ?>
                </div>
            </div>
            <div>
                <label class="at-label" for="portal_favicon">Portal Favicon (PNG, JPG, WebP, ICO — max 512KB)</label>
                <input id="portal_favicon" type="file" name="portal_favicon" accept="image/png,image/jpeg,image/webp,image/x-icon" class="at-input at-focusable">
                <?php
                $favRel = ltrim((string) $portalBrand['favicon_path'], '/');
                $favExists = $favRel !== '' && is_file($phHubRoot . '/' . $favRel);
                $favVer = $favExists ? PartnerBrandingService::assetVersion($favRel) : '';
                $favUrl = ($favExists && $phPublicBase !== '') ? ($phPublicBase . '/' . $favRel . ($favVer !== '' ? '?v=' . $favVer : '')) : '';
                ?>
                <div class="mt-2 flex items-center gap-3" id="portalFaviconPreviewWrap">
                    <img id="portalFaviconPreviewImg" src="<?= Security::escape($favUrl) ?>" alt="Portal Favicon" style="max-height:24px;width:auto;<?= $favUrl === '' ? 'display:none;' : '' ?>">
                    <span id="portalFaviconEmptyText" class="text-xs at-muted"<?= $favUrl !== '' ? ' style="display:none;"' : '' ?>>
                        <?= $favRel !== '' && !$favExists ? 'Saved favicon file not found (' . Security::escape($favRel) . '). Upload a new favicon to restore.' : 'Default Partner Hub favicon is active.' ?>
                    </span>
                    <?php if ($favRel !== ''): ?>
                        <label class="flex items-center gap-1.5 text-xs text-red-700">
                            <input type="checkbox" name="remove_portal_favicon" value="1" class="at-checkbox">
                            <span>Remove custom favicon</span>
                        </label>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <button type="submit" class="at-btn at-btn--primary at-focusable">Save Branding Settings</button>
    </form>
</div>

<?php $svCfg = PartnerStorefrontVisibility::getConfig(); ?>
<div class="at-admin-card mb-6" id="storefrontVisibility">
    <div class="at-admin-card__head"><h3 class="font-bold">Storefront Visibility (Main Website)</h3></div>
    <form method="post" class="at-admin-card__body space-y-4">
        <?= Csrf::field() ?>
        <input type="hidden" name="settings_action" value="storefront_visibility">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 pb-3 border-b border-black/10">
            <label class="flex items-center gap-2 text-sm font-semibold">
                <input type="checkbox" name="storefront_partner_visible" value="1" class="at-checkbox"<?= !empty($svCfg['enabled']) ? ' checked' : '' ?>>
                <span>Enable Partner Program visibility on the main website</span>
            </label>
            <span class="text-xs at-muted">Master switch overrides all placements below. Disabling only hides storefront links &amp; promo.</span>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label class="at-label" for="sv_partner_hub_base_url">Partner Portal URL (shared with Partner Hub Base URL)</label>
                <input id="sv_partner_hub_base_url" type="url" name="partner_hub_base_url" class="at-input at-focusable" maxlength="255"
                       value="<?= Security::escape((string) $svCfg['partner_hub_base_url']) ?>" placeholder="<?= Security::escape((string) $svCfg['portal_url']) ?>">
                <p class="text-xs at-muted mt-1">Leave blank to auto-resolve locally, or enter your production HTTPS URL.</p>
            </div>
            <div>
                <label class="at-label" for="storefront_partner_nav_title">Navigation Link Title</label>
                <input id="storefront_partner_nav_title" name="storefront_partner_nav_title" class="at-input at-focusable" maxlength="40"
                       value="<?= Security::escape((string) $svCfg['nav_title']) ?>" placeholder="Become a Partner">
            </div>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 border-t border-black/10 pt-4 text-sm">
            <label class="flex items-center gap-2">
                <input type="checkbox" name="storefront_partner_show_desktop_header" value="1" class="at-checkbox"<?= !empty($svCfg['raw_show_desktop_header']) ? ' checked' : '' ?>>
                <span>Desktop Header</span>
            </label>
            <label class="flex items-center gap-2">
                <input type="checkbox" name="storefront_partner_show_mobile_nav" value="1" class="at-checkbox"<?= !empty($svCfg['raw_show_mobile_nav']) ? ' checked' : '' ?>>
                <span>Mobile Menu</span>
            </label>
            <label class="flex items-center gap-2">
                <input type="checkbox" name="storefront_partner_show_homepage" value="1" class="at-checkbox"<?= !empty($svCfg['raw_show_homepage']) ? ' checked' : '' ?>>
                <span>Homepage Section</span>
            </label>
            <label class="flex items-center gap-2">
                <input type="checkbox" name="storefront_partner_show_footer" value="1" class="at-checkbox"<?= !empty($svCfg['raw_show_footer']) ? ' checked' : '' ?>>
                <span>Footer Section</span>
            </label>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 border-t border-black/10 pt-4">
            <div>
                <label class="at-label" for="storefront_partner_footer_title">Footer Section Title</label>
                <input id="storefront_partner_footer_title" name="storefront_partner_footer_title" class="at-input at-focusable" maxlength="40"
                       value="<?= Security::escape((string) $svCfg['footer_title']) ?>" placeholder="Partner Program">
            </div>
            <div>
                <label class="at-label" for="storefront_partner_footer_primary_label">Footer Primary Link Title</label>
                <input id="storefront_partner_footer_primary_label" name="storefront_partner_footer_primary_label" class="at-input at-focusable" maxlength="40"
                       value="<?= Security::escape((string) $svCfg['footer_primary_label']) ?>" placeholder="Become a Partner">
            </div>
            <div>
                <label class="at-label" for="storefront_partner_footer_login_label">Footer Login Link Title</label>
                <input id="storefront_partner_footer_login_label" name="storefront_partner_footer_login_label" class="at-input at-focusable" maxlength="40"
                       value="<?= Security::escape((string) $svCfg['footer_login_label']) ?>" placeholder="Partner Login">
            </div>
        </div>

        <div class="space-y-3 border-t border-black/10 pt-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="at-label" for="storefront_partner_home_heading">Homepage Section Heading</label>
                    <input id="storefront_partner_home_heading" name="storefront_partner_home_heading" class="at-input at-focusable" maxlength="100"
                           value="<?= Security::escape((string) $svCfg['home_heading']) ?>">
                </div>
                <div>
                    <label class="at-label" for="storefront_partner_home_description">Homepage Section Description</label>
                    <input id="storefront_partner_home_description" name="storefront_partner_home_description" class="at-input at-focusable" maxlength="250"
                           value="<?= Security::escape((string) $svCfg['home_description']) ?>">
                </div>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-end">
                <div>
                    <label class="at-label" for="storefront_partner_home_primary_cta">Primary CTA Text</label>
                    <input id="storefront_partner_home_primary_cta" name="storefront_partner_home_primary_cta" class="at-input at-focusable" maxlength="40"
                           value="<?= Security::escape((string) $svCfg['home_primary_cta']) ?>">
                </div>
                <div>
                    <label class="at-label" for="storefront_partner_home_secondary_cta">Secondary CTA Text</label>
                    <input id="storefront_partner_home_secondary_cta" name="storefront_partner_home_secondary_cta" class="at-input at-focusable" maxlength="40"
                           value="<?= Security::escape((string) $svCfg['home_secondary_cta']) ?>">
                </div>
                <div class="pb-2">
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" name="storefront_partner_home_show_secondary" value="1" class="at-checkbox"<?= !empty($svCfg['home_show_secondary']) ? ' checked' : '' ?>>
                        <span>Show Secondary CTA (Partner Login)</span>
                    </label>
                </div>
            </div>
        </div>

        <button type="submit" class="at-btn at-btn--primary at-focusable">Save Storefront Visibility</button>
    </form>
</div>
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
                    <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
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
                        <div>
                            <label class="at-label" for="payout_processing_days">Processing Timeframe (Business Days)</label>
                            <input id="payout_processing_days" name="payout_processing_days" class="at-input at-focusable" maxlength="20"
                                   value="<?= Security::escape($settings['payout_processing_days'] ?? '') ?>" placeholder="e.g. 2-3">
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
$repReady = PartnerReportService::tablesReady();
$repCfg = PartnerReportService::getConfig();
$repFreq = (string) ($repCfg['auto_report_frequency'] ?? 'weekly');
$repNextRun = PartnerReportService::nextScheduledRunDisplay($repCfg);
$repDeliveries = $repReady ? PartnerReportService::listDeliveries(30) : [];
$repDeliveriesError = PartnerReportService::lastDeliveryQueryError();
$activePartnersList = $tablesReady ? PartnerAdminService::searchCreators(['status' => 'active'], 1, 100)['rows'] : [];
$isWeekly = $repFreq === 'weekly';
$isMonthly = $repFreq === 'monthly';
$isCustom = $repFreq === 'custom';
$isIntervalStart = in_array($repFreq, ['biweekly', 'custom'], true);
?>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-5 mt-6" id="autoReports">
    <form method="post" class="at-admin-card" id="autoReportForm">
        <div class="at-admin-card__head"><h3 class="font-bold">Automatic Partner Reports</h3></div>
        <div class="at-admin-card__body space-y-4">
            <?= Csrf::field() ?>
            <input type="hidden" name="settings_action" value="auto_reports">
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" name="auto_report_enabled" value="1" class="at-checkbox"<?= ($repCfg['auto_report_enabled'] ?? '0') === '1' ? ' checked' : '' ?>>
                <span>Enable Automatic Partner Performance Report Emails</span>
            </label>
            <div class="rounded border border-black/10 bg-black/[0.02] px-3 py-2 text-xs">
                <?php if ($repNextRun !== null): ?>
                    <strong>Next Scheduled Report:</strong> <?= Security::escape($repNextRun) ?>
                <?php else: ?>
                    <span class="at-muted">Automatic reports are currently paused. Enable the checkbox above and save to schedule.</span>
                <?php endif; ?>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="at-label" for="auto_report_frequency">Frequency</label>
                    <select id="auto_report_frequency" name="auto_report_frequency" class="at-select at-focusable">
                        <?php foreach (PartnerReportService::FREQUENCIES as $fk => $fl): ?>
                            <option value="<?= Security::escape($fk) ?>"<?= $repFreq === $fk ? ' selected' : '' ?>><?= Security::escape($fl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="at-label" for="auto_report_send_time_ist">Sending Time (IST)</label>
                    <input id="auto_report_send_time_ist" type="time" name="auto_report_send_time_ist" class="at-input at-focusable" required
                           value="<?= Security::escape($repCfg['auto_report_send_time_ist'] ?? '09:00') ?>">
                </div>
            </div>
            <div id="autoReportFreqFields" class="grid grid-cols-1 <?= $isCustom ? 'sm:grid-cols-2 ' : '' ?>gap-4">
                <div data-freq-group="weekly"<?= !$isWeekly ? ' hidden' : '' ?>>
                    <label class="at-label" for="auto_report_weekly_day">Weekly Day</label>
                    <select id="auto_report_weekly_day" name="auto_report_weekly_day" class="at-select at-focusable" data-freq-required="1"<?= $isWeekly ? ' required' : ' disabled' ?>>
                        <?php foreach ([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'] as $dk => $dl): ?>
                            <option value="<?= $dk ?>"<?= (int) ($repCfg['auto_report_weekly_day'] ?? 1) === $dk ? ' selected' : '' ?>><?= Security::escape($dl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div data-freq-group="monthly"<?= !$isMonthly ? ' hidden' : '' ?>>
                    <label class="at-label" for="auto_report_monthly_day">Monthly Date (1–28)</label>
                    <input id="auto_report_monthly_day" type="number" min="1" max="28" name="auto_report_monthly_day" class="at-input at-focusable" data-freq-required="1"<?= $isMonthly ? ' required' : ' disabled' ?>
                           value="<?= Security::escape($repCfg['auto_report_monthly_day'] ?? '1') ?>">
                </div>
                <div data-freq-group="custom"<?= !$isCustom ? ' hidden' : '' ?>>
                    <label class="at-label" for="auto_report_custom_days">Custom Interval (Days)</label>
                    <input id="auto_report_custom_days" type="number" min="1" max="90" name="auto_report_custom_days" class="at-input at-focusable" data-freq-required="1"<?= $isCustom ? ' required' : ' disabled' ?>
                           value="<?= Security::escape($repCfg['auto_report_custom_days'] ?? '14') ?>">
                </div>
                <div data-freq-group="biweekly custom"<?= !$isIntervalStart ? ' hidden' : '' ?>>
                    <label class="at-label" for="auto_report_interval_start_ist">Interval Start Date (IST, optional)</label>
                    <input id="auto_report_interval_start_ist" type="date" name="auto_report_interval_start_ist" class="at-input at-focusable"<?= !$isIntervalStart ? ' disabled' : '' ?>
                           value="<?= Security::escape($repCfg['auto_report_interval_start_ist'] ?? '') ?>">
                    <p class="text-xs at-muted mt-1">Optional. If left blank, the schedule defaults to starting 15 days (or Custom Interval days) before today at the configured Sending Time.</p>
                </div>
            </div>
            <div>
                <label class="at-label" for="auto_report_format">Attachment Format</label>
                <select id="auto_report_format" name="auto_report_format" class="at-select at-focusable">
                    <option value="csv" selected>CSV (Excel-compatible UTF-8 BOM)</option>
                </select>
            </div>
            <div class="space-y-2 text-sm">
                <label class="flex items-center gap-2">
                    <input type="checkbox" name="auto_report_include_commission" value="1" class="at-checkbox"<?= ($repCfg['auto_report_include_commission'] ?? '1') === '1' ? ' checked' : '' ?>>
                    <span>Include Commission Summary (when commissions are enabled)</span>
                </label>
                <label class="flex items-center gap-2">
                    <input type="checkbox" name="auto_report_include_attribution" value="1" class="at-checkbox"<?= ($repCfg['auto_report_include_attribution'] ?? '1') === '1' ? ' checked' : '' ?>>
                    <span>Include Coupon &amp; Referral Performance</span>
                </label>
                <label class="flex items-center gap-2">
                    <input type="checkbox" name="auto_report_skip_empty" value="1" class="at-checkbox"<?= ($repCfg['auto_report_skip_empty'] ?? '1') === '1' ? ' checked' : '' ?>>
                    <span>Skip partners with zero attributed orders in the period</span>
                </label>
            </div>
            <button type="submit" class="at-btn at-btn--primary at-focusable">Save Report Schedule</button>
        </div>
    </form>

    <form method="post" class="at-admin-card" id="manualReports">
        <div class="at-admin-card__head"><h3 class="font-bold">Manual Report Generation &amp; Download</h3></div>
        <div class="at-admin-card__body space-y-4">
            <?= Csrf::field() ?>
            <input type="hidden" name="settings_action" value="manual_report">
            <div>
                <label class="at-label" for="manual_creator_id">Active Partner</label>
                <select id="manual_creator_id" name="manual_creator_id" class="at-select at-focusable" required>
                    <option value="">Select a partner...</option>
                    <?php foreach ($activePartnersList as $ap): ?>
                        <option value="<?= (int) $ap['id'] ?>"><?= Security::escape((string) $ap['full_name']) ?> (<?= Security::escape((string) ($ap['application_ref'] ?? '#' . (int) $ap['id'])) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="at-label" for="manual_start_ist">Start Date (IST)</label>
                    <input id="manual_start_ist" type="date" name="manual_start_ist" class="at-input at-focusable" required value="<?= Security::escape(date('Y-m-d', strtotime('-7 days'))) ?>">
                </div>
                <div>
                    <label class="at-label" for="manual_end_ist">End Date (IST)</label>
                    <input id="manual_end_ist" type="date" name="manual_end_ist" class="at-input at-focusable" required value="<?= Security::escape(date('Y-m-d', strtotime('-1 day'))) ?>">
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="submit" name="download_csv" value="1" class="at-btn at-btn--secondary at-focusable">Download CSV</button>
                <button type="submit" name="send_email" value="1" class="at-btn at-btn--primary at-focusable"<?= !$repReady ? ' disabled' : '' ?>>Queue Report Email</button>
            </div>
            <?php if (!$repReady): ?>
                <p class="text-xs at-muted">Apply migration <code>1.72.0_partner_hub_auto_reports.sql</code> to enable scheduled deliveries and delivery history.</p>
            <?php endif; ?>
        </div>
    </form>
</div>

<?php if ($repReady): ?>
    <div class="at-admin-card mt-5">
        <div class="at-admin-card__head"><h3 class="font-bold">Report Delivery History</h3></div>
        <div class="at-admin-card__body">
            <?php if ($repDeliveriesError !== null): ?>
                <div class="at-alert at-alert--error text-sm"><?= Security::escape($repDeliveriesError) ?></div>
            <?php elseif ($repDeliveries === []): ?>
                <p class="text-sm at-muted">No partner performance reports have been queued yet.</p>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="at-table text-xs">
                        <thead>
                            <tr>
                                <th>Partner</th>
                                <th>Period (IST)</th>
                                <th>Type</th>
                                <th>Orders / Net Sales</th>
                                <th>Scheduled (IST)</th>
                                <th>Status</th>
                                <th>Sent (IST)</th>
                                <th>Failure Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($repDeliveries as $rd):
                                $qSt = (string) ($rd['queue_status'] ?? ($rd['queue_id'] === null ? 'skipped_empty' : 'pending'));
                            ?>
                                <tr>
                                    <td><?= Security::escape((string) $rd['partner_name']) ?> <span class="at-muted">(<?= Security::escape((string) ($rd['application_ref'] ?? '')) ?>)</span></td>
                                    <td><?= Security::escape((string) $rd['period_start_ist']) ?> &rarr; <?= Security::escape((string) $rd['period_end_ist']) ?></td>
                                    <td><?= Security::escape(ucfirst((string) $rd['trigger_type'])) ?></td>
                                    <td><?= (int) $rd['orders_count'] ?> / ₹<?= Security::escape(PartnerReportService::paiseToInr((int) $rd['net_sales_paise'])) ?></td>
                                    <td><?= Security::escape(PartnerAdminService::formatUtcToIst((string) $rd['scheduled_for_utc'])) ?></td>
                                    <td><?= Security::escape(ucwords(str_replace('_', ' ', $qSt))) ?></td>
                                    <td><?= Security::escape(PartnerAdminService::formatUtcToIst(isset($rd['sent_at']) ? (string) $rd['sent_at'] : null)) ?></td>
                                    <td class="text-red-700"><?= Security::escape((string) ($rd['last_error'] ?? '—')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
<script>
(function () {
    var freqSelect = document.getElementById('auto_report_frequency');
    var container = document.getElementById('autoReportFreqFields');
    if (!freqSelect || !container) {
        return;
    }
    var groups = container.querySelectorAll('[data-freq-group]');

    function syncFrequencyFields() {
        var freq = freqSelect.value || 'weekly';
        var visibleCount = 0;
        for (var i = 0; i < groups.length; i++) {
            var group = groups[i];
            var allowed = (group.getAttribute('data-freq-group') || '').split(/\s+/);
            var show = allowed.indexOf(freq) !== -1;
            group.hidden = !show;
            if (show) {
                visibleCount++;
            }
            var controls = group.querySelectorAll('input, select');
            for (var j = 0; j < controls.length; j++) {
                var ctrl = controls[j];
                ctrl.disabled = !show;
                if (ctrl.getAttribute('data-freq-required') === '1') {
                    ctrl.required = show;
                }
            }
        }
        container.classList.toggle('sm:grid-cols-2', visibleCount > 1);
    }

    freqSelect.addEventListener('change', syncFrequencyFields);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', syncFrequencyFields);
    } else {
        syncFrequencyFields();
    }
})();

(function () {
    function bindPreview(inputId, imgId, emptyId) {
        var input = document.getElementById(inputId);
        var img = document.getElementById(imgId);
        var empty = document.getElementById(emptyId);
        if (!input || !img) {
            return;
        }
        input.addEventListener('change', function () {
            var file = input.files && input.files[0];
            if (!file) {
                return;
            }
            if (window.URL && URL.createObjectURL) {
                img.src = URL.createObjectURL(file);
                img.style.display = 'inline-block';
                if (empty) {
                    empty.style.display = 'none';
                }
            }
        });
    }
    bindPreview('portal_logo', 'portalLogoPreviewImg', 'portalLogoEmptyText');
    bindPreview('portal_favicon', 'portalFaviconPreviewImg', 'portalFaviconEmptyText');
})();
</script>
<?php
admin_layout_end();
