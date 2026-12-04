<?php

declare(strict_types=1);

/**
 * Aligns storefront gateway session expiry with orders.payment_expires_at (authoritative local deadline).
 *
 * Gateway API support (audited for implementation):
 * - Razorpay Orders API: optional {@see https://razorpay.com/docs/api/orders/create/} `expire_at` (Unix).
 *   No supported public “void unpaid order” API used here; late capture → existing reconciliation.
 * - Cashfree PG Orders API (2023-08-01): `order_expiry_time` on create order.
 *   No unsupported cancel/terminate calls; late paid → reconciliation.
 */
final class StorefrontPaymentDeadline
{
    /** Buffer before local deadline — avoid starting a session that cannot complete. */
    public const MIN_REMAINING_SECONDS_TO_START = 45;

    /** Razorpay: expire_at must be strictly in the future; keep small skew buffer. */
    public const RAZORPAY_MIN_FUTURE_SECONDS = 60;

    public static function localDeadline(?array $orderRow): ?DateTimeImmutable
    {
        if ($orderRow === null || !UnpaidOrderExpiryService::columnReady()) {
            return null;
        }
        $raw = trim((string) ($orderRow['payment_expires_at'] ?? ''));
        if ($raw === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($raw);
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function remainingSeconds(?array $orderRow): ?int
    {
        $deadline = self::localDeadline($orderRow);
        if ($deadline === null) {
            return null;
        }
        $remaining = $deadline->getTimestamp() - DeliveryConfig::now()->getTimestamp();

        return max(0, $remaining);
    }

    public static function remainingWindowSufficientForGateway(array $orderRow, string $gateway): bool
    {
        $remaining = self::remainingSeconds($orderRow);
        if ($remaining === null) {
            return true;
        }
        $min = match ($gateway) {
            'razorpay' => max(self::MIN_REMAINING_SECONDS_TO_START, self::RAZORPAY_MIN_FUTURE_SECONDS),
            default => self::MIN_REMAINING_SECONDS_TO_START,
        };

        return $remaining >= $min;
    }

    /**
     * Unix expire_at for Razorpay create order, capped by local deadline when set.
     */
    public static function razorpayExpireAtUnixForOrder(array $orderRow): int
    {
        $now = DeliveryConfig::now();
        $policy = $now->getTimestamp() + (PaymentSlotHoldService::RAZORPAY_SESSION_MINUTES * 60);
        $deadline = self::localDeadline($orderRow);
        if ($deadline === null) {
            return $policy;
        }
        $cap = $deadline->getTimestamp();
        $target = min($policy, $cap);
        $floor = $now->getTimestamp() + self::RAZORPAY_MIN_FUTURE_SECONDS;

        return max($floor, min($target, $cap));
    }

    public static function cashfreeOrderExpiryForOrder(array $orderRow): DateTimeImmutable
    {
        $policy = PaymentSlotHoldService::cashfreeOrderExpiryTime();
        $deadline = self::localDeadline($orderRow);
        if ($deadline === null) {
            return $policy;
        }
        $policyImmutable = DateTimeImmutable::createFromInterface($policy);

        return $deadline < $policyImmutable ? $deadline : $policyImmutable;
    }

    public static function capSessionExpiryToOrderDeadline(array $orderRow, DateTimeInterface $sessionExpires): DateTimeImmutable
    {
        $session = DateTimeImmutable::createFromInterface($sessionExpires);
        $deadline = self::localDeadline($orderRow);
        if ($deadline === null || $session <= $deadline) {
            return $session;
        }

        return $deadline;
    }
}