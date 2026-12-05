<?php

declare(strict_types=1);

/** Manual recovery send orchestration with idempotency and cooldowns. */
final class CartRecoverySendService
{
    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function preview(int $customerId, array $input): array
    {
        CartRecoveryTemplateSeeder::ensureDefaults();
        $locale = (string) ($input['locale'] ?? CartRecoverySettings::defaultLocale());
        $recoveryKind = (string) ($input['recovery_kind'] ?? 'merchandise_cart');
        $orderId = isset($input['order_id']) ? (int) $input['order_id'] : null;
        $templateId = isset($input['template_id']) && (int) $input['template_id'] > 0
            ? (int) $input['template_id']
            : null;
        $check = AbandonedCartEligibilityService::validateForPreview(
            $customerId,
            $recoveryKind,
            $orderId,
            isset($input['coupon_id']) ? (int) $input['coupon_id'] : null
        );
        if (empty($check['ok'])) {
            return ['ok' => false, 'message' => (string) ($check['message'] ?? 'Not eligible.')];
        }
        $snapshot = $check['snapshot'] ?? AdminCustomerCartReadService::snapshotForCustomer($customerId);
        $couponMeta = self::resolvePreviewCoupon($customerId, $snapshot, $input);
        $ctx = self::selectorContext($snapshot, $input);
        $ctx['coupon_id'] = (int) ($couponMeta['coupon_id'] ?? 0);
        $ctx['coupon_code'] = (string) ($couponMeta['code'] ?? '');
        $emailTpl = CartRecoveryTemplateSelector::choose('email', $customerId, $ctx, $templateId, $locale);
        $waForcedId = self::pairedWhatsappTemplateId($templateId, $locale);
        $waTpl = CartRecoveryTemplateSelector::choose('whatsapp', $customerId, $ctx, $waForcedId, $locale);
        if ($emailTpl === null && $waTpl === null) {
            return ['ok' => false, 'message' => 'No eligible template for this cart.'];
        }
        $extras = self::extras($customerId, $snapshot, $recoveryKind, $orderId, $input);
        $extras['coupon_code'] = $ctx['coupon_code'];
        $emailRendered = $emailTpl
            ? CartRecoveryRenderer::render('email', $emailTpl, $snapshot, $extras)
            : ['subject' => '', 'html' => '', 'text' => ''];
        $waRendered = $waTpl
            ? CartRecoveryRenderer::render('whatsapp', $waTpl, $snapshot, $extras)
            : ['whatsapp' => ''];

        return [
            'ok' => true,
            'email_template_id' => (int) ($emailTpl['id'] ?? 0),
            'whatsapp_template_id' => (int) ($waTpl['id'] ?? 0),
            'email_subject' => $emailRendered['subject'],
            'email_html' => $emailRendered['html'],
            'email_text' => $emailRendered['text'],
            'whatsapp_message' => $waRendered['whatsapp'],
            'margin' => $couponMeta['margin'] ?? null,
            'coupon_code_preview' => $ctx['coupon_code'],
            'contacts' => self::customerContacts($customerId),
        ];
    }

