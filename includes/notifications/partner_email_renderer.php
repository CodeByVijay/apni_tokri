<?php

declare(strict_types=1);

/**
 * Partner Hub — Branded Email Renderer & Queue Enqueue Helpers.
 *
 * Compatible with PHP 7.3 and PHP 8.x.
 * Uses table-based HTML, inline CSS, responsive mobile rules, zero JS,
 * and plain-text fallbacks.
 */
final class PartnerEmailRenderer
{
    public const EVENT_REGISTRATION = 'partner.registration.confirmed';
    public const EVENT_APPROVED = 'partner.account.approved';
    public const EVENT_COUPON_READY = 'partner.coupon.ready';
    public const EVENT_REJECTED = 'partner.application.rejected';
    public const EVENT_RECONSIDERATION_SUBMITTED = 'partner.reconsideration.submitted';
    public const EVENT_RECONSIDERATION_REJECTED = 'partner.reconsideration.rejected';
    public const EVENT_ADMIN_RECONSIDERATION = 'admin.partner.reconsideration_requested';
    public const EVENT_PERFORMANCE_REPORT = 'partner.performance.report';
    public const EVENT_COMMISSION_AVAILABLE = 'partner.commission.available';
    public const EVENT_PAYOUT_REQUESTED = 'partner.payout.requested';
    public const EVENT_PAYOUT_STATUS = 'partner.payout.status_updated';

    public const TPL_REGISTRATION = 'partner.registration.confirmed.email';
    public const TPL_APPROVED = 'partner.account.approved.email';
    public const TPL_COUPON_READY = 'partner.coupon.ready.email';
    public const TPL_REJECTED = 'partner.application.rejected.email';
    public const TPL_RECONSIDERATION_SUBMITTED = 'partner.reconsideration.submitted.email';
    public const TPL_RECONSIDERATION_REJECTED = 'partner.reconsideration.rejected.email';
    public const TPL_ADMIN_RECONSIDERATION = 'admin.partner.reconsideration_requested.email';
    public const TPL_PERFORMANCE_REPORT = 'partner.performance.report.email';

