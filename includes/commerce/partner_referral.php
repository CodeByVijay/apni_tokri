<?php

declare(strict_types=1);

/**
 * Partner Hub Step B — Referral link generation, signed cookie/session tracking,
 * and guest-to-authenticated continuity.
 *
 * Compatible with PHP 7.3 and PHP 8.x.
 */
final class PartnerReferralService
{
    public const COOKIE_NAME = 'AT_PARTNER_REF';
    private const PAYLOAD_VERSION = 1;
    private const SESSION_KEY = 'partner_referral';
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** @var bool|null */
    private static $tablesReady = null;

    public static function tablesReady(?PDO $pdo = null): bool
    {
        if (self::$tablesReady !== null) {
            return self::$tablesReady;
        }
        if (!Install::isSchemaReady()) {
            self::$tablesReady = false;

            return false;
        }
        try {
            Install::ensureConnection();
            $db = $pdo ?? Database::pdo();
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME IN ('partner_creators', 'partner_referral_links', 'partner_settings')"
            );
            $stmt->execute();
            self::$tablesReady = ((int) $stmt->fetchColumn()) === 3;
        } catch (Throwable $e) {
            self::$tablesReady = false;
        }

        return self::$tablesReady;
    }

    public static function clearCache(): void
    {
        self::$tablesReady = null;
    }

    public static function validityDays(?PDO $pdo = null): int
    {
        if (!self::tablesReady($pdo)) {
            return 0;
        }
        $db = $pdo ?? Database::pdo();
        $stmt = $db->prepare("SELECT setting_value FROM partner_settings WHERE setting_key = 'referral_validity_days' LIMIT 1");
        $stmt->execute();
        $val = (string) ($stmt->fetchColumn() ?: '0');
        $days = (int) trim($val);

        return $days > 0 ? min($days, 365) : 0;
    }

    public static function canonicalStorefrontBaseUrl(?PDO $pdo = null): string
    {
        if (self::tablesReady($pdo)) {
            $db = $pdo ?? Database::pdo();
            $stmt = $db->prepare("SELECT setting_value FROM partner_settings WHERE setting_key = 'storefront_canonical_url' LIMIT 1");
            $stmt->execute();
            $configured = trim((string) ($stmt->fetchColumn() ?: ''));
            if ($configured !== '') {
                return rtrim($configured, '/');
            }
        }

        if (class_exists('App')) {
            $cfg = App::config();
            $base = trim((string) ($cfg['app']['base_url'] ?? ''));
            if ($base !== '') {
                $urlPath = trim((string) ($cfg['app']['url_path'] ?? ''), '/');
                $full = rtrim($base, '/');
                if ($urlPath !== '' && substr($full, -strlen('/' . $urlPath)) !== '/' . $urlPath) {
                    $full .= '/' . $urlPath;
                }

                return $full;
            }
        }

        return '';
    }

    public static function buildReferralUrl(string $referralCode, ?PDO $pdo = null): string
    {
        $base = self::canonicalStorefrontBaseUrl($pdo);
        $query = '/?ref=' . rawurlencode($referralCode);

        return $base !== '' ? $base . $query : $query;
    }

    public static function generateUniqueCode(PDO $pdo, int $length = 10): string
    {
        $alphabet = self::CODE_ALPHABET;
        $maxIdx = strlen($alphabet) - 1;
        for ($attempt = 0; $attempt < 15; $attempt++) {
            $code = '';
            $bytes = random_bytes($length);
            for ($i = 0; $i < $length; $i++) {
                $code .= $alphabet[ord($bytes[$i]) % ($maxIdx + 1)];
            }
            $chk = $pdo->prepare('SELECT 1 FROM partner_referral_links WHERE referral_code = ? LIMIT 1');
            $chk->execute([$code]);
            if (!$chk->fetchColumn()) {
                return $code;
            }
        }

        throw new RuntimeException('Unable to generate a unique referral code.');
    }

    /**
     * Captures ?ref=CODE on storefront GET requests. Never throws or breaks normal browsing.
     */
    public static function captureFromRequest(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' || !isset($_GET['ref']) || !is_string($_GET['ref'])) {
            return;
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        if (strpos($uri, '/admin/') !== false) {
            return;
        }

        $code = strtoupper(trim($_GET['ref']));
        if (preg_match('/^[A-Z0-9]{6,32}$/', $code) !== 1) {
            return;
        }

        try {
            if (!self::tablesReady()) {
                return;
            }
            $pdo = Database::pdo();
            $days = self::validityDays($pdo);
            if ($days <= 0) {
                return;
            }

            $stmt = $pdo->prepare(
                "SELECT l.id, l.creator_id, l.referral_code
                 FROM partner_referral_links l
                 INNER JOIN partner_creators c ON c.id = l.creator_id
                 WHERE l.referral_code = ? AND l.is_active = 1 AND c.status = 'active'
                 LIMIT 1"
            );
            $stmt->execute([$code]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return;
            }

            $now = time();
            $exp = $now + ($days * 86400);
            $payload = [
                'v' => self::PAYLOAD_VERSION,
                'code' => (string) $row['referral_code'],
                'cid' => (int) $row['creator_id'],
                'lid' => (int) $row['id'],
                'iat' => $now,
                'exp' => $exp,
            ];

            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION[self::SESSION_KEY] = $payload;
            }
            self::writeSignedCookie($payload, $exp);
        } catch (Throwable $e) {
            // Never disrupt storefront browsing on referral capture failure
        }
    }

    /**
     * Resolves and revalidates the latest eligible referral for checkout/attribution.
     *
     * @return array{creator_id: int, referral_link_id: int, referral_code: string}|null
     */
    public static function currentEligibleReferral(?int $customerId, ?PDO $pdo = null): ?array
    {
        if (!self::tablesReady($pdo)) {
            return null;
        }
        $db = $pdo ?? Database::pdo();
        if (self::validityDays($db) <= 0) {
            return null;
        }

        $payload = null;
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION[self::SESSION_KEY]) && is_array($_SESSION[self::SESSION_KEY])) {
            $payload = $_SESSION[self::SESSION_KEY];
        }
        if ($payload === null) {
            $payload = self::readSignedCookie();
            if ($payload !== null && session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION[self::SESSION_KEY] = $payload;
            }
        }
        if ($payload === null) {
            return null;
        }

        $exp = (int) ($payload['exp'] ?? 0);
        $code = strtoupper(trim((string) ($payload['code'] ?? '')));
        if ($exp <= time() || preg_match('/^[A-Z0-9]{6,32}$/', $code) !== 1) {
            return null;
        }

        $stmt = $db->prepare(
            "SELECT l.id, l.creator_id, l.referral_code
             FROM partner_referral_links l
             INNER JOIN partner_creators c ON c.id = l.creator_id
             WHERE l.referral_code = ? AND l.is_active = 1 AND c.status = 'active'
             LIMIT 1"
        );
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $creatorId = (int) $row['creator_id'];
        if ($customerId !== null && class_exists('PartnerAttributionService')
            && PartnerAttributionService::isSelfReferral($db, $creatorId, $customerId)) {
            return null;
        }

        return [
            'creator_id' => $creatorId,
            'referral_link_id' => (int) $row['id'],
            'referral_code' => (string) $row['referral_code'],
        ];
    }

    /** @param array<string, mixed> $payload */
    private static function writeSignedCookie(array $payload, int $expires): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }
        $body = self::b64urlEncode($json);
        $sig = self::b64urlEncode(hash_hmac('sha256', $body, self::signingKey(), true));
        $value = $body . '.' . $sig;
        if (strlen($value) > 2048 || headers_sent()) {
            return;
        }

        $path = '/';
        if (function_exists('url_base')) {
            $ub = rtrim((string) url_base(), '/');
            $path = $ub !== '' ? $ub . '/' : '/';
        }
        setcookie(self::COOKIE_NAME, $value, [
            'expires' => $expires,
            'path' => $path,
            'secure' => Security::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE_NAME] = $value;
    }

    /** @return array<string, mixed>|null */
    private static function readSignedCookie(): ?array
    {
        $raw = $_COOKIE[self::COOKIE_NAME] ?? null;
        if (!is_string($raw) || $raw === '' || strlen($raw) > 2048) {
            return null;
        }
        $parts = explode('.', $raw, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        $expected = self::b64urlEncode(hash_hmac('sha256', $parts[0], self::signingKey(), true));
        if (!Security::hashEquals($expected, $parts[1])) {
            return null;
        }
        $json = self::b64urlDecode($parts[0]);
        if ($json === null) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || (int) ($data['v'] ?? 0) !== self::PAYLOAD_VERSION) {
            return null;
        }

        return $data;
    }

    private static function signingKey(): string
    {
        $secretMaterial = '';
        if (class_exists('InvoiceProductionSecurity')) {
            $keyPath = InvoiceProductionSecurity::effectiveMasterKeyPath();
            if ($keyPath !== '' && is_readable($keyPath)) {
                $raw = @file_get_contents($keyPath);
                if (is_string($raw) && $raw !== '') {
                    $secretMaterial = $raw;
                }
            }
        }
        if ($secretMaterial === '' && class_exists('App')) {
            $cfg = App::config();
            $secretMaterial = (string) ($cfg['database']['password'] ?? '')
                . '|' . (string) ($cfg['database']['name'] ?? '')
                . '|' . (string) ($cfg['app']['base_url'] ?? '');
        }

        return hash_hmac('sha256', 'partner-referral-v1', $secretMaterial . '|' . APNI_TOKRI_ROOT, true);
    }

    private static function b64urlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $str): ?string
    {
        $pad = strlen($str) % 4;
        if ($pad > 0) {
            $str .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($str, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
