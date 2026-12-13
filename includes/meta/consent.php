<?php

declare(strict_types=1);

/** Browser preferences and server-recorded consent for account Purchases. */
final class MetaConsent
{
    public const COOKIE_NAME = 'at_consent';
    /** Bump to re-prompt visitors when the consent policy text changes. */
    public const POLICY_VERSION = 2;
    /** Seconds a consent decision remains valid (180 days). */
    public const TTL_SECONDS = 15552000;

    /**
     * Validated consent state for the current request.
     *
     * @return array{set: bool, essential: bool, analytics: bool, marketing: bool, recorded_at: int, expired: bool}
     */
    public static function state(): array
    {
        $default = [
            'set' => false,
            'essential' => true,
            'analytics' => false,
            'marketing' => false,
            'recorded_at' => 0,
            'expired' => false,
        ];

        $raw = $_COOKIE[self::COOKIE_NAME] ?? null;
        if (!is_string($raw) || $raw === '' || strlen($raw) > 2048) {
            return $default;
        }
        $decoded = base64_decode(strtr($raw, '-_', '+/'), true);
        if ($decoded === false) {
            return $default;
        }
        try {
            $data = json_decode($decoded, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            return $default;
        }
        if (!is_array($data)
            || ($data['v'] ?? null) !== self::POLICY_VERSION
            || !is_int($data['t'] ?? null)
            || !is_bool($data['a'] ?? null)
            || !is_bool($data['m'] ?? null)) {
            return $default;
        }

        $now = time();
        $age = $now - (int) $data['t'];
        if ($age < 0 || $age > self::TTL_SECONDS) {
            $default['expired'] = true;

            return $default;
        }

        return [
            'set' => true,
            'essential' => true,
            'analytics' => $data['a'],
            'marketing' => $data['m'],
            'recorded_at' => (int) $data['t'],
            'expired' => false,
        ];
    }

    /** Essential cookies are always enabled regardless of optional consent. */
    public static function essentialAllowed(): bool
    {
        return true;
    }

    /** Marketing consent — required before the Meta Pixel may load. */
    public static function marketingAllowed(): bool
    {
        return self::state()['marketing'];
    }

    public static function browserMarketingAllowed(): bool
    {
        if (!self::marketingAllowed()) {
            return false;
        }
        $customer = CustomerAuth::id();
        if ($customer === null) {
            return true;
        }
        try {
            return MetaCapi::tableReady() && self::purchaseGrant($customer) !== null;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Analytics consent — reserved for future first-party analytics. */
    public static function analyticsAllowed(): bool
    {
        return self::state()['analytics'];
    }

    public static function saveMarketingDecision(int $customerId, bool $granted): ?string
    {
        if (!MetaCapi::tableReady()) {
            return null;
        }

        $grant = $granted ? bin2hex(random_bytes(16)) : null;
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO meta_marketing_consent (customer_id, grant_id, expires_at)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE grant_id = VALUES(grant_id), expires_at = VALUES(expires_at)'
        )->execute([$customerId, $grant, $granted ? date('Y-m-d H:i:s', time() + self::TTL_SECONDS) : null]);

        if (!$granted) {
            try {
                $pdo->prepare(
                    "UPDATE meta_capi_events AS e SET status = 'suppressed', next_attempt_at = NULL,
                         last_error = 'Marketing consent was withdrawn.', browser_data = NULL,
                         payload_json = JSON_OBJECT('scrubbed', 'consent')
                     WHERE customer_id = ? AND (status IN ('pending', 'browser_only')
                         OR (status = 'failed' AND next_attempt_at IS NOT NULL))
                       AND NOT EXISTS (SELECT 1 FROM meta_marketing_consent AS c WHERE c.customer_id = e.customer_id
                           AND c.grant_id = e.consent_grant_id AND c.expires_at > NOW())"
                )->execute([$customerId]);
            } catch (Throwable $e) {
                // Consent is already withdrawn. The worker independently checks it before sending.
                error_log('The tracking worker will reconcile withdrawn consent with pending events.');
            }
        }
        return $grant;
    }

    public static function purchaseGrant(int $customerId): ?string
    {
        $grant = $_SESSION['meta_marketing_grant'] ?? null;
        return is_string($grant) && self::marketingAllowed()
            && self::grantIsCurrent(Database::pdo(), $customerId, $grant) ? $grant : null;
    }

    /** A worker locks the consent record until the in-flight transmission completes. */
    public static function grantIsCurrent(PDO $pdo, int $customerId, string $grant, bool $forUpdate = false): bool
    {
        $stmt = $pdo->prepare(
            'SELECT grant_id FROM meta_marketing_consent WHERE customer_id = ? AND expires_at > NOW()'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$customerId]);
        $stored = $stmt->fetchColumn();
        return $grant !== '' && is_string($stored) && hash_equals($stored, $grant);
    }

    /**
     * Serializable state for `window.__AT_META__` so meta-consent.js can render
     * the banner/modal without re-parsing the cookie.
     *
     * @return array<string, mixed>
     */
    public static function clientConfig(): array
    {
        $state = self::state();

        $customer = CustomerAuth::id();
        $accountAccepted = $customer === null || self::browserMarketingAllowed();
        return [
            'account' => $customer !== null,
            'accountAccepted' => $accountAccepted,
            'needsAccountDecision' => !$accountAccepted && $state['marketing'] && MetaCapi::tableReady(),
            'cookie' => self::COOKIE_NAME,
            'version' => self::POLICY_VERSION,
            'ttl' => self::TTL_SECONDS,
            'set' => $state['set'],
            'analytics' => $state['analytics'],
            'marketing' => $state['marketing'],
        ];
    }
}