    /** @return array<string, mixed> */
    public static function buildContextForCreator(PDO $pdo, int $creatorId): array
    {
        $ctx = [
            'creator_id' => $creatorId,
            'partner_name' => 'Partner',
            'partner_email' => '',
            'application_ref' => 'PH-APP-' . strtoupper(substr(hash('sha256', (string) $creatorId), 0, 8)),
            'status' => 'pending',
            'registered_at_ist' => '',
            'approved_at_ist' => '',
            'coupon_code' => '',
            'coupon_is_active' => false,
            'coupon_discount_text' => '',
            'coupon_min_order_text' => '',
            'coupon_validity_text' => '',
            'coupon_conditions' => [],
            'referral_code' => '',
            'referral_url' => '',
            'referral_active' => false,
            'referral_validity_days' => 0,
            'commission_enabled' => false,
            'commission_rate_text' => '',
            'holding_days' => 7,
            'payout_enabled' => false,
            'min_withdrawal_text' => '',
            'portal_base_url' => self::resolvePortalBaseUrl($pdo),
            'logo_url' => self::resolveLogoUrl($pdo),
            'logo_alt' => class_exists('BrandingSettings') ? BrandingSettings::logoAlt() : 'Partner Hub',
            'support_email' => '',
            'support_phone' => '',
            'brand_name' => 'Partner Hub',
        ];

        $hasAppRef = (int) ($pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partner_creators' AND COLUMN_NAME = 'application_ref'")->fetchColumn() ?: 0) > 0;
        $hasReconsCols = (int) ($pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partner_creators' AND COLUMN_NAME = 'reconsideration_eligible_at'")->fetchColumn() ?: 0) > 0;
        $appRefCol = $hasAppRef ? 'c.application_ref, ' : '';
        $reconsCols = $hasReconsCols ? 'c.rejection_feedback, c.reconsideration_eligible_at, c.reconsideration_blocked, ' : '';
        $cStmt = $pdo->prepare(
            "SELECT c.id, {$appRefCol}{$reconsCols}c.email, c.status, c.created_at, c.approved_at, p.full_name
             FROM partner_creators c
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             WHERE c.id = ? LIMIT 1"
        );
        $cStmt->execute([$creatorId]);
        $c = $cStmt->fetch(PDO::FETCH_ASSOC);
        if ($c) {
            $ctx['partner_name'] = (string) ($c['full_name'] ?? 'Partner');
            $ctx['partner_email'] = (string) ($c['email'] ?? '');
            if (!empty($c['application_ref'])) {
                $ctx['application_ref'] = (string) $c['application_ref'];
            }
            $ctx['status'] = (string) ($c['status'] ?? 'pending');
            $ctx['registered_at_ist'] = self::formatUtcToIst((string) ($c['created_at'] ?? ''));
            $ctx['approved_at_ist'] = self::formatUtcToIst(isset($c['approved_at']) ? (string) $c['approved_at'] : null);
            $ctx['rejection_feedback'] = (string) ($c['rejection_feedback'] ?? '');
            $ctx['reconsideration_blocked'] = !empty($c['reconsideration_blocked']);
            $ctx['reconsideration_eligible_at_ist'] = self::formatUtcToIst(isset($c['reconsideration_eligible_at']) ? (string) $c['reconsideration_eligible_at'] : null);
        }

        $sRows = $pdo->query('SELECT setting_key, setting_value FROM partner_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        if (is_array($sRows)) {
            $ctx['support_email'] = trim((string) ($sRows['support_email'] ?? ''));
        $usePortalBrand = !array_key_exists('portal_email_use_portal_branding', $sRows)
            || ((string) $sRows['portal_email_use_portal_branding']) === '1';
        if ($usePortalBrand) {
            $pBrandName = trim((string) ($sRows['portal_brand_name'] ?? ''));
            if ($pBrandName !== '') {
                $ctx['brand_name'] = $pBrandName;
                $ctx['logo_alt'] = $pBrandName;
            }
            $pLogoRel = trim((string) ($sRows['portal_logo_path'] ?? ''));
            $pBase = rtrim((string) ($ctx['portal_base_url'] ?? ''), '/');
            if ($pLogoRel !== '' && $pBase !== '') {
                if (!class_exists('PartnerBrandingService') && defined('APNI_TOKRI_ROOT')) {
                    $pbFile = APNI_TOKRI_ROOT . '/includes/admin/partner_branding.php';
                    if (is_file($pbFile)) {
                        require_once $pbFile;
                    }
                }
                $hubRoot = class_exists('PartnerBrandingService')
                    ? PartnerBrandingService::partnerHubRoot()
                    : dirname(APNI_TOKRI_ROOT) . '/veggie_tokri_partner_hub';
                $logoAbs = $hubRoot . '/' . ltrim($pLogoRel, '/');
                if (is_file($logoAbs)) {
                    $ver = @filemtime($logoAbs);
                    $ctx['logo_url'] = $pBase . '/' . ltrim($pLogoRel, '/') . ($ver !== false ? ('?v=' . $ver) : '');
                }
            }
        } else {
            if (class_exists('BrandingSettings')) {
                $ctx['brand_name'] = BrandingSettings::siteName();
            }
        }
            $ctx['support_phone'] = trim((string) ($sRows['support_phone'] ?? ''));
            $ctx['referral_validity_days'] = max(0, (int) ($sRows['referral_validity_days'] ?? 0));
            $ctx['commission_enabled'] = trim((string) ($sRows['commission_enabled'] ?? '0')) === '1';
            $ctx['holding_days'] = max(0, (int) ($sRows['commission_holding_days'] ?? 7));
            $ctx['payout_enabled'] = trim((string) ($sRows['payout_enabled'] ?? '0')) === '1';
            $minInr = trim((string) ($sRows['min_withdrawal_inr'] ?? ''));
            if ($minInr !== '' && is_numeric($minInr)) {
                $ctx['min_withdrawal_text'] = '₹' . number_format((float) $minInr, 0);
            }
        }

        if (class_exists('PartnerCommissionService') && PartnerCommissionService::tablesReady($pdo) && $ctx['commission_enabled']) {
            $rate = PartnerCommissionService::resolveRatePercent($pdo, $creatorId);
            if ($rate !== null) {
                $ctx['commission_rate_text'] = rtrim(rtrim($rate, '0'), '.') . '%';
            }
        }

        if (class_exists('PartnerReferralService') && PartnerReferralService::tablesReady($pdo)) {
            $cpStmt = $pdo->prepare(
                'SELECT cp.* FROM partner_coupon_assignments pca
                 INNER JOIN coupons cp ON cp.id = pca.coupon_id
                 WHERE pca.creator_id = ? AND pca.is_active = 1
                 LIMIT 1'
            );
            $cpStmt->execute([$creatorId]);
            $cp = $cpStmt->fetch(PDO::FETCH_ASSOC);
            if ($cp) {
                $nowTs = time();
                $startsOk = empty($cp['starts_at']) || strtotime((string) $cp['starts_at']) <= $nowTs;
                $endsOk = empty($cp['ends_at']) || strtotime((string) $cp['ends_at']) >= $nowTs;
                $isActiveNow = !empty($cp['is_active']) && $startsOk && $endsOk;
                $ctx['coupon_code'] = (string) $cp['code'];
                $ctx['coupon_is_active'] = $isActiveNow;
                if ($isActiveNow) {
                $ctx['coupon_code'] = (string) $cp['code'];
                $ctx['coupon_discount_text'] = ($cp['discount_type'] ?? '') === 'percent'
                    ? (rtrim(rtrim((string) $cp['discount_value'], '0'), '.') . '% OFF')
                    : ('₹' . number_format((float) $cp['discount_value'], 0) . ' OFF');
                if (!empty($cp['max_discount']) && ($cp['discount_type'] ?? '') === 'percent') {
                    $ctx['coupon_discount_text'] .= ' (up to ₹' . number_format((float) $cp['max_discount'], 0) . ')';
                }
                $ctx['coupon_min_order_text'] = ($cp['min_cart_value'] !== null && (float) $cp['min_cart_value'] > 0)
                    ? ('₹' . number_format((float) $cp['min_cart_value'], 0))
                    : 'No minimum order';
                $starts = !empty($cp['starts_at']) ? date('d M Y', strtotime((string) $cp['starts_at'])) : 'Immediate';
                $ends = !empty($cp['ends_at']) ? date('d M Y', strtotime((string) $cp['ends_at'])) : 'No expiry';
                $ctx['coupon_validity_text'] = $starts . ' – ' . $ends;
                $conds = [];
                if (!empty($cp['first_order_only'])) {
                    $conds[] = 'Valid on customer first order only';
                }
                if (!empty($cp['per_customer_limit'])) {
                    $conds[] = 'Max ' . (int) $cp['per_customer_limit'] . ' use(s) per customer';
                }
                if (!empty($cp['usage_limit'])) {
                    $conds[] = 'Total limit: ' . (int) $cp['usage_limit'] . ' redemptions';
                }
                $conds[] = 'Not valid for partner self-purchases';
                $ctx['coupon_conditions'] = $conds;
                }
            }

            if ($ctx['referral_validity_days'] > 0) {
                $rStmt = $pdo->prepare('SELECT referral_code FROM partner_referral_links WHERE creator_id = ? AND is_active = 1 LIMIT 1');
                $rStmt->execute([$creatorId]);
                $rCode = (string) ($rStmt->fetchColumn() ?: '');
                if ($rCode !== '') {
                    $ctx['referral_code'] = $rCode;
                    $ctx['referral_url'] = PartnerReferralService::buildReferralUrl($rCode, $pdo);
                    $ctx['referral_active'] = true;
                }
            }
        }

        return $ctx;
    }

    /** @return array{subject: string, html: string, text: string}|null */
    public static function renderByEventType(string $eventType, array $payload): ?array
    {
        $creatorId = (int) ($payload['creator_id'] ?? 0);
        if ($creatorId > 0 && Install::isSchemaReady()) {
            try {
                Install::ensureConnection();
                $ctx = self::buildContextForCreator(Database::pdo(), $creatorId);
                $payload = array_merge($ctx, array_filter($payload, static function ($v): bool {
                    return $v !== '' && $v !== null;
                }));
            } catch (Throwable $e) {
                // Fall back to payload
            }
        }

        if ($eventType === self::EVENT_REGISTRATION) {
            return self::renderRegistrationConfirmation($payload);
        }
        if ($eventType === self::EVENT_APPROVED) {
            return self::renderApprovalWelcome($payload);
        }
        if ($eventType === self::EVENT_COUPON_READY) {
            return self::renderCouponReady($payload);
        }
        if ($eventType === self::EVENT_REJECTED) {
            return self::renderApplicationRejected($payload);
        }
        if ($eventType === self::EVENT_RECONSIDERATION_SUBMITTED) {
            return self::renderReconsiderationSubmitted($payload);
        }
        if ($eventType === self::EVENT_RECONSIDERATION_REJECTED) {
            return self::renderReconsiderationRejected($payload);
        }
        if ($eventType === self::EVENT_ADMIN_RECONSIDERATION) {
            return self::renderAdminReconsiderationAlert($payload);
        }
        if ($eventType === self::EVENT_PERFORMANCE_REPORT) {
            return self::renderPerformanceReport($payload);
        }
        if ($eventType === self::EVENT_COMMISSION_AVAILABLE) {
            return self::renderCommissionAvailable($payload);
        }
        if ($eventType === self::EVENT_PAYOUT_REQUESTED) {
            return self::renderPayoutRequested($payload);
        }
        if ($eventType === self::EVENT_PAYOUT_STATUS) {
            return self::renderPayoutStatusUpdated($payload);
        }

        return null;
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderRegistrationConfirmation(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Creator'));
        $ref = self::esc((string) ($d['application_ref'] ?? ''));
        $regDate = self::esc((string) ($d['registered_at_ist'] ?? ''));
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $statusUrl = $portalBase !== '' ? $portalBase . '/login.php' : '#';

        $subject = 'Your Partnership Journey Starts Here!';

        $body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr><td style="padding-bottom:18px;">'
            . '<span style="display:inline-block;background:#F1EAFF;color:#5B2BE8;font-size:11px;font-weight:700;'
            . 'padding:5px 12px;border-radius:999px;letter-spacing:0.05em;">APPLICATION RECEIVED</span>'
            . '<h1 style="margin:14px 0 10px;font-size:25px;line-height:1.25;color:#161329;font-weight:800;">'
            . 'Great Things Begin with a Connection.</h1>'
            . '<p style="margin:0 0 12px;font-size:15px;line-height:1.65;color:#161329;">Hi ' . $name . ',</p>'
            . '<p style="margin:0 0 12px;font-size:15px;line-height:1.65;color:#565078;">'
            . 'Thank you for taking the first step towards becoming part of our partner community. '
            . 'We\'re excited to connect with passionate individuals who believe in sharing meaningful experiences, '
            . 'building genuine connections, and creating new opportunities.</p>'
            . '<p style="margin:0;font-size:15px;line-height:1.65;color:#565078;">'
            . 'Your application has been successfully received. Our team will review your details and keep you updated '
            . 'on the next steps. This is the beginning of something exciting, and we look forward to exploring what\'s possible together.</p>'
            . '</td></tr>'
            . '<tr><td style="padding:16px 18px;background:#FAF7FF;border:1px solid #E5DCFF;border-radius:12px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;color:#161329;">'
            . '<tr><td style="padding:5px 0;color:#565078;">Application Reference</td>'
            . '<td align="right" style="padding:5px 0;font-weight:700;font-family:monospace;">' . $ref . '</td></tr>'
            . '<tr><td style="padding:5px 0;color:#565078;">Registration Date</td>'
            . '<td align="right" style="padding:5px 0;font-weight:600;">' . $regDate . '</td></tr>'
            . '<tr><td style="padding:5px 0;color:#565078;">Review Status</td>'
            . '<td align="right" style="padding:5px 0;font-weight:700;color:#5B2BE8;">Pending Review</td></tr>'
            . '</table></td></tr>'
            . '<tr><td style="padding:22px 0 8px;">'
            . '<h2 style="margin:0 0 8px;font-size:16px;color:#161329;font-weight:700;">What happens next?</h2>'
            . '<p style="margin:0;font-size:14px;line-height:1.65;color:#565078;">'
            . '1. Our partner team reviews your profile and channel details.<br>'
            . '2. Once approved, we\'ll send your welcome email with access to your Partner Dashboard.<br>'
            . '3. You\'ll receive your personalized sharing tools to connect with your community at your own pace.</p>'
            . '</td></tr>'
            . '<tr><td align="center" style="padding:22px 0 8px;">'
            . '<a href="' . self::esc($statusUrl) . '" style="display:inline-block;background:#7545FF;color:#FFFFFF;'
            . 'font-size:15px;font-weight:700;text-decoration:none;padding:13px 30px;border-radius:8px;">Track Your Application</a>'
            . '</td></tr></table>';

        $text = "Great Things Begin with a Connection.\n\n"
            . "Hi " . (string) ($d['partner_name'] ?? 'Creator') . ",\n\n"
            . "Thank you for taking the first step towards becoming part of our partner community.\n"
            . "Your application has been successfully received.\n\n"
            . "Application Reference: " . (string) ($d['application_ref'] ?? '') . "\n"
            . "Registration Date: " . (string) ($d['registered_at_ist'] ?? '') . "\n"
            . "Review Status: Pending Review\n\n"
            . "Track Your Application: " . $statusUrl . "\n"
            . self::supportTextFooter($d);

        return [
            'subject' => $subject,
            'html' => self::wrapPartnerLayout($subject, 'Your Partner Hub application has been received.', $body, $d),
            'text' => $text,
        ];
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderApprovalWelcome(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Creator'));
        $pid = (int) ($d['creator_id'] ?? 0);
        $appRef = self::esc((string) ($d['application_ref'] ?? ''));
        $appDate = self::esc((string) ($d['approved_at_ist'] ?? ''));
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $dashUrl = $portalBase !== '' ? $portalBase . '/portal/dashboard.php' : '#';
        $couponPortalUrl = $portalBase !== '' ? $portalBase . '/portal/coupons.php' : '#';
        $refPortalUrl = $portalBase !== '' ? $portalBase . '/portal/referral-link.php' : '#';

        $subject = "You're In! Welcome to Our Partner Community";

        $couponCode = trim((string) ($d['coupon_code'] ?? ''));
        $couponIsActive = !array_key_exists('coupon_is_active', $d) || !empty($d['coupon_is_active']);
        if ($couponCode !== '' && $couponIsActive) {
            $condHtml = '';
            foreach ((array) ($d['coupon_conditions'] ?? []) as $cond) {
                $condHtml .= '&bull; ' . self::esc((string) $cond) . '<br>';
            }
            $couponCard = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="background:#FAF7FF;border:2px dashed #7545FF;border-radius:12px;margin:16px 0;">'
                . '<tr><td style="padding:18px 20px;text-align:center;">'
                . '<div style="font-size:11px;font-weight:700;color:#5B2BE8;text-transform:uppercase;letter-spacing:0.06em;">Your Personalized Coupon</div>'
                . '<div style="margin:8px 0;font-size:26px;font-weight:800;font-family:monospace;color:#161329;letter-spacing:0.08em;">'
                . self::esc($couponCode) . '</div>'
                . '<div style="font-size:15px;font-weight:700;color:#161329;margin-bottom:10px;">'
                . self::esc((string) ($d['coupon_discount_text'] ?? '')) . '</div>'
                . '<div style="font-size:13px;color:#565078;line-height:1.55;text-align:left;background:#FFFFFF;padding:12px 14px;border-radius:8px;">'
                . '<strong>Min Order:</strong> ' . self::esc((string) ($d['coupon_min_order_text'] ?? '')) . '<br>'
                . '<strong>Validity:</strong> ' . self::esc((string) ($d['coupon_validity_text'] ?? '')) . '<br>'
                . $condHtml
                . '</div>'
                . '<div style="margin-top:12px;"><a href="' . self::esc($couponPortalUrl) . '" '
                . 'style="display:inline-block;background:#161329;color:#D5FA62;font-size:13px;font-weight:700;text-decoration:none;padding:9px 18px;border-radius:6px;">'
                . 'Copy &amp; Share in Dashboard</a></div>'
                . '</td></tr></table>';
        } elseif ($couponCode !== '') {
            $couponCard = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="background:#FAF7FF;border:1px solid #E5DCFF;border-radius:12px;margin:16px 0;">'
                . '<tr><td style="padding:16px 18px;">'
                . '<span style="display:inline-block;background:#F1EAFF;color:#5B2BE8;font-size:10px;font-weight:800;padding:3px 9px;border-radius:999px;letter-spacing:0.04em;">ACTIVATION PENDING</span>'
                . '<div style="margin:8px 0 4px;font-size:20px;font-weight:800;font-family:monospace;color:#161329;letter-spacing:0.06em;">' . self::esc($couponCode) . '</div>'
                . '<p style="margin:0;font-size:13px;line-height:1.55;color:#565078;">'
                . 'Your personalized coupon code has been reserved and is currently undergoing final activation. '
                . 'It cannot be used at checkout yet — we\'ll notify you as soon as it\'s active.</p>'
                . '</td></tr></table>';
        } else {
            $couponCard = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="background:#FAF7FF;border:1px solid #E5DCFF;border-radius:10px;margin:16px 0;">'
                . '<tr><td style="padding:14px 16px;font-size:13px;color:#565078;">'
                . '<strong style="color:#161329;">Personalized Coupon:</strong> Not assigned yet. We\'ll notify you as soon as your personal code is ready.'
                . '</td></tr></table>';
        }

        $refUrl = trim((string) ($d['referral_url'] ?? ''));
        if (!empty($d['referral_active']) && $refUrl !== '') {
            $refCard = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="background:#F1EAFF;border:1px solid #D6C7FF;border-radius:12px;margin:16px 0;">'
                . '<tr><td style="padding:16px 18px;">'
                . '<div style="font-size:11px;font-weight:700;color:#5B2BE8;text-transform:uppercase;letter-spacing:0.06em;">Your Unique Referral Link</div>'
                . '<div style="margin:8px 0;padding:10px;background:#FFFFFF;border-radius:6px;font-family:monospace;font-size:12px;color:#161329;word-break:break-all;">'
                . self::esc($refUrl) . '</div>'
                . '<a href="' . self::esc($refPortalUrl) . '" '
                . 'style="display:inline-block;background:#7545FF;color:#FFFFFF;font-size:13px;font-weight:700;text-decoration:none;padding:9px 18px;border-radius:6px;">'
                . 'Copy &amp; Share Referral Link</a>'
                . '</td></tr></table>';
        } else {
            $refCard = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="background:#FAF7FF;border:1px solid #E5DCFF;border-radius:10px;margin:16px 0;">'
                . '<tr><td style="padding:14px 16px;font-size:13px;color:#565078;">'
                . '<strong style="color:#161329;">Referral Link:</strong> Currently unavailable. Once activated, your unique link will appear in your Partner Dashboard.'
                . '</td></tr></table>';
        }

        $commHtml = '';
        if (!empty($d['commission_enabled']) && !empty($d['commission_rate_text'])) {
            $commHtml .= '<tr><td style="padding:14px 16px;background:#FAF7FF;border:1px solid #E5DCFF;border-radius:10px;">'
                . '<div style="font-size:13px;font-weight:700;color:#161329;margin-bottom:6px;">Program Terms</div>'
                . '<div style="font-size:13px;color:#565078;line-height:1.55;">'
                . '<strong>Applicable Commission Rate:</strong> ' . self::esc((string) $d['commission_rate_text']) . '<br>'
                . '<strong>Holding Period:</strong> ' . (int) ($d['holding_days'] ?? 7) . ' days after delivery<br>';
            if (!empty($d['payout_enabled']) && !empty($d['min_withdrawal_text'])) {
                $commHtml .= '<strong>Minimum Withdrawal:</strong> ' . self::esc((string) $d['min_withdrawal_text']) . ' (UPI / Bank Transfer)';
            } else {
                $commHtml .= '<strong>Withdrawals:</strong> Currently pending activation.';
            }
            $commHtml .= '</div></td></tr>';
        }

        $body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr><td style="padding-bottom:16px;">'
            . '<span style="display:inline-block;background:#D5FA62;color:#161329;font-size:11px;font-weight:800;'
            . 'padding:5px 12px;border-radius:999px;letter-spacing:0.04em;">PARTNERSHIP APPROVED</span>'
            . '<h1 style="margin:14px 0 10px;font-size:25px;line-height:1.25;color:#161329;font-weight:800;">'
            . 'Welcome to Something Bigger.</h1>'
            . '<p style="margin:0 0 12px;font-size:15px;line-height:1.65;color:#161329;">Congratulations, ' . $name . '!</p>'
            . '<p style="margin:0 0 12px;font-size:15px;line-height:1.65;color:#565078;">'
            . 'We\'re delighted to officially welcome you to our partner community. Your creativity, your voice, and your '
            . 'connections have the potential to make a meaningful difference. We\'re excited to have you on board as we build something valuable together.</p>'
            . '<p style="margin:0;font-size:15px;line-height:1.65;color:#565078;">'
            . 'Your partnership journey starts today. Explore your personalized tools, share with your community, and discover new opportunities at your own pace.</p>'
            . '</td></tr>'
            . '<tr><td style="padding:14px 16px;background:#161329;color:#FFFFFF;border-radius:10px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:13px;">'
            . ($appRef !== '' ? '<tr><td style="color:#C8C2E6;">Application Reference</td><td align="right" style="font-weight:700;color:#D5FA62;font-family:monospace;">' . $appRef . '</td></tr>' : '')
            . '<tr><td style="color:#C8C2E6;padding-top:4px;">Account Status</td><td align="right" style="font-weight:700;padding-top:4px;">Approved</td></tr>'
            . '<tr><td style="color:#C8C2E6;padding-top:4px;">Approved Date</td><td align="right" style="font-weight:600;padding-top:4px;">' . $appDate . '</td></tr>'
            . '</table></td></tr>'
            . '<tr><td>' . $couponCard . $refCard . '</td></tr>'
            . $commHtml
            . '<tr><td style="padding:18px 0 8px;">'
            . '<h2 style="margin:0 0 8px;font-size:16px;color:#161329;font-weight:700;">Simple Next Steps</h2>'
            . '<p style="margin:0;font-size:14px;line-height:1.65;color:#565078;">'
            . '<strong>1. Explore:</strong> Sign in to your Partner Dashboard to review your tools.<br>'
            . '<strong>2. Share:</strong> Post authentically on Instagram, Facebook, WhatsApp, YouTube, or with your community.<br>'
            . '<strong>3. Track:</strong> Follow attributed orders and updates directly in your portal.</p>'
            . '</td></tr>'
            . '<tr><td align="center" style="padding:20px 0 8px;">'
            . '<a href="' . self::esc($dashUrl) . '" style="display:inline-block;background:#7545FF;color:#FFFFFF;'
            . 'font-size:15px;font-weight:700;text-decoration:none;padding:13px 30px;border-radius:8px;">Explore Your Partner Dashboard</a>'
            . '</td></tr></table>';

        $text = "Welcome to Something Bigger.\n\n"
            . "Congratulations, " . (string) ($d['partner_name'] ?? 'Creator') . "!\n\n"
            . ($appRef !== '' ? "Application Reference: " . (string) ($d['application_ref'] ?? '') . "\n" : '')
            . "Approved: " . (string) ($d['approved_at_ist'] ?? '') . "\n\n"
            . ($couponCode !== '' && $couponIsActive
                ? "Personalized Coupon: {$couponCode} (" . (string) ($d['coupon_discount_text'] ?? '') . ")\n"
                : ($couponCode !== '' ? "Personalized Coupon: {$couponCode} (Activation Pending — cannot be used at checkout yet)\n" : "Personalized Coupon: Not assigned yet.\n"))
            . (!empty($d['referral_active']) && $refUrl !== '' ? "Referral Link: {$refUrl}\n" : "Referral Link: Currently unavailable.\n")
            . "\nExplore Your Partner Dashboard: {$dashUrl}\n"
            . self::supportTextFooter($d);

        return [
            'subject' => $subject,
            'html' => self::wrapPartnerLayout($subject, 'Welcome to our partner community! Your account is approved.', $body, $d),
            'text' => $text,
        ];
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderCouponReady(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Creator'));
        $couponCode = (!array_key_exists('coupon_is_active', $d) || !empty($d['coupon_is_active']))
            ? trim((string) ($d['coupon_code'] ?? ''))
            : '';
        $refUrl = trim((string) ($d['referral_url'] ?? ''));
        $hasRef = !empty($d['referral_active']) && $refUrl !== '';
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $dashUrl = $portalBase !== '' ? $portalBase . '/portal/dashboard.php' : '#';
        $couponPortalUrl = $portalBase !== '' ? $portalBase . '/portal/coupons.php' : $dashUrl;
        $refPortalUrl = $portalBase !== '' ? $portalBase . '/portal/referral-link.php' : $dashUrl;

        $subject = 'Your Personalized Partner Benefits Are Ready!';

        $couponCard = '';
        if ($couponCode !== '') {
            $condHtml = '';
            foreach ((array) ($d['coupon_conditions'] ?? []) as $cond) {
                $condHtml .= '&bull; ' . self::esc((string) $cond) . '<br>';
            }
            $couponCard = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="background:#FAF7FF;border:2px dashed #7545FF;border-radius:12px;margin:16px 0;">'
                . '<tr><td style="padding:18px 20px;text-align:center;">'
                . '<div style="font-size:11px;font-weight:700;color:#5B2BE8;text-transform:uppercase;letter-spacing:0.06em;">Assigned Coupon Code</div>'
                . '<div style="margin:8px 0;font-size:28px;font-weight:800;font-family:monospace;color:#161329;letter-spacing:0.08em;">' . self::esc($couponCode) . '</div>'
                . '<div style="font-size:15px;font-weight:700;color:#5B2BE8;margin-bottom:10px;">' . self::esc((string) ($d['coupon_discount_text'] ?? '')) . '</div>'
                . '<div style="font-size:13px;color:#565078;line-height:1.55;text-align:left;background:#FFFFFF;padding:12px 14px;border-radius:8px;">'
                . '<strong>Min Order:</strong> ' . self::esc((string) ($d['coupon_min_order_text'] ?? '')) . '<br>'
                . '<strong>Validity:</strong> ' . self::esc((string) ($d['coupon_validity_text'] ?? '')) . '<br>'
                . $condHtml . '</div>'
                . '<div style="margin-top:12px;"><a href="' . self::esc($couponPortalUrl) . '" '
                . 'style="display:inline-block;background:#161329;color:#D5FA62;font-size:13px;font-weight:700;text-decoration:none;padding:9px 18px;border-radius:6px;">Copy &amp; Share Coupon</a></div>'
                . '</td></tr></table>';
        }

        $refCard = '';
        if ($hasRef) {
            $refCard = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="background:#F1EAFF;border:1px solid #D6C7FF;border-radius:12px;margin:16px 0;">'
                . '<tr><td style="padding:16px 18px;">'
                . '<div style="font-size:11px;font-weight:700;color:#5B2BE8;text-transform:uppercase;letter-spacing:0.06em;">Your Active Referral Link</div>'
                . '<div style="margin:8px 0;padding:10px;background:#FFFFFF;border-radius:6px;font-family:monospace;font-size:12px;color:#161329;word-break:break-all;">'
                . self::esc($refUrl) . '</div>'
                . '<a href="' . self::esc($refPortalUrl) . '" '
                . 'style="display:inline-block;background:#7545FF;color:#FFFFFF;font-size:13px;font-weight:700;text-decoration:none;padding:9px 18px;border-radius:6px;">Copy &amp; Share Referral Link</a>'
                . '</td></tr></table>';
        }

        $introLine = ($couponCode !== '' && $hasRef)
            ? 'Your personalized coupon and referral link are active and ready to share with your community.'
            : ($couponCode !== ''
                ? 'Your personalized partner coupon is active and ready to share with your community.'
                : 'Your personalized partner referral link is active and ready to share with your community.');

        $body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr><td style="padding-bottom:14px;">'
            . '<span style="display:inline-block;background:#D5FA62;color:#161329;font-size:11px;font-weight:800;padding:5px 12px;border-radius:999px;letter-spacing:0.04em;">PARTNER BENEFITS</span>'
            . '<h1 style="margin:14px 0 10px;font-size:24px;color:#161329;font-weight:800;">Something Special, Created for You.</h1>'
            . '<p style="margin:0 0 10px;font-size:15px;line-height:1.65;color:#161329;">Hi ' . $name . ',</p>'
            . '<p style="margin:0;font-size:15px;line-height:1.65;color:#565078;">' . self::esc($introLine) . '</p>'
            . '</td></tr>'
            . '<tr><td>' . $couponCard . $refCard . '</td></tr>'
            . '<tr><td style="padding:10px 0 6px;font-size:14px;line-height:1.6;color:#565078;">'
            . 'Share naturally through your Reels, Stories, WhatsApp updates, YouTube descriptions, or direct recommendations.'
            . '</td></tr>'
            . '<tr><td align="center" style="padding:20px 0 8px;">'
            . '<a href="' . self::esc($dashUrl) . '" style="display:inline-block;background:#7545FF;color:#FFFFFF;font-size:15px;font-weight:700;text-decoration:none;padding:13px 30px;border-radius:8px;">Open Partner Dashboard</a>'
            . '</td></tr></table>';

        $text = "Something Special, Created for You.\n\n"
            . "Hi " . (string) ($d['partner_name'] ?? 'Creator') . ",\n\n"
            . $introLine . "\n\n"
            . ($couponCode !== '' ? "Coupon: {$couponCode} (" . (string) ($d['coupon_discount_text'] ?? '') . ")\nMin Order: " . (string) ($d['coupon_min_order_text'] ?? '') . "\nValidity: " . (string) ($d['coupon_validity_text'] ?? '') . "\n" : '')
            . ($hasRef ? "Referral Link: {$refUrl}\n" : '')
            . "\nOpen Partner Dashboard: {$dashUrl}\n"
            . self::supportTextFooter($d);

        return [
            'subject' => $subject,
            'html' => self::wrapPartnerLayout($subject, 'Your personalized Partner Hub benefits are ready to share.', $body, $d),
            'text' => $text,
        ];
    }

    public static function enqueueRegistrationConfirmation(int $creatorId): void
    {
        self::enqueueSafe($creatorId, self::EVENT_REGISTRATION, self::TPL_REGISTRATION, 'partner_reg:' . $creatorId);
    }

    public static function enqueueApprovalWelcome(int $creatorId): void
    {
        self::enqueueSafe($creatorId, self::EVENT_APPROVED, self::TPL_APPROVED, 'partner_approved:' . $creatorId);
    }

    public static function enqueueCouponReady(int $creatorId, int $couponId): void
    {
        self::enqueueSafe($creatorId, self::EVENT_COUPON_READY, self::TPL_COUPON_READY, 'partner_coupon_ready:' . $creatorId . ':' . $couponId);
    }

    public static function enqueueRejectionNotice(int $creatorId): void
    {
        self::enqueueSafe($creatorId, self::EVENT_REJECTED, self::TPL_REJECTED, 'partner_rejected:' . $creatorId . ':' . gmdate('YmdHis'));
    }

    public static function enqueueReconsiderationSubmitted(int $creatorId, int $requestId): void
    {
        self::enqueueSafe($creatorId, self::EVENT_RECONSIDERATION_SUBMITTED, self::TPL_RECONSIDERATION_SUBMITTED, 'partner_recons_sub:' . $creatorId . ':' . $requestId);
        // Notify admin support email if configured
        try {
            if (!class_exists('NotificationQueueService') || !NotificationQueueService::tableReady()) {
                return;
            }
            $pdo = Database::pdo();
            $ctx = self::buildContextForCreator($pdo, $creatorId);
            $adminEmail = trim((string) ($ctx['support_email'] ?? ''));
            if ($adminEmail === '' && class_exists('SmtpSettingsService')) {
                $adminEmail = trim((string) (SmtpSettingsService::runtimeConfig()['from_email'] ?? ''));
            }
            if ($adminEmail === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                return;
            }
            NotificationQueueService::enqueue(
                self::EVENT_ADMIN_RECONSIDERATION,
                'email',
                $adminEmail,
                'admin_partner_recons:' . $creatorId,
                self::TPL_ADMIN_RECONSIDERATION,
                ['creator_id' => $creatorId, 'request_id' => $requestId, 'application_ref' => $ctx['application_ref'], 'partner_name' => $ctx['partner_name']],
                'admin_recons_req:' . $requestId
            );
        } catch (Throwable $e) {
            error_log('PartnerEmailRenderer::enqueueReconsiderationSubmitted admin alert failed: ' . $e->getMessage());
        }
    }

    public static function enqueueReconsiderationRejected(int $creatorId, int $requestId): void
    {
        self::enqueueSafe($creatorId, self::EVENT_RECONSIDERATION_REJECTED, self::TPL_RECONSIDERATION_REJECTED, 'partner_recons_rej:' . $creatorId . ':' . $requestId);
    }

    public static function enqueueCommissionAvailable(int $creatorId, int $commissionId, int $amountPaise): void
    {
        self::enqueueEventWithPayload(
            $creatorId,
            self::EVENT_COMMISSION_AVAILABLE,
            'partner.commission.available.email',
            ['commission_id' => $commissionId, 'amount_paise' => $amountPaise],
            'partner_comm_avail:' . $commissionId
        );
    }

    public static function enqueuePayoutRequested(int $creatorId, string $requestNumber, int $amountPaise): void
    {
        self::enqueueEventWithPayload(
            $creatorId,
            self::EVENT_PAYOUT_REQUESTED,
            'partner.payout.requested.email',
            ['request_number' => $requestNumber, 'amount_paise' => $amountPaise],
            'partner_payout_req:' . $requestNumber
        );
    }

    public static function enqueuePayoutStatus(int $creatorId, int $requestId, string $requestNumber, string $status, int $amountPaise, string $note = ''): void
    {
        self::enqueueEventWithPayload(
            $creatorId,
            self::EVENT_PAYOUT_STATUS,
            'partner.payout.status_updated.email',
            ['request_id' => $requestId, 'request_number' => $requestNumber, 'payout_status' => $status, 'amount_paise' => $amountPaise, 'note' => $note],
            'partner_payout_st:' . $requestId . ':' . $status
        );
    }

    private static function enqueueEventWithPayload(int $creatorId, string $eventType, string $templateKey, array $extra, string $idemKey): void
    {
        try {
            if ($creatorId <= 0 || !class_exists('NotificationQueueService') || !NotificationQueueService::tableReady()) {
                return;
            }
            $ctx = self::buildContextForCreator(Database::pdo(), $creatorId);
            $email = trim((string) ($ctx['partner_email'] ?? ''));
            if ($email === '') {
                return;
            }
            $payload = array_merge(['creator_id' => $creatorId, 'application_ref' => $ctx['application_ref'], 'partner_name' => $ctx['partner_name']], $extra);
            NotificationQueueService::enqueue($eventType, 'email', $email, 'partner_creator:' . $creatorId, $templateKey, $payload, $idemKey);
        } catch (Throwable $e) {
            error_log('PartnerEmailRenderer::enqueueEventWithPayload failed: ' . $e->getMessage());
        }
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderCommissionAvailable(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Partner'));
        $amt = '₹' . number_format(((int) ($d['amount_paise'] ?? 0)) / 100, 2);
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $url = $portalBase !== '' ? $portalBase . '/portal/earnings.php' : '#';
        $subject = 'Commission Released to Your Available Balance (' . $amt . ')';
        $body = '<h1 style="margin:0 0 10px;font-size:22px;color:#161329;font-weight:800;">Commission Released!</h1>'
            . '<p style="font-size:15px;color:#161329;">Hi ' . $name . ',</p>'
            . '<p style="font-size:14px;color:#565078;"><strong>' . self::esc($amt) . '</strong> has completed its holding period and is now available in your Partner Hub balance.</p>'
            . self::ctaButton($url, 'View Earnings & Withdrawals');
        $text = "Hi " . (string) ($d['partner_name'] ?? 'Partner') . ",\n\n{$amt} has completed its holding period and is now available in your Partner Hub balance.\n"
            . ($url !== '#' ? "\nView Earnings: {$url}\n" : '') . self::supportTextFooter($d);

        return ['subject' => $subject, 'html' => self::wrapPartnerLayout($subject, 'Commission is now available for withdrawal.', $body, $d), 'text' => $text];
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderPayoutRequested(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Partner'));
        $reqNum = self::esc((string) ($d['request_number'] ?? ''));
        $amt = '₹' . number_format(((int) ($d['amount_paise'] ?? 0)) / 100, 2);
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $url = $portalBase !== '' ? $portalBase . '/portal/payouts.php' : '#';
        $subject = 'Withdrawal Request Received (' . (string) ($d['request_number'] ?? '') . ')';
        $body = '<h1 style="margin:0 0 10px;font-size:22px;color:#161329;font-weight:800;">Withdrawal Request Submitted</h1>'
            . '<p style="font-size:15px;color:#161329;">Hi ' . $name . ',</p>'
            . '<p style="font-size:14px;color:#565078;">We received your withdrawal request <strong>' . $reqNum . '</strong> for <strong>' . self::esc($amt) . '</strong>. You can track its status anytime in your Payouts page.</p>'
            . self::ctaButton($url, 'Track Withdrawal');
        $text = "Hi " . (string) ($d['partner_name'] ?? 'Partner') . ",\n\nYour withdrawal request " . (string) ($d['request_number'] ?? '') . " for {$amt} has been received.\n"
            . ($url !== '#' ? "\nTrack Withdrawal: {$url}\n" : '') . self::supportTextFooter($d);

        return ['subject' => $subject, 'html' => self::wrapPartnerLayout($subject, 'Your withdrawal request has been received.', $body, $d), 'text' => $text];
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderPayoutStatusUpdated(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Partner'));
        $reqNum = self::esc((string) ($d['request_number'] ?? ''));
        $st = strtolower(trim((string) ($d['payout_status'] ?? 'updated')));
        $amt = '₹' . number_format(((int) ($d['amount_paise'] ?? 0)) / 100, 2);
        $note = trim((string) ($d['note'] ?? ''));
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $url = $portalBase !== '' ? $portalBase . '/portal/payouts.php' : '#';
        $stTitle = ucfirst($st);
        $subject = "Withdrawal {$stTitle} — " . (string) ($d['request_number'] ?? '');
        $noteHtml = $note !== '' ? '<p style="font-size:14px;color:#161329;"><strong>Details:</strong> ' . self::esc($note) . '</p>' : '';
        $body = '<h1 style="margin:0 0 10px;font-size:22px;color:#161329;font-weight:800;">Withdrawal ' . self::esc($stTitle) . '</h1>'
            . '<p style="font-size:15px;color:#161329;">Hi ' . $name . ',</p>'
            . '<p style="font-size:14px;color:#565078;">Your withdrawal request <strong>' . $reqNum . '</strong> (' . self::esc($amt) . ') is now <strong>' . self::esc($stTitle) . '</strong>.</p>'
            . $noteHtml
            . self::ctaButton($url, 'View Payout Details');
        $text = "Hi " . (string) ($d['partner_name'] ?? 'Partner') . ",\n\nYour withdrawal request " . (string) ($d['request_number'] ?? '') . " ({$amt}) is now {$stTitle}.\n"
            . ($note !== '' ? "Details: {$note}\n" : '')
            . ($url !== '#' ? "\nView Payout Details: {$url}\n" : '') . self::supportTextFooter($d);

        return ['subject' => $subject, 'html' => self::wrapPartnerLayout($subject, 'Withdrawal status update.', $body, $d), 'text' => $text];
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderApplicationRejected(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Creator'));
        $ref = self::esc((string) ($d['application_ref'] ?? ''));
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $statusUrl = $portalBase !== '' ? $portalBase . '/login.php' : '#';
        $feedback = trim((string) ($d['rejection_feedback'] ?? ''));
        $blocked = !empty($d['reconsideration_blocked']);
        $eligibleIst = trim((string) ($d['reconsideration_eligible_at_ist'] ?? ''));

        $subject = 'Update on Your Partner Hub Application (' . (string) ($d['application_ref'] ?? '') . ')';
        $reconsNote = $blocked
            ? 'Further reconsideration requests are not available for this application.'
            : ($eligibleIst !== '' && $eligibleIst !== '—'
                ? 'You can sign in to view details and request reconsideration starting <strong>' . self::esc($eligibleIst) . '</strong>.'
                : 'You can sign in to view details and submit a reconsideration request.');

        $body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr><td style="padding-bottom:16px;">'
            . '<h1 style="margin:0 0 10px;font-size:23px;line-height:1.25;color:#161329;font-weight:800;">Application Status Update</h1>'
            . '<p style="margin:0 0 12px;font-size:15px;line-height:1.65;color:#161329;">Hi ' . $name . ',</p>'
            . '<p style="margin:0 0 12px;font-size:15px;line-height:1.65;color:#565078;">Thank you for your interest in joining Partner Hub. After reviewing your application (<strong>' . $ref . '</strong>), we are unable to approve it at this time.</p>'
            . ($feedback !== '' ? '<div style="margin:14px 0;padding:14px 16px;background:#FAF7FF;border:1px solid #E5DCFF;border-radius:10px;font-size:14px;color:#161329;"><strong>Reviewer Feedback:</strong><br>' . nl2br(self::esc($feedback)) . '</div>' : '')
            . '<p style="margin:12px 0 18px;font-size:14px;line-height:1.6;color:#565078;">' . $reconsNote . '</p>'
            . self::ctaButton($statusUrl, 'View Application Status')
            . '</td></tr></table>';

        $text = "Hi " . (string) ($d['partner_name'] ?? 'Creator') . ",\n\n"
            . "Your Partner Hub application (" . (string) ($d['application_ref'] ?? '') . ") was not approved at this time.\n"
            . ($feedback !== '' ? "\nReviewer Feedback:\n{$feedback}\n" : '')
            . ($statusUrl !== '#' ? "\nView Application Status: {$statusUrl}\n" : '')
            . self::supportTextFooter($d);

        return ['subject' => $subject, 'html' => self::wrapPartnerLayout($subject, 'An update on your Partner Hub application.', $body, $d), 'text' => $text];
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderReconsiderationSubmitted(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Creator'));
        $ref = self::esc((string) ($d['application_ref'] ?? ''));
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $statusUrl = $portalBase !== '' ? $portalBase . '/login.php' : '#';
        $subject = 'Reconsideration Request Received (' . (string) ($d['application_ref'] ?? '') . ')';

        $body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr><td style="padding-bottom:16px;">'
            . '<h1 style="margin:0 0 10px;font-size:23px;line-height:1.25;color:#161329;font-weight:800;">Reconsideration Request Received</h1>'
            . '<p style="margin:0 0 12px;font-size:15px;line-height:1.65;color:#161329;">Hi ' . $name . ',</p>'
            . '<p style="margin:0 0 16px;font-size:15px;line-height:1.65;color:#565078;">We have received your reconsideration request for application <strong>' . $ref . '</strong>. Our review team will evaluate your updated details and notify you once a decision is made.</p>'
            . self::ctaButton($statusUrl, 'Check Application Status')
            . '</td></tr></table>';

        $text = "Hi " . (string) ($d['partner_name'] ?? 'Creator') . ",\n\n"
            . "We have received your reconsideration request for application " . (string) ($d['application_ref'] ?? '') . ". Our team will review it and update you soon.\n"
            . ($statusUrl !== '#' ? "\nCheck Status: {$statusUrl}\n" : '')
            . self::supportTextFooter($d);

        return ['subject' => $subject, 'html' => self::wrapPartnerLayout($subject, 'Your reconsideration request is under review.', $body, $d), 'text' => $text];
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderReconsiderationRejected(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Creator'));
        $ref = self::esc((string) ($d['application_ref'] ?? ''));
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $statusUrl = $portalBase !== '' ? $portalBase . '/login.php' : '#';
        $feedback = trim((string) ($d['rejection_feedback'] ?? ''));
        $blocked = !empty($d['reconsideration_blocked']);
        $eligibleIst = trim((string) ($d['reconsideration_eligible_at_ist'] ?? ''));

        $subject = 'Reconsideration Review Update (' . (string) ($d['application_ref'] ?? '') . ')';
        $nextNote = $blocked
            ? 'Further reconsideration requests are not permitted for this application.'
            : ($eligibleIst !== '' && $eligibleIst !== '—'
                ? 'You may submit another reconsideration request starting <strong>' . self::esc($eligibleIst) . '</strong>.'
                : 'You may sign in to view your current application status.');

        $body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr><td style="padding-bottom:16px;">'
            . '<h1 style="margin:0 0 10px;font-size:23px;line-height:1.25;color:#161329;font-weight:800;">Reconsideration Review Update</h1>'
            . '<p style="margin:0 0 12px;font-size:15px;line-height:1.65;color:#161329;">Hi ' . $name . ',</p>'
            . '<p style="margin:0 0 12px;font-size:15px;line-height:1.65;color:#565078;">Thank you for submitting your reconsideration request for application <strong>' . $ref . '</strong>. After careful review, we are unable to approve the application at this stage.</p>'
            . ($feedback !== '' ? '<div style="margin:14px 0;padding:14px 16px;background:#FAF7FF;border:1px solid #E5DCFF;border-radius:10px;font-size:14px;color:#161329;"><strong>Reviewer Feedback:</strong><br>' . nl2br(self::esc($feedback)) . '</div>' : '')
            . '<p style="margin:12px 0 18px;font-size:14px;line-height:1.6;color:#565078;">' . $nextNote . '</p>'
            . self::ctaButton($statusUrl, 'View Application Status')
            . '</td></tr></table>';

        $text = "Hi " . (string) ($d['partner_name'] ?? 'Creator') . ",\n\n"
            . "Your reconsideration request for application " . (string) ($d['application_ref'] ?? '') . " was not approved.\n"
            . ($feedback !== '' ? "\nReviewer Feedback:\n{$feedback}\n" : '')
            . ($statusUrl !== '#' ? "\nView Status: {$statusUrl}\n" : '')
            . self::supportTextFooter($d);

        return ['subject' => $subject, 'html' => self::wrapPartnerLayout($subject, 'Reconsideration review update for your Partner Hub application.', $body, $d), 'text' => $text];
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderAdminReconsiderationAlert(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Partner'));
        $ref = self::esc((string) ($d['application_ref'] ?? ''));
        $subject = 'Partner Reconsideration Requested — ' . (string) ($d['application_ref'] ?? '');
        $body = '<p style="font-size:15px;color:#161329;">Partner <strong>' . $name . '</strong> (<code>' . $ref . '</code>) has submitted a reconsideration request. Please review it in Partner Management &rarr; Applications.</p>';
        $text = "Partner " . (string) ($d['partner_name'] ?? 'Partner') . " (" . (string) ($d['application_ref'] ?? '') . ") has submitted a reconsideration request. Please review it in Partner Management -> Applications.";

        return ['subject' => $subject, 'html' => self::wrapPartnerLayout($subject, 'New partner reconsideration request awaiting review.', $body, $d), 'text' => $text];
    }

    /** @return array{subject: string, html: string, text: string, attachments?: list<array{filename: string, mime: string, content: string}>} */
    public static function renderPerformanceReport(array $d): array
    {
        if (!class_exists('PartnerReportService')) {
            $svc = APNI_TOKRI_ROOT . '/includes/admin/partner_report_service.php';
            if (is_file($svc)) {
                require_once $svc;
            }
        }
        if (!class_exists('ReportCsvExport')) {
            $csvLib = APNI_TOKRI_ROOT . '/includes/reports/csv_export.php';
            if (is_file($csvLib)) {
                require_once $csvLib;
            }
        }
        if (!class_exists('PartnerCommissionService')) {
            $commLib = APNI_TOKRI_ROOT . '/includes/commerce/partner_commission.php';
            if (is_file($commLib)) {
                require_once $commLib;
            }
        }
        if (!class_exists('PartnerPayoutService')) {
            $payLib = APNI_TOKRI_ROOT . '/includes/commerce/partner_payout.php';
            if (is_file($payLib)) {
                require_once $payLib;
            }
        }

        $cid = (int) ($d['creator_id'] ?? 0);
        $startIst = trim((string) ($d['period_start_ist'] ?? gmdate('Y-m-d', strtotime('-7 days'))));
        $endIst = trim((string) ($d['period_end_ist'] ?? gmdate('Y-m-d', strtotime('-1 day'))));
        $includeComm = !array_key_exists('include_commission', $d) || !empty($d['include_commission']);
        $includeAttr = !array_key_exists('include_attribution', $d) || !empty($d['include_attribution']);

        $attachments = [];
        $summary = [
            'period_label' => $startIst . ' to ' . $endIst . ' (IST)',
            'total_orders' => 0,
            'delivered_orders' => 0,
            'pending_orders' => 0,
            'cancelled_orders' => 0,
            'refunded_orders' => 0,
            'coupon_orders' => 0,
            'referral_orders' => 0,
            'net_product_sales_paise' => 0,
            'commission_enabled' => false,
            'period_commission_earned_paise' => 0,
            'period_commission_pending_paise' => 0,
            'period_commission_on_hold_paise' => 0,
            'period_commission_available_paise' => 0,
            'period_commission_reversed_paise' => 0,
            'period_commission_paid_paise' => 0,
            'current_balances' => ['pending_paise' => 0, 'on_hold_paise' => 0, 'available_paise' => 0, 'paid_paise' => 0],
        ];

        if ($cid > 0 && class_exists('PartnerReportService') && Install::isSchemaReady()) {
            Install::ensureConnection();
            $att = PartnerReportService::buildCsvAttachment(Database::pdo(), $cid, $startIst, $endIst, $includeComm);
            $summary = $att['summary'];
            $attachments[] = [
                'filename' => $att['filename'],
                'mime' => $att['mime'],
                'content' => $att['content'],
            ];
        }

        $name = self::esc((string) ($d['partner_name'] ?? 'Partner'));
        $ref = self::esc((string) ($d['application_ref'] ?? ''));
        $periodLabel = (string) ($summary['period_label'] ?? ($startIst . ' to ' . $endIst . ' (IST)'));
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $dashUrl = $portalBase !== '' ? $portalBase . '/portal/dashboard.php' : '#';
        $subject = 'Your Partner Performance Report (' . $periodLabel . ')';
        $fmt = static function (int $paise): string {
            return '₹' . number_format($paise / 100, 2);
        };

        $attrHtml = $includeAttr
            ? '<tr><td style="padding:5px 0;color:#565078;">Coupon / Referral Orders</td>'
              . '<td style="padding:5px 0;text-align:right;font-weight:700;">'
              . (int) $summary['coupon_orders'] . ' Coupon &bull; ' . (int) $summary['referral_orders'] . ' Referral</td></tr>'
            : '';

        $commHtml = '';
        $commText = '';
        if (!empty($summary['commission_enabled'])) {
            $bal = $summary['current_balances'] ?? [];
            $nr = $summary['next_release'] ?? null;
            $nrHtml = is_array($nr)
                ? '<tr><td style="padding:3px 0;color:#565078;">Next Expected Release</td><td style="text-align:right;font-weight:700;">'
                  . self::esc($fmt((int) $nr['amount_paise'])) . ' (' . self::esc((string) $nr['release_ist']) . ')</td></tr>'
                : '';
            $commHtml = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:14px 0;padding:14px 16px;background:#FAF7FF;border:1px solid #E5DCFF;border-radius:12px;font-size:13px;color:#161329;">'
                . '<tr><td colspan="2" style="padding-bottom:8px;font-weight:800;color:#5B2BE8;text-transform:uppercase;font-size:11px;letter-spacing:0.05em;">Reporting-Period Commission Summary</td></tr>'
                . '<tr><td style="padding:4px 0;color:#565078;">Earned (Net of Reversals)</td><td style="text-align:right;font-weight:700;">' . self::esc($fmt((int) $summary['period_commission_earned_paise'])) . '</td></tr>'
                . '<tr><td style="padding:4px 0;color:#565078;">Pending / On Hold / Available</td><td style="text-align:right;">'
                . self::esc($fmt((int) $summary['period_commission_pending_paise'])) . ' / '
                . self::esc($fmt((int) $summary['period_commission_on_hold_paise'])) . ' / '
                . self::esc($fmt((int) $summary['period_commission_available_paise'])) . '</td></tr>'
                . '<tr><td style="padding:4px 0;color:#565078;">Reversed / Paid in Period</td><td style="text-align:right;">'
                . self::esc($fmt((int) $summary['period_commission_reversed_paise'])) . ' / '
                . self::esc($fmt((int) $summary['period_commission_paid_paise'])) . '</td></tr>'
                . '<tr><td colspan="2" style="padding:10px 0 4px;border-top:1px solid #E5DCFF;font-weight:800;color:#161329;font-size:12px;">Current Account Balances &amp; Withdrawals (As of Now)</td></tr>'
                . '<tr><td style="padding:3px 0;color:#565078;">Available for Withdrawal / In Progress / Total Withdrawn</td><td style="text-align:right;font-weight:700;">'
                . self::esc($fmt((int) ($bal['available_paise'] ?? 0))) . ' / '
                . self::esc($fmt((int) ($bal['reserved_paise'] ?? 0))) . ' / '
                . self::esc($fmt((int) ($bal['paid_paise'] ?? 0))) . '</td></tr>'
                . $nrHtml
                . '</table>';

            $commText = "\nReporting-Period Commission Summary:\n"
                . '- Earned (Net): ' . $fmt((int) $summary['period_commission_earned_paise']) . "\n"
                . '- Pending / On Hold / Available: ' . $fmt((int) $summary['period_commission_pending_paise']) . ' / ' . $fmt((int) $summary['period_commission_on_hold_paise']) . ' / ' . $fmt((int) $summary['period_commission_available_paise']) . "\n"
                . '- Reversed / Paid: ' . $fmt((int) $summary['period_commission_reversed_paise']) . ' / ' . $fmt((int) $summary['period_commission_paid_paise']) . "\n"
                . "Current Account Balances & Withdrawals (As of Now):\n"
                . '- Available: ' . $fmt((int) ($bal['available_paise'] ?? 0)) . ' | Withdrawal in Progress: ' . $fmt((int) ($bal['reserved_paise'] ?? 0)) . ' | Total Withdrawn: ' . $fmt((int) ($bal['paid_paise'] ?? 0)) . "\n"
                . (is_array($nr) ? ('- Next Expected Release: ' . $fmt((int) $nr['amount_paise']) . ' (' . $nr['release_ist'] . ")\n") : '');
        }

        $body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr><td style="padding-bottom:14px;">'
            . '<span style="display:inline-block;background:#F1EAFF;color:#5B2BE8;font-size:11px;font-weight:700;padding:5px 12px;border-radius:999px;letter-spacing:0.05em;">PERFORMANCE REPORT</span>'
            . '<h1 style="margin:12px 0 8px;font-size:23px;line-height:1.25;color:#161329;font-weight:800;">Your Partner Performance Summary</h1>'
            . '<p style="margin:0 0 8px;font-size:15px;line-height:1.6;color:#161329;">Hi ' . $name . ',</p>'
            . '<p style="margin:0;font-size:14px;line-height:1.6;color:#565078;">Here is your performance summary for <strong>' . self::esc($periodLabel) . '</strong> (Ref: <code>' . $ref . '</code>). Your order-wise CSV statement is attached.</p>'
            . '</td></tr>'
            . '<tr><td style="padding:14px 16px;background:#FAF7FF;border:1px solid #E5DCFF;border-radius:12px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:13px;color:#161329;">'
            . '<tr><td style="padding:5px 0;color:#565078;">Net Product Sales</td><td style="padding:5px 0;text-align:right;font-weight:800;font-size:16px;color:#5B2BE8;">' . self::esc($fmt((int) $summary['net_product_sales_paise'])) . '</td></tr>'
            . '<tr><td style="padding:5px 0;color:#565078;">Total Attributed Orders</td><td style="padding:5px 0;text-align:right;font-weight:700;">' . (int) $summary['total_orders'] . '</td></tr>'
            . '<tr><td style="padding:5px 0;color:#565078;">Delivered / Pending / Cancelled / Refunded</td><td style="padding:5px 0;text-align:right;">'
            . (int) $summary['delivered_orders'] . ' / ' . (int) $summary['pending_orders'] . ' / ' . (int) $summary['cancelled_orders'] . ' / ' . (int) $summary['refunded_orders'] . '</td></tr>'
            . $attrHtml
            . '</table></td></tr>'
            . '<tr><td>' . $commHtml . '</td></tr>'
            . '<tr><td style="padding-top:14px;">' . self::ctaButton($dashUrl, 'View Partner Dashboard') . '</td></tr>'
            . '</table>';

        $text = "Hi " . (string) ($d['partner_name'] ?? 'Partner') . ",\n\n"
            . "Your Partner Performance Report for {$periodLabel} (Ref: " . (string) ($d['application_ref'] ?? '') . ") is attached.\n\n"
            . "Net Product Sales: " . $fmt((int) $summary['net_product_sales_paise']) . "\n"
            . "Orders: Total " . (int) $summary['total_orders'] . " (Delivered " . (int) $summary['delivered_orders'] . ", Pending " . (int) $summary['pending_orders'] . ", Cancelled " . (int) $summary['cancelled_orders'] . ", Refunded " . (int) $summary['refunded_orders'] . ")\n"
            . ($includeAttr ? "Attribution: " . (int) $summary['coupon_orders'] . " Coupon, " . (int) $summary['referral_orders'] . " Referral\n" : '')
            . $commText
            . ($dashUrl !== '#' ? "\nView Partner Dashboard: {$dashUrl}\n" : '')
            . self::supportTextFooter($d);

        return [
            'subject' => $subject,
            'html' => self::wrapPartnerLayout($subject, 'Your Partner Hub performance summary and order statement.', $body, $d),
            'text' => $text,
            'attachments' => $attachments,
        ];
    }

    private static function enqueueSafe(int $creatorId, string $eventType, string $templateKey, string $idempotencyKey): void
    {
        try {
            if ($creatorId <= 0 || !class_exists('NotificationQueueService') || !NotificationQueueService::tableReady()) {
                return;
            }
            $ctx = self::buildContextForCreator(Database::pdo(), $creatorId);
            $email = trim((string) ($ctx['partner_email'] ?? ''));
            if ($email === '') {
                return;
            }
            NotificationQueueService::enqueue(
                $eventType,
                'email',
                $email,
                'partner_creator:' . $creatorId,
                $templateKey,
                ['creator_id' => $creatorId, 'application_ref' => $ctx['application_ref'], 'partner_name' => $ctx['partner_name'], 'coupon_code' => $ctx['coupon_code']],
                $idempotencyKey
            );
        } catch (Throwable $e) {
            error_log('PartnerEmailRenderer::enqueueSafe failed: ' . $e->getMessage());
        }
    }

    private static function wrapPartnerLayout(string $title, string $preheader, string $bodyHtml, array $d): string
    {
        $logoUrl = trim((string) ($d['logo_url'] ?? ''));
        $logoAlt = trim((string) ($d['logo_alt'] ?? 'Partner Hub'));
        $brandHtml = $logoUrl !== ''
            ? '<td style="padding-right:12px;vertical-align:middle;"><img src="' . self::esc($logoUrl) . '" alt="' . self::esc($logoAlt) . '" height="34" style="height:34px;width:auto;max-width:150px;display:block;border:0;"></td>'
            : '';
        $supEmail = trim((string) ($d['support_email'] ?? ''));
        $supPhone = trim((string) ($d['support_phone'] ?? ''));
        $supLine = '';
        if ($supEmail !== '' || $supPhone !== '') {
            $parts = [];
            if ($supEmail !== '') {
                $parts[] = 'Email: ' . self::esc($supEmail);
            }
            if ($supPhone !== '') {
                $parts[] = 'Phone: ' . self::esc($supPhone);
            }
            $supLine = '<div style="margin-bottom:6px;">Need help? ' . implode(' &middot; ', $parts) . '</div>';
        }

        return "<!DOCTYPE html>\r\n<html lang=\"en\">\r\n<head>\r\n<meta charset=\"utf-8\">\r\n"
            . "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">\r\n"
            . "<title>" . self::esc($title) . "</title>\r\n"
            . "<style>@media only screen and (max-width:620px){.ph-container{width:100%!important;border-radius:0!important;}.ph-pad{padding:20px 16px!important;}}</style>\r\n"
            . "</head>\r\n<body style=\"margin:0;padding:0;background:#FAF7FF;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#161329;\">\r\n"
            . "<div style=\"display:none;max-height:0;overflow:hidden;opacity:0;\">" . self::esc($preheader) . "</div>\r\n"
            . "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"background:#FAF7FF;padding:24px 12px;\">\r\n"
            . "<tr><td align=\"center\">\r\n"
            . "<table role=\"presentation\" class=\"ph-container\" width=\"600\" cellpadding=\"0\" cellspacing=\"0\" style=\"max-width:600px;width:100%;background:#FFFFFF;border-radius:14px;overflow:hidden;border:1px solid #E5DCFF;\">\r\n"
            . "<tr><td style=\"background:#161329;padding:18px 26px;\">\r\n"
            . "<table role=\"presentation\" cellpadding=\"0\" cellspacing=\"0\"><tr>\r\n"
            . $brandHtml
            . "<td style=\"vertical-align:middle;\"><span style=\"color:#FFFFFF;font-size:19px;font-weight:800;letter-spacing:0.02em;\">Partner Hub</span>"
            . "<span style=\"display:inline-block;margin-left:8px;background:#29244E;color:#D5FA62;font-size:10px;font-weight:700;padding:3px 8px;border-radius:999px;vertical-align:middle;\">CREATOR COMMUNITY</span></td>\r\n"
            . "</tr></table>\r\n</td></tr>\r\n"
            . "<tr><td class=\"ph-pad\" style=\"padding:28px 26px;\">\r\n" . $bodyHtml . "\r\n</td></tr>\r\n"
            . "<tr><td style=\"background:#FAF7FF;padding:18px 26px;border-top:1px solid #E5DCFF;font-size:12px;color:#565078;line-height:1.5;\">\r\n"
            . $supLine
            . "<div>&copy; " . date('Y') . " Partner Hub. All rights reserved.</div>\r\n"
            . "</td></tr>\r\n</table>\r\n</td></tr>\r\n</table>\r\n</body>\r\n</html>";
    }

    private static function supportTextFooter(array $d): string
    {
        $parts = [];
        if (!empty($d['support_email'])) {
            $parts[] = 'Email: ' . $d['support_email'];
        }
        if (!empty($d['support_phone'])) {
            $parts[] = 'Phone: ' . $d['support_phone'];
        }

        return $parts !== [] ? ("\nSupport: " . implode(' | ', $parts) . "\n") : '';
    }

    public static function resolvePortalBaseUrl(PDO $pdo): string
    {
        try {
            $stmt = $pdo->prepare("SELECT setting_value FROM partner_settings WHERE setting_key = 'partner_hub_base_url' LIMIT 1");
            $stmt->execute();
            $configured = rtrim(trim((string) ($stmt->fetchColumn() ?: '')), '/');
            if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_URL)) {
                $scheme = strtolower((string) (parse_url($configured, PHP_URL_SCHEME) ?? ''));
                if (in_array($scheme, ['http', 'https'], true)) {
                    return $configured;
                }
            }
        } catch (Throwable $e) {
            // Fall back safely when table/setting is unavailable
        }

        if (class_exists('PartnerReferralService')) {
            $base = PartnerReferralService::canonicalStorefrontBaseUrl($pdo);
            if ($base !== '') {
                if (!class_exists('PartnerBrandingService') && defined('APNI_TOKRI_ROOT')) {
                    $pbFile = APNI_TOKRI_ROOT . '/includes/admin/partner_branding.php';
                    if (is_file($pbFile)) {
                        require_once $pbFile;
                    }
                }
                $hubDir = class_exists('PartnerBrandingService') ? basename(PartnerBrandingService::partnerHubRoot()) : 'veggie_tokri_partner_hub';
                $mainDir = defined('APNI_TOKRI_ROOT') ? basename(APNI_TOKRI_ROOT) : 'veggie_tokri';
                $rootBase = preg_replace('#/(?:' . preg_quote($mainDir, '#') . '|Apni_Tokri)$#', '', $base);
                return rtrim((string) $rootBase, '/') . '/' . $hubDir;
            }
        }

        return '';
    }

    private static function resolveLogoUrl(PDO $pdo): string
    {
        $base = class_exists('PartnerReferralService') ? PartnerReferralService::canonicalStorefrontBaseUrl($pdo) : '';
        if ($base === '' || strpos($base, 'http') !== 0) {
            return '';
        }
        if (class_exists('BrandingSettings')) {
            $stored = trim((string) AppSettings::get(BrandingSettings::KEY_LOGO_PATH, ''));
            $rel = $stored !== '' ? $stored : BrandingSettings::DEFAULT_LOGO;
            $absFile = APNI_TOKRI_ROOT . '/' . ltrim($rel, '/');
            if ($rel !== '' && is_file($absFile)) {
                return rtrim($base, '/') . '/' . ltrim($rel, '/');
            }
        }

        return '';
    }

    private static function formatUtcToIst(?string $utc): string
    {
        if ($utc === null || trim($utc) === '') {
            return '—';
        }
        try {
            return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('Asia/Kolkata'))
                ->format('d M Y, h:i A \I\S\T');
        } catch (Throwable $e) {
            return $utc;
        }
    }

    private static function esc(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function ctaButton(string $url, string $label): string
    {
        return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:6px 0 4px;">'
            . '<tr><td style="border-radius:10px;background:#7545FF;">'
            . '<a href="' . self::esc($url) . '" style="display:inline-block;padding:12px 22px;'
            . 'font-size:14px;font-weight:700;color:#FFFFFF;text-decoration:none;border-radius:10px;">'
            . self::esc($label) . '</a></td></tr></table>';
    }
}
