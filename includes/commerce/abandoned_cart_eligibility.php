<?php

declare(strict_types=1);

/**
 * Central abandoned-cart / checkout recovery eligibility (Phase 3).
 * Distinguishes active cart, merchandise abandon, unpaid order, failed payment, etc.
 */
final class AbandonedCartEligibilityService
{
    public const KIND_ACTIVE_CART = 'active_cart';
    public const KIND_MERCHANDISE_ABANDONED = 'merchandise_abandoned';
    public const KIND_EMPTY_CART = 'empty_cart';
    public const KIND_ORDER_UNPAID = 'order_unpaid';
    public const KIND_PAYMENT_RETRYABLE = 'payment_retryable';
    public const KIND_ORDER_CLOSED = 'order_closed';
    public const KIND_CONTACTED = 'contacted';
    public const KIND_ATTRIBUTED = 'attributed';
    public const KIND_INELIGIBLE = 'ineligible';

    /**
     * @param array<string, mixed> $context from list read or snapshot
     * @return array{eligible: bool, kind: string, reasons: list<string>, recovery_kind: string, order_id?: int}
     */
    public static function classifyRow(array $context): array
    {
        $reasons = [];
        $customerId = (int) ($context['customer_id'] ?? 0);
        if ($customerId <= 0) {
            return self::result(false, self::KIND_INELIGIBLE, ['Logged-in customer required.'], 'merchandise_cart');
        }
        if (!empty($context['has_attribution'])) {
            return self::result(false, self::KIND_ATTRIBUTED, ['Recovery already attributed for a recent purchase.'], 'merchandise_cart');
        }
        $orderId = (int) ($context['open_order_id'] ?? 0);
        $orderEligible = !empty($context['open_order_payment_eligible']);
        if ($orderId > 0 && $orderEligible) {
            $kind = ((string) ($context['open_order_status'] ?? '')) === 'payment_failed'
                ? self::KIND_PAYMENT_RETRYABLE
                : self::KIND_ORDER_UNPAID;

            return self::result(true, $kind, [], 'checkout_payment', $orderId);
        }
        if ($orderId > 0 && !$orderEligible) {
            $reasons[] = 'Open order is cancelled, expired, or already paid.';
        }
        $lineCount = (int) ($context['line_count'] ?? 0);
        if ($lineCount <= 0) {
            return self::result(false, self::KIND_EMPTY_CART, array_merge($reasons, ['Cart has no items.']), 'merchandise_cart');
        }
        if (empty($context['purchasable_merchandise_inr']) || (float) $context['purchasable_merchandise_inr'] <= 0) {
            return self::result(false, self::KIND_INELIGIBLE, ['No purchasable merchandise in cart.'], 'merchandise_cart');
        }
        if (!empty($context['pending_paid_cleanup'])) {
            return self::result(false, self::KIND_INELIGIBLE, ['Paid order cart cleanup is pending — not abandoned merchandise.'], 'merchandise_cart');
        }
        if (!CartRecoverySettings::enabled()) {
            return self::result(false, self::KIND_ACTIVE_CART, ['Recovery is disabled in settings.'], 'merchandise_cart');
        }
        $minMerch = CartRecoverySettings::minMerchandiseInr();
        $merch = (float) ($context['purchasable_merchandise_inr'] ?? 0);
        if ($merch < $minMerch) {
            $reasons[] = 'Below minimum merchandise value for recovery.';
        }
        $inactiveOk = !empty($context['inactivity_met']);
        if (!$inactiveOk) {
            return self::result(false, self::KIND_ACTIVE_CART, array_merge($reasons, ['Customer activity is within the inactivity threshold.']), 'merchandise_cart');
        }
        if (!empty($context['recently_contacted'])) {
            $reason = (string) ($context['contact_limit_reason'] ?? 'Within reminder cooldown or frequency limit.');

            return self::result(false, self::KIND_CONTACTED, [$reason], 'merchandise_cart');
        }

        return self::result($reasons === [], self::KIND_MERCHANDISE_ABANDONED, $reasons, 'merchandise_cart');
    }

    /**
     * Snapshot + cart checks for admin preview (no per-channel marketing consent).
     *
     * @return array{ok: bool, message?: string, snapshot?: array<string, mixed>}
     */
    public static function validateForPreview(
        int $customerId,
        string $recoveryKind,
        ?int $orderId,
        ?int $couponId
    ): array {
        return self::validateSendCore($customerId, $recoveryKind, $orderId, $couponId, null, null, true);
    }

    /**
     * Revalidate immediately before send (cart, consent, coupon, order link).
     *
     * @return array{ok: bool, message?: string, snapshot?: array<string, mixed>}
     */
    public static function validateBeforeSend(
        int $customerId,
        string $channel,
        string $recoveryKind,
        ?int $orderId,
        ?int $couponId
    ): array {
        $norm = CustomerMarketingPreferences::normalizeChannel($channel);
        $consentLabel = $norm === 'whatsapp' ? 'WhatsApp' : 'email';

        return self::validateSendCore($customerId, $recoveryKind, $orderId, $couponId, $norm, $consentLabel, true);
    }

    /**
     * Worker send-time checks only (cart, consent, settings) — not cooldown or pending duplicate limits.
     *
     * @return array{ok: bool, message?: string, snapshot?: array<string, mixed>}
     */
    public static function validateAtQueueSend(
        int $customerId,
        string $recoveryKind,
        ?int $orderId
    ): array {
        return self::validateSendCore($customerId, $recoveryKind, $orderId, null, 'email', 'email', false);
    }

