<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_coupons');

$base = url_base() . '/admin/partners';
$couponBase = url_base() . '/admin/coupons';
$tablesReady = PartnerStepBAdminService::tablesReady();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $action = trim((string) ($_POST['action'] ?? ''));
    $creatorId = isset($_POST['creator_id']) ? (int) $_POST['creator_id'] : 0;
    $reason = (string) ($_POST['reason'] ?? '');

    if (in_array($action, ['assign_coupon', 'revoke_coupon'], true)) {
        if (!Permission::can('partners.coupons.manage')) {
            admin_flash_set('You do not have permission to manage partner coupon assignments.', 'error');
            header('Location: ' . $base . '/coupons-referrals.php', true, 302);
            exit;
        }
        if ($action === 'assign_coupon') {
            $couponId = isset($_POST['coupon_id']) ? (int) $_POST['coupon_id'] : 0;
            $confirmGeneral = !empty($_POST['confirm_general_coupon']);
            $res = PartnerStepBAdminService::assignCoupon($creatorId, $couponId, $reason, $confirmGeneral, AdminAuth::id());
        } else {
            $res = PartnerStepBAdminService::revokeCoupon($creatorId, $reason, AdminAuth::id());
        }
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        header('Location: ' . $base . '/coupons-referrals.php?manage=' . $creatorId, true, 302);
        exit;
    }

    if (in_array($action, ['generate_referral', 'regenerate_referral', 'disable_referral'], true)) {
        if (!Permission::can('partners.referrals.manage')) {
            admin_flash_set('You do not have permission to manage partner referral links.', 'error');
            header('Location: ' . $base . '/coupons-referrals.php', true, 302);
            exit;
        }
        if ($action === 'disable_referral') {
            $res = PartnerStepBAdminService::disableReferral($creatorId, $reason, AdminAuth::id());
        } else {
            $res = PartnerStepBAdminService::generateReferral($creatorId, $reason, $action === 'regenerate_referral', AdminAuth::id());
        }
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        header('Location: ' . $base . '/coupons-referrals.php?manage=' . $creatorId, true, 302);
        exit;
    }

    admin_flash_set('Unknown action.', 'error');
    header('Location: ' . $base . '/coupons-referrals.php', true, 302);
    exit;
}

$manageCreatorId = isset($_GET['manage']) ? (int) $_GET['manage'] : 0;
$manageCreator = ($tablesReady && $manageCreatorId > 0) ? PartnerAdminService::findCreator($manageCreatorId) : null;
$availableCoupons = ($tablesReady && $manageCreator) ? PartnerStepBAdminService::availableCouponsForPartner($manageCreatorId) : [];

$listQ = AdminServerList::searchFromRequest(isset($_GET['q']) ? (string) $_GET['q'] : '');
$listPage = AdminServerList::pageFromRequest(isset($_GET['page']) ? (int) $_GET['page'] : null);
$listPerPage = AdminServerList::perPageFromRequest(isset($_GET['per_page']) ? (int) $_GET['per_page'] : null);
$filterStatus = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
if ($filterStatus !== '' && !array_key_exists($filterStatus, PartnerAdminService::STATUS_LABELS)) {
    $filterStatus = '';
}
$filterAssignment = isset($_GET['assignment']) ? trim((string) $_GET['assignment']) : '';
if (!in_array($filterAssignment, ['has_coupon', 'no_coupon', 'has_referral', 'no_referral'], true)) {
    $filterAssignment = '';
}

$queryBase = array_filter([
    'q' => $listQ !== '' ? $listQ : null,
    'status' => $filterStatus !== '' ? $filterStatus : null,
    'assignment' => $filterAssignment !== '' ? $filterAssignment : null,
], static function ($v): bool {
    return $v !== null;
});

admin_layout_start(['pageTitle' => 'Partner Hub — Coupons & Referrals', 'activeAdminNav' => 'partners_coupons']);
$pageHeading = 'Coupons & Referrals';
$pageDescription = 'Assign personal coupons from Coupon Management, manage unique referral links, and monitor attribution readiness.';
$pageActionsHtml = '';
if (Permission::can('coupons.manage')) {
    $pageActionsHtml .= '<a href="' . Security::escape($couponBase) . '/edit.php" class="at-btn at-btn--primary at-btn--sm at-focusable">Create Coupon</a>';
}
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'coupons';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';
admin_flash_render();

