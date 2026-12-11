<?php

declare(strict_types=1);

/** Channel-specific marketing consent for cart recovery (unknown ≠ opted in). */
final class CustomerMarketingPreferences
{
    public const STATUS_UNKNOWN = 'unknown';
    public const STATUS_OPTED_IN = 'opted_in';
    public const STATUS_OPTED_OUT = 'opted_out';

    /** Recorded when new-customer registration applies store marketing defaults (not explicit customer action). */
    public const SOURCE_REGISTRATION_DEFAULT = 'registration_default';

    private static ?bool $tableReady = null;

    public static function tableReady(?PDO $pdo = null): bool
    {
        if (self::$tableReady !== null) {
            return self::$tableReady;
        }
        if (!CommerceGateway::useDatabase() || !Install::isSchemaReady()) {
            self::$tableReady = false;

            return false;
        }
        $pdo = $pdo ?? Database::pdo();
        try {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $stmt->execute(['customer_marketing_preferences']);
            self::$tableReady = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable $e) {
            self::$tableReady = false;
        }

        return self::$tableReady;
    }

    public static function resetTableReadyCache(): void
    {
        self::$tableReady = null;
    }

    /** @return array<string, mixed>|null */
    public static function forCustomer(int $customerId, ?PDO $pdo = null): ?array
    {
        if ($customerId <= 0 || !self::tableReady()) {
            return null;
        }
        $pdo = $pdo ?? Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM customer_marketing_preferences WHERE customer_id = ? LIMIT 1');
        $stmt->execute([$customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public static function ensureRow(int $customerId, ?PDO $pdo = null): void
    {
        if ($customerId <= 0 || !self::tableReady()) {
            return;
        }
        $pdo = $pdo ?? Database::pdo();
        if (self::forCustomer($customerId, $pdo) !== null) {
            return;
        }
        $token = self::generateToken();
        $pdo->prepare(
            'INSERT IGNORE INTO customer_marketing_preferences (customer_id, unsubscribe_token, unsubscribe_token_issued_at)
             VALUES (?, ?, NOW())'
        )->execute([$customerId, $token]);
    }

    /** Normalize recovery channel names (e.g. whatsapp_compose → whatsapp). */
    public static function normalizeChannel(string $channel): string
    {
        return str_starts_with($channel, 'whatsapp') ? 'whatsapp' : 'email';
    }

    public static function channelAllowed(int $customerId, string $channel, ?PDO $pdo = null): bool
    {
        if ($customerId <= 0) {
            return false;
        }
        self::ensureRow($customerId, $pdo);
        $row = self::forCustomer($customerId, $pdo);
        if ($row === null) {
            return false;
        }
        $norm = self::normalizeChannel($channel);
        $col = $norm === 'whatsapp' ? 'whatsapp_status' : 'email_status';
        $status = (string) ($row[$col] ?? self::STATUS_UNKNOWN);

        return $status === self::STATUS_OPTED_IN;
    }

    /**
     * New OTP registration only: create row and set both channels to opted_in (registration default).
     * Does not override existing non-unknown statuses (e.g. legacy rows or retries).
     */
    public static function applyNewCustomerRegistrationDefaults(int $customerId, ?PDO $pdo = null): void
    {
        if ($customerId <= 0 || !self::tableReady($pdo)) {
            return;
        }
        $pdo = $pdo ?? Database::pdo();
        self::ensureRow($customerId, $pdo);
        $pdo->prepare(
            'UPDATE customer_marketing_preferences SET
                email_status = ?, email_status_at = NOW(), email_status_source = ?,
                whatsapp_status = ?, whatsapp_status_at = NOW(), whatsapp_status_source = ?
             WHERE customer_id = ?
               AND email_status = ? AND whatsapp_status = ?'
        )->execute([
            self::STATUS_OPTED_IN,
            self::SOURCE_REGISTRATION_DEFAULT,
            self::STATUS_OPTED_IN,
            self::SOURCE_REGISTRATION_DEFAULT,
            $customerId,
            self::STATUS_UNKNOWN,
            self::STATUS_UNKNOWN,
        ]);
    }

    /**
     * Admin-assisted consent update (customer-authorized change recorded in audit).
     *
     * @param array<string, mixed> $post
     * @return array{ok: bool, message?: string}
     */
    public static function saveFromAdmin(int $customerId, array $post, int $adminUserId): array
    {
        if ($customerId <= 0 || !self::tableReady()) {
            return ['ok' => false, 'message' => 'Preferences are not available.'];
        }
        if ($adminUserId <= 0) {
            return ['ok' => false, 'message' => 'Admin session required.'];
        }
        $pdo = Database::pdo();
        self::ensureRow($customerId, $pdo);
        $emailIn = !empty($post['email_recovery_opt_in']);
        $waIn = !empty($post['whatsapp_recovery_opt_in']);
        $pdo->prepare(
            'UPDATE customer_marketing_preferences SET
                email_status = ?, email_status_at = NOW(), email_status_source = ?,
                whatsapp_status = ?, whatsapp_status_at = NOW(), whatsapp_status_source = ?
             WHERE customer_id = ?'
        )->execute([
            $emailIn ? self::STATUS_OPTED_IN : self::STATUS_OPTED_OUT,
            'admin_assisted:' . $adminUserId,
            $waIn ? self::STATUS_OPTED_IN : self::STATUS_OPTED_OUT,
            'admin_assisted:' . $adminUserId,
            $customerId,
        ]);
        AuditLog::write('customer.marketing_preferences', 'customer', (string) $customerId, [
            'email' => $emailIn ? self::STATUS_OPTED_IN : self::STATUS_OPTED_OUT,
            'whatsapp' => $waIn ? self::STATUS_OPTED_IN : self::STATUS_OPTED_OUT,
            'admin_user_id' => $adminUserId,
        ]);

        return ['ok' => true, 'message' => 'Marketing preferences updated.'];
    }

    /**
     * @param array<string, mixed> $post
     * @return array{ok: bool, message?: string}
     */
    public static function saveFromCustomerAccount(int $customerId, array $post): array
    {
        if ($customerId <= 0 || !self::tableReady()) {
            return ['ok' => false, 'message' => 'Preferences are not available.'];
        }
        $pdo = Database::pdo();
        self::ensureRow($customerId, $pdo);
        $emailIn = !empty($post['email_recovery_opt_in']);
        $waIn = !empty($post['whatsapp_recovery_opt_in']);
        $pdo->prepare(
            'UPDATE customer_marketing_preferences SET
                email_status = ?, email_status_at = NOW(), email_status_source = ?,
                whatsapp_status = ?, whatsapp_status_at = NOW(), whatsapp_status_source = ?
             WHERE customer_id = ?'
        )->execute([
            $emailIn ? self::STATUS_OPTED_IN : self::STATUS_OPTED_OUT,
            'customer_account',
            $waIn ? self::STATUS_OPTED_IN : self::STATUS_OPTED_OUT,
            'customer_account',
            $customerId,
        ]);

        return ['ok' => true, 'message' => 'Marketing preferences updated.'];
    }

    /** @return array{ok: bool, customer_id?: int, channel?: string, message?: string} */
    public static function processUnsubscribeToken(string $token, string $channel): array
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 64 || !self::tableReady()) {
            return ['ok' => false, 'message' => 'This link is invalid or has expired.'];
        }
        if (!in_array($channel, ['email', 'whatsapp'], true)) {
            return ['ok' => false, 'message' => 'Invalid unsubscribe request.'];
        }
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT customer_id FROM customer_marketing_preferences WHERE unsubscribe_token = ? LIMIT 1'
        );
        $stmt->execute([$token]);
        $customerId = (int) $stmt->fetchColumn();
        if ($customerId <= 0) {
            return ['ok' => false, 'message' => 'This link is invalid or has expired.'];
        }
        $col = $channel === 'whatsapp' ? 'whatsapp_status' : 'email_status';
        $atCol = $channel === 'whatsapp' ? 'whatsapp_status_at' : 'email_status_at';
        $srcCol = $channel === 'whatsapp' ? 'whatsapp_status_source' : 'email_status_source';
        $pdo->prepare(
            "UPDATE customer_marketing_preferences SET {$col} = ?, {$atCol} = NOW(), {$srcCol} = ? WHERE customer_id = ?"
        )->execute([self::STATUS_OPTED_OUT, 'unsubscribe_link', $customerId]);

        return ['ok' => true, 'customer_id' => $customerId, 'channel' => $channel];
    }

