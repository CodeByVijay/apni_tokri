<?php

declare(strict_types=1);

/**
 * Long-lived guest "general delivery area" memory (HttpOnly signed cookie).
 *
 * Stores only coarse locality fields needed to re-run server-side serviceability —
 * never house/street, receiver details, or saved-address IDs.
 * Ignored for authenticated customers so account addresses are never overridden.
 */
final class GuestLocationRemember
{
    public const COOKIE_NAME = 'at_guest_loc';
    private const PAYLOAD_VERSION = 1;

    public static function enabled(): bool
    {
        $cfg = App::config()['delivery']['guest_location_remember'] ?? [];

        return !isset($cfg['enabled']) || !empty($cfg['enabled']);
    }

    public static function maxAgeSeconds(): int
    {
        $cfg = App::config()['delivery']['guest_location_remember'] ?? [];
        $days = isset($cfg['max_age_days']) ? (int) $cfg['max_age_days'] : 30;

        return max(1, min(365, $days)) * 86400;
    }

    /**
     * Restore remembered general location into the PHP session when the visitor is a guest
     * with no current delivery selection. Re-validates serviceability server-side.
     */
    public static function maybeRestoreToSession(): void
    {
        if (PHP_SAPI === 'cli' || !self::enabled()) {
            return;
        }
        if (CustomerService::isLoggedIn()) {
            return;
        }
        if (DeliverySessionAddress::current() !== null) {
            return;
        }

        $payload = self::readVerifiedPayload();
        if ($payload === null) {
            return;
        }

        $snapshot = self::snapshotFromPayload($payload);
        if ($snapshot === null) {
            self::clearCookie();

            return;
        }

        $snapshot = DeliverySessionAddress::refreshServiceability($snapshot);
        if (empty($snapshot['serviceable'])) {
            self::clearCookie();

            return;
        }

        DeliverySessionAddress::store($snapshot);
    }

    /**
     * Logged-in customers: restore coarse remembered area when account saved selection is absent.
     */
    public static function maybeRestoreGeneralForLoggedInCustomer(): void
    {
        if (PHP_SAPI === 'cli' || !self::enabled() || !CustomerService::isLoggedIn()) {
            return;
        }
        if (DeliverySessionAddress::current() !== null) {
            return;
        }

        $payload = self::readVerifiedPayload();
        if ($payload === null) {
            return;
        }

        $snapshot = self::snapshotFromPayload($payload);
        if ($snapshot === null) {
            self::clearCookie();

            return;
        }

        $snapshot = DeliverySessionAddress::refreshServiceability($snapshot);
        if (empty($snapshot['serviceable'])) {
            self::clearCookie();

            return;
        }

        DeliverySessionAddress::store($snapshot);
    }

    /**
     * Logout: persist only coarse locality (no house, receiver, or saved-address identifiers).
     *
     * @param array<string, mixed>|null $snapshot
     */
    public static function persistGeneralFromAnySnapshot(?array $snapshot): void
    {
        if ($snapshot === null) {
            return;
        }
        $guestShaped = [
            'kind' => 'guest',
            'pincode' => $snapshot['pincode'] ?? '',
            'area' => $snapshot['area'] ?? '',
            'city' => $snapshot['city'] ?? '',
            'state' => $snapshot['state'] ?? '',
            'latitude' => $snapshot['latitude'] ?? null,
            'longitude' => $snapshot['longitude'] ?? null,
            'location_confirmed' => !empty($snapshot['location_confirmed']),
        ];
        self::persistFromSnapshot($guestShaped);
    }

