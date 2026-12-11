<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_accounts');

$base = url_base() . '/admin/partners';
$creatorId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['creator_id'])) {
    $creatorId = (int) $_POST['creator_id'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    if (isset($_POST['provision_missing_assets'])) {
        if (!Permission::can('partners.coupons.manage') && !Permission::can('partners.accounts.manage')) {
            admin_flash_set('You do not have permission to provision partner assets.', 'error');
        } else {
            $res = PartnerAdminService::provisionMissingAssets($creatorId, AdminAuth::id());
            admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        }
        header('Location: ' . $base . '/view.php?id=' . $creatorId, true, 302);
        exit;
    }
    if (isset($_POST['update_partner_profile'])) {
        if (!Permission::can('partners.account.manage') && !Permission::can('partners.accounts.manage')) {
            admin_flash_set('You do not have permission to edit partner profiles.', 'error');
        } else {
            $res = PartnerAdminService::updatePartnerProfile(
                $creatorId,
                $_POST,
                (string) ($_POST['profile_reason'] ?? ''),
                AdminAuth::id()
            );
            admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        }
        header('Location: ' . $base . '/view.php?id=' . $creatorId, true, 302);
        exit;
    }
    if (isset($_POST['change_partner_contact'])) {
        if (!Permission::can('partners.account.manage') && !Permission::can('partners.accounts.manage')) {
            admin_flash_set('You do not have permission to change partner contact details.', 'error');
        } else {
            $res = PartnerAdminService::adminChangePartnerContact(
                $creatorId,
                (string) ($_POST['new_email'] ?? ''),
                (string) ($_POST['new_mobile'] ?? ''),
                (string) ($_POST['contact_reason'] ?? ''),
                !empty($_POST['contact_verified_confirm']),
                AdminAuth::id()
            );
            admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        }
        header('Location: ' . $base . '/view.php?id=' . $creatorId, true, 302);
        exit;
    }
    if (isset($_POST['generate_partner_reset'])) {
        if (!Permission::can('partners.account.manage') && !Permission::can('partners.accounts.manage')) {
            admin_flash_set('You do not have permission to generate partner password resets.', 'error');
        } else {
            $res = PartnerAdminService::adminGeneratePasswordReset(
                $creatorId,
                (string) ($_POST['reset_reason'] ?? ''),
                AdminAuth::id()
            );
            if ($res['ok'] && !empty($res['reset_url'])) {
                $_SESSION['partner_admin_reset_url_' . $creatorId] = (string) $res['reset_url'];
            }
            admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        }
        header('Location: ' . $base . '/view.php?id=' . $creatorId, true, 302);
        exit;
    }
    if (isset($_POST['delete_partner_account'])) {
        if (!Permission::can('partners.account.delete')) {
            admin_flash_set('You do not have permission to permanently delete partner accounts.', 'error');
            header('Location: ' . $base . '/view.php?id=' . $creatorId, true, 302);
            exit;
        }
        $res = PartnerAdminService::deletePartnerAccount(
            $creatorId,
            (string) ($_POST['confirm_email'] ?? ''),
            (string) ($_POST['delete_reason'] ?? ''),
            AdminAuth::id()
        );
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        if ($res['ok']) {
            header('Location: ' . $base . '/all.php', true, 302);
            exit;
        }
        header('Location: ' . $base . '/view.php?id=' . $creatorId, true, 302);
        exit;
    }
    if (isset($_POST['resend_email_type'])) {
        if (!Permission::can('partners.communications.resend')) {
            admin_flash_set('You do not have permission to resend partner emails.', 'error');
            header('Location: ' . $base . '/view.php?id=' . $creatorId, true, 302);
            exit;
        }
        $res = PartnerAdminService::resendPartnerEmail(
            $creatorId,
            trim((string) $_POST['resend_email_type']),
            AdminAuth::id()
        );
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        header('Location: ' . $base . '/view.php?id=' . $creatorId, true, 302);
        exit;
    }

    $targetStatus = strtolower(trim((string) ($_POST['target_status'] ?? '')));
    $reason = (string) ($_POST['reason'] ?? '');

    $creatorSnapshot = PartnerAdminService::findCreator($creatorId);
    $currentStatus = $creatorSnapshot ? (string) ($creatorSnapshot['status'] ?? '') : '';

    $isReviewAction = ($currentStatus === 'pending' && in_array($targetStatus, ['active', 'rejected'], true));
    $authorized = $isReviewAction
        ? (Permission::can('partners.applications.review') || Permission::can('partners.accounts.manage'))
        : Permission::can('partners.accounts.manage');

    if (!$authorized) {
        admin_flash_set('You do not have permission to perform this status transition.', 'error');
        header('Location: ' . $base . '/view.php?id=' . $creatorId, true, 302);
        exit;
    }

    $res = PartnerAdminService::transitionStatus(
        $creatorId,
        $targetStatus,
        $reason,
        AdminAuth::id()
    );
    admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
    header('Location: ' . $base . '/view.php?id=' . $creatorId, true, 302);
    exit;
}

$tablesReady = PartnerAdminService::tablesReady();
$creator = $tablesReady ? PartnerAdminService::findCreator($creatorId) : null;
$history = $creator ? PartnerAdminService::activityHistory($creatorId) : [];

admin_layout_start(['pageTitle' => 'Partner Hub — Partner Details', 'activeAdminNav' => 'partners_accounts']);
$pageHeading = $creator ? ('Partner #' . (int) $creator['id'] . ' — ' . (string) $creator['full_name']) : 'Partner Details';
$pageDescription = 'Partner profile, Basic membership, coupon/referral readiness, and audited account status management.';
$breadcrumbs = [
    ['label' => 'Partner Management', 'href' => $base . '/index.php'],
    ['label' => 'All Partners', 'href' => $base . '/all.php'],
    ['label' => $creator ? ('#' . (int) $creator['id']) : 'Details'],
];
$pageActionsHtml = '<a href="' . Security::escape($base) . '/all.php" class="at-btn at-btn--secondary at-btn--sm at-focusable">Back to All Partners</a>';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'all';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';
admin_flash_render();

if (!$tablesReady):
    partner_admin_render_schema_notice();
elseif (!$creator):
    echo '<div class="at-alert at-alert--error">Partner account not found.</div>';
else:
    $status = (string) ($creator['status'] ?? '');
    $allowedNext = PartnerAdminService::allowedNextStatuses($status);
    $canManage = Permission::can('partners.accounts.manage');
    $canReview = Permission::can('partners.applications.review');

    $transitionMeta = [
        'active' => [
            'label' => $status === 'suspended' ? 'Reactivate Partner' : 'Approve & Assign Basic Plan',
            'btnClass' => 'at-btn--primary',
            'confirm' => $status === 'suspended'
                ? 'Reactivate this partner account?'
                : 'Approve this partner account and assign the free Basic Plan?',
        ],
        'rejected' => [
            'label' => 'Reject Application',
            'btnClass' => 'at-btn--danger',
            'confirm' => 'Reject this partner application and revoke any reset tokens?',
        ],
        'suspended' => [
            'label' => 'Suspend Partner',
            'btnClass' => 'at-btn--danger',
            'confirm' => 'Suspend this partner? Existing sessions will be invalidated immediately.',
        ],
        'disabled' => [
            'label' => 'Disable Partner',
            'btnClass' => 'at-btn--danger',
            'confirm' => 'Disable this partner account? Existing sessions and reset tokens will be revoked.',
        ],
        'pending' => [
            'label' => 'Return for Re-review',
            'btnClass' => 'at-btn--secondary',
            'confirm' => 'Return this partner account to Pending for re-review?',
        ],
    ];
?>
<div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
    <div class="lg:col-span-2 space-y-5">
        <div class="at-admin-card">
            <div class="at-admin-card__head flex items-center justify-between gap-2">
                <h3 class="font-bold">Partner Profile</h3>
                <?= admin_status_badge($status, PartnerAdminService::statusLabel($status)) ?>
            </div>
            <div class="at-admin-card__body grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                <div><span class="at-muted block text-xs">Partner ID</span><strong>#<?= (int) $creator['id'] ?></strong></div>
                <div><span class="at-muted block text-xs">Application Reference</span><strong class="font-mono"><?= Security::escape(PartnerAdminService::formatAppRef((int) $creator['id'], isset($creator['application_ref']) ? (string) $creator['application_ref'] : null)) ?></strong></div>
                <div><span class="at-muted block text-xs">Full Name</span><strong><?= Security::escape((string) $creator['full_name']) ?></strong></div>
                <div><span class="at-muted block text-xs">Email</span><strong><?= Security::escape((string) $creator['email']) ?></strong></div>
                <div><span class="at-muted block text-xs">Mobile</span><strong><?= Security::escape((string) $creator['mobile']) ?></strong></div>
                <div><span class="at-muted block text-xs">Category</span><strong><?= Security::escape(PartnerAdminService::categoryLabel((string) $creator['category'])) ?></strong></div>
                <div><span class="at-muted block text-xs">City</span><strong><?= Security::escape((string) $creator['city']) ?></strong></div>
                <div><span class="at-muted block text-xs">Instagram</span><strong><?= Security::escape((string) ($creator['instagram'] !== '' ? $creator['instagram'] : '—')) ?></strong></div>
                <div><span class="at-muted block text-xs">YouTube</span><strong><?= Security::escape((string) ($creator['youtube'] !== '' ? $creator['youtube'] : '—')) ?></strong></div>
                <div class="sm:col-span-2"><span class="at-muted block text-xs">Social Details</span><strong><?= Security::escape((string) ($creator['social_details'] !== '' ? $creator['social_details'] : '—')) ?></strong></div>
                <div><span class="at-muted block text-xs">Content Language</span><strong><?= Security::escape(strtoupper((string) ($creator['content_language'] ?? 'en'))) ?></strong></div>
                <div><span class="at-muted block text-xs">Email Notifications</span><strong><?= !empty($creator['email_notifications']) ? 'Enabled' : 'Disabled' ?></strong></div>
                <div><span class="at-muted block text-xs">Registered (IST)</span><strong><?= Security::escape(PartnerAdminService::formatUtcToIst((string) $creator['created_at'])) ?></strong></div>
                <div><span class="at-muted block text-xs">Approved At (IST)</span><strong><?= Security::escape(PartnerAdminService::formatUtcToIst(isset($creator['approved_at']) ? (string) $creator['approved_at'] : null)) ?></strong></div>
                <div><span class="at-muted block text-xs">Status Updated (IST)</span><strong><?= Security::escape(PartnerAdminService::formatUtcToIst((string) $creator['status_updated_at'])) ?></strong></div>
                <div><span class="at-muted block text-xs">Terms Version</span><strong><?= Security::escape((string) $creator['terms_version']) ?></strong></div>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div class="at-admin-card">
                <div class="at-admin-card__head"><h3 class="font-bold">Basic Membership</h3></div>
                <div class="at-admin-card__body text-sm space-y-1">
                    <?php if (!empty($creator['plan_name'])): ?>
                        <p><strong><?= Security::escape((string) $creator['plan_name']) ?></strong></p>
                        <p class="at-muted">Type: <?= Security::escape(ucfirst((string) $creator['plan_type'])) ?></p>
                        <p class="at-muted">Started: <?= Security::escape(PartnerAdminService::formatUtcToIst(isset($creator['membership_starts_at']) ? (string) $creator['membership_starts_at'] : null)) ?></p>
                        <p class="at-muted">Ends: <?= Security::escape(PartnerAdminService::formatUtcToIst(isset($creator['membership_ends_at']) ? (string) $creator['membership_ends_at'] : null)) ?></p>
                    <?php else: ?>
                        <p class="at-muted">No membership assigned yet. Free Basic Plan is assigned on approval.</p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="at-admin-card">
                <div class="at-admin-card__head"><h3 class="font-bold">Assigned Coupon</h3></div>
                <div class="at-admin-card__body text-sm space-y-1">
                    <?php if (!empty($creator['coupon_code'])): ?>
                        <p><strong class="font-mono"><?= Security::escape((string) $creator['coupon_code']) ?></strong></p>
                        <p class="at-muted">Coupon Status: <?= !empty($creator['coupon_is_active']) ? 'Active' : 'Inactive' ?></p>
                        <p class="at-muted">Assigned: <?= Security::escape(PartnerAdminService::formatUtcToIst((string) ($creator['coupon_assigned_at'] ?? ''))) ?></p>
                    <?php else: ?>
                        <p class="at-muted">No personal coupon assigned.</p>
                    <?php endif; ?>
                    <?php if (Permission::can('partners.coupons.view')): ?>
                        <p class="pt-1"><a class="underline text-xs" href="<?= Security::escape($base) ?>/coupons-referrals.php?manage=<?= (int) $creator['id'] ?>">Manage Coupon &amp; Referral &rarr;</a></p>
                    <?php endif; ?>
                    <?php if ($status === 'active' && (empty($creator['coupon_code']) || empty($creator['referral_code'])) && (Permission::can('partners.coupons.manage') || Permission::can('partners.accounts.manage'))): ?>
                        <form method="post" class="pt-2">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="provision_missing_assets" value="1">
                            <button type="submit" class="at-btn at-btn--secondary at-btn--sm at-focusable">Provision Missing Assets</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
            <div class="at-admin-card">
                <div class="at-admin-card__head"><h3 class="font-bold">Assigned Referral</h3></div>
                <div class="at-admin-card__body text-sm space-y-1">
                    <?php if (!empty($creator['referral_code'])): ?>
                        <p><strong class="font-mono"><?= Security::escape((string) $creator['referral_code']) ?></strong></p>
                        <p class="text-xs at-muted break-all"><?= Security::escape((string) ($creator['referral_url'] ?? '')) ?></p>
                    <?php else: ?>
                        <p class="at-muted">No active referral link.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="at-admin-card">
            <div class="at-admin-card__head flex flex-wrap items-center justify-between gap-2">
                <h3 class="font-bold">Partner Performance &amp; Growth</h3>
                <?php
                $pRangeParsed = PartnerReportRange::fromRequest($_GET, 'lifetime');
                $pRange = $pRangeParsed['ok'] ? $pRangeParsed['range'] : PartnerReportRange::fromRequest(['preset' => 'lifetime'])['range'];
                $perf = PartnerPerformanceService::tablesReady() ? PartnerPerformanceService::individualPartnerPerformance((int) $creator['id'], $pRange) : null;
                ?>
                <form method="get" class="flex flex-wrap gap-2 items-center">
                    <input type="hidden" name="id" value="<?= (int) $creator['id'] ?>">
                    <select name="preset" class="at-select text-xs py-1 px-2 at-focusable" onchange="this.form.submit()">
                        <?php foreach (PartnerReportRange::PRESET_LABELS as $pk => $pl): ?>
                            <option value="<?= Security::escape($pk) ?>"<?= ($pRange['preset'] ?? '') === $pk ? ' selected' : '' ?>><?= Security::escape($pl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
            <div class="at-admin-card__body space-y-5 text-sm">
                <?php if ($perf === null): ?>
                    <p class="at-muted">Performance reporting is unavailable until partner tables are installed.</p>
                <?php else:
                    $po = $perf['orders'];
                    $bal = $perf['balances'];
                    $gr = $perf['growth'];
                    $origComm = (int) ($po['orig_commission_paise'] ?? 0);
                    $revComm = (int) ($po['reversed_commission_paise'] ?? 0);
                    $netComm = max(0, $origComm - $revComm);

                    $memDays = '—';
                    if (!empty($creator['membership_starts_at'])) {
                        try {
                            $ms = new DateTimeImmutable((string) $creator['membership_starts_at'], new DateTimeZone('UTC'));
                            $memDays = (string) $ms->diff(new DateTimeImmutable('now', new DateTimeZone('UTC')))->days . ' days';
                        } catch (Throwable $e) {
                        }
                    }
                    $daysSinceLast = '—';
                    if (!empty($gr['lifetime_last_completed'])) {
                        try {
                            $lc = new DateTimeImmutable((string) $gr['lifetime_last_completed'], new DateTimeZone('Asia/Kolkata'));
                            $daysSinceLast = (string) $lc->diff(new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->days . ' days';
                        } catch (Throwable $e) {
                        }
                    }
                ?>
                    <div>
                        <h4 class="font-bold text-xs uppercase tracking-wide at-muted mb-2">Order Performance (<?= Security::escape((string) $pRange['label']) ?>)</h4>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                            <div><span class="at-muted block text-xs">Attributed Orders</span><strong><?= (int) ($po['total_orders'] ?? 0) ?></strong></div>
                            <div><span class="at-muted block text-xs">Paid Orders</span><strong><?= (int) ($po['paid_orders'] ?? 0) ?></strong></div>
                            <div><span class="at-muted block text-xs">Completed</span><strong><?= (int) ($po['completed_orders'] ?? 0) ?></strong></div>
                            <div><span class="at-muted block text-xs">In Progress</span><strong><?= (int) ($po['in_progress_orders'] ?? 0) ?></strong></div>
                            <div><span class="at-muted block text-xs">Cancelled</span><strong><?= (int) ($po['cancelled_orders'] ?? 0) ?></strong></div>
                            <div><span class="at-muted block text-xs">Full / Partial Refunds</span><strong><?= (int) ($po['full_refund_orders'] ?? 0) ?> / <?= (int) ($po['partial_refund_orders'] ?? 0) ?></strong></div>
                            <div><span class="at-muted block text-xs">Completion Rate</span><strong><?= number_format((float) $perf['completion_rate'], 1) ?>%</strong></div>
                            <div><span class="at-muted block text-xs">Coupon / Referral</span><strong><?= (int) ($po['coupon_orders'] ?? 0) ?> / <?= (int) ($po['referral_orders'] ?? 0) ?></strong></div>
                        </div>
                    </div>

                    <div class="border-t border-black/10 pt-4">
                        <h4 class="font-bold text-xs uppercase tracking-wide at-muted mb-2">Sales Performance (<?= Security::escape((string) $pRange['label']) ?>)</h4>
                        <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
                            <div><span class="at-muted block text-xs">Gross Sales</span><strong>₹<?= PartnerCommissionService::paiseToInr((int) ($po['gross_sales_paise'] ?? 0)) ?></strong></div>
                            <div><span class="at-muted block text-xs">Discounts</span><strong>₹<?= PartnerCommissionService::paiseToInr((int) ($po['discounts_paise'] ?? 0)) ?></strong></div>
                            <div><span class="at-muted block text-xs">Eligible Refunds</span><strong>₹<?= PartnerCommissionService::paiseToInr((int) ($po['refunded_eligible_paise'] ?? 0)) ?></strong></div>
                            <div><span class="at-muted block text-xs">Net Eligible Sales</span><strong>₹<?= PartnerCommissionService::paiseToInr((int) $perf['net_sales_paise']) ?></strong></div>
                            <div><span class="at-muted block text-xs">Avg Completed Order</span><strong>₹<?= PartnerCommissionService::paiseToInr((int) $perf['aov_paise']) ?></strong></div>
                        </div>
                    </div>

                    <div class="border-t border-black/10 pt-4">
                        <h4 class="font-bold text-xs uppercase tracking-wide at-muted mb-2">Commission &amp; Current Balances</h4>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                            <div><span class="at-muted block text-xs">Original Commission</span><strong>₹<?= PartnerCommissionService::paiseToInr($origComm) ?></strong></div>
                            <div><span class="at-muted block text-xs">Reversed</span><strong>₹<?= PartnerCommissionService::paiseToInr($revComm) ?></strong></div>
                            <div><span class="at-muted block text-xs">Net Earned (Period)</span><strong>₹<?= PartnerCommissionService::paiseToInr($netComm) ?></strong></div>
                            <div><span class="at-muted block text-xs">Current Rate</span><strong><?= Security::escape((string) $perf['rate_info']) ?></strong></div>
                            <div><span class="at-muted block text-xs">Pending (Current)</span><strong>₹<?= PartnerCommissionService::paiseToInr((int) $bal['pending_paise']) ?></strong></div>
                            <div><span class="at-muted block text-xs">On Hold (Current)</span><strong>₹<?= PartnerCommissionService::paiseToInr((int) $bal['on_hold_paise']) ?></strong></div>
                            <div><span class="at-muted block text-xs">Available (Current)</span><strong>₹<?= PartnerCommissionService::paiseToInr((int) $bal['available_paise']) ?></strong></div>
                            <div><span class="at-muted block text-xs">Reserved / Paid</span><strong>₹<?= PartnerCommissionService::paiseToInr((int) $bal['reserved_paise']) ?> / ₹<?= PartnerCommissionService::paiseToInr((int) $bal['paid_paise']) ?></strong></div>
                            <div><span class="at-muted block text-xs">Withdrawal Requests</span><strong><?= (int) $perf['withdrawal_requests_count'] ?></strong></div>
                            <div><span class="at-muted block text-xs">Outstanding Deficit</span><strong>₹<?= PartnerCommissionService::paiseToInr((int) $bal['adjustments_paise']) ?></strong></div>
                        </div>
                    </div>

                    <div class="border-t border-black/10 pt-4">
                        <h4 class="font-bold text-xs uppercase tracking-wide at-muted mb-2">Partner Growth &amp; Activity</h4>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                            <div><span class="at-muted block text-xs">Membership Duration</span><strong><?= Security::escape($memDays) ?></strong></div>
                            <div><span class="at-muted block text-xs">Last Completed Order</span><strong><?= Security::escape((string) ($gr['lifetime_last_completed'] ?? '—')) ?></strong></div>
                            <div><span class="at-muted block text-xs">Days Since Last Order</span><strong><?= Security::escape($daysSinceLast) ?></strong></div>
                            <div><span class="at-muted block text-xs">Completed (30 / 60 / 90d)</span><strong><?= (int) ($gr['comp_30'] ?? 0) ?> / <?= (int) ($gr['comp_60'] ?? 0) ?> / <?= (int) ($gr['comp_90'] ?? 0) ?></strong></div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="at-admin-card">
            <div class="at-admin-card__head"><h3 class="font-bold">Partner Communications</h3></div>
            <div class="at-admin-card__body space-y-4">
                <?php
                $commHistory = PartnerAdminService::communicationHistory((int) $creator['id'], 25);
                $emailCtx = class_exists('PartnerEmailRenderer') ? PartnerEmailRenderer::buildContextForCreator(Database::pdo(), (int) $creator['id']) : [];
                $hasValidCoupon = !empty($emailCtx['coupon_is_active']) && trim((string) ($emailCtx['coupon_code'] ?? '')) !== '';
                $hasValidRef = !empty($emailCtx['referral_active']) && trim((string) ($emailCtx['referral_url'] ?? '')) !== '';
                $canResend = Permission::can('partners.communications.resend');
                $isActivePartner = ($status === 'active');

                $lastWelcome = null;
                $lastCouponEmail = null;
                foreach ($commHistory as $ch) {
                    if ($lastWelcome === null && ($ch['event_type'] ?? '') === PartnerEmailRenderer::EVENT_APPROVED) {
                        $lastWelcome = $ch;
                    }
                    if ($lastCouponEmail === null && ($ch['event_type'] ?? '') === PartnerEmailRenderer::EVENT_COUPON_READY) {
                        $lastCouponEmail = $ch;
                    }
                }
                ?>
                <?php if ($canResend): ?>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div class="border border-black/10 rounded-lg p-3 space-y-2">
                            <div class="flex items-center gap-2 font-bold text-sm"><?= at_icon('mail', 'w-4 h-4') ?> <span>Resend Welcome Email</span></div>
                            <p class="text-xs at-muted">Sends the partnership welcome email with latest valid coupon &amp; referral details without altering approval date or status.</p>
                            <?php if ($lastWelcome): ?>
                                <p class="text-xs at-muted">Last queued: <?= Security::escape((string) $lastWelcome['created_at']) ?> · Status: <strong><?= Security::escape(ucfirst((string) $lastWelcome['status'])) ?></strong></p>
                            <?php endif; ?>
                            <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable"
                                    <?= !$isActivePartner ? 'disabled' : '' ?>
                                    onclick="phOpenResendModal('welcome', 'Resend Welcome Email', <?= Security::escape(json_encode((string) $creator['email'])) ?>)">
                                Resend Welcome Email
                            </button>
                            <?php if (!$isActivePartner): ?>
                                <p class="text-xs at-muted">Available for active, approved partners only.</p>
                            <?php endif; ?>
                        </div>

                        <div class="border border-black/10 rounded-lg p-3 space-y-2">
                            <div class="flex items-center gap-2 font-bold text-sm"><?= at_icon('mail', 'w-4 h-4') ?> <span>Resend Coupon &amp; Referral Details</span></div>
                            <p class="text-xs at-muted">Sends current active, non-expired coupon and/or active referral link details without regenerating codes.</p>
                            <?php if ($lastCouponEmail): ?>
                                <p class="text-xs at-muted">Last queued: <?= Security::escape((string) $lastCouponEmail['created_at']) ?> · Status: <strong><?= Security::escape(ucfirst((string) $lastCouponEmail['status'])) ?></strong></p>
                            <?php endif; ?>
                            <button type="button" class="at-btn at-btn--secondary at-btn--sm at-focusable"
                                    <?= (!$isActivePartner || (!$hasValidCoupon && !$hasValidRef)) ? 'disabled' : '' ?>
                                    onclick="phOpenResendModal('coupon_referral', 'Resend Coupon &amp; Referral Details', <?= Security::escape(json_encode((string) $creator['email'])) ?>)">
                                Resend Coupon &amp; Referral Details
                            </button>
                            <?php if (!$isActivePartner): ?>
                                <p class="text-xs at-muted">Available for active partners only.</p>
                            <?php elseif (!$hasValidCoupon && !$hasValidRef): ?>
                                <p class="text-xs at-muted">Disabled: partner has no active, non-expired coupon or active referral link.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div>
                    <h4 class="font-bold text-sm mb-2">Email Communication History</h4>
                    <?php if ($commHistory === []): ?>
                        <p class="text-sm at-muted">No partner emails queued yet.</p>
                    <?php else: ?>
                        <div class="at-admin-table-wrap">
                            <table class="at-admin-table">
                                <thead>
                                    <tr>
                                        <th>Email Type</th>
                                        <th>Recipient</th>
                                        <th>Source</th>
                                        <th>Requested</th>
                                        <th>Status</th>
                                        <th>Sent</th>
                                        <th>Notes</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $typeLabels = [
                                        PartnerEmailRenderer::EVENT_REGISTRATION => 'Registration Confirmation',
                                        PartnerEmailRenderer::EVENT_APPROVED => 'Welcome Email',
                                        PartnerEmailRenderer::EVENT_COUPON_READY => 'Coupon & Referral Details',
                                    ];
                                    $statusLabels = ['pending' => 'Queued', 'processing' => 'Processing', 'sent' => 'Sent', 'failed' => 'Failed', 'cancelled' => 'Cancelled'];
                                    foreach ($commHistory as $ch):
                                        $pJson = json_decode((string) ($ch['payload_json'] ?? '{}'), true);
                                        $isManual = !empty($pJson['manual_resend']);
                                        $reqBy = trim((string) ($pJson['requested_by_admin_name'] ?? ''));
                                        $srcText = $isManual ? ('Manual Resend' . ($reqBy !== '' ? ' (' . $reqBy . ')' : '')) : 'Automatic';
                                        $stRaw = (string) ($ch['status'] ?? 'pending');
                                    ?>
                                        <tr>
                                            <td><?= Security::escape($typeLabels[(string) ($ch['event_type'] ?? '')] ?? (string) ($ch['event_type'] ?? '')) ?></td>
                                            <td><?= Security::escape((string) ($ch['recipient'] ?? '')) ?></td>
                                            <td><?= Security::escape($srcText) ?></td>
                                            <td class="text-xs"><?= Security::escape((string) ($ch['created_at'] ?? '—')) ?></td>
                                            <td><?= admin_status_badge($stRaw, $statusLabels[$stRaw] ?? ucfirst($stRaw)) ?></td>
                                            <td class="text-xs"><?= Security::escape((string) ($ch['sent_at'] ?? '—')) ?></td>
                                            <td class="text-xs at-muted"><?= Security::escape((string) ($ch['error_message'] ?? '—')) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <dialog id="phResendModal" class="rounded-xl p-0 border border-black/15 shadow-xl max-w-md w-full">
            <form method="post" class="p-5 space-y-4" onsubmit="var b=this.querySelector('button[type=submit]');b.disabled=true;b.textContent='Queueing...';">
                <?= Csrf::field() ?>
                <input type="hidden" name="creator_id" value="<?= (int) $creator['id'] ?>">
                <input type="hidden" name="resend_email_type" id="phResendType" value="">
                <h3 class="font-bold text-base" id="phResendTitle">Confirm Email Resend</h3>
                <p class="text-sm at-muted">This will queue the email for delivery via the notification worker to <strong id="phResendRecipient"></strong>.</p>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" class="at-btn at-btn--ghost at-btn--sm" onclick="document.getElementById('phResendModal').close()">Cancel</button>
                    <button type="submit" class="at-btn at-btn--primary at-btn--sm">Queue Email</button>
                </div>
            </form>
        </dialog>
        <script>
        function phOpenResendModal(type, title, recipient) {
            document.getElementById('phResendType').value = type;
            document.getElementById('phResendTitle').textContent = title;
            document.getElementById('phResendRecipient').textContent = recipient;
            document.getElementById('phResendModal').showModal();
        }
        </script>

        <div class="at-admin-card">
            <div class="at-admin-card__head"><h3 class="font-bold">Administrative Activity History</h3></div>
            <div class="at-admin-card__body">
                <?php if ($history === []): ?>
                    <p class="text-sm at-muted">No administrative actions recorded for this partner yet.</p>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($history as $item):
                            $payload = $item['payload'] ?? [];
                            $beforeSt = (string) ($payload['before']['status'] ?? '');
                            $afterSt = (string) ($payload['after']['status'] ?? '');
                            $reason = (string) ($payload['reason'] ?? '');
                            $actor = trim((string) ($item['admin_name'] ?? ''));
                            if ($actor === '') {
                                $actor = (string) ($item['admin_email'] ?? ('Admin #' . (int) ($item['admin_user_id'] ?? 0)));
                            }
                        ?>
                            <div class="border-b border-black/10 pb-3 last:border-b-0 last:pb-0 text-sm">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <strong><?= Security::escape((string) $item['action']) ?></strong>
                                    <span class="text-xs at-muted"><?= Security::escape((string) ($item['created_at'] ?? '')) ?></span>
                                </div>
                                <p class="text-xs at-muted mt-1">Actor: <?= Security::escape($actor) ?></p>
                                <?php if ($beforeSt !== '' || $afterSt !== ''): ?>
                                    <p class="mt-1">Transition: <code><?= Security::escape($beforeSt) ?></code> &rarr; <code><?= Security::escape($afterSt) ?></code></p>
                                <?php endif; ?>
                                <?php if (!empty($payload['membership_assigned'])): ?>
                                    <p class="mt-1 text-xs at-muted">Membership assigned: <code><?= Security::escape((string) $payload['membership_assigned']) ?></code></p>
                                <?php endif; ?>
                                <?php if ($reason !== ''): ?>
                                    <p class="mt-1">Reason: <?= Security::escape($reason) ?></p>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="space-y-5">
        <div class="at-admin-card">
            <div class="at-admin-card__head"><h3 class="font-bold">Account Status Actions</h3></div>
            <div class="at-admin-card__body">
                <?php
                $visibleActions = [];
                foreach ($allowedNext as $nextSt) {
                    $isPendingReview = ($status === 'pending' && in_array($nextSt, ['active', 'rejected'], true));
                    if (($isPendingReview && ($canReview || $canManage)) || (!$isPendingReview && $canManage)) {
                        $visibleActions[] = $nextSt;
                    }
                }
                ?>
                <?php if ($visibleActions === []): ?>
                    <p class="text-sm at-muted">No status transitions are permitted for your role on this account.</p>
                <?php else: ?>
                    <p class="text-xs at-muted mb-3">All status changes increment <code>auth_version</code>, invalidate active Partner Hub sessions, and revoke password reset tokens when access is revoked.</p>
                    <form method="post" class="space-y-4">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="creator_id" value="<?= (int) $creator['id'] ?>">
                        <div>
                            <label class="at-label" for="reason">Administrative Reason <span class="text-red-600">*</span></label>
                            <textarea id="reason" name="reason" rows="3" required minlength="3" maxlength="500" class="at-input at-focusable" placeholder="Private administrative reason for audit log"></textarea>
                        </div>
                        <div class="flex flex-col gap-2">
                            <?php foreach ($visibleActions as $nextSt):
                                $meta = $transitionMeta[$nextSt] ?? ['label' => PartnerAdminService::statusLabel($nextSt), 'btnClass' => 'at-btn--secondary', 'confirm' => 'Confirm status change?'];
                            ?>
                                <button type="submit" name="target_status" value="<?= Security::escape($nextSt) ?>"
                                        class="at-btn <?= Security::escape($meta['btnClass']) ?> at-focusable"
                                        onclick="return confirm(<?= Security::escape(json_encode($meta['confirm'])) ?>);">
                                    <?= Security::escape($meta['label']) ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <?php
        $canAccountManage = Permission::can('partners.account.manage') || Permission::can('partners.accounts.manage');
        $canAccountDelete = Permission::can('partners.account.delete');
        $generatedResetUrl = '';
        $resetFlashKey = 'partner_admin_reset_url_' . (int) $creator['id'];
        if (!empty($_SESSION[$resetFlashKey])) {
            $generatedResetUrl = (string) $_SESSION[$resetFlashKey];
            unset($_SESSION[$resetFlashKey]);
        }
        $delEligibility = PartnerAdminService::checkDeletionEligibility((int) $creator['id']);
        ?>

        <?php if ($canAccountManage): ?>
            <div class="at-admin-card">
                <div class="at-admin-card__head"><h3 class="font-bold">Edit Partner Profile</h3></div>
                <div class="at-admin-card__body">
                    <form method="post" class="space-y-3">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="creator_id" value="<?= (int) $creator['id'] ?>">
                        <input type="hidden" name="update_partner_profile" value="1">
                        <div>
                            <label class="at-label" for="edit_full_name">Full Name</label>
                            <input id="edit_full_name" name="full_name" class="at-input at-focusable" required maxlength="120" value="<?= Security::escape((string) ($creator['full_name'] ?? '')) ?>">
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="at-label" for="edit_category">Category</label>
                                <input id="edit_category" name="category" class="at-input at-focusable" required maxlength="40" value="<?= Security::escape((string) ($creator['category'] ?? '')) ?>">
                            </div>
                            <div>
                                <label class="at-label" for="edit_city">City</label>
                                <input id="edit_city" name="city" class="at-input at-focusable" required maxlength="80" value="<?= Security::escape((string) ($creator['city'] ?? '')) ?>">
                            </div>
                        </div>
                        <div>
                            <label class="at-label" for="edit_social">Social Media Profile</label>
                            <input id="edit_social" name="social_details" class="at-input at-focusable" maxlength="255" value="<?= Security::escape((string) ($creator['social_details'] ?? '')) ?>">
                        </div>
                        <div>
                            <label class="at-label" for="profile_reason">Audit Reason <span class="text-red-600">*</span></label>
                            <input id="profile_reason" name="profile_reason" class="at-input at-focusable" required minlength="3" maxlength="300" placeholder="Reason for profile edit">
                        </div>
                        <button type="submit" class="at-btn at-btn--secondary at-focusable w-full">Save Profile Changes</button>
                    </form>
                </div>
            </div>

            <div class="at-admin-card">
                <div class="at-admin-card__head"><h3 class="font-bold">Contact &amp; Recovery</h3></div>
                <div class="at-admin-card__body space-y-4">
                    <form method="post" class="space-y-3">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="creator_id" value="<?= (int) $creator['id'] ?>">
                        <input type="hidden" name="change_partner_contact" value="1">
                        <div>
                            <label class="at-label" for="new_email">Registered Email</label>
                            <input id="new_email" type="email" name="new_email" class="at-input at-focusable" required maxlength="254" value="<?= Security::escape((string) ($creator['email'] ?? '')) ?>">
                        </div>
                        <div>
                            <label class="at-label" for="new_mobile">Registered Mobile</label>
                            <input id="new_mobile" name="new_mobile" class="at-input at-focusable" required maxlength="16" value="<?= Security::escape((string) ($creator['mobile'] ?? '')) ?>">
                        </div>
                        <label class="flex items-start gap-2 text-xs">
                            <input type="checkbox" name="contact_verified_confirm" value="1" class="at-checkbox mt-0.5" required>
                            <span>I confirm the partner's identity and ownership of the new email/mobile have been verified.</span>
                        </label>
                        <div>
                            <label class="at-label" for="contact_reason">Audit Reason <span class="text-red-600">*</span></label>
                            <input id="contact_reason" name="contact_reason" class="at-input at-focusable" required minlength="3" maxlength="300" placeholder="Verification ticket / reason">
                        </div>
                        <button type="submit" class="at-btn at-btn--secondary at-focusable w-full" onclick="return confirm('Update registered contact details and revoke active sessions?');">Update Contact Details</button>
                    </form>

                    <div class="border-t border-black/10 pt-3">
                        <p class="text-xs font-semibold mb-2">Account Recovery — Password Reset Link</p>
                        <?php if ($generatedResetUrl !== ''): ?>
                            <div class="at-alert at-alert--success mb-2 text-xs break-all">
                                <strong>One-Time Reset Link (60 min):</strong><br>
                                <code><?= Security::escape($generatedResetUrl) ?></code>
                            </div>
                        <?php endif; ?>
                        <form method="post" class="space-y-2">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="creator_id" value="<?= (int) $creator['id'] ?>">
                            <input type="hidden" name="generate_partner_reset" value="1">
                            <input name="reset_reason" class="at-input at-focusable text-xs" required minlength="3" maxlength="300" placeholder="Reason for password reset link">
                            <button type="submit" class="at-btn at-btn--secondary at-btn--sm at-focusable w-full" onclick="return confirm('Generate a new one-time password reset link and invalidate previous reset tokens?');">Generate Password Reset Link</button>
                        </form>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($canAccountDelete): ?>
            <div class="at-admin-card border-red-200">
                <div class="at-admin-card__head"><h3 class="font-bold text-red-700">Permanent Account Deletion</h3></div>
                <div class="at-admin-card__body space-y-3 text-sm">
                    <?php if (!$delEligibility['eligible']): ?>
                        <p class="text-xs at-muted">
                            Permanent deletion is <strong>blocked</strong> because this partner has retained records:
                            <strong><?= Security::escape(implode(', ', $delEligibility['reasons'])) ?></strong>.
                            Use <strong>Disable Account</strong> above to revoke access while preserving financial history.
                        </p>
                    <?php else: ?>
                        <p class="text-xs at-muted">This partner has no attributed orders, commissions, ledger entries, or payout requests. Deletion permanently removes their account, sessions, referral links, and unused personal coupons while preserving audit logs.</p>
                        <form method="post" class="space-y-3">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="creator_id" value="<?= (int) $creator['id'] ?>">
                            <input type="hidden" name="delete_partner_account" value="1">
                            <div>
                                <label class="at-label" for="confirm_email">Type Partner Email to Confirm</label>
                                <input id="confirm_email" name="confirm_email" class="at-input at-focusable" required placeholder="<?= Security::escape((string) ($creator['email'] ?? '')) ?>">
                            </div>
                            <div>
                                <label class="at-label" for="delete_reason">Deletion Reason <span class="text-red-600">*</span></label>
                                <input id="delete_reason" name="delete_reason" class="at-input at-focusable" required minlength="5" maxlength="300" placeholder="Mandatory audit reason">
                            </div>
                            <button type="submit" class="at-btn at-btn--danger at-focusable w-full" onclick="return confirm('Permanently delete this partner account? This action cannot be undone.');">Permanently Delete Partner</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php
endif;
admin_layout_end();
