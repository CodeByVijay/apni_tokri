<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('marketing');
if (!CartRecoverySchema::ready()) {
    Ajax::error('Cart recovery is not installed.', 503);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed.', 405);
}
Csrf::requireValid();
$action = trim((string) ($_POST['action'] ?? ''));
$customerId = (int) ($_POST['customer_id'] ?? 0);
$adminId = AdminAuth::id() ?? 0;

if ($action === 'meta' && $customerId > 0) {
    $locale = (string) ($_POST['locale'] ?? CartRecoverySettings::defaultLocale());
    Ajax::success([
        'templates' => CartRecoveryAdminService::templateOptions($locale),
        'coupons' => CartRecoveryAdminService::eligibleCouponsForCustomer($customerId),
        'history' => CartRecoveryAdminService::reminderHistory($customerId),
        'recovery_summary' => CartRecoveryAdminService::customerRecoverySummary($customerId),
        'contacts' => CartRecoverySendService::customerContacts($customerId),
        'can_create_coupon' => Permission::can('coupons.manage'),
        'default_locale' => CartRecoverySettings::defaultLocale(),
    ]);
}

if ($customerId <= 0) {
    Ajax::error('Invalid customer.');
}

$input = CartRecoveryAdminService::parseSendInput($_POST);

if ($action === 'preview') {
    $res = CartRecoverySendService::preview($customerId, $input);
    if (empty($res['ok'])) {
        Ajax::error((string) ($res['message'] ?? 'Preview failed.'));
    }
    Ajax::success($res);
}

if ($action === 'coupon_margin') {
    $snap = AdminCustomerCartReadService::snapshotForCustomer($customerId);
    $spec = CartRecoveryAdminService::parseCreateCouponSpec($_POST);
  $cid = (int) ($_POST['coupon_id'] ?? 0);
    if ($cid > 0) {
        $check = PushCouponNotificationService::validateForPromotionalPush($cid, $customerId);
        if (empty($check['ok'])) {
            Ajax::error((string) ($check['message'] ?? 'Coupon invalid.'));
        }
        $margin = CartRecoveryCouponService::previewImpact($snap, [], $check['coupon']);
    } else {
        $margin = CartRecoveryCouponService::previewImpact($snap, $spec);
    }
    Ajax::success(['margin' => $margin]);
}

if ($action === 'send') {
    $token = trim((string) ($_POST['idempotency_token'] ?? ''));
    if ($token === '') {
        Ajax::error('Missing idempotency token.');
    }
    $input['channel'] = (string) ($_POST['channel'] ?? 'email');
    $res = CartRecoverySendService::send($customerId, $input, $adminId, $token);
    if (empty($res['ok'])) {
        Ajax::error((string) ($res['message'] ?? 'Send failed.'));
    }
    Ajax::success($res);
}

if ($action === 'email_retry') {
    $rid = (int) ($_POST['reminder_id'] ?? 0);
    $res = CartRecoverySendService::retryFailedEmail($rid, $adminId);
    if (empty($res['ok'])) {
        Ajax::error((string) ($res['message'] ?? 'Could not retry.'));
    }
    Ajax::success($res);
}

if ($action === 'whatsapp_confirm') {
    $rid = (int) ($_POST['reminder_id'] ?? 0);
    $res = CartRecoverySendService::markWhatsAppSent($rid, $adminId);
    if (empty($res['ok'])) {
        Ajax::error((string) ($res['message'] ?? 'Could not confirm.'));
    }
    Ajax::success($res);
}

Ajax::error('Invalid action.');