    /**
     * @return array{ok: bool, message?: string, snapshot?: array<string, mixed>}
     */
    private static function validateSendCore(
        int $customerId,
        string $recoveryKind,
        ?int $orderId,
        ?int $couponId,
        ?string $consentChannel,
        ?string $consentLabel = null,
        bool $enforceContactLimits = true
    ): array {
        if (!CartRecoverySchema::ready() || !CartRecoverySettings::enabled()) {
            return ['ok' => false, 'message' => 'Cart recovery is not enabled.'];
        }
        if ($consentChannel === 'email' && !CartRecoverySettings::channelEmailEnabled()) {
            return ['ok' => false, 'message' => 'Email recovery channel is disabled.'];
        }
        if ($consentChannel === 'whatsapp' && !CartRecoverySettings::channelWhatsappEnabled()) {
            return ['ok' => false, 'message' => 'WhatsApp recovery channel is disabled.'];
        }
        if ($consentChannel !== null && !CustomerMarketingPreferences::channelAllowed($customerId, $consentChannel)) {
            $label = $consentLabel ?? $consentChannel;

            return ['ok' => false, 'message' => 'Customer has opted out of marketing messages.'];
        }
        $snapshot = AdminCustomerCartReadService::snapshotForCustomer($customerId);
        $channelForLimits = null;
        if ($enforceContactLimits && $consentChannel === 'email') {
            $channelForLimits = 'email';
        } elseif ($enforceContactLimits && $consentChannel === 'whatsapp') {
            $channelForLimits = 'whatsapp';
        }
        $ctx = AbandonedCartListReadService::enrichmentFromSnapshot($customerId, $snapshot, $channelForLimits);
        if ($recoveryKind === 'checkout_payment' && $orderId !== null && $orderId > 0) {
            $ctx['open_order_id'] = $orderId;
            $ctx['open_order_payment_eligible'] = self::orderPaymentEligible($orderId);
            $ctx['open_order_status'] = self::orderStatus($orderId);
        }
        if (!$enforceContactLimits) {
            $ctx['recently_contacted'] = false;
            $ctx['contact_limit_reason'] = '';
        }
        $class = self::classifyRow($ctx);
        if (empty($class['eligible']) && $class['kind'] !== self::KIND_MERCHANDISE_ABANDONED) {
            if ($recoveryKind === 'checkout_payment' && !empty($ctx['open_order_payment_eligible'])) {
                // allow checkout path
            } elseif (!$class['eligible']) {
                return ['ok' => false, 'message' => implode(' ', $class['reasons']) ?: 'Customer is not eligible for recovery.'];
            }
        }
        $lineCount = (int) ($snapshot['line_count'] ?? count($snapshot['lines'] ?? []));
        if ($recoveryKind === 'merchandise_cart' && $lineCount <= 0) {
            return ['ok' => false, 'message' => 'Cart is empty.'];
        }
        if ($couponId !== null && $couponId > 0) {
            $check = PushCouponNotificationService::validateForPromotionalPush($couponId, $customerId);
            if (empty($check['ok'])) {
                return ['ok' => false, 'message' => (string) ($check['message'] ?? 'Coupon is not valid.')];
            }
        }

        return ['ok' => true, 'snapshot' => $snapshot];
    }

    public static function lastMeaningfulActivityAt(int $customerId, int $cartId, ?PDO $pdo = null): ?string
    {
        $pdo = $pdo ?? Database::pdo();
        if (CartActivityService::tableReady($pdo)) {
            $stmt = $pdo->prepare(
                "SELECT MAX(created_at) FROM customer_cart_events
                 WHERE customer_id = ? AND cart_id = ?
                   AND event_type NOT IN ('coupon_cleared_invalid', 'purchased_lines_removed')"
            );
            $stmt->execute([$customerId, $cartId]);
            $ts = $stmt->fetchColumn();
            if (is_string($ts) && $ts !== '') {
                return $ts;
            }
        }
        $stmt = $pdo->prepare(
            'SELECT GREATEST(COALESCE(updated_at, created_at), created_at) AS ts FROM carts WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$cartId]);
        $fallback = $stmt->fetchColumn();

        return is_string($fallback) && $fallback !== '' ? $fallback : null;
    }

    public static function inactivityThresholdMet(?string $lastActivityAt): bool
    {
        if ($lastActivityAt === null || $lastActivityAt === '') {
            return true;
        }
        $minutes = CartRecoverySettings::inactivityMinutes();
        $cutoff = time() - ($minutes * 60);

        return strtotime($lastActivityAt) <= $cutoff;
    }

    public static function episodeKey(int $customerId, int $cartId, string $recoveryKind, ?int $orderId): string
    {
        if ($recoveryKind === 'checkout_payment' && $orderId !== null && $orderId > 0) {
            return 'order:' . $orderId;
        }

        return 'cart:' . $customerId . ':' . $cartId;
    }

    private static function orderPaymentEligible(int $orderId): bool
    {
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare('SELECT * FROM orders WHERE id = ? LIMIT 1');
            $stmt->execute([$orderId]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($order)
                && !empty(PaymentService::storefrontPaymentEligibility($order)['eligible']);
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function orderStatus(int $orderId): string
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT status FROM orders WHERE id = ? LIMIT 1');
        $stmt->execute([$orderId]);

        return (string) ($stmt->fetchColumn() ?: '');
    }

    /**
     * @param list<string> $reasons
     * @return array{eligible: bool, kind: string, reasons: list<string>, recovery_kind: string, order_id?: int}
     */
    private static function result(bool $eligible, string $kind, array $reasons, string $recoveryKind, ?int $orderId = null): array
    {
        $out = [
            'eligible' => $eligible,
            'kind' => $kind,
            'reasons' => $reasons,
            'recovery_kind' => $recoveryKind,
        ];
        if ($orderId !== null && $orderId > 0) {
            $out['order_id'] = $orderId;
        }

        return $out;
    }
}