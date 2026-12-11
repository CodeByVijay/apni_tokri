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

    public const TPL_REGISTRATION = 'partner.registration.confirmed.email';
    public const TPL_APPROVED = 'partner.account.approved.email';
    public const TPL_COUPON_READY = 'partner.coupon.ready.email';

    /** @return array<string, mixed> */
    public static function buildContextForCreator(PDO $pdo, int $creatorId): array
    {
        $ctx = [
            'creator_id' => $creatorId,
            'partner_name' => 'Partner',
            'partner_email' => '',
            'application_ref' => 'PH-APP-' . str_pad((string) $creatorId, 5, '0', STR_PAD_LEFT),
            'status' => 'pending',
            'registered_at_ist' => '',
            'approved_at_ist' => '',
            'plan_name' => 'Basic Plan (Free)',
            'coupon_code' => '',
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
            'support_email' => '',
            'support_phone' => '',
            'brand_name' => 'Partner Hub',
        ];

        $cStmt = $pdo->prepare(
            'SELECT c.id, c.email, c.status, c.created_at, c.approved_at, p.full_name,
                    plan.name AS plan_name, plan.plan_type
             FROM partner_creators c
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             LEFT JOIN partner_creator_memberships m ON m.creator_id = c.id
             LEFT JOIN partner_membership_plans plan ON plan.id = m.plan_id
             WHERE c.id = ? LIMIT 1'
        );
        $cStmt->execute([$creatorId]);
        $c = $cStmt->fetch(PDO::FETCH_ASSOC);
        if ($c) {
            $ctx['partner_name'] = (string) ($c['full_name'] ?? 'Partner');
            $ctx['partner_email'] = (string) ($c['email'] ?? '');
            $ctx['status'] = (string) ($c['status'] ?? 'pending');
            $ctx['registered_at_ist'] = self::formatUtcToIst((string) ($c['created_at'] ?? ''));
            $ctx['approved_at_ist'] = self::formatUtcToIst(isset($c['approved_at']) ? (string) $c['approved_at'] : null);
            if (!empty($c['plan_name'])) {
                $ctx['plan_name'] = (string) $c['plan_name'] . ' (' . ucfirst((string) ($c['plan_type'] ?? 'free')) . ')';
            }
        }

        $sRows = $pdo->query('SELECT setting_key, setting_value FROM partner_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        if (is_array($sRows)) {
            $ctx['support_email'] = trim((string) ($sRows['support_email'] ?? ''));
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
                 WHERE pca.creator_id = ? AND pca.is_active = 1 LIMIT 1'
            );
            $cpStmt->execute([$creatorId]);
            $cp = $cpStmt->fetch(PDO::FETCH_ASSOC);
            if ($cp) {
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

        return null;
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderRegistrationConfirmation(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Partner'));
        $ref = self::esc((string) ($d['application_ref'] ?? 'PH-APP'));
        $regDate = self::esc((string) ($d['registered_at_ist'] ?? ''));
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $statusUrl = $portalBase !== '' ? $portalBase . '/login.php' : '#';

        $subject = 'Application Received — Partner Hub (' . (string) ($d['application_ref'] ?? 'Pending Review') . ')';

        $body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr><td style="padding-bottom:18px;">'
            . '<span style="display:inline-block;background:#F1EAFF;color:#5B2BE8;font-size:12px;font-weight:700;'
            . 'padding:5px 12px;border-radius:999px;letter-spacing:0.03em;">PENDING REVIEW</span>'
            . '<h1 style="margin:12px 0 8px;font-size:24px;line-height:1.25;color:#161329;font-weight:800;">'
            . 'Thank you for applying, ' . $name . '!</h1>'
            . '<p style="margin:0;font-size:15px;line-height:1.6;color:#565078;">'
            . 'We have received your Partner Hub creator application. Our team reviews every application to ensure a great fit for our community.</p>'
            . '</td></tr>'
            . '<tr><td style="padding:16px 18px;background:#FAF7FF;border:1px solid #E5DCFF;border-radius:10px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;color:#161329;">'
            . '<tr><td style="padding:4px 0;color:#565078;">Application Reference</td><td align="right" style="padding:4px 0;font-weight:700;">' . $ref . '</td></tr>'
            . '<tr><td style="padding:4px 0;color:#565078;">Registration Date</td><td align="right" style="padding:4px 0;font-weight:600;">' . $regDate . '</td></tr>'
            . '<tr><td style="padding:4px 0;color:#565078;">Current Status</td><td align="right" style="padding:4px 0;font-weight:700;color:#5B2BE8;">Pending Review</td></tr>'
            . '</table></td></tr>'
            . '<tr><td style="padding:20px 0 8px;">'
            . '<h2 style="margin:0 0 8px;font-size:16px;color:#161329;font-weight:700;">What happens next?</h2>'
            . '<p style="margin:0 0 12px;font-size:14px;line-height:1.6;color:#565078;">'
            . '1. Our review team verifies your profile and social details.<br>'
            . '2. Once approved, you receive an Approval Welcome email with your Basic Plan (Free) access.<br>'
            . '3. You can then share your personal coupon and referral link across your channels.</p>'
            . '<h2 style="margin:14px 0 8px;font-size:16px;color:#161329;font-weight:700;">Partner Program Benefits</h2>'
            . '<p style="margin:0;font-size:14px;line-height:1.6;color:#565078;">'
            . '&bull; Free Basic Plan membership<br>'
            . '&bull; Personal promotional coupon &amp; unique referral link<br>'
            . '&bull; Transparent order tracking &amp; straightforward payouts</p>'
            . '</td></tr>'
            . '<tr><td align="center" style="padding:20px 0 8px;">'
            . '<a href="' . self::esc($statusUrl) . '" style="display:inline-block;background:#7545FF;color:#FFFFFF;'
            . 'font-size:15px;font-weight:700;text-decoration:none;padding:13px 28px;border-radius:8px;">Check Application Status</a>'
            . '</td></tr></table>';

        $text = "Thank you for applying to Partner Hub, " . (string) ($d['partner_name'] ?? 'Partner') . "!\n\n"
            . "Application Reference: " . (string) ($d['application_ref'] ?? '') . "\n"
            . "Registration Date: " . (string) ($d['registered_at_ist'] ?? '') . "\n"
            . "Status: Pending Review\n\n"
            . "What happens next:\n"
            . "1. Our team reviews your creator profile.\n"
            . "2. Once approved, you will receive your Approval Welcome email.\n\n"
            . "Check Application Status: " . $statusUrl . "\n"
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
        $name = self::esc((string) ($d['partner_name'] ?? 'Partner'));
        $pid = (int) ($d['creator_id'] ?? 0);
        $plan = self::esc((string) ($d['plan_name'] ?? 'Basic Plan (Free)'));
        $appDate = self::esc((string) ($d['approved_at_ist'] ?? ''));
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $dashUrl = $portalBase !== '' ? $portalBase . '/portal/dashboard.php' : '#';
        $couponPortalUrl = $portalBase !== '' ? $portalBase . '/portal/coupons.php' : '#';
        $refPortalUrl = $portalBase !== '' ? $portalBase . '/portal/referral-link.php' : '#';

        $subject = 'Welcome to Partner Hub — Your Account Is Approved!';

        $couponCode = trim((string) ($d['coupon_code'] ?? ''));
        if ($couponCode !== '') {
            $condHtml = '';
            foreach ((array) ($d['coupon_conditions'] ?? []) as $cond) {
                $condHtml .= '&bull; ' . self::esc((string) $cond) . '<br>';
            }
            $couponCard = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="background:#FAF7FF;border:2px dashed #7545FF;border-radius:12px;margin:16px 0;">'
                . '<tr><td style="padding:18px 20px;text-align:center;">'
                . '<div style="font-size:12px;font-weight:700;color:#5B2BE8;text-transform:uppercase;letter-spacing:0.06em;">Your Personal Coupon</div>'
                . '<div style="margin:8px 0;font-size:26px;font-weight:800;font-family:monospace;color:#161329;letter-spacing:0.08em;">'
                . self::esc($couponCode) . '</div>'
                . '<div style="font-size:15px;font-weight:700;color:#161329;margin-bottom:8px;">'
                . self::esc((string) ($d['coupon_discount_text'] ?? '')) . '</div>'
                . '<div style="font-size:13px;color:#565078;line-height:1.5;text-align:left;background:#FFFFFF;padding:10px 12px;border-radius:8px;">'
                . '<strong>Min Order:</strong> ' . self::esc((string) ($d['coupon_min_order_text'] ?? '')) . '<br>'
                . '<strong>Validity:</strong> ' . self::esc((string) ($d['coupon_validity_text'] ?? '')) . '<br>'
                . $condHtml
                . '</div>'
                . '<div style="margin-top:12px;"><a href="' . self::esc($couponPortalUrl) . '" '
                . 'style="display:inline-block;background:#161329;color:#D5FA62;font-size:13px;font-weight:700;text-decoration:none;padding:9px 18px;border-radius:6px;">'
                . 'Copy &amp; Share Coupon in Portal</a></div>'
                . '</td></tr></table>';
        } else {
            $couponCard = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="background:#FAF7FF;border:1px solid #E5DCFF;border-radius:10px;margin:16px 0;">'
                . '<tr><td style="padding:14px 16px;font-size:13px;color:#565078;">'
                . '<strong style="color:#161329;">Personal Coupon:</strong> Setup pending — your personal coupon will be emailed separately once assigned by our team.'
                . '</td></tr></table>';
        }

        $refUrl = trim((string) ($d['referral_url'] ?? ''));
        if (!empty($d['referral_active']) && $refUrl !== '') {
            $refCard = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="background:#F1EAFF;border:1px solid #D6C7FF;border-radius:12px;margin:16px 0;">'
                . '<tr><td style="padding:16px 18px;">'
                . '<div style="font-size:12px;font-weight:700;color:#5B2BE8;text-transform:uppercase;">Your Unique Referral Link</div>'
                . '<div style="margin:8px 0;padding:10px;background:#FFFFFF;border-radius:6px;font-family:monospace;font-size:12px;color:#161329;word-break:break-all;">'
                . self::esc($refUrl) . '</div>'
                . '<a href="' . self::esc($refPortalUrl) . '" '
                . 'style="display:inline-block;background:#7545FF;color:#FFFFFF;font-size:13px;font-weight:700;text-decoration:none;padding:9px 18px;border-radius:6px;">'
                . 'Copy Referral Link in Portal</a>'
                . '</td></tr></table>';
        } else {
            $refCard = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="background:#FAF7FF;border:1px solid #E5DCFF;border-radius:10px;margin:16px 0;">'
                . '<tr><td style="padding:14px 16px;font-size:13px;color:#565078;">'
                . '<strong style="color:#161329;">Referral Link:</strong> Referral tracking is currently pending activation. It will appear in your Partner Dashboard once enabled.'
                . '</td></tr></table>';
        }

        $commHtml = '';
        if (!empty($d['commission_enabled']) && !empty($d['commission_rate_text'])) {
            $commHtml .= '<tr><td style="padding:14px 16px;background:#FAF7FF;border:1px solid #E5DCFF;border-radius:10px;">'
                . '<div style="font-size:13px;font-weight:700;color:#161329;margin-bottom:6px;">Commission &amp; Payout Terms</div>'
                . '<div style="font-size:13px;color:#565078;line-height:1.5;">'
                . '<strong>Applicable Commission Rate:</strong> ' . self::esc((string) $d['commission_rate_text']) . '<br>'
                . '<strong>Holding Period:</strong> ' . (int) ($d['holding_days'] ?? 7) . ' days after delivery<br>';
            if (!empty($d['payout_enabled']) && !empty($d['min_withdrawal_text'])) {
                $commHtml .= '<strong>Minimum Withdrawal:</strong> ' . self::esc((string) $d['min_withdrawal_text']) . ' (UPI / Bank Transfer)';
            } else {
                $commHtml .= '<strong>Payouts:</strong> Currently pending activation by administrator.';
            }
            $commHtml .= '</div></td></tr>';
        }

        $body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr><td style="padding-bottom:16px;">'
            . '<span style="display:inline-block;background:#D5FA62;color:#161329;font-size:12px;font-weight:800;'
            . 'padding:5px 12px;border-radius:999px;">ACCOUNT APPROVED</span>'
            . '<h1 style="margin:12px 0 8px;font-size:24px;line-height:1.25;color:#161329;font-weight:800;">'
            . 'Congratulations, ' . $name . '!</h1>'
            . '<p style="margin:0;font-size:15px;line-height:1.6;color:#565078;">'
            . 'Your Partner Hub account is now active. You can start sharing with your audience right away.</p>'
            . '</td></tr>'
            . '<tr><td style="padding:14px 16px;background:#161329;color:#FFFFFF;border-radius:10px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:13px;">'
            . '<tr><td style="color:#C8C2E6;">Partner ID</td><td align="right" style="font-weight:700;color:#D5FA62;">#' . $pid . '</td></tr>'
            . '<tr><td style="color:#C8C2E6;padding-top:4px;">Membership</td><td align="right" style="font-weight:700;padding-top:4px;">' . $plan . '</td></tr>'
            . '<tr><td style="color:#C8C2E6;padding-top:4px;">Approved Date</td><td align="right" style="font-weight:600;padding-top:4px;">' . $appDate . '</td></tr>'
            . '</table></td></tr>'
            . '<tr><td>' . $couponCard . $refCard . '</td></tr>'
            . $commHtml
            . '<tr><td style="padding:16px 0 8px;">'
            . '<h2 style="margin:0 0 8px;font-size:16px;color:#161329;">3 Simple Steps to Get Started</h2>'
            . '<p style="margin:0;font-size:14px;line-height:1.6;color:#565078;">'
            . '<strong>1. Create:</strong> Film authentic Reels, Stories, or posts featuring fresh produce.<br>'
            . '<strong>2. Share:</strong> Post on Instagram, Facebook, WhatsApp, YouTube, and personal networks.<br>'
            . '<strong>3. Earn:</strong> Track attributed orders and earnings inside your Partner Dashboard.</p>'
            . '</td></tr>'
            . '<tr><td align="center" style="padding:20px 0 8px;">'
            . '<a href="' . self::esc($dashUrl) . '" style="display:inline-block;background:#7545FF;color:#FFFFFF;'
            . 'font-size:15px;font-weight:700;text-decoration:none;padding:13px 28px;border-radius:8px;">Open Partner Dashboard</a>'
            . '</td></tr></table>';

        $text = "Congratulations " . (string) ($d['partner_name'] ?? 'Partner') . "! Your Partner Hub account (#{$pid}) is approved.\n"
            . "Membership: " . (string) ($d['plan_name'] ?? 'Basic Plan (Free)') . "\n"
            . "Approved: " . (string) ($d['approved_at_ist'] ?? '') . "\n\n"
            . ($couponCode !== '' ? "Personal Coupon: {$couponCode} (" . (string) ($d['coupon_discount_text'] ?? '') . ")\n" : "Personal Coupon: Setup pending.\n")
            . (!empty($d['referral_active']) && $refUrl !== '' ? "Referral Link: {$refUrl}\n" : "Referral Link: Pending activation.\n")
            . "\nOpen Partner Dashboard: {$dashUrl}\n"
            . self::supportTextFooter($d);

        return [
            'subject' => $subject,
            'html' => self::wrapPartnerLayout($subject, 'Welcome to Partner Hub! Your creator account is approved.', $body, $d),
            'text' => $text,
        ];
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function renderCouponReady(array $d): array
    {
        $name = self::esc((string) ($d['partner_name'] ?? 'Partner'));
        $couponCode = trim((string) ($d['coupon_code'] ?? ''));
        $portalBase = rtrim((string) ($d['portal_base_url'] ?? ''), '/');
        $couponPortalUrl = $portalBase !== '' ? $portalBase . '/portal/coupons.php' : '#';
        $subject = 'Your Personal Partner Coupon Is Ready (' . $couponCode . ')';

        $condHtml = '';
        foreach ((array) ($d['coupon_conditions'] ?? []) as $cond) {
            $condHtml .= '&bull; ' . self::esc((string) $cond) . '<br>';
        }
        $refUrl = trim((string) ($d['referral_url'] ?? ''));

        $body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr><td style="padding-bottom:16px;">'
            . '<span style="display:inline-block;background:#D5FA62;color:#161329;font-size:12px;font-weight:800;padding:5px 12px;border-radius:999px;">COUPON READY</span>'
            . '<h1 style="margin:12px 0 8px;font-size:23px;color:#161329;font-weight:800;">Your Personal Coupon Is Ready, ' . $name . '!</h1>'
            . '<p style="margin:0;font-size:15px;line-height:1.6;color:#565078;">Share this exclusive code with your audience so they can save on their orders.</p>'
            . '</td></tr>'
            . '<tr><td><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#FAF7FF;border:2px dashed #7545FF;border-radius:12px;">'
            . '<tr><td style="padding:18px 20px;text-align:center;">'
            . '<div style="font-size:28px;font-weight:800;font-family:monospace;color:#161329;letter-spacing:0.08em;">' . self::esc($couponCode) . '</div>'
            . '<div style="font-size:15px;font-weight:700;color:#5B2BE8;margin:6px 0 10px;">' . self::esc((string) ($d['coupon_discount_text'] ?? '')) . '</div>'
            . '<div style="font-size:13px;color:#565078;line-height:1.5;text-align:left;background:#FFFFFF;padding:10px 12px;border-radius:8px;">'
            . '<strong>Min Order:</strong> ' . self::esc((string) ($d['coupon_min_order_text'] ?? '')) . '<br>'
            . '<strong>Validity:</strong> ' . self::esc((string) ($d['coupon_validity_text'] ?? '')) . '<br>'
            . $condHtml . '</div></td></tr></table></td></tr>'
            . ($refUrl !== '' ? '<tr><td style="padding-top:14px;font-size:13px;color:#565078;"><strong>Your Referral Link:</strong> <span style="font-family:monospace;word-break:break-all;color:#161329;">' . self::esc($refUrl) . '</span></td></tr>' : '')
            . '<tr><td align="center" style="padding:20px 0 8px;">'
            . '<a href="' . self::esc($couponPortalUrl) . '" style="display:inline-block;background:#7545FF;color:#FFFFFF;font-size:15px;font-weight:700;text-decoration:none;padding:13px 28px;border-radius:8px;">Copy &amp; Share in Partner Portal</a>'
            . '</td></tr></table>';

        $text = "Hello " . (string) ($d['partner_name'] ?? 'Partner') . ",\n\n"
            . "Your personal coupon {$couponCode} (" . (string) ($d['coupon_discount_text'] ?? '') . ") is ready!\n"
            . "Min Order: " . (string) ($d['coupon_min_order_text'] ?? '') . "\n"
            . "Validity: " . (string) ($d['coupon_validity_text'] ?? '') . "\n"
            . ($refUrl !== '' ? "Referral Link: {$refUrl}\n" : '')
            . "\nOpen Partner Portal: {$couponPortalUrl}\n"
            . self::supportTextFooter($d);

        return [
            'subject' => $subject,
            'html' => self::wrapPartnerLayout($subject, 'Your personal Partner Hub coupon is now active.', $body, $d),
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
        $brandHtml = $logoUrl !== ''
            ? '<img src="' . self::esc($logoUrl) . '" alt="Partner Hub" width="32" height="32" style="vertical-align:middle;border-radius:6px;margin-right:10px;">'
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
            . "<tr><td style=\"background:#161329;padding:20px 26px;\">"
            . $brandHtml . "<span style=\"color:#FFFFFF;font-size:19px;font-weight:800;letter-spacing:0.02em;vertical-align:middle;\">Partner Hub</span>"
            . "<span style=\"display:inline-block;margin-left:8px;background:#29244E;color:#D5FA62;font-size:11px;font-weight:700;padding:2px 8px;border-radius:999px;vertical-align:middle;\">CREATOR PROGRAM</span>"
            . "</td></tr>\r\n"
            . "<tr><td class=\"ph-pad\" style=\"padding:26px;\">\r\n" . $bodyHtml . "\r\n</td></tr>\r\n"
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

    private static function resolvePortalBaseUrl(PDO $pdo): string
    {
        if (class_exists('PartnerReferralService')) {
            $base = PartnerReferralService::canonicalStorefrontBaseUrl($pdo);
            if ($base !== '') {
                return preg_replace('#/Apni_Tokri$#', '', $base) . '/Partner_Hub';
            }
        }

        return '';
    }

    private static function resolveLogoUrl(PDO $pdo): string
    {
        if (class_exists('PartnerReferralService')) {
            $base = PartnerReferralService::canonicalStorefrontBaseUrl($pdo);
            if ($base !== '') {
                return rtrim($base, '/') . '/assets/images/logo.svg';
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
}