    public static function unsubscribeUrl(int $customerId, string $channel): ?string
    {
        $res = self::requireMarketingUnsubscribeUrl($customerId, $channel);

        return !empty($res['ok']) ? (string) ($res['url'] ?? '') : null;
    }

    /**
     * Ensures a per-customer token and absolute HTTPS unsubscribe URL for marketing sends.
     *
     * @return array{ok: bool, url?: string, code?: string, message?: string}
     */
    public static function requireMarketingUnsubscribeUrl(int $customerId, string $channel): array
    {
        if ($customerId <= 0) {
            return ['ok' => false, 'code' => 'invalid_customer', 'message' => 'Invalid customer for marketing unsubscribe.'];
        }
        if (!in_array($channel, ['email', 'whatsapp'], true)) {
            return ['ok' => false, 'code' => 'invalid_channel', 'message' => 'Invalid marketing channel.'];
        }
        if (!self::tableReady()) {
            return [
                'ok' => false,
                'code' => 'marketing_prefs_unavailable',
                'message' => 'Marketing preferences are not installed. Apply migration 1.55 before sending recovery emails.',
            ];
        }
        $pdo = Database::pdo();
        self::ensureRow($customerId, $pdo);
        $row = self::forCustomer($customerId, $pdo);
        if ($row === null) {
            return [
                'ok' => false,
                'code' => 'missing_prefs_row',
                'message' => 'Could not create marketing preferences for this customer. Cannot send without unsubscribe.',
            ];
        }
        $token = trim((string) ($row['unsubscribe_token'] ?? ''));
        if ($token === '') {
            $token = self::generateToken();
            $pdo->prepare(
                'UPDATE customer_marketing_preferences SET unsubscribe_token = ?, unsubscribe_token_issued_at = NOW() WHERE customer_id = ?'
            )->execute([$token, $customerId]);
        }
        $configured = BusinessSettings::configuredWebsiteUrl();
        if ($configured === null || trim($configured) === '') {
            return [
                'ok' => false,
                'code' => 'store_url_not_configured',
                'message' => 'Canonical website URL is not configured. Set Admin → Settings → Website URL before sending marketing emails.',
            ];
        }
        $path = '/marketing-unsubscribe.php?token=' . rawurlencode($token)
            . '&channel=' . rawurlencode($channel);
        $url = SeoUrl::absolute($path);
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return [
                'ok' => false,
                'code' => 'invalid_unsubscribe_url',
                'message' => 'Could not build a valid unsubscribe link. Check Website URL settings.',
            ];
        }

        return ['ok' => true, 'url' => $url];
    }

    private static function generateToken(): string
    {
        return bin2hex(random_bytes(24));
    }
}