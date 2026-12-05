<?php

declare(strict_types=1);

/**
 * Single server-side policy for when the next OTP SMS may be requested.
 * Merges resend cooldown and rolling-window rate limits into one retry deadline.
 */
final class OtpSendPolicy
{
    public const WAIT_MESSAGE = 'Please wait before requesting another code.';
    public const WAIT_NETWORK_MESSAGE = 'Too many sign-in attempts from this connection. Please wait before trying again.';
    public const WAIT_BUSY_MESSAGE = 'Our sign-in service is busy. Please wait before trying again.';
    public const WAIT_DAILY_MESSAGE = 'Too many codes were sent to this number today. Please try again tomorrow.';

    /**
     * @return array{
     *   can_send: bool,
     *   retry_at: int,
     *   remaining_seconds: int,
     *   scope: string|null,
     *   message: string
     * }
     */
    public static function restrictionState(string $mobile, ?string $ip = null, bool $dbBackedCooldown = true): array
    {
        if (OtpResendCooldown::$bypassForTests) {
            $now = time();

            return [
                'can_send' => true,
                'retry_at' => $now,
                'remaining_seconds' => 0,
                'scope' => null,
                'message' => '',
            ];
        }
        $mobile = Validation::normalizeMobileIndia($mobile) ?? '';
        $ip = OtpRateLimit::normalizeClientIp($ip ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
        $now = time();
        $retryAt = $now;
        $scope = null;

        /** @var list<array{scope: string, remaining_seconds: int, at: int}> $candidates */
        $candidates = [];

        if ($mobile !== '') {
            $cooldownRem = $dbBackedCooldown
                ? OtpResendCooldown::remainingSeconds($mobile)
                : OtpResendCooldown::sessionRemainingSecondsForMobile($mobile);
            if ($cooldownRem > 0) {
                $candidates[] = [
                    'scope' => 'cooldown',
                    'remaining_seconds' => $cooldownRem,
                    'at' => $now + $cooldownRem,
                ];
            }
        }

        if ($mobile !== '' || $ip !== '') {
            foreach (OtpRateLimit::activeBlocks($mobile, $ip) as $block) {
                $rem = max(0, (int) ($block['remaining_seconds'] ?? 0));
                if ($rem > 0) {
                    $candidates[] = [
                        'scope' => (string) ($block['scope'] ?? 'mobile'),
                        'remaining_seconds' => $rem,
                        'at' => $now + $rem,
                    ];
                }
            }
        }

        foreach ($candidates as $candidate) {
            if ($candidate['at'] > $retryAt) {
                $retryAt = $candidate['at'];
                $scope = $candidate['scope'];
            }
        }

        $remaining = max(0, $retryAt - $now);

        return [
            'can_send' => $remaining === 0,
            'retry_at' => $retryAt,
            'remaining_seconds' => $remaining,
            'scope' => $scope,
            'message' => $remaining > 0 ? self::messageForScope($scope) : '',
        ];
    }

    public static function messageForScope(?string $scope): string
    {
        return match ($scope) {
            'ip' => self::WAIT_NETWORK_MESSAGE,
            'global' => self::WAIT_BUSY_MESSAGE,
            'mobile_daily' => self::WAIT_DAILY_MESSAGE,
            'mobile', 'cooldown', null => self::WAIT_MESSAGE,
            default => self::WAIT_MESSAGE,
        };
    }

    /**
     * Unix timestamp when another OTP send is allowed (now when immediately allowed).
     *
     * @param bool $dbBackedCooldown false for Play Review fast path (session hint only).
     */
    public static function retryAvailableAtUnix(string $mobile, ?string $ip = null, bool $dbBackedCooldown = true): int
    {
        return self::restrictionState($mobile, $ip, $dbBackedCooldown)['retry_at'];
    }

    public static function remainingSecondsUntilSend(string $mobile, ?string $ip = null, bool $dbBackedCooldown = true): int
    {
        return self::restrictionState($mobile, $ip, $dbBackedCooldown)['remaining_seconds'];
    }

    /**
     * @param bool $dbBackedCooldown false for Play Review (no OTP attempt rows written).
     */
    public static function assertCanSend(string $mobile, ?string $ip = null, bool $dbBackedCooldown = true): void
    {
        $state = self::restrictionState($mobile, $ip, $dbBackedCooldown);
        if (!$state['can_send']) {
            throw new OtpRequestException(
                OtpSmsService::ERR_RESEND_COOLDOWN,
                $state['message'],
                $state['remaining_seconds']
            );
        }
    }
}