if (!$tablesReady):
?>
    <div class="at-alert at-alert--warn mb-4">
        <strong>Partner coupon and referral tables are not configured yet.</strong>
        Apply <code>database/migrations/1.67.0_partner_hub_step_b_coupons_referrals.sql</code> after owner approval.
    </div>
<?php
else:
    $validityDays = PartnerReferralService::validityDays();
    if ($validityDays <= 0):
?>
    <div class="at-alert at-alert--warn mb-4">
        <strong>Referral tracking is currently inactive</strong> (<code>referral_validity_days = 0</code>). Configure the approved validity period in
        <a class="underline font-semibold" href="<?= Security::escape($base) ?>/settings.php">Partner Hub Settings</a>.
    </div>
<?php
    endif;

    if ($manageCreator):
        $canManageCoupons = Permission::can('partners.coupons.manage');
        $canManageReferrals = Permission::can('partners.referrals.manage');
        $isActivePartner = ((string) ($manageCreator['status'] ?? '')) === 'active';
?>
    <div class="at-admin-card mb-5">
        <div class="at-admin-card__head flex items-center justify-between gap-2">
            <h3 class="font-bold">Manage Partner #<?= (int) $manageCreator['id'] ?> — <?= Security::escape((string) $manageCreator['full_name']) ?></h3>
            <div class="flex items-center gap-2">
                <?= admin_status_badge((string) $manageCreator['status'], PartnerAdminService::statusLabel((string) $manageCreator['status'])) ?>
                <a href="<?= Security::escape($base) ?>/coupons-referrals.php" class="at-btn at-btn--ghost at-btn--sm at-focusable">Close</a>
            </div>
        </div>
        <div class="at-admin-card__body grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div>
                <h4 class="font-bold text-sm mb-2">Personal Coupon Assignment</h4>
                <?php if (!empty($manageCreator['coupon_code'])): ?>
                    <p class="text-sm mb-3">
                        Current Coupon: <strong class="font-mono"><?= Security::escape((string) $manageCreator['coupon_code']) ?></strong>
                        <?php if (Permission::can('coupons.manage')): ?>
                            · <a class="underline text-xs" href="<?= Security::escape($couponBase) ?>/edit.php?id=<?= (int) $manageCreator['coupon_id'] ?>">Edit Coupon</a>
                        <?php endif; ?>
                    </p>
                <?php else: ?>
                    <p class="text-sm at-muted mb-3">No personal coupon currently assigned.</p>
                <?php endif; ?>

                <?php if ($canManageCoupons && $isActivePartner): ?>
                    <form method="post" class="space-y-3 border-t border-black/10 pt-3">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="creator_id" value="<?= (int) $manageCreator['id'] ?>">
                        <div>
                            <label class="at-label" for="coupon_id">Assign / Replace Coupon</label>
                            <select id="coupon_id" name="coupon_id" class="at-select at-focusable">
                                <option value="">Select eligible coupon...</option>
                                <?php foreach ($availableCoupons as $cp):
                                    $discText = ($cp['discount_type'] ?? '') === 'percent'
                                        ? ((float) $cp['discount_value'] . '%')
                                        : ('₹' . number_format((float) $cp['discount_value'], 0));
                                    $warnGeneral = ((int) ($cp['prior_partner_links'] ?? 0) === 0 && (int) ($cp['prior_usages'] ?? 0) > 0) ? ' [General usage history]' : '';
                                ?>
                                    <option value="<?= (int) $cp['id'] ?>"<?= ((int) ($manageCreator['coupon_id'] ?? 0) === (int) $cp['id']) ? ' selected' : '' ?>>
                                        <?= Security::escape((string) $cp['code']) ?> (<?= Security::escape($discText) ?><?= !empty($cp['is_active']) ? '' : ', Inactive' ?>)<?= Security::escape($warnGeneral) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <label class="flex items-center gap-2 text-xs">
                            <input type="checkbox" name="confirm_general_coupon" value="1" class="at-checkbox">
                            <span>Confirm if assigning an existing general-purpose coupon with prior usage history</span>
                        </label>
                        <div>
                            <label class="at-label" for="coupon_reason">Administrative Reason <span class="text-red-600">*</span></label>
                            <input id="coupon_reason" name="reason" required minlength="3" maxlength="500" class="at-input at-focusable" placeholder="Reason for assignment or revocation">
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" name="action" value="assign_coupon" class="at-btn at-btn--primary at-btn--sm at-focusable">Assign Coupon</button>
                            <?php if (!empty($manageCreator['coupon_id'])): ?>
                                <button type="submit" name="action" value="revoke_coupon" class="at-btn at-btn--danger at-btn--sm at-focusable"
                                        onclick="return confirm('Revoke this partner coupon assignment? Revoked partner coupons cannot be used as general coupons.');">
                                    Revoke Coupon
                                </button>
                            <?php endif; ?>
                        </div>
                    </form>
                <?php elseif (!$isActivePartner): ?>
                    <p class="text-xs at-muted">Partner must be <strong>Active</strong> to assign a coupon.</p>
                <?php endif; ?>
            </div>

            <div>
                <h4 class="font-bold text-sm mb-2">Unique Referral Link</h4>
                <?php if (!empty($manageCreator['referral_code'])): ?>
                    <div class="p-3 rounded border bg-black/5 mb-3 text-sm">
                        <div class="text-xs at-muted">Code: <strong class="font-mono"><?= Security::escape((string) $manageCreator['referral_code']) ?></strong></div>
                        <div class="font-mono text-xs break-all mt-1"><?= Security::escape((string) $manageCreator['referral_url']) ?></div>
                        <button type="button" class="at-btn at-btn--secondary at-btn--sm mt-2 at-focusable"
                                onclick="navigator.clipboard && navigator.clipboard.writeText(<?= Security::escape(json_encode((string) $manageCreator['referral_url'])) ?>);">
                            Copy Referral URL
                        </button>
                    </div>
                <?php else: ?>
                    <p class="text-sm at-muted mb-3">No active referral link.</p>
                <?php endif; ?>

                <?php if ($canManageReferrals && $isActivePartner): ?>
                    <form method="post" class="space-y-3 border-t border-black/10 pt-3">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="creator_id" value="<?= (int) $manageCreator['id'] ?>">
                        <div>
                            <label class="at-label" for="ref_reason">Administrative Reason <span class="text-red-600">*</span></label>
                            <input id="ref_reason" name="reason" required minlength="3" maxlength="500" class="at-input at-focusable" placeholder="Reason for generating, regenerating, or disabling">
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <?php if (empty($manageCreator['referral_code'])): ?>
                                <button type="submit" name="action" value="generate_referral" class="at-btn at-btn--primary at-btn--sm at-focusable">Generate Referral Link</button>
                            <?php else: ?>
                                <button type="submit" name="action" value="regenerate_referral" class="at-btn at-btn--secondary at-btn--sm at-focusable"
                                        onclick="return confirm('Generate a new referral code and disable the previous one? Historical order attribution will be preserved.');">
                                    Regenerate Link
                                </button>
                                <button type="submit" name="action" value="disable_referral" class="at-btn at-btn--danger at-btn--sm at-focusable"
                                        onclick="return confirm('Disable this referral link?');">
                                    Disable Link
                                </button>
                            <?php endif; ?>
                        </div>
                    </form>
                <?php elseif (!$isActivePartner): ?>
                    <p class="text-xs at-muted">Partner must be <strong>Active</strong> to activate a referral link.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php
    endif;
