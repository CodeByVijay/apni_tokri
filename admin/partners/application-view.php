<?php

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

AdminDemoPerms::denyIfCannot('partners_applications');

$base = url_base() . '/admin/partners';
$creatorId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['creator_id'])) {
    $creatorId = (int) $_POST['creator_id'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    if (!Permission::can('partners.applications.review')) {
        admin_flash_set('You do not have permission to review partner applications.', 'error');
        header('Location: ' . $base . '/application-view.php?id=' . $creatorId, true, 302);
        exit;
    }

    $action = trim((string) ($_POST['decision'] ?? ''));
    if ($action === 'review_reconsideration') {
        $reqId = (int) ($_POST['request_id'] ?? 0);
        $reconsDecision = trim((string) ($_POST['recons_decision'] ?? ''));
        $res = PartnerAdminService::reviewReconsideration(
            $reqId,
            $reconsDecision,
            (string) ($_POST['reason'] ?? ''),
            (string) ($_POST['partner_feedback'] ?? ''),
            (string) ($_POST['internal_notes'] ?? ''),
            [
                'wait_mode' => (string) ($_POST['wait_mode'] ?? 'default'),
                'custom_days' => (string) ($_POST['custom_days'] ?? ''),
                'custom_datetime_ist' => (string) ($_POST['custom_datetime_ist'] ?? ''),
            ],
            AdminAuth::id()
        );
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        header('Location: ' . $base . '/application-view.php?id=' . $creatorId, true, 302);
        exit;
    }
    if ($action === 'override_reconsideration') {
        $res = PartnerAdminService::overrideReconsiderationSchedule(
            $creatorId,
            (string) ($_POST['override_mode'] ?? 'unlock'),
            (string) ($_POST['custom_datetime_ist'] ?? ''),
            (string) ($_POST['reason'] ?? ''),
            AdminAuth::id()
        );
        admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
        header('Location: ' . $base . '/application-view.php?id=' . $creatorId, true, 302);
        exit;
    }

    $reason = (string) ($_POST['reason'] ?? '');
    $targetMap = [
        'approve' => 'active',
        'reject' => 'rejected',
        're_review' => 'pending',
    ];
    if (!isset($targetMap[$action])) {
        admin_flash_set('Invalid application decision.', 'error');
        header('Location: ' . $base . '/application-view.php?id=' . $creatorId, true, 302);
        exit;
    }

    $res = PartnerAdminService::transitionStatus(
        $creatorId,
        $targetMap[$action],
        $reason,
        AdminAuth::id(),
        [
            'partner_feedback' => (string) ($_POST['partner_feedback'] ?? ''),
            'wait_mode' => (string) ($_POST['wait_mode'] ?? 'default'),
            'custom_days' => (string) ($_POST['custom_days'] ?? ''),
            'custom_datetime_ist' => (string) ($_POST['custom_datetime_ist'] ?? ''),
        ]
    );
    admin_flash_set($res['message'], $res['ok'] ? 'success' : 'error');
    header('Location: ' . $base . '/application-view.php?id=' . $creatorId, true, 302);
    exit;
}

$tablesReady = PartnerAdminService::tablesReady();
$creator = $tablesReady ? PartnerAdminService::findCreator($creatorId) : null;
$history = $creator ? PartnerAdminService::activityHistory($creatorId) : [];

admin_layout_start(['pageTitle' => 'Partner Hub — Application Details', 'activeAdminNav' => 'partners_applications']);
$pageHeading = $creator ? ('Application #' . (int) $creator['id'] . ' — ' . (string) $creator['full_name']) : 'Application Details';
$pageDescription = 'Inspect creator profile details and record an audited approval or rejection decision.';
$breadcrumbs = [
    ['label' => 'Partner Management', 'href' => $base . '/index.php'],
    ['label' => 'Applications', 'href' => $base . '/applications.php'],
    ['label' => $creator ? ('#' . (int) $creator['id']) : 'Details'],
];
$pageActionsHtml = '<a href="' . Security::escape($base) . '/applications.php" class="at-btn at-btn--secondary at-btn--sm at-focusable">Back to Applications</a>';
if ($creator && Permission::can('partners.accounts.view')) {
    $pageActionsHtml .= ' <a href="' . Security::escape($base) . '/view.php?id=' . (int) $creator['id'] . '" class="at-btn at-btn--ghost at-btn--sm at-focusable">Open Partner Profile</a>';
}
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
$partnerTab = 'applications';
require APNI_TOKRI_ROOT . '/includes/partials/admin/partner-nav.php';
admin_flash_render();

if (!$tablesReady):
    partner_admin_render_schema_notice();
elseif (!$creator):
    echo '<div class="at-alert at-alert--error">Partner application not found.</div>';
else:
    $status = (string) ($creator['status'] ?? '');
    $canReview = Permission::can('partners.applications.review');
    $allowedNext = PartnerAdminService::allowedNextStatuses($status);
?>
<div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
    <div class="lg:col-span-2 space-y-5">
        <div class="at-admin-card">
            <div class="at-admin-card__head flex items-center justify-between gap-2">
                <h3 class="font-bold">Applicant Information</h3>
                <?= admin_status_badge($status, PartnerAdminService::statusLabel($status)) ?>
            </div>
            <div class="at-admin-card__body grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                <div><span class="at-muted block text-xs">Partner ID</span><strong>#<?= (int) $creator['id'] ?></strong></div>
                <div><span class="at-muted block text-xs">Application Reference</span><strong class="font-mono"><?= Security::escape(PartnerAdminService::formatAppRef((int) $creator['id'], isset($creator['application_ref']) ? (string) $creator['application_ref'] : null)) ?></strong></div>
                <div><span class="at-muted block text-xs">Full Name</span><strong><?= Security::escape((string) $creator['full_name']) ?></strong></div>
                <div><span class="at-muted block text-xs">Email</span><strong><?= Security::escape((string) $creator['email']) ?></strong></div>
                <div><span class="at-muted block text-xs">Mobile</span><strong><?= Security::escape((string) $creator['mobile']) ?></strong></div>
                <div><span class="at-muted block text-xs">Creator Category</span><strong><?= Security::escape(PartnerAdminService::categoryLabel((string) $creator['category'])) ?></strong></div>
                <div><span class="at-muted block text-xs">City</span><strong><?= Security::escape((string) $creator['city']) ?></strong></div>
                <div><span class="at-muted block text-xs">Instagram</span><strong><?= Security::escape((string) ($creator['instagram'] !== '' ? $creator['instagram'] : '—')) ?></strong></div>
                <div><span class="at-muted block text-xs">YouTube</span><strong><?= Security::escape((string) ($creator['youtube'] !== '' ? $creator['youtube'] : '—')) ?></strong></div>
                <div class="sm:col-span-2"><span class="at-muted block text-xs">Social Details</span><strong><?= Security::escape((string) ($creator['social_details'] !== '' ? $creator['social_details'] : '—')) ?></strong></div>
                <div><span class="at-muted block text-xs">Content Language</span><strong><?= Security::escape(strtoupper((string) ($creator['content_language'] ?? 'en'))) ?></strong></div>
                <div><span class="at-muted block text-xs">Terms Version Accepted</span><strong><?= Security::escape((string) $creator['terms_version']) ?> (<?= Security::escape(PartnerAdminService::formatUtcToIst((string) $creator['terms_accepted_at'])) ?>)</strong></div>
                <div><span class="at-muted block text-xs">Registered (IST)</span><strong><?= Security::escape(PartnerAdminService::formatUtcToIst((string) $creator['created_at'])) ?></strong></div>
                <div><span class="at-muted block text-xs">Status Updated (IST)</span><strong><?= Security::escape(PartnerAdminService::formatUtcToIst((string) $creator['status_updated_at'])) ?></strong></div>
                <div><span class="at-muted block text-xs">Approved At (IST)</span><strong><?= Security::escape(PartnerAdminService::formatUtcToIst(isset($creator['approved_at']) ? (string) $creator['approved_at'] : null)) ?></strong></div>
                <div>
                    <span class="at-muted block text-xs">Basic Membership</span>
                    <strong>
                        <?php if (!empty($creator['plan_name'])): ?>
                            <?= Security::escape((string) $creator['plan_name']) ?> (<?= Security::escape(ucfirst((string) $creator['plan_type'])) ?>)
                        <?php else: ?>
                            Not assigned (assigned automatically on approval)
                        <?php endif; ?>
                    </strong>
                </div>
            </div>
        </div>

        <?php
        $reconsHistory = PartnerAdminService::reconsiderationHistory((int) $creator['id']);
        $pendingRecons = null;
        foreach ($reconsHistory as $rh) {
            if (($rh['status'] ?? '') === 'pending') {
                $pendingRecons = $rh;
                break;
            }
        }
        ?>
        <?php if ($reconsHistory !== [] || $status === 'rejected'): ?>
            <div class="at-admin-card">
                <div class="at-admin-card__head flex items-center justify-between gap-2">
                    <h3 class="font-bold">Reconsideration &amp; Review History</h3>
                    <?php if ($pendingRecons): ?>
                        <?= admin_status_badge('pending', 'Reconsideration Pending') ?>
                    <?php endif; ?>
                </div>
                <div class="at-admin-card__body space-y-4 text-sm">
                    <?php if (!empty($creator['rejection_feedback'])): ?>
                        <div class="p-3 rounded border border-black/10 bg-black/[0.02]">
                            <span class="at-muted text-xs block">Current Partner-Visible Feedback</span>
                            <p class="mt-1"><?= nl2br(Security::escape((string) $creator['rejection_feedback'])) ?></p>
                        </div>
                    <?php endif; ?>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                        <div>
                            <span class="at-muted block">Next Eligible Request (IST)</span>
                            <strong>
                                <?php if (!empty($creator['reconsideration_blocked'])): ?>
                                    Further requests disallowed
                                <?php elseif (!empty($creator['reconsideration_eligible_at'])): ?>
                                    <?= Security::escape(PartnerAdminService::formatUtcToIst((string) $creator['reconsideration_eligible_at'])) ?>
                                <?php else: ?>
                                    Eligible immediately
                                <?php endif; ?>
                            </strong>
                        </div>
                    </div>
                    <?php if ($reconsHistory === []): ?>
                        <p class="text-xs at-muted">No reconsideration requests submitted yet.</p>
                    <?php else: ?>
                        <div class="space-y-3">
                            <?php foreach ($reconsHistory as $rh): ?>
                                <div class="p-3 rounded border border-black/10 space-y-1">
                                    <div class="flex items-center justify-between gap-2">
                                        <strong>Request #<?= (int) $rh['id'] ?> — <?= Security::escape(ucfirst((string) $rh['status'])) ?></strong>
                                        <span class="text-xs at-muted"><?= Security::escape(PartnerAdminService::formatUtcToIst((string) $rh['created_at'])) ?></span>
                                    </div>
                                    <p><strong>Clarification:</strong> <?= nl2br(Security::escape((string) $rh['clarification_message'])) ?></p>
                                    <?php if (!empty($rh['supporting_details'])): ?>
                                        <p class="text-xs"><strong>Supporting Info:</strong> <?= nl2br(Security::escape((string) $rh['supporting_details'])) ?></p>
                                    <?php endif; ?>
                                    <?php if (!empty($rh['updated_profile_json'])): ?>
                                        <p class="text-xs at-muted"><strong>Updated Profile Details:</strong> <code><?= Security::escape((string) $rh['updated_profile_json']) ?></code></p>
                                    <?php endif; ?>
                                    <?php if (!empty($rh['partner_feedback'])): ?>
                                        <p class="text-xs"><strong>Partner Feedback:</strong> <?= Security::escape((string) $rh['partner_feedback']) ?></p>
                                    <?php endif; ?>
                                    <?php if (!empty($rh['admin_internal_notes'])): ?>
                                        <p class="text-xs text-amber-800"><strong>Internal Notes:</strong> <?= Security::escape((string) $rh['admin_internal_notes']) ?></p>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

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
            <div class="at-admin-card__head"><h3 class="font-bold">Application Decision</h3></div>
            <div class="at-admin-card__body">
                <?php if (!$canReview): ?>
                    <p class="text-sm at-muted">You have view-only access. Contact a Super Admin for <code>partners.applications.review</code> permission.</p>
                <?php elseif ($status === 'pending'): ?>
                    <form method="post" class="space-y-4">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="creator_id" value="<?= (int) $creator['id'] ?>">
                        <div>
                            <label class="at-label" for="reason">Administrative Reason (Internal) <span class="text-red-600">*</span></label>
                            <textarea id="reason" name="reason" rows="2" required minlength="3" maxlength="500" class="at-input at-focusable" placeholder="Private administrative reason for audit log"></textarea>
                        </div>
                        <div>
                            <label class="at-label" for="partner_feedback">Partner-Visible Feedback (on Rejection)</label>
                            <textarea id="partner_feedback" name="partner_feedback" rows="2" maxlength="1000" class="at-input at-focusable" placeholder="Optional constructive feedback shown to the partner if rejected"></textarea>
                        </div>
                        <div class="border-t border-black/10 pt-3 space-y-2">
                            <label class="at-label" for="wait_mode">Reconsideration Waiting Period (if Rejected)</label>
                            <select id="wait_mode" name="wait_mode" class="at-select at-focusable">
                                <option value="default">Global Default (from Settings)</option>
                                <option value="immediately">Immediately</option>
                                <option value="7d">After 7 Days</option>
                                <option value="15d">After 15 Days</option>
                                <option value="30d">After 30 Days</option>
                                <option value="custom_days">Custom Number of Days</option>
                                <option value="custom_datetime">Custom Date &amp; Time (IST)</option>
                                <option value="never">Do Not Allow Further Requests</option>
                            </select>
                            <input type="number" name="custom_days" min="0" max="365" class="at-input at-focusable text-xs" placeholder="Custom days (if Custom Days selected)">
                            <input type="datetime-local" name="custom_datetime_ist" class="at-input at-focusable text-xs" title="Custom Date & Time in IST">
                        </div>
                        <div class="flex flex-col gap-2">
                            <button type="submit" name="decision" value="approve"
                                    class="at-btn at-btn--primary at-focusable"
                                    onclick="return confirm('Approve this partner application and assign the free Basic Plan?');">
                                Approve &amp; Assign Basic Plan
                            </button>
                            <button type="submit" name="decision" value="reject"
                                    class="at-btn at-btn--danger at-focusable"
                                    onclick="return confirm('Reject this partner application?');">
                                Reject Application
                            </button>
                        </div>
                    </form>
                <?php elseif ($status === 'rejected' && $pendingRecons): ?>
                    <form method="post" class="space-y-3">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="creator_id" value="<?= (int) $creator['id'] ?>">
                        <input type="hidden" name="decision" value="review_reconsideration">
                        <input type="hidden" name="request_id" value="<?= (int) $pendingRecons['id'] ?>">
                        <p class="text-xs at-muted">Pending Reconsideration Request #<?= (int) $pendingRecons['id'] ?></p>
                        <div>
                            <label class="at-label" for="rc_reason">Administrative Reason <span class="text-red-600">*</span></label>
                            <textarea id="rc_reason" name="reason" rows="2" required minlength="3" maxlength="500" class="at-input at-focusable" placeholder="Audit reason"></textarea>
                        </div>
                        <div>
                            <label class="at-label" for="rc_internal">Internal Admin Notes (Private)</label>
                            <textarea id="rc_internal" name="internal_notes" rows="2" maxlength="1000" class="at-input at-focusable"></textarea>
                        </div>
                        <div>
                            <label class="at-label" for="rc_feedback">Partner-Visible Feedback (on Rejection)</label>
                            <textarea id="rc_feedback" name="partner_feedback" rows="2" maxlength="1000" class="at-input at-focusable"></textarea>
                        </div>
                        <div>
                            <label class="at-label" for="rc_wait_mode">Next Reconsideration Waiting Period (if Rejected)</label>
                            <select id="rc_wait_mode" name="wait_mode" class="at-select at-focusable">
                                <option value="default">Global Default</option>
                                <option value="immediately">Immediately</option>
                                <option value="7d">After 7 Days</option>
                                <option value="15d">After 15 Days</option>
                                <option value="30d">After 30 Days</option>
                                <option value="custom_days">Custom Days</option>
                                <option value="custom_datetime">Custom Date &amp; Time (IST)</option>
                                <option value="never">Do Not Allow Further Requests</option>
                            </select>
                            <input type="number" name="custom_days" min="0" max="365" class="at-input at-focusable text-xs mt-1" placeholder="Custom days">
                            <input type="datetime-local" name="custom_datetime_ist" class="at-input at-focusable text-xs mt-1">
                        </div>
                        <div class="flex flex-col gap-2">
                            <button type="submit" name="recons_decision" value="approved" class="at-btn at-btn--primary at-focusable" onclick="return confirm('Approve reconsideration and activate this partner account?');">Approve Reconsideration</button>
                            <button type="submit" name="recons_decision" value="rejected" class="at-btn at-btn--danger at-focusable" onclick="return confirm('Reject this reconsideration request?');">Reject Reconsideration</button>
                        </div>
                    </form>
                <?php elseif ($status === 'rejected'): ?>
                    <p class="text-sm at-muted mb-3">Application is <strong>Rejected</strong>. Adjust reconsideration eligibility or return to pending:</p>
                    <form method="post" class="space-y-3 mb-4 pb-4 border-b border-black/10">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="creator_id" value="<?= (int) $creator['id'] ?>">
                        <input type="hidden" name="decision" value="override_reconsideration">
                        <select name="override_mode" class="at-select at-focusable text-xs">
                            <option value="unlock">Unlock Reconsideration Immediately</option>
                            <option value="custom_datetime">Set Custom Date &amp; Time (IST)</option>
                            <option value="never">Disallow Further Requests</option>
                        </select>
                        <input type="datetime-local" name="custom_datetime_ist" class="at-input at-focusable text-xs">
                        <input name="reason" class="at-input at-focusable text-xs" required minlength="3" maxlength="300" placeholder="Mandatory audit reason">
                        <button type="submit" class="at-btn at-btn--secondary at-btn--sm at-focusable w-full">Update Reconsideration Schedule</button>
                    </form>
                    <form method="post" class="space-y-3">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="creator_id" value="<?= (int) $creator['id'] ?>">
                        <textarea name="reason" rows="2" required minlength="3" maxlength="500" class="at-input at-focusable" placeholder="Reason for returning to re-review"></textarea>
                        <button type="submit" name="decision" value="re_review" class="at-btn at-btn--secondary at-focusable w-full" onclick="return confirm('Return this application to Pending for re-review?');">Return for Re-review</button>
                    </form>
                <?php elseif (in_array('pending', $allowedNext, true)): ?>
                    <p class="text-sm at-muted mb-3">This application is currently <strong><?= Security::escape(PartnerAdminService::statusLabel($status)) ?></strong>. You may return it to pending for re-review.</p>
                    <form method="post" class="space-y-4">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="creator_id" value="<?= (int) $creator['id'] ?>">
                        <div>
                            <label class="at-label" for="reason">Administrative Reason <span class="text-red-600">*</span></label>
                            <textarea id="reason" name="reason" rows="3" required minlength="3" maxlength="500" class="at-input at-focusable" placeholder="Reason for returning to re-review"></textarea>
                        </div>
                        <button type="submit" name="decision" value="re_review"
                                class="at-btn at-btn--secondary at-focusable w-full"
                                onclick="return confirm('Return this application to Pending for re-review?');">
                            Return for Re-review
                        </button>
                    </form>
                <?php else: ?>
                    <p class="text-sm at-muted">Current status is <strong><?= Security::escape(PartnerAdminService::statusLabel($status)) ?></strong>. No pending application decision is available. Use <a class="underline" href="<?= Security::escape($base) ?>/view.php?id=<?= (int) $creator['id'] ?>">All Partners</a> for account lifecycle actions.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php
endif;
admin_layout_end();