    /**
     * Profile contact fields used for recovery (customers.id → email, mobile).
     *
     * @return array{
     *   email: string|null,
     *   email_ready: bool,
     *   mobile: string|null,
     *   mobile_ready: bool,
     *   mobile_masked: string|null
     * }
     */
    public static function customerContacts(int $customerId): array
    {
        $email = self::lookupCustomerEmail($customerId);
        $mobile = self::lookupCustomerMobile($customerId);

        return [
            'email' => $email,
            'email_ready' => $email !== null,
            'mobile' => $mobile,
            'mobile_ready' => $mobile !== null,
            'mobile_masked' => $mobile !== null ? self::maskMobileIndia($mobile) : null,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function resolveEmailForSend(int $customerId, array $input): ?string
    {
        if (isset($input['email']) && is_string($input['email']) && trim($input['email']) !== '') {
            return Validation::normalizeEmail(trim($input['email']));
        }

        return self::lookupCustomerEmail($customerId);
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function resolveMobileForSend(int $customerId, array $input): ?string
    {
        if (isset($input['mobile']) && is_string($input['mobile']) && trim($input['mobile']) !== '') {
            return Validation::normalizeMobileIndia(trim($input['mobile']));
        }

        return self::lookupCustomerMobile($customerId);
    }

    public static function maskMobileIndia(string $digits10): string
    {
        if (strlen($digits10) !== 10) {
            return '+91 ••••••••••';
        }

        return '+91 ' . substr($digits10, 0, 2) . '••••' . substr($digits10, 8, 2);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{coupon_id?: int, code?: string, margin?: array<string, mixed>}
     */
    private static function resolvePreviewCoupon(int $customerId, array $snapshot, array $input): array
    {
        $cid = isset($input['coupon_id']) ? (int) $input['coupon_id'] : 0;
        if ($cid > 0) {
            $check = PushCouponNotificationService::validateForPromotionalPush($cid, $customerId);
            if (empty($check['ok'])) {
                return ['margin' => ['available' => false, 'message' => (string) ($check['message'] ?? '')]];
            }

            return [
                'coupon_id' => $cid,
                'code' => (string) ($check['coupon']['code'] ?? ''),
                'margin' => CartRecoveryCouponService::previewImpact($snapshot, [], $check['coupon']),
            ];
        }
        if (!empty($input['create_coupon']['create'])) {
            $spec = $input['create_coupon'];

            return [
                'code' => 'PREVIEW',
                'margin' => CartRecoveryCouponService::previewImpact($snapshot, $spec),
            ];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function send(int $customerId, array $input, int $adminUserId, string $idempotencyToken): array
    {
        if (!CartRecoverySettings::enabled()) {
            return ['ok' => false, 'message' => 'Cart recovery is disabled in settings.'];
        }
        if (!CommerceGateway::useDatabase() || !Install::isSchemaReady()) {
            return ['ok' => false, 'message' => 'Database persistence is required to send recovery messages.'];
        }
        $channel = (string) ($input['channel'] ?? '');
        if (!in_array($channel, ['email', 'whatsapp'], true)) {
            return ['ok' => false, 'message' => 'Invalid channel.'];
        }
        if ($idempotencyToken === '') {
            return ['ok' => false, 'message' => 'Missing idempotency token.'];
        }
        $idempotencyKeyEarly = 'cart.recovery:' . $channel . ':' . $customerId . ':' . $idempotencyToken;
        if (CartRecoverySchema::ready()) {
            $dupEarly = Database::pdo()->prepare('SELECT id FROM cart_recovery_reminders WHERE idempotency_key = ? LIMIT 1');
            $dupEarly->execute([$idempotencyKeyEarly]);
            if ((int) $dupEarly->fetchColumn() > 0) {
                return ['ok' => true, 'duplicate' => true, 'message' => 'This reminder was already recorded.'];
            }
        }
        $recoveryKind = (string) ($input['recovery_kind'] ?? 'merchandise_cart');
        $orderId = isset($input['order_id']) ? (int) $input['order_id'] : null;
        $cartId = (int) ($input['cart_id'] ?? 0);
        $check = AbandonedCartEligibilityService::validateBeforeSend(
            $customerId,
            $channel,
            $recoveryKind,
            $orderId,
            isset($input['coupon_id']) ? (int) $input['coupon_id'] : null
        );
        if (empty($check['ok'])) {
            return ['ok' => false, 'message' => (string) ($check['message'] ?? 'Not eligible.')];
        }
        if ($cartId <= 0) {
            $cartId = (int) (($check['snapshot'] ?? [])['primary_cart_id'] ?? 0);
        }
        $snapshot = $check['snapshot'] ?? [];
        $episodeKey = AbandonedCartEligibilityService::episodeKey($customerId, $cartId, $recoveryKind, $orderId);
        $idempotencyKey = 'cart.recovery:' . $channel . ':' . $customerId . ':' . $idempotencyToken;
        $pdoPre = Database::pdo();
        $dupPre = $pdoPre->prepare('SELECT id FROM cart_recovery_reminders WHERE idempotency_key = ? LIMIT 1');
        $dupPre->execute([$idempotencyKey]);
        if ((int) $dupPre->fetchColumn() > 0) {
            return ['ok' => true, 'duplicate' => true, 'message' => 'This reminder was already recorded.'];
        }
        if (!self::cooldownAllows($customerId, $channel)) {
            return ['ok' => false, 'message' => 'Cooldown or combined frequency limit applies.'];
        }
        if (!self::episodeAllows($episodeKey)) {
            return ['ok' => false, 'message' => 'Maximum reminders for this recovery episode reached.'];
        }
        $resolvedEmail = null;
        $resolvedMobile = null;
        if ($channel === 'email') {
            $resolvedEmail = self::resolveEmailForSend($customerId, $input);
            if ($resolvedEmail === null) {
                return ['ok' => false, 'message' => 'Valid customer email required.'];
            }
        } elseif ($channel === 'whatsapp') {
            $resolvedMobile = self::resolveMobileForSend($customerId, $input);
            if ($resolvedMobile === null) {
                return ['ok' => false, 'message' => 'Invalid or missing mobile number for WhatsApp.'];
            }
        }
        $couponRes = CartRecoveryCouponService::resolveCouponForEpisode(
            $customerId,
            $episodeKey,
            isset($input['coupon_id']) ? (int) $input['coupon_id'] : null,
            $input['create_coupon'] ?? null,
            $snapshot
        );
        if (empty($couponRes['ok'])) {
            return ['ok' => false, 'message' => (string) ($couponRes['message'] ?? 'Coupon error.')];
        }
        $ctx = self::selectorContext($snapshot, $input);
        $ctx['coupon_id'] = (int) ($couponRes['coupon_id'] ?? 0);
        $ctx['coupon_code'] = (string) ($couponRes['code'] ?? '');
        $templateId = isset($input['template_id']) && (int) $input['template_id'] > 0
            ? (int) $input['template_id']
            : null;
        $locale = (string) ($input['locale'] ?? CartRecoverySettings::defaultLocale());
        $forcedId = $channel === 'whatsapp' ? self::pairedWhatsappTemplateId($templateId, $locale) : $templateId;
        $template = CartRecoveryTemplateSelector::choose(
            $channel === 'whatsapp' ? 'whatsapp' : 'email',
            $customerId,
            $ctx,
            $forcedId,
            $locale
        );
        if ($template === null) {
            return ['ok' => false, 'message' => 'No eligible template.'];
        }
        $extras = self::extras($customerId, $snapshot, $recoveryKind, $orderId, $input);
        $extras['coupon_code'] = $ctx['coupon_code'];
        $rendered = CartRecoveryRenderer::render($channel === 'whatsapp' ? 'whatsapp' : 'email', $template, $snapshot, $extras);
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM customers WHERE id = ? FOR UPDATE')->execute([$customerId]);
            $dup = $pdo->prepare('SELECT id FROM cart_recovery_reminders WHERE idempotency_key = ? LIMIT 1');
            $dup->execute([$idempotencyKey]);
            if ((int) $dup->fetchColumn() > 0) {
                $pdo->rollBack();

                return ['ok' => true, 'duplicate' => true, 'message' => 'This reminder was already recorded.'];
            }
            $status = $channel === 'whatsapp' ? 'compose_opened' : 'queued';
            $pdo->prepare(
                'INSERT INTO cart_recovery_reminders
                 (customer_id, cart_id, order_id, recovery_kind, episode_key, channel, template_id, template_version,
                  coupon_id, locale, admin_user_id, status, idempotency_key, cart_snapshot_json, content_snapshot)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $customerId,
                $cartId > 0 ? $cartId : null,
                $orderId,
                $recoveryKind,
                $episodeKey,
                $channel === 'whatsapp' ? 'whatsapp_compose' : 'email',
                (int) ($template['id'] ?? 0),
                (int) ($template['version'] ?? 1),
                ($couponRes['coupon_id'] ?? 0) > 0 ? (int) $couponRes['coupon_id'] : null,
                in_array($locale, ['en', 'hi', 'hinglish'], true) ? $locale : CartRecoverySettings::defaultLocale(),
                $adminUserId > 0 ? $adminUserId : null,
                $status,
                $idempotencyKey,
                json_encode(self::minimalSnapshot($snapshot), JSON_THROW_ON_ERROR),
                mb_substr($channel === 'whatsapp' ? $rendered['whatsapp'] : $rendered['text'], 0, 16000),
            ]);
            $reminderId = (int) $pdo->lastInsertId();
            $queueId = null;
            if ($channel === 'email') {
                $email = $resolvedEmail ?? self::resolveEmailForSend($customerId, $input);
                if ($email === null) {
                    throw new RuntimeException('Valid customer email required.');
                }
                $payload = [
                    'recovery_subject' => $rendered['subject'],
                    'recovery_html' => $rendered['html'],
                    'recovery_text' => $rendered['text'],
                    'list_unsubscribe' => CustomerMarketingPreferences::unsubscribeUrl($customerId, 'email'),
                    'reminder_id' => $reminderId,
                ];
                $enq = NotificationQueueService::enqueue(
                    'cart.recovery',
                    'email',
                    $email,
                    'customer:' . $customerId,
                    'cart.recovery.email',
                    $payload,
                    $idempotencyKey
                );
                if (empty($enq['ok'])) {
                    throw new RuntimeException('Could not queue email.');
                }
                $queueId = isset($enq['id']) ? (int) $enq['id'] : null;
                $pdo->prepare('UPDATE cart_recovery_reminders SET notification_queue_id = ? WHERE id = ?')
                    ->execute([$queueId, $reminderId]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        $waUrl = null;
        if ($channel === 'whatsapp') {
            $mobileDigits = $resolvedMobile ?? self::resolveMobileForSend($customerId, $input);
            $waUrl = $mobileDigits !== null
                ? CartRecoveryWhatsappCompose::urlForMobile($mobileDigits, $rendered['whatsapp'])
                : null;
            if ($waUrl === null) {
                return ['ok' => false, 'message' => 'Invalid or missing mobile number for WhatsApp.'];
            }
        }

        AuditLog::write('cart_recovery.send', 'customer', (string) $customerId, [
            'channel' => $channel,
            'reminder_id' => $reminderId,
        ]);

        return [
            'ok' => true,
            'reminder_id' => $reminderId,
            'queue_id' => $queueId,
            'whatsapp_url' => $waUrl,
            'margin' => $couponRes['margin'] ?? null,
        ];
    }

    public static function markWhatsAppSent(int $reminderId, int $adminUserId): array
    {
        if ($reminderId <= 0) {
            return ['ok' => false, 'message' => 'Invalid reminder.'];
        }
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'UPDATE cart_recovery_reminders SET status = ?, manually_confirmed_at = NOW(), admin_user_id = COALESCE(admin_user_id, ?)
             WHERE id = ? AND channel = ? AND status = ?'
        );
        $stmt->execute(['manually_confirmed', $adminUserId, $reminderId, 'whatsapp_compose', 'compose_opened']);

        return $stmt->rowCount() === 1
            ? ['ok' => true]
            : ['ok' => false, 'message' => 'Reminder not found or not awaiting confirmation.'];
    }

    /** @param array<string, mixed> $snapshot */
    private static function selectorContext(array $snapshot, array $input): array
    {
        return [
            'savings_inr' => (float) ($snapshot['summary']['total_customer_savings'] ?? 0),
            'coupon_id' => (int) ($input['coupon_id'] ?? 0),
            'coupon_code' => (string) ($input['coupon_code'] ?? ''),
            'has_fresh_produce' => ($snapshot['lines'] ?? []) !== [],
        ];
    }

    /** @param array<string, mixed> $snapshot */
    private static function extras(int $customerId, array $snapshot, string $recoveryKind, ?int $orderId, array $input): array
    {
        $extras = [
            'customer_name' => (string) ($snapshot['customer_name'] ?? 'there'),
            'unsubscribe_url' => CustomerMarketingPreferences::unsubscribeUrl($customerId, 'email') ?? '',
        ];
        if ($recoveryKind === 'checkout_payment' && $orderId !== null && $orderId > 0) {
            Install::ensureConnection();
            $ost = Database::pdo()->prepare('SELECT order_number FROM orders WHERE id = ? LIMIT 1');
            $ost->execute([$orderId]);
            $on = (string) ($ost->fetchColumn() ?: '');
            if ($on !== '') {
                $extras['payment_url'] = OrderEmailContext::customerPaymentRetryUrl($on);
            }
        }

        return $extras;
    }

    /** @param array<string, mixed> $snapshot */
    private static function minimalSnapshot(array $snapshot): array
    {
        $lines = [];
        foreach (($snapshot['lines'] ?? []) as $line) {
            $lines[] = [
                'variant_id' => (int) ($line['variant_id'] ?? 0),
                'product_id' => (int) ($line['product_id'] ?? 0),
                'qty' => (int) ($line['quantity'] ?? 0),
                'subtotal' => (float) ($line['line_subtotal'] ?? 0),
            ];
        }

        return [
            'merchandise_inr' => (float) ($snapshot['summary']['merchandise_subtotal_inr'] ?? 0),
            'lines' => $lines,
        ];
    }

    private static function cooldownAllows(int $customerId, string $channel): bool
    {
        $pdo = Database::pdo();
        $combinedH = CartRecoverySettings::combinedFrequencyHours();
        if ($combinedH > 0) {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM cart_recovery_reminders
                 WHERE customer_id = ? AND status NOT IN ('cancelled','failed')
                   AND created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)"
            );
            $stmt->execute([$customerId, $combinedH]);
            if ((int) $stmt->fetchColumn() > 0) {
                return false;
            }
        }
        $hours = $channel === 'whatsapp'
            ? CartRecoverySettings::cooldownWhatsappHours()
            : CartRecoverySettings::cooldownEmailHours();
        if ($hours <= 0) {
            return true;
        }
        $ch = $channel === 'whatsapp' ? 'whatsapp_compose' : 'email';
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM cart_recovery_reminders
             WHERE customer_id = ? AND channel = ? AND status NOT IN ('cancelled','failed')
               AND created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)"
        );
        $stmt->execute([$customerId, $ch, $hours]);

        return (int) $stmt->fetchColumn() === 0;
    }

    private static function lookupCustomerEmail(int $customerId): ?string
    {
        if ($customerId <= 0) {
            return null;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT email FROM customers WHERE id = ? LIMIT 1');
        $stmt->execute([$customerId]);
        $raw = trim((string) ($stmt->fetchColumn() ?: ''));
        if ($raw === '') {
            return null;
        }

        return Validation::normalizeEmail($raw);
    }

    private static function lookupCustomerMobile(int $customerId): ?string
    {
        if ($customerId <= 0) {
            return null;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT mobile FROM customers WHERE id = ? LIMIT 1');
        $stmt->execute([$customerId]);
        $raw = trim((string) ($stmt->fetchColumn() ?: ''));

        return $raw !== '' ? Validation::normalizeMobileIndia($raw) : null;
    }

    private static function episodeAllows(string $episodeKey): bool
    {
        $max = CartRecoverySettings::maxRemindersPerEpisode();
        $stmt = Database::pdo()->prepare(
            "SELECT COUNT(*) FROM cart_recovery_reminders
             WHERE episode_key = ? AND status NOT IN ('cancelled','failed')"
        );
        $stmt->execute([$episodeKey]);

        return (int) $stmt->fetchColumn() < $max;
    }

    private static function pairedWhatsappTemplateId(?int $manualTemplateId, string $locale): ?int
    {
        if ($manualTemplateId === null || $manualTemplateId <= 0) {
            return null;
        }
        $row = CartRecoveryTemplateRepository::findById($manualTemplateId);
        if ($row === null) {
            return $manualTemplateId;
        }
        if ((string) ($row['channel'] ?? '') === 'whatsapp') {
            return $manualTemplateId;
        }
        $wa = CartRecoveryTemplateRepository::findActiveTheme('whatsapp', (string) ($row['theme_slug'] ?? ''), $locale);
        if ($wa === null) {
            return null;
        }

        return (int) ($wa['id'] ?? 0) > 0 ? (int) $wa['id'] : null;
    }
}