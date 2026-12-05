<?php

declare(strict_types=1);

/**
 * Single server-side policy for when the next OTP SMS may be requested.
 * Merges resend cooldown and rolling-window rate limits into one retry deadline.
 */
final class OtpSendPolicy
{
    public const WAIT_MESSAGE = 'Please wait before requesting another code.';

    /**
     * Unix timestamp when another OTP send is allowed (now when immediately allowed).
     *
     * @param bool $dbBackedCooldown false for Play Review fast path (session hint only).
     */
    public static function retryAvailableAtUnix(string $mobile, ?string $ip = null, bool $dbBackedCooldown = true): int
    {
        if (OtpResendCooldown::$bypassForTests) {
            return time();
        }
        $mobile = Validation::normalizeMobileIndia($mobile) ?? '';
        if ($mobile === '') {
            return time();
        }
        $at = time();
        $cooldownRem = $dbBackedCooldown
            ? OtpResendCooldown::remainingSeconds($mobile)
            : OtpResendCooldown::sessionRemainingSecondsForMobile($mobile);
        if ($cooldownRem > 0) {
            $at = max($at, time() + $cooldownRem);
        }
        foreach (OtpRateLimit::activeBlocks($mobile, $ip) as $block) {
            $at = max($at, time() + $block['remaining_seconds']);
        }

        return $at;
    }

    public static function remainingSecondsUntilSend(string $mobile, ?string $ip = null, bool $dbBackedCooldown = true): int
    {
        return max(0, self::retryAvailableAtUnix($mobile, $ip, $dbBackedCooldown) - time());
    }

    /**
     * @param bool $dbBackedCooldown false for Play Review (no OTP attempt rows written).
     */
    public static function assertCanSend(string $mobile, ?string $ip = null, bool $dbBackedCooldown = true): void
    {
        $rem = self::remainingSecondsUntilSend($mobile, $ip, $dbBackedCooldown);
        if ($rem > 0) {
            throw new OtpRequestException(OtpSmsService::ERR_RESEND_COOLDOWN, self::WAIT_MESSAGE, $rem);
        }
    }
}