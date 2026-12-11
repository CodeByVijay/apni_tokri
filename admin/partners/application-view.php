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
        AdminAuth::id()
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
                            <label class="at-label" for="reason">Administrative Reason <span class="text-red-600">*</span></label>
                            <textarea id="reason" name="reason" rows="3" required minlength="3" maxlength="500" class="at-input at-focusable" placeholder="Record review notes (private to admins)"></textarea>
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