    /**
     * Persist general location from a guest session snapshot after a successful selection.
     * No-op for saved-account selections or when disabled.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function persistFromSnapshot(array $snapshot): void
    {
        if (!self::enabled() || ($snapshot['kind'] ?? '') !== 'guest') {
            return;
        }
        $payload = self::generalPayloadFromSnapshot($snapshot);
        if ($payload === null) {
            self::clearCookie();

            return;
        }
        self::writeCookie($payload);
    }

    public static function clearCookie(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        $path = self::cookiePath();
        $secure = Security::isHttps();
        setcookie(self::COOKIE_NAME, '', [
            'expires' => time() - 3600,
            'path' => $path,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE[self::COOKIE_NAME]);
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>|null
     */
    public static function generalPayloadFromSnapshot(array $snapshot): ?array
    {
        $pin = preg_replace('/\D+/', '', (string) ($snapshot['pincode'] ?? '')) ?? '';
        if (!preg_match('/^\d{6}$/', $pin)) {
            return null;
        }

        $area = self::clip((string) ($snapshot['area'] ?? ''), 150);
        $city = self::clip((string) ($snapshot['city'] ?? ''), 128);
        $state = self::clip((string) ($snapshot['state'] ?? ''), 128);

        if ($area === '' && $city === '') {
            return null;
        }

        $lat = isset($snapshot['latitude']) && $snapshot['latitude'] !== null && $snapshot['latitude'] !== ''
            ? (float) $snapshot['latitude'] : null;
        $lng = isset($snapshot['longitude']) && $snapshot['longitude'] !== null && $snapshot['longitude'] !== ''
            ? (float) $snapshot['longitude'] : null;
        $confirmed = !empty($snapshot['location_confirmed']) && $lat !== null && $lng !== null;
        if (!$confirmed) {
            $lat = null;
            $lng = null;
        } elseif ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat === 0.0 && $lng === 0.0)) {
            $lat = null;
            $lng = null;
            $confirmed = false;
        }

        return [
            'v' => self::PAYLOAD_VERSION,
            't' => time(),
            'pincode' => $pin,
            'area' => $area,
            'city' => $city !== '' ? $city : 'Indore',
            'state' => $state !== '' ? $state : 'Madhya Pradesh',
            'latitude' => $lat,
            'longitude' => $lng,
            'location_confirmed' => $confirmed ? 1 : 0,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function snapshotFromPayload(array $payload): ?array
    {
        $pin = preg_replace('/\D+/', '', (string) ($payload['pincode'] ?? '')) ?? '';
        if (!preg_match('/^\d{6}$/', $pin)) {
            return null;
        }
        $area = self::clip((string) ($payload['area'] ?? ''), 150);
        $city = self::clip((string) ($payload['city'] ?? ''), 128);
        $state = self::clip((string) ($payload['state'] ?? ''), 128);
        if ($area === '' && $city === '') {
            return null;
        }

        $lat = isset($payload['latitude']) && $payload['latitude'] !== null && $payload['latitude'] !== ''
            ? (float) $payload['latitude'] : null;
        $lng = isset($payload['longitude']) && $payload['longitude'] !== null && $payload['longitude'] !== ''
            ? (float) $payload['longitude'] : null;
        $confirmed = !empty($payload['location_confirmed']) && $lat !== null && $lng !== null;

        return [
            'version' => DeliverySessionAddress::VERSION,
            'kind' => 'guest',
            'source_address_id' => null,
            'source_address_ref' => null,
            'address_type' => 'Home',
            'address_name' => null,
            'label' => 'Home',
            'receiver_name' => null,
            'receiver_phone' => null,
            'house_number' => null,
            'building_name' => null,
            'street' => null,
            'area' => $area !== '' ? $area : null,
            'landmark' => null,
            'city' => $city !== '' ? $city : 'Indore',
            'state' => $state !== '' ? $state : 'Madhya Pradesh',
            'pincode' => $pin,
            'latitude' => $confirmed ? $lat : null,
            'longitude' => $confirmed ? $lng : null,
            'location_confirmed' => $confirmed,
        ];
    }

    /** @param array<string, mixed> $payload */
    private static function writeCookie(array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }
        $body = self::b64urlEncode($json);
        $sig = self::b64urlEncode(hash_hmac('sha256', $body, self::signingKey(), true));
        $value = $body . '.' . $sig;
        if (strlen($value) > 4096) {
            return;
        }
        if (PHP_SAPI === 'cli') {
            $_COOKIE[self::COOKIE_NAME] = $value;

            return;
        }
        if (headers_sent()) {
            return;
        }
        $secure = Security::isHttps();
        setcookie(self::COOKIE_NAME, $value, [
            'expires' => time() + self::maxAgeSeconds(),
            'path' => self::cookiePath(),
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE_NAME] = $value;
    }

    /** @return array<string, mixed>|null */
    private static function readVerifiedPayload(): ?array
    {
        $raw = $_COOKIE[self::COOKIE_NAME] ?? null;
        if (!is_string($raw) || $raw === '' || strlen($raw) > 4096) {
            return null;
        }
        $parts = explode('.', $raw, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$body, $sig] = $parts;
        if ($body === '' || $sig === '') {
            return null;
        }
        $expected = self::b64urlEncode(hash_hmac('sha256', $body, self::signingKey(), true));
        if (!Security::hashEquals($expected, $sig)) {
            return null;
        }
        $json = self::b64urlDecode($body);
        if ($json === null) {
            return null;
        }
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            return null;
        }
        if (!is_array($data) || (int) ($data['v'] ?? 0) !== self::PAYLOAD_VERSION) {
            return null;
        }
        $savedAt = (int) ($data['t'] ?? 0);
        if ($savedAt <= 0 || (time() - $savedAt) > self::maxAgeSeconds()) {
            return null;
        }

        return $data;
    }

    private static function signingKey(): string
    {
        static $key = null;
        if ($key !== null) {
            return $key;
        }
        $path = APNI_TOKRI_ROOT . '/storage/secrets/guest_location_hmac.key';
        if (!is_readable($path)) {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            if (!is_readable($path)) {
                $bytes = random_bytes(32);
                @file_put_contents($path, $bytes, LOCK_EX);
                @chmod($path, 0640);
            }
        }
        if (is_readable($path)) {
            $raw = file_get_contents($path);
            if (is_string($raw) && strlen($raw) >= 16) {
                $key = hash('sha256', $raw . '|guest-loc-v1', true);

                return $key;
            }
        }
        $key = hash('sha256', 'apni-tokri-guest-loc-fallback|' . APNI_TOKRI_ROOT, true);

        return $key;
    }

    private static function cookiePath(): string
    {
        $base = url_base();

        return $base !== '' ? $base : '/';
    }

    private static function clip(string $v, int $max): string
    {
        $v = preg_replace('/\s+/u', ' ', trim($v)) ?? '';

        return function_exists('mb_strlen') && mb_strlen($v) > $max
            ? mb_substr($v, 0, $max)
            : (strlen($v) > $max ? substr($v, 0, $max) : $v);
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
        $bin = base64_decode(strtr($str, '-_', '+/'), true);

        return $bin === false ? null : $bin;
    }
}