?>

<form method="get" class="at-admin-card mb-4">
    <div class="at-admin-card__body grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
        <div class="lg:col-span-2">
            <label class="at-label" for="q">Search</label>
            <input id="q" name="q" class="at-input at-focusable" value="<?= Security::escape($listQ) ?>" placeholder="Partner ID, name, email, coupon, referral code">
        </div>
        <div>
            <label class="at-label" for="status">Partner Status</label>
            <select id="status" name="status" class="at-select at-focusable">
                <option value="">All statuses</option>
                <?php foreach (PartnerAdminService::STATUS_LABELS as $stKey => $stLabel): ?>
                    <option value="<?= Security::escape($stKey) ?>"<?= $filterStatus === $stKey ? ' selected' : '' ?>><?= Security::escape($stLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="at-label" for="assignment">Assignment Filter</label>
            <select id="assignment" name="assignment" class="at-select at-focusable">
                <option value="">All</option>
                <option value="has_coupon"<?= $filterAssignment === 'has_coupon' ? ' selected' : '' ?>>Has assigned coupon</option>
                <option value="no_coupon"<?= $filterAssignment === 'no_coupon' ? ' selected' : '' ?>>No assigned coupon</option>
                <option value="has_referral"<?= $filterAssignment === 'has_referral' ? ' selected' : '' ?>>Has active referral</option>
                <option value="no_referral"<?= $filterAssignment === 'no_referral' ? ' selected' : '' ?>>No active referral</option>
            </select>
        </div>
        <div class="flex gap-2">
            <input type="hidden" name="per_page" value="<?= (int) $listPerPage ?>">
            <button type="submit" class="at-btn at-btn--primary at-btn--sm at-focusable">Filter</button>
            <a href="<?= Security::escape($base) ?>/coupons-referrals.php" class="at-btn at-btn--ghost at-btn--sm at-focusable">Reset</a>
        </div>
    </div>
</form>

<?php
    $list = PartnerStepBAdminService::searchPartnerAssignments([
        'q' => $listQ,
        'status' => $filterStatus,
        'assignment' => $filterAssignment,
    ], $listPage, $listPerPage);

    $rows = [];
    foreach ($list['rows'] as $row) {
        $cid = (int) $row['id'];
        $couponCode = (string) ($row['coupon_code'] ?? '');
        $couponCell = '—';
        if ($couponCode !== '') {
            $disc = ($row['discount_type'] ?? '') === 'percent'
                ? ((float) $row['discount_value'] . '%')
                : ('₹' . number_format((float) $row['discount_value'], 0));
            $cActive = !empty($row['coupon_is_active']) ? 'Active' : 'Inactive';
            $couponCell = '<span class="font-mono font-bold">' . Security::escape($couponCode) . '</span>'
                . ' <span class="text-xs at-muted">(' . Security::escape($disc . ', ' . $cActive) . ')</span>';
        }

        $refCode = (string) ($row['referral_code'] ?? '');
        $refCell = '—';
        if ($refCode !== '') {
            $refUrl = PartnerReferralService::buildReferralUrl($refCode);
            $refCell = '<span class="font-mono text-xs">' . Security::escape($refCode) . '</span> '
                . '<button type="button" class="at-btn at-btn--ghost at-btn--sm" onclick="navigator.clipboard && navigator.clipboard.writeText(' . Security::escape(json_encode($refUrl)) . ');">Copy</button>';
        }

        $actions = '<span class="at-admin-actions">'
            . '<a class="at-btn at-btn--sm at-btn--secondary at-focusable" href="' . Security::escape($base . '/coupons-referrals.php?manage=' . $cid) . '">Manage</a>';
        if (!empty($row['coupon_id']) && Permission::can('coupons.manage')) {
            $actions .= ' <a class="at-btn at-btn--sm at-btn--ghost at-focusable" href="' . Security::escape($couponBase . '/edit.php?id=' . (int) $row['coupon_id']) . '">Edit Coupon</a>';
        }
        $actions .= '</span>';

        $rows[] = [
            'partner' => '#' . $cid . ' ' . (string) $row['full_name'],
            'status' => (string) $row['status'],
            'coupon' => $couponCell,
            'referral' => $refCell,
            'assigned_at' => PartnerAdminService::formatUtcToIst(isset($row['coupon_assigned_at']) ? (string) $row['coupon_assigned_at'] : null),
            'orders' => (string) (int) ($row['attributed_orders'] ?? 0),
            'actions' => $actions,
        ];
    }

    $columns = [
        ['label' => 'Partner', 'key' => 'partner', 'class' => 'at-col-primary'],
        ['label' => 'Account Status', 'key' => 'status'],
        ['label' => 'Assigned Coupon', 'key' => 'coupon', 'raw' => true],
        ['label' => 'Referral Link', 'key' => 'referral', 'raw' => true],
        ['label' => 'Coupon Assigned (IST)', 'key' => 'assigned_at', 'class' => 'at-col-meta'],
        ['label' => 'Attributed Orders', 'key' => 'orders', 'align' => 'num'],
        ['label' => 'Actions', 'key' => 'actions', 'align' => 'actions', 'raw' => true],
    ];
    $emptyMessage = 'No partners match the current filters.';
    require APNI_TOKRI_ROOT . '/includes/partials/admin/data-table.php';

    if ((int) $list['total_pages'] > 1) {
        admin_list_pagination((int) $list['page'], (int) $list['total'], $listPerPage, $queryBase, $base . '/coupons-referrals.php');
    }
endif;

admin_layout_end();
