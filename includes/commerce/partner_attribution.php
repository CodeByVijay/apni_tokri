<?php

declare(strict_types=1);

/**
 * Partner Hub Step B — Partner coupon validation, self-referral prevention,
 * and immutable order attribution.
 *
 * Compatible with PHP 7.3 and PHP 8.x.
 */
final class PartnerAttributionService
{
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
                   AND TABLE_NAME IN ('partner_creators', 'partner_coupon_assignments', 'partner_referral_links', 'partner_order_attributions')"
            );
            $stmt->execute();
            self::$tablesReady = ((int) $stmt->fetchColumn()) === 4;
        } catch (Throwable $e) {
            self::$tablesReady = false;
        }

        return self::$tablesReady;
    }

    public static function clearCache(): void
    {
        self::$tablesReady = null;
    }

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    public static function normalizeMobile(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile);
        if (!is_string($digits) || $digits === '') {
            return '';
        }
        if (strlen($digits) === 12 && substr($digits, 0, 2) === '91') {
            return '+91' . substr($digits, 2);
        }
        if (strlen($digits) === 11 && substr($digits, 0, 1) === '0') {
            return '+91' . substr($digits, 1);
        }
        if (strlen($digits) === 10) {
            return '+91' . $digits;
        }

        return '+' . $digits;
    }

    public static function isSelfReferral(PDO $pdo, int $creatorId, ?int $customerId): bool
    {
        if ($creatorId <= 0 || $customerId === null || $customerId <= 0) {
            return false;
        }
        $custStmt = $pdo->prepare('SELECT email, mobile FROM customers WHERE id = ? LIMIT 1');
        $custStmt->execute([$customerId]);
        $cust = $custStmt->fetch(PDO::FETCH_ASSOC);
        if (!$cust) {
            return false;
        }

        $partStmt = $pdo->prepare('SELECT email, mobile FROM partner_creators WHERE id = ? LIMIT 1');
        $partStmt->execute([$creatorId]);
        $part = $partStmt->fetch(PDO::FETCH_ASSOC);
        if (!$part) {
            return false;
        }

        $custEmail = self::normalizeEmail((string) ($cust['email'] ?? ''));
        $partEmail = self::normalizeEmail((string) ($part['email'] ?? ''));
        if ($custEmail !== '' && $partEmail !== '' && $custEmail === $partEmail) {
            return true;
        }

        $custMob = self::normalizeMobile((string) ($cust['mobile'] ?? ''));
        $partMob = self::normalizeMobile((string) ($part['mobile'] ?? ''));
        if ($custMob !== '' && $partMob !== '' && $custMob === $partMob) {
            return true;
        }

        // Also check previously registered contact details from partner.contact_changed audit logs
        if ($custEmail !== '' || $custMob !== '') {
            try {
                $histStmt = $pdo->prepare(
                    "SELECT payload_json FROM admin_audit_logs
                     WHERE entity_type = 'partner_creator' AND entity_id = ? AND action = 'partner.contact_changed'
                     ORDER BY id DESC LIMIT 20"
                );
                $histStmt->execute([(string) $creatorId]);
                while ($pJson = $histStmt->fetchColumn()) {
                    $payload = json_decode((string) $pJson, true);
                    $prevEmail = self::normalizeEmail((string) ($payload['before']['email'] ?? ''));
                    $prevMob = self::normalizeMobile((string) ($payload['before']['mobile'] ?? ''));
                    if ($custEmail !== '' && $prevEmail !== '' && $custEmail === $prevEmail) {
                        return true;
                    }
                    if ($custMob !== '' && $prevMob !== '' && $custMob === $prevMob) {
                        return true;
                    }
                }
            } catch (Throwable $e) {
                // Keep self-referral check resilient if audit log table is unavailable
            }
        }

        return false;
    }

    /**
     * Validates partner-associated coupons inside CouponService::validate().
     *
     * @return array{ok: bool, reason?: string, message?: string, creator_id?: int}
     */
    public static function validatePartnerCoupon(int $couponId, ?int $customerId, ?PDO $pdo = null): array
    {
        if ($couponId <= 0 || !self::tablesReady($pdo)) {
            return ['ok' => true];
        }
        $db = $pdo ?? Database::pdo();

        $stmt = $db->prepare(
            'SELECT a.creator_id, c.status AS partner_status
             FROM partner_coupon_assignments a
             INNER JOIN partner_creators c ON c.id = a.creator_id
             WHERE a.coupon_id = ? AND a.is_active = 1
             LIMIT 1'
        );
        $stmt->execute([$couponId]);
        $active = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($active) {
            if ((string) ($active['partner_status'] ?? '') !== 'active') {
                return [
                    'ok' => false,
                    'reason' => 'partner_inactive',
                    'message' => 'This partner coupon is currently unavailable.',
                ];
            }
            $creatorId = (int) $active['creator_id'];
            if (self::isSelfReferral($db, $creatorId, $customerId)) {
                return [
                    'ok' => false,
                    'reason' => 'self_referral',
                    'message' => 'Partners cannot use their own promotional coupon.',
                ];
            }

            return ['ok' => true, 'creator_id' => $creatorId];
        }

        // Prevent revoked partner coupons from silently acting as unrestricted normal coupons.
        $revStmt = $db->prepare(
            'SELECT 1 FROM partner_coupon_assignments WHERE coupon_id = ? AND is_active = 0 LIMIT 1'
        );
        $revStmt->execute([$couponId]);
        if ($revStmt->fetchColumn()) {
            return [
                'ok' => false,
                'reason' => 'partner_coupon_revoked',
                'message' => 'This partner coupon is no longer active.',
            ];
        }

        return ['ok' => true];
    }

    /**
     * Immutable order attribution inside checkout transaction.
     * Priority:
     *   1. Valid partner coupon applied to the order
     *   2. Latest valid eligible partner referral link
     *   3. Organic order (no attribution row)
     */
    public static function attributeOrder(PDO $pdo, int $orderId, int $customerId, ?string $couponCode): void
    {
        if ($orderId <= 0 || !self::tablesReady($pdo)) {
            return;
        }

        // Idempotency guard against retries/concurrency
        $dupStmt = $pdo->prepare('SELECT 1 FROM partner_order_attributions WHERE order_id = ? LIMIT 1');
        $dupStmt->execute([$orderId]);
        if ($dupStmt->fetchColumn()) {
            return;
        }

        $code = $couponCode !== null ? strtoupper(trim($couponCode)) : '';
        if ($code !== '') {
            $cStmt = $pdo->prepare(
                "SELECT cp.id AS coupon_id, cp.code, a.creator_id
                 FROM coupons cp
                 INNER JOIN partner_coupon_assignments a ON a.coupon_id = cp.id AND a.is_active = 1
                 INNER JOIN partner_creators pc ON pc.id = a.creator_id AND pc.status = 'active'
                 WHERE cp.code = ?
                 LIMIT 1"
            );
            $cStmt->execute([$code]);
            $partnerCoupon = $cStmt->fetch(PDO::FETCH_ASSOC);
            if ($partnerCoupon) {
                $creatorId = (int) $partnerCoupon['creator_id'];
                if (!self::isSelfReferral($pdo, $creatorId, $customerId)) {
                    self::insertAttribution($pdo, [
                        $orderId,
                        $creatorId,
                        'coupon',
                        (int) $partnerCoupon['coupon_id'],
                        (string) $partnerCoupon['code'],
                        null,
                        null,
                    ]);
                }

                return;
            }
        }

        if (class_exists('PartnerReferralService')) {
            $ref = PartnerReferralService::currentEligibleReferral($customerId, $pdo);
            if ($ref !== null) {
                self::insertAttribution($pdo, [
                    $orderId,
                    (int) $ref['creator_id'],
                    'referral',
                    null,
                    null,
                    (int) $ref['referral_link_id'],
                    (string) $ref['referral_code'],
                ]);
            }
        }
    }

    /**
     * Inserts attribution row without silently ignoring unexpected DB errors.
     * Only duplicate primary key (1062 on order_id) is treated as idempotent no-op.
     *
     * @param list<mixed> $params
     */
    private static function insertAttribution(PDO $pdo, array $params): void
    {
        try {
            $ins = $pdo->prepare(
                'INSERT INTO partner_order_attributions
                 (order_id, creator_id, attribution_source, coupon_id, coupon_code_snapshot, referral_link_id, referral_code_snapshot, attributed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
            );
            $ins->execute($params);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return;
            }
            throw $e;
        }
    }

    /**
     * Used by existing Coupons admin UI to display Partner Coupon indicator.
     *
     * @return array{creator_id: int, full_name: string, status: string}|null
     */
    public static function couponAssignmentSummary(int $couponId, ?PDO $pdo = null): ?array
    {
        if ($couponId <= 0 || !self::tablesReady($pdo)) {
            return null;
        }
        $db = $pdo ?? Database::pdo();
        $stmt = $db->prepare(
            'SELECT a.creator_id, p.full_name, c.status
             FROM partner_coupon_assignments a
             INNER JOIN partner_creators c ON c.id = a.creator_id
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             WHERE a.coupon_id = ? AND a.is_active = 1
             LIMIT 1'
        );
        $stmt->execute([$couponId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return [
            'creator_id' => (int) $row['creator_id'],
            'full_name' => (string) $row['full_name'],
            'status' => (string) $row['status'],
        ];
    }
}
