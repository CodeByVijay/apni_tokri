<?php

declare(strict_types=1);

/** Admin helpers for abandoned-cart recovery UI. */
final class CartRecoveryAdminService
{
    /** @return array{email: list<array{id: int, label: string}>, whatsapp: list<array{id: int, label: string}>, locale: string} */
    public static function templateOptions(string $locale): array
    {
        CartRecoveryTemplateSeeder::ensureDefaults();
        $locale = in_array($locale, ['en', 'hi', 'hinglish'], true) ? $locale : CartRecoverySettings::defaultLocale();
        $email = [];
        $wa = [];
        foreach (CartRecoveryTemplateRepository::activeForChannel('email', $locale) as $row) {
            $email[] = [
                'id' => (int) ($row['id'] ?? 0),
                'label' => self::templateLabel($row),
            ];
        }
        if ($email === []) {
            foreach (CartRecoveryTemplateRepository::activeForChannel('email', 'en') as $row) {
                $email[] = ['id' => (int) ($row['id'] ?? 0), 'label' => self::templateLabel($row)];
            }
        }
        foreach (CartRecoveryTemplateRepository::activeForChannel('whatsapp', $locale) as $row) {
            $wa[] = ['id' => (int) ($row['id'] ?? 0), 'label' => self::templateLabel($row)];
        }
        if ($wa === []) {
            foreach (CartRecoveryTemplateRepository::activeForChannel('whatsapp', 'en') as $row) {
                $wa[] = ['id' => (int) ($row['id'] ?? 0), 'label' => self::templateLabel($row)];
            }
        }

        return ['email' => $email, 'whatsapp' => $wa, 'locale' => $locale];
    }

    /** @return list<array<string, mixed>> */
    public static function eligibleCouponsForCustomer(int $customerId): array
    {
        if ($customerId <= 0) {
            return [];
        }
        $out = [];
        foreach (CouponRepository::activeForStorefront($customerId, 50) as $row) {
            $cid = (int) ($row['id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            $check = PushCouponNotificationService::validateForPromotionalPush($cid, $customerId);
            if (empty($check['ok'])) {
                continue;
            }
            $out[] = [
                'id' => $cid,
                'code' => (string) ($row['code'] ?? ''),
                'label' => (string) ($row['code'] ?? '') . ' — ' . PushCouponNotificationService::formatDiscountValue($row),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public static function reminderHistory(int $customerId, int $limit = 10): array
    {
        if ($customerId <= 0 || !CartRecoverySchema::ready()) {
            return [];
        }
        CartRecoveryReminderPolicy::reconcileCustomer($customerId);
        $stmt = Database::pdo()->prepare(
            'SELECT r.id, r.channel, r.status, r.sent_at, r.created_at, r.compose_opened_at, r.manually_confirmed_at,
                    r.notification_queue_id, r.error_message, t.theme_slug, t.locale
             FROM cart_recovery_reminders r
             LEFT JOIN cart_recovery_templates t ON t.id = r.template_id
             WHERE r.customer_id = ?
             ORDER BY r.id DESC LIMIT ?'
        );
        $stmt->bindValue(1, $customerId, PDO::PARAM_INT);
        $stmt->bindValue(2, max(1, min(30, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $queueRow = null;
            $queueId = (int) ($r['notification_queue_id'] ?? 0);
            if ($queueId > 0 && NotificationQueueService::tableReady()) {
                $queueRow = NotificationQueueService::adminRow($queueId);
            }
            $successAt = (string) ($r['sent_at'] ?? $r['manually_confirmed_at'] ?? '');
            $canRetry = (string) ($r['channel'] ?? '') === 'email'
                && (string) ($r['status'] ?? '') === 'failed'
                && is_array($queueRow)
                && ($queueRow['status'] ?? '') === NotificationQueueService::STATUS_FAILED;
            $rows[] = [
                'id' => (int) ($r['id'] ?? 0),
                'channel' => (string) ($r['channel'] ?? ''),
                'status' => (string) ($r['status'] ?? ''),
                'theme' => (string) ($r['theme_slug'] ?? ''),
                'locale' => (string) ($r['locale'] ?? ''),
                'at' => (string) ($r['created_at'] ?? ''),
                'successful_at' => $successAt !== '' ? $successAt : null,
                'status_label' => CartRecoveryReminderPolicy::adminStatusLabel($r, $queueRow),
                'queue_status' => is_array($queueRow) ? (string) ($queueRow['status'] ?? '') : null,
                'error_message' => (string) ($r['error_message'] ?? ''),
                'can_retry' => $canRetry,
            ];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public static function customerRecoverySummary(int $customerId): array
    {
        CartRecoveryReminderPolicy::reconcileCustomer($customerId);

        return [
            'successful_count' => CartRecoveryReminderPolicy::successfulCount($customerId),
            'last_successful_at' => CartRecoveryReminderPolicy::lastSuccessfulAt($customerId),
            'last_attempt_at' => CartRecoveryReminderPolicy::lastAttemptAt($customerId),
            'email_send_gate' => CartRecoveryReminderPolicy::sendGate($customerId, 'email'),
            'whatsapp_send_gate' => CartRecoveryReminderPolicy::sendGate($customerId, 'whatsapp'),
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function parseSendInput(array $post): array
    {
        $locale = (string) ($post['locale'] ?? CartRecoverySettings::defaultLocale());
        if (!in_array($locale, ['en', 'hi', 'hinglish'], true)) {
            $locale = 'en';
        }
        $templateRaw = (string) ($post['template_mode'] ?? 'smart');
        $templateId = null;
        if ($templateRaw !== '' && $templateRaw !== 'smart') {
            $templateId = (int) $templateRaw;
        }
        $input = [
            'channel' => (string) ($post['channel'] ?? 'email'),
            'recovery_kind' => (string) ($post['recovery_kind'] ?? 'merchandise_cart'),
            'order_id' => isset($post['order_id']) && (int) $post['order_id'] > 0 ? (int) $post['order_id'] : null,
            'cart_id' => (int) ($post['cart_id'] ?? 0),
            'template_id' => $templateId,
            'locale' => $locale,
        ];
        if (isset($post['email']) && is_string($post['email']) && trim($post['email']) !== '') {
            $input['email'] = trim($post['email']);
        }
        if (isset($post['mobile']) && is_string($post['mobile']) && trim($post['mobile']) !== '') {
            $input['mobile'] = trim($post['mobile']);
        }
        $couponMode = (string) ($post['coupon_mode'] ?? 'none');
        if ($couponMode === 'existing') {
            $input['coupon_id'] = (int) ($post['coupon_id'] ?? 0);
        } elseif ($couponMode === 'create' && Permission::can('coupons.manage')) {
            $input['create_coupon'] = self::parseCreateCouponSpec($post);
            $input['create_coupon']['create'] = true;
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function parseCreateCouponSpec(array $post): array
    {
        $dtype = ($post['coupon_discount_type'] ?? '') === 'percent' ? 'percent' : 'fixed';
        $ends = trim((string) ($post['coupon_ends_at'] ?? ''));
        if ($ends === '') {
            $ends = date('Y-m-d H:i:s', strtotime('+14 days'));
        }

        return [
            'discount_type' => $dtype,
            'discount_value' => (float) ($post['coupon_discount_value'] ?? 0),
            'min_cart_value' => ($post['coupon_min_cart'] ?? '') !== '' ? (float) $post['coupon_min_cart'] : null,
            'max_discount' => ($post['coupon_max_discount'] ?? '') !== '' ? (float) $post['coupon_max_discount'] : null,
            'ends_at' => $ends,
        ];
    }

    /** @param array<string, mixed> $row */
    private static function templateLabel(array $row): string
    {
        $slug = str_replace('_', ' ', (string) ($row['theme_slug'] ?? 'theme'));
        $loc = (string) ($row['locale'] ?? 'en');

        return ucwords($slug) . ' (' . $loc . ')';
    }
}