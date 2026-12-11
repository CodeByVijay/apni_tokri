<?php

declare(strict_types=1);

/**
 * Partner Hub Phase 4 (Step A) — Admin Management Backend Service.
 *
 * Compatible with PHP 7.3 and PHP 8.x.
 * Partner Hub persists timestamps in UTC; this service writes UTC_TIMESTAMP()
 * and converts UTC timestamps to IST (+05:30) for admin display.
 */
final class PartnerAdminService
{
    /** @var bool|null */
    private static $tablesReady = null;

    /** @var bool|null */
    private static $hasAppRefCol = null;

    public static function hasApplicationRefColumn(?PDO $pdo = null): bool
    {
        if (self::$hasAppRefCol !== null) {
            return self::$hasAppRefCol;
        }
        if (!self::tablesReady($pdo)) {
            self::$hasAppRefCol = false;

            return false;
        }
        try {
            $db = $pdo ?? Database::pdo();
            $n = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partner_creators' AND COLUMN_NAME = 'application_ref'")->fetchColumn();
            self::$hasAppRefCol = $n > 0;
        } catch (Throwable $e) {
            self::$hasAppRefCol = false;
        }

        return self::$hasAppRefCol;
    }

    public static function formatAppRef(int $creatorId, ?string $storedRef = null): string
    {
        $r = trim((string) ($storedRef ?? ''));
        if ($r !== '') {
            return $r;
        }

        return 'PH-APP-' . strtoupper(substr(hash('sha256', (string) $creatorId), 0, 8));
    }

    /** @var array<string, string> */
    public const STATUS_LABELS = [
        'pending'   => 'Pending',
        'active'    => 'Active',
        'rejected'  => 'Rejected',
        'suspended' => 'Suspended',
        'disabled'  => 'Disabled',
    ];

    /** @var array<string, string> */
    public const CATEGORY_LABELS = [
        'content_creators'      => 'Content Creators',
        'influencers'           => 'Influencers',
        'homemakers'            => 'Homemakers',
        'students'              => 'Students',
        'working_professionals' => 'Working Professionals',
        'food_bloggers'         => 'Food Bloggers',
        'community_members'     => 'Community Members',
        'local_business_owners' => 'Local Business Owners',
    ];

    /** @var array<string, list<string>> */
    public const ALLOWED_TRANSITIONS = [
        'pending'   => ['active', 'rejected', 'disabled'],
        'active'    => ['suspended', 'disabled'],
        'rejected'  => ['pending', 'disabled'],
        'suspended' => ['active', 'disabled'],
        'disabled'  => ['pending'],
    ];

    /** @var list<string> */
    private const REVOKING_STATUSES = ['pending', 'rejected', 'suspended', 'disabled'];

    /** @var list<string> */
    private const REQUIRED_TABLES = [
        'partner_creators',
        'partner_creator_profiles',
        'partner_password_resets',
        'partner_membership_plans',
        'partner_creator_memberships',
        'partner_settings',
    ];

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
            $placeholders = implode(',', array_fill(0, count(self::REQUIRED_TABLES), '?'));
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($placeholders)"
            );
            $stmt->execute(self::REQUIRED_TABLES);
            self::$tablesReady = ((int) $stmt->fetchColumn()) === count(self::REQUIRED_TABLES);
        } catch (Throwable $e) {
            self::$tablesReady = false;
        }

        return self::$tablesReady;
    }

    public static function clearTablesReadyCache(): void
    {
        self::$tablesReady = null;
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? ucfirst($status);
    }

    public static function categoryLabel(string $category): string
    {
        return self::CATEGORY_LABELS[$category] ?? ucwords(str_replace('_', ' ', $category));
    }

    public static function formatUtcToIst(?string $utcDatetime): string
    {
        if ($utcDatetime === null || trim($utcDatetime) === '') {
            return '—';
        }
        try {
            $dt = new DateTimeImmutable($utcDatetime, new DateTimeZone('UTC'));

            return $dt->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y, h:i A');
        } catch (Throwable $e) {
            return $utcDatetime;
        }
    }

    /**
     * @return list<string>
     */
    public static function allowedNextStatuses(string $currentStatus): array
    {
        return self::ALLOWED_TRANSITIONS[$currentStatus] ?? [];
    }

    /**
     * @return array{
     *   counts: array<string, int>,
     *   recent_applications: list<array<string, mixed>>
     * }
     */
    public static function dashboardStats(): array
    {
        $counts = [
            'total'     => 0,
            'pending'   => 0,
            'active'    => 0,
            'rejected'  => 0,
            'suspended' => 0,
            'disabled'  => 0,
        ];
        if (!self::tablesReady()) {
            return ['counts' => $counts, 'recent_applications' => []];
        }

        $pdo = Database::pdo();
        $stmt = $pdo->query('SELECT status, COUNT(*) AS cnt FROM partner_creators GROUP BY status');
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $st = (string) ($row['status'] ?? '');
            $cnt = (int) ($row['cnt'] ?? 0);
            if (array_key_exists($st, $counts)) {
                $counts[$st] = $cnt;
            }
            $counts['total'] += $cnt;
        }

        $recentStmt = $pdo->query(
            'SELECT c.id, c.email, c.mobile, c.status, c.created_at,
                    p.full_name, p.category, p.city
             FROM partner_creators c
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             ORDER BY c.created_at DESC, c.id DESC
             LIMIT 10'
        );
        $recent = $recentStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'counts' => $counts,
            'recent_applications' => is_array($recent) ? $recent : [],
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{
     *   rows: list<array<string, mixed>>,
     *   total: int,
     *   page: int,
     *   per_page: int,
     *   total_pages: int
     * }
     */
    public static function searchCreators(array $filters, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        if (!self::tablesReady()) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
        }

        $where = [];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        $hasAppRef = self::hasApplicationRefColumn();
        if ($q !== '') {
            $like = '%' . $q . '%';
            $appRefClause = $hasAppRef ? ' OR c.application_ref LIKE ?' : '';
            if (ctype_digit($q)) {
                $where[] = "(c.id = ? OR c.email LIKE ? OR c.mobile LIKE ? OR p.full_name LIKE ? OR p.city LIKE ?{$appRefClause})";
                $params[] = (int) $q;
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                if ($hasAppRef) {
                    $params[] = $like;
                }
            } else {
                $where[] = "(c.email LIKE ? OR c.mobile LIKE ? OR p.full_name LIKE ? OR p.city LIKE ?{$appRefClause})";
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                if ($hasAppRef) {
                    $params[] = $like;
                }
            }
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && array_key_exists($status, self::STATUS_LABELS)) {
            $where[] = 'c.status = ?';
            $params[] = $status;
        }

        $category = trim((string) ($filters['category'] ?? ''));
        if ($category !== '' && array_key_exists($category, self::CATEGORY_LABELS)) {
            $where[] = 'p.category = ?';
            $params[] = $category;
        }

        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1) {
            try {
                $fromUtc = (new DateTimeImmutable($dateFrom . ' 00:00:00', new DateTimeZone('Asia/Kolkata')))
                    ->setTimezone(new DateTimeZone('UTC'))
                    ->format('Y-m-d H:i:s');
                $where[] = 'c.created_at >= ?';
                $params[] = $fromUtc;
            } catch (Throwable $e) {
                // Ignore malformed date
            }
        }

        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1) {
            try {
                $toUtc = (new DateTimeImmutable($dateTo . ' 23:59:59', new DateTimeZone('Asia/Kolkata')))
                    ->setTimezone(new DateTimeZone('UTC'))
                    ->format('Y-m-d H:i:s');
                $where[] = 'c.created_at <= ?';
                $params[] = $toUtc;
            } catch (Throwable $e) {
                // Ignore malformed date
            }
        }

        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';
        $pdo = Database::pdo();

        $countSql = "SELECT COUNT(*)
                     FROM partner_creators c
                     INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
                     $whereSql";
        $countStmt = $pdo->prepare($countSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $appRefSelect = $hasAppRef ? 'c.application_ref, ' : '';
        $listSql = "SELECT c.id, {$appRefSelect}c.email, c.mobile, c.status, c.status_updated_at, c.approved_at, c.created_at,
                           p.full_name, p.category, p.city, p.instagram, p.youtube, p.social_details,
                           plan.plan_key, plan.name AS plan_name, plan.plan_type
                    FROM partner_creators c
                    INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
                    LEFT JOIN partner_creator_memberships m ON m.creator_id = c.id
                    LEFT JOIN partner_membership_plans plan ON plan.id = m.plan_id
                    $whereSql
                    ORDER BY c.created_at DESC, c.id DESC
                    LIMIT ? OFFSET ?";
        $listStmt = $pdo->prepare($listSql);
        $idx = 1;
        foreach ($params as $val) {
            $listStmt->bindValue($idx++, $val);
        }
        $listStmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
        $listStmt->bindValue($idx++, $offset, PDO::PARAM_INT);
        $listStmt->execute();
        $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'rows'        => is_array($rows) ? $rows : [],
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * Never returns password_hash or reset tokens.
     *
     * @return array<string, mixed>|null
     */
    public static function findCreator(int $creatorId): ?array
    {
        if ($creatorId <= 0 || !self::tablesReady()) {
            return null;
        }
        $appRefSelect = self::hasApplicationRefColumn() ? 'c.application_ref, ' : '';
        $stmt = Database::pdo()->prepare(
            "SELECT c.id, {$appRefSelect}c.email, c.mobile, c.status, c.status_updated_at, c.approved_at,
                    c.terms_version, c.terms_accepted_at, c.marketing_consent_at,
                    c.created_at, c.updated_at,
                    p.full_name, p.category, p.city, p.instagram, p.youtube, p.social_details,
                    p.content_language, p.email_notifications,
                    m.starts_at AS membership_starts_at, m.ends_at AS membership_ends_at,
                    plan.id AS plan_id, plan.plan_key, plan.name AS plan_name,
                    plan.plan_type, plan.is_enabled AS plan_is_enabled
             FROM partner_creators c
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             LEFT JOIN partner_creator_memberships m ON m.creator_id = c.id
             LEFT JOIN partner_membership_plans plan ON plan.id = m.plan_id
             WHERE c.id = ?
             LIMIT 1"
        );
        $stmt->execute([$creatorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        if (class_exists('PartnerReferralService') && PartnerReferralService::tablesReady()) {
            $cStmt = Database::pdo()->prepare(
                'SELECT pca.coupon_id, pca.assigned_at AS coupon_assigned_at, cp.code AS coupon_code, cp.is_active AS coupon_is_active
                 FROM partner_coupon_assignments pca
                 INNER JOIN coupons cp ON cp.id = pca.coupon_id
                 WHERE pca.creator_id = ? AND pca.is_active = 1
                 LIMIT 1'
            );
            $cStmt->execute([$creatorId]);
            $cRow = $cStmt->fetch(PDO::FETCH_ASSOC);
            if ($cRow) {
                $row['coupon_id'] = (int) $cRow['coupon_id'];
                $row['coupon_code'] = (string) $cRow['coupon_code'];
                $row['coupon_is_active'] = (int) $cRow['coupon_is_active'];
                $row['coupon_assigned_at'] = (string) $cRow['coupon_assigned_at'];
            }
            $rStmt = Database::pdo()->prepare(
                'SELECT id, referral_code, created_at FROM partner_referral_links WHERE creator_id = ? AND is_active = 1 LIMIT 1'
            );
            $rStmt->execute([$creatorId]);
            $rRow = $rStmt->fetch(PDO::FETCH_ASSOC);
            if ($rRow) {
                $row['referral_link_id'] = (int) $rRow['id'];
                $row['referral_code'] = (string) $rRow['referral_code'];
                $row['referral_url'] = PartnerReferralService::buildReferralUrl((string) $rRow['referral_code']);
                $row['referral_created_at'] = (string) $rRow['created_at'];
            }
        }

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function activityHistory(int $creatorId, int $limit = 50): array
    {
        if ($creatorId <= 0 || !Install::isSchemaReady()) {
            return [];
        }
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                'SELECT l.id, l.admin_user_id, l.action, l.payload_json, l.ip_address, l.created_at,
                        u.name AS admin_name, u.email AS admin_email
                 FROM admin_audit_logs l
                 LEFT JOIN admin_users u ON u.id = l.admin_user_id
                 WHERE l.entity_type = ? AND l.entity_id = ?
                 ORDER BY l.created_at DESC, l.id DESC
                 LIMIT ?'
            );
            $stmt->bindValue(1, 'partner_creator');
            $stmt->bindValue(2, (string) $creatorId);
            $stmt->bindValue(3, max(1, min(200, $limit)), PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!is_array($rows)) {
                return [];
            }
            foreach ($rows as &$r) {
                $decoded = null;
                if (!empty($r['payload_json']) && is_string($r['payload_json'])) {
                    $tmp = json_decode($r['payload_json'], true);
                    if (is_array($tmp)) {
                        $decoded = $tmp;
                    }
                }
                $r['payload'] = $decoded ?? [];
            }
            unset($r);

            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Atomically transitions a partner account status, enforces Partner Hub rules,
     * assigns free Basic membership on activation, invalidates sessions via auth_version,
     * revokes password reset tokens on access revocation, and writes an audit log.
     *
     * @return array{ok: bool, message: string, from_status?: string, to_status?: string}
     */
    public static function transitionStatus(
        int $creatorId,
        string $targetStatus,
        string $reason,
        ?int $actingAdminUserId = null
    ): array {
        if ($creatorId <= 0) {
            return ['ok' => false, 'message' => 'Invalid partner account ID.'];
        }
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Partner Hub tables are not installed yet.'];
        }
        $targetStatus = strtolower(trim($targetStatus));
        if (!array_key_exists($targetStatus, self::STATUS_LABELS)) {
            return ['ok' => false, 'message' => 'Invalid target status.'];
        }
        $reason = trim($reason);
        $reasonLen = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
        if ($reasonLen < 3 || $reasonLen > 500) {
            return ['ok' => false, 'message' => 'Please enter an administrative reason (3 to 500 characters).'];
        }

        try {
            $result = Database::transaction(static function (PDO $pdo) use ($creatorId, $targetStatus, $reason, $actingAdminUserId): array {
                $lockStmt = $pdo->prepare(
                    'SELECT id, status, auth_version, approved_at
                     FROM partner_creators
                     WHERE id = ?
                     FOR UPDATE'
                );
                $lockStmt->execute([$creatorId]);
                $locked = $lockStmt->fetch(PDO::FETCH_ASSOC);
                if (!$locked) {
                    return ['ok' => false, 'message' => 'Partner account not found.'];
                }

                $currentStatus = (string) ($locked['status'] ?? '');
                if ($currentStatus === $targetStatus) {
                    return [
                        'ok' => false,
                        'message' => 'Partner account is already ' . self::statusLabel($currentStatus) . '.',
                    ];
                }
                $allowed = self::ALLOWED_TRANSITIONS[$currentStatus] ?? [];
                if (!in_array($targetStatus, $allowed, true)) {
                    return [
                        'ok' => false,
                        'message' => sprintf(
                            'Cannot transition partner from %s to %s.',
                            self::statusLabel($currentStatus),
                            self::statusLabel($targetStatus)
                        ),
                    ];
                }

                $prevVersion = (int) ($locked['auth_version'] ?? 1);
                $newVersion = $prevVersion + 1;

                if ($targetStatus === 'active') {
                    $upd = $pdo->prepare(
                        'UPDATE partner_creators
                         SET status = ?,
                             auth_version = ?,
                             status_updated_at = UTC_TIMESTAMP(),
                             approved_at = COALESCE(approved_at, UTC_TIMESTAMP())
                         WHERE id = ?'
                    );
                    $upd->execute([$targetStatus, $newVersion, $creatorId]);
                } else {
                    $upd = $pdo->prepare(
                        'UPDATE partner_creators
                         SET status = ?,
                             auth_version = ?,
                             status_updated_at = UTC_TIMESTAMP()
                         WHERE id = ?'
                    );
                    $upd->execute([$targetStatus, $newVersion, $creatorId]);
                }

                $assignedPlanKey = null;
                if ($targetStatus === 'active') {
                    $planStmt = $pdo->prepare(
                        "SELECT id, plan_key, plan_type, is_enabled
                         FROM partner_membership_plans
                         WHERE plan_key = 'basic'
                         LIMIT 1"
                    );
                    $planStmt->execute();
                    $plan = $planStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$plan || (int) ($plan['is_enabled'] ?? 0) !== 1 || (string) ($plan['plan_type'] ?? '') !== 'free') {
                        throw new RuntimeException('Free Basic membership plan is missing or disabled. Apply migration 1.66.0 first.');
                    }
                    $planId = (int) $plan['id'];
                    $assignedPlanKey = (string) $plan['plan_key'];

                    $memStmt = $pdo->prepare(
                        'INSERT INTO partner_creator_memberships (creator_id, plan_id, starts_at, ends_at)
                         VALUES (?, ?, UTC_TIMESTAMP(), NULL)
                         ON DUPLICATE KEY UPDATE
                           plan_id = VALUES(plan_id),
                           ends_at = NULL'
                    );
                    $memStmt->execute([$creatorId, $planId]);

                    // Provision personalized draft coupon & active referral link on approval (never duplicates or overwrites existing)
                    self::provisionPartnerAssetsInTx($pdo, $creatorId, $actingAdminUserId);
                }

                $resetsRevoked = 0;
                if (in_array($targetStatus, self::REVOKING_STATUSES, true)) {
                    $delReset = $pdo->prepare('DELETE FROM partner_password_resets WHERE creator_id = ?');
                    $delReset->execute([$creatorId]);
                    $resetsRevoked = $delReset->rowCount();
                }

                AuditLog::write(
                    'partner.status_change',
                    'partner_creator',
                    (string) $creatorId,
                    [
                        'before' => [
                            'status' => $currentStatus,
                            'auth_version' => $prevVersion,
                        ],
                        'after' => [
                            'status' => $targetStatus,
                            'auth_version' => $newVersion,
                        ],
                        'reason' => $reason,
                        'membership_assigned' => $assignedPlanKey,
                        'password_resets_revoked' => $resetsRevoked,
                        'occurred_at_utc' => gmdate('Y-m-d H:i:s'),
                    ],
                    $actingAdminUserId
                );

                return [
                    'ok' => true,
                    'message' => sprintf(
                        'Partner status updated from %s to %s.',
                        self::statusLabel($currentStatus),
                        self::statusLabel($targetStatus)
                    ),
                    'from_status' => $currentStatus,
                    'to_status' => $targetStatus,
                ];
            });

            if (!empty($result['ok']) && ($result['from_status'] ?? '') === 'pending' && ($result['to_status'] ?? '') === 'active'
                && class_exists('PartnerEmailRenderer')) {
                PartnerEmailRenderer::enqueueApprovalWelcome($creatorId);
            }

            return $result;
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{
     *   registration_status: string,
     *   terms_version: string,
     *   support_email: string,
     *   support_phone: string,
     *   basic_plan: array<string, mixed>|null
     * }
     */
    public static function getSettings(): array
    {
        $defaults = [
            'registration_status' => 'pending',
            'terms_version' => 'phase-3-v1',
            'support_email' => '',
            'support_phone' => '',
            'storefront_canonical_url' => '',
            'referral_validity_days' => '0',
            'commission_enabled' => '0',
            'default_commission_percent' => '',
            'commission_holding_days' => '7',
            'payout_enabled' => '0',
            'min_withdrawal_inr' => '200',
            'auto_coupon_enabled' => '1',
            'auto_referral_enabled' => '1',
            'default_coupon_discount_type' => 'percent',
            'default_coupon_discount_value' => '',
            'default_coupon_min_cart' => '',
            'default_coupon_max_discount' => '',
            'default_coupon_validity_days' => '',
            'default_coupon_usage_limit' => '',
            'default_coupon_per_customer_limit' => '1',
            'basic_plan' => null,
        ];
        if (!self::tablesReady()) {
            return $defaults;
        }
        $pdo = Database::pdo();
        $rows = $pdo->query(
            "SELECT setting_key, setting_value
             FROM partner_settings
             WHERE setting_key IN (
               'registration_status', 'terms_version', 'support_email', 'support_phone',
               'storefront_canonical_url', 'referral_validity_days',
               'commission_enabled', 'default_commission_percent', 'commission_holding_days',
               'payout_enabled', 'min_withdrawal_inr',
               'auto_coupon_enabled', 'auto_referral_enabled',
               'default_coupon_discount_type', 'default_coupon_discount_value',
               'default_coupon_min_cart', 'default_coupon_max_discount',
               'default_coupon_validity_days', 'default_coupon_usage_limit',
               'default_coupon_per_customer_limit'
             )"
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        if (is_array($rows)) {
            foreach (array_keys($defaults) as $k) {
                if ($k !== 'basic_plan' && isset($rows[$k])) {
                    $defaults[$k] = (string) $rows[$k];
                }
            }
        }

        $planStmt = $pdo->query(
            "SELECT id, plan_key, name, plan_type, is_enabled, created_at, updated_at
             FROM partner_membership_plans
             WHERE plan_key = 'basic'
             LIMIT 1"
        );
        $plan = $planStmt->fetch(PDO::FETCH_ASSOC);
        $defaults['basic_plan'] = is_array($plan) ? $plan : null;

        return $defaults;
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function saveSettings(
        string $registrationStatus,
        string $termsVersion,
        string $supportEmail,
        string $supportPhone,
        ?int $actingAdminUserId = null,
        string $storefrontCanonicalUrl = '',
        string $referralValidityDays = '0',
        array $stepCSettings = []
    ): array {
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Partner Hub tables are not installed yet.'];
        }
        $registrationStatus = trim($registrationStatus);
        if (!in_array($registrationStatus, ['pending', 'active'], true)) {
            return ['ok' => false, 'message' => 'Invalid registration approval mode.'];
        }
        $termsVersion = trim($termsVersion);
        if ($termsVersion === '' || strlen($termsVersion) > 40 || preg_match('/^[a-zA-Z0-9._-]+$/', $termsVersion) !== 1) {
            return ['ok' => false, 'message' => 'Terms version must be 1-40 characters (letters, numbers, dot, underscore, hyphen).'];
        }
        $supportEmail = trim($supportEmail);
        if ($supportEmail !== '' && (strlen($supportEmail) > 254 || !filter_var($supportEmail, FILTER_VALIDATE_EMAIL))) {
            return ['ok' => false, 'message' => 'Enter a valid partner support email address or leave blank.'];
        }
        $supportPhone = trim($supportPhone);
        if (strlen($supportPhone) > 30) {
            return ['ok' => false, 'message' => 'Partner support phone must be 30 characters or fewer.'];
        }
        $storefrontCanonicalUrl = rtrim(trim($storefrontCanonicalUrl), '/');
        if ($storefrontCanonicalUrl !== '') {
            $parts = parse_url($storefrontCanonicalUrl);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            if (strlen($storefrontCanonicalUrl) > 255
                || !filter_var($storefrontCanonicalUrl, FILTER_VALIDATE_URL)
                || !in_array($scheme, ['http', 'https'], true)) {
                return ['ok' => false, 'message' => 'Enter a valid http/https canonical storefront URL (e.g. https://veggietokri.com) or leave blank.'];
            }
        }
        $daysInt = (int) trim($referralValidityDays);
        if ($daysInt < 0 || $daysInt > 365) {
            return ['ok' => false, 'message' => 'Referral validity days must be between 0 (disabled) and 365.'];
        }

        $before = self::getSettings();
        unset($before['basic_plan']);

        $newValues = [
            'registration_status' => $registrationStatus,
            'terms_version' => $termsVersion,
            'support_email' => $supportEmail,
            'support_phone' => $supportPhone,
            'storefront_canonical_url' => $storefrontCanonicalUrl,
            'referral_validity_days' => (string) $daysInt,
        ];

        if ($stepCSettings !== []) {
            $commEnabled = !empty($stepCSettings['commission_enabled']) ? '1' : '0';
            $defPercent = trim((string) ($stepCSettings['default_commission_percent'] ?? ''));
            if ($defPercent !== '' && (!is_numeric($defPercent) || (float) $defPercent < 0 || (float) $defPercent > 100)) {
                return ['ok' => false, 'message' => 'Default commission percentage must be between 0 and 100.'];
            }
            if ($commEnabled === '1' && $defPercent === '') {
                return ['ok' => false, 'message' => 'Configure a default commission percentage before enabling commissions.'];
            }
            $holdDays = (int) ($stepCSettings['commission_holding_days'] ?? 7);
            if ($holdDays < 0 || $holdDays > 90) {
                return ['ok' => false, 'message' => 'Holding period must be between 0 and 90 days.'];
            }
            $payoutEnabled = !empty($stepCSettings['payout_enabled']) ? '1' : '0';
            $minWithdraw = trim((string) ($stepCSettings['min_withdrawal_inr'] ?? '200'));
            if (!is_numeric($minWithdraw) || (float) $minWithdraw < 1) {
                return ['ok' => false, 'message' => 'Minimum withdrawal must be at least ₹1.'];
            }
            $newValues['commission_enabled'] = $commEnabled;
            $newValues['default_commission_percent'] = $defPercent !== '' ? number_format((float) $defPercent, 2, '.', '') : '';
            $newValues['commission_holding_days'] = (string) $holdDays;
            $newValues['payout_enabled'] = $payoutEnabled;
            $newValues['min_withdrawal_inr'] = number_format((float) $minWithdraw, 2, '.', '');

            if (array_key_exists('auto_coupon_enabled', $stepCSettings)) {
                $newValues['auto_coupon_enabled'] = !empty($stepCSettings['auto_coupon_enabled']) ? '1' : '0';
                $newValues['auto_referral_enabled'] = !empty($stepCSettings['auto_referral_enabled']) ? '1' : '0';
                $dType = trim((string) ($stepCSettings['default_coupon_discount_type'] ?? 'percent'));
                $newValues['default_coupon_discount_type'] = in_array($dType, ['percent', 'fixed'], true) ? $dType : 'percent';
                $dVal = trim((string) ($stepCSettings['default_coupon_discount_value'] ?? ''));
                if ($dVal !== '' && (!is_numeric($dVal) || (float) $dVal < 0)) {
                    return ['ok' => false, 'message' => 'Default coupon discount value must be non-negative.'];
                }
                $newValues['default_coupon_discount_value'] = $dVal !== '' ? number_format((float) $dVal, 2, '.', '') : '';
                foreach (['default_coupon_min_cart', 'default_coupon_max_discount'] as $mk) {
                    $mv = trim((string) ($stepCSettings[$mk] ?? ''));
                    if ($mv !== '' && (!is_numeric($mv) || (float) $mv < 0)) {
                        return ['ok' => false, 'message' => 'Coupon monetary limits must be non-negative.'];
                    }
                    $newValues[$mk] = $mv !== '' ? number_format((float) $mv, 2, '.', '') : '';
                }
                foreach (['default_coupon_validity_days', 'default_coupon_usage_limit', 'default_coupon_per_customer_limit'] as $ik) {
                    $iv = trim((string) ($stepCSettings[$ik] ?? ''));
                    if ($iv !== '' && (!ctype_digit($iv) || (int) $iv < 0)) {
                        return ['ok' => false, 'message' => 'Coupon limits and validity days must be whole numbers.'];
                    }
                    $newValues[$ik] = $iv;
                }
            }
        }

        try {
            Database::transaction(static function (PDO $pdo) use ($newValues, $before, $actingAdminUserId): void {
                $stmt = $pdo->prepare(
                    'INSERT INTO partner_settings (setting_key, setting_value)
                     VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
                );
                foreach ($newValues as $k => $v) {
                    $stmt->execute([$k, $v]);
                }

                AuditLog::write(
                    'partner.settings_update',
                    'partner_settings',
                    'global',
                    [
                        'before' => $before,
                        'after' => $newValues,
                        'occurred_at_utc' => gmdate('Y-m-d H:i:s'),
                    ],
                    $actingAdminUserId
                );
            });

            return ['ok' => true, 'message' => 'Partner Hub settings saved.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Failed to save settings: ' . $e->getMessage()];
        }
    }

    /**
     * Manual admin resend of Welcome or Coupon/Referral details email.
     *
     * @return array{ok: bool, message: string}
     */
    public static function resendPartnerEmail(int $creatorId, string $emailType, ?int $actingAdminUserId = null): array
    {
        if ($creatorId <= 0 || !self::tablesReady()) {
            return ['ok' => false, 'message' => 'Invalid partner account.'];
        }
        if (!in_array($emailType, ['welcome', 'coupon_referral'], true)) {
            return ['ok' => false, 'message' => 'Invalid email type.'];
        }
        if (!class_exists('NotificationQueueService') || !NotificationQueueService::tableReady()) {
            return ['ok' => false, 'message' => 'Notification queue is not available.'];
        }

        $creator = self::findCreator($creatorId);
        if (!$creator) {
            return ['ok' => false, 'message' => 'Partner account not found.'];
        }
        if ((string) ($creator['status'] ?? '') !== 'active') {
            return ['ok' => false, 'message' => 'Manual email resends are only available for active, approved partners.'];
        }
        $email = trim((string) ($creator['email'] ?? ''));
        if ($email === '') {
            return ['ok' => false, 'message' => 'Partner does not have a valid saved email address.'];
        }

        $pdo = Database::pdo();
        $ctx = class_exists('PartnerEmailRenderer') ? PartnerEmailRenderer::buildContextForCreator($pdo, $creatorId) : [];

        if ($emailType === 'coupon_referral') {
            $hasCoupon = !empty($ctx['coupon_is_active']) && trim((string) ($ctx['coupon_code'] ?? '')) !== '';
            $hasRef = !empty($ctx['referral_active']) && trim((string) ($ctx['referral_url'] ?? '')) !== '';
            if (!$hasCoupon && !$hasRef) {
                return ['ok' => false, 'message' => 'No active, valid coupon or referral link is currently available for this partner.'];
            }
            $eventType = PartnerEmailRenderer::EVENT_COUPON_READY;
            $templateKey = PartnerEmailRenderer::TPL_COUPON_READY;
            $successMsg = 'Coupon & referral details email queued successfully.';
        } else {
            $eventType = PartnerEmailRenderer::EVENT_APPROVED;
            $templateKey = PartnerEmailRenderer::TPL_APPROVED;
            $successMsg = 'Welcome email queued successfully.';
        }

        $recipientRef = 'partner_creator:' . $creatorId;

        // Prevent duplicate enqueueing while same email is pending or processing
        $inflightStmt = $pdo->prepare(
            "SELECT 1 FROM notification_queue
             WHERE recipient_ref = ? AND event_type = ? AND status IN ('pending', 'processing')
             LIMIT 1"
        );
        $inflightStmt->execute([$recipientRef, $eventType]);
        if ($inflightStmt->fetchColumn()) {
            return ['ok' => false, 'message' => 'This email is already queued or being processed for this partner.'];
        }

        // Enforce 60-second cooldown per partner and email type
        $coolStmt = $pdo->prepare(
            'SELECT 1 FROM notification_queue
             WHERE recipient_ref = ? AND event_type = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 60 SECOND)
             LIMIT 1'
        );
        $coolStmt->execute([$recipientRef, $eventType]);
        if ($coolStmt->fetchColumn()) {
            return ['ok' => false, 'message' => 'Please wait at least 60 seconds before resending this email again.'];
        }

        $adminName = '';
        if ($actingAdminUserId !== null && $actingAdminUserId > 0) {
            $uStmt = $pdo->prepare('SELECT name, email FROM admin_users WHERE id = ? LIMIT 1');
            $uStmt->execute([$actingAdminUserId]);
            $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                $adminName = trim((string) ($uRow['name'] ?: $uRow['email']));
            }
        }

        $idemKey = 'partner_manual:' . $emailType . ':' . $creatorId . ':' . bin2hex(random_bytes(6));
        $payload = [
            'creator_id' => $creatorId,
            'application_ref' => self::formatAppRef($creatorId, isset($creator['application_ref']) ? (string) $creator['application_ref'] : null),
            'partner_name' => (string) ($creator['full_name'] ?? 'Partner'),
            'coupon_code' => (string) ($ctx['coupon_code'] ?? ''),
            'manual_resend' => true,
            'requested_by_admin_id' => $actingAdminUserId,
            'requested_by_admin_name' => $adminName,
        ];

        $enq = NotificationQueueService::enqueue(
            $eventType,
            'email',
            $email,
            $recipientRef,
            $templateKey,
            $payload,
            $idemKey
        );
        if (empty($enq['ok'])) {
            return ['ok' => false, 'message' => 'Could not queue email. Please try again.'];
        }

        AuditLog::write(
            'partner.email_resend',
            'partner_creator',
            (string) $creatorId,
            [
                'email_type' => $emailType,
                'event_type' => $eventType,
                'recipient' => $email,
                'queue_id' => $enq['id'] ?? null,
                'occurred_at_utc' => gmdate('Y-m-d H:i:s'),
            ],
            $actingAdminUserId
        );

        return ['ok' => true, 'message' => $successMsg];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function communicationHistory(int $creatorId, int $limit = 25): array
    {
        if ($creatorId <= 0 || !class_exists('NotificationQueueService') || !NotificationQueueService::tableReady()) {
            return [];
        }
        $stmt = Database::pdo()->prepare(
            'SELECT id, event_type, recipient, payload_json, status, error_message, created_at, sent_at
             FROM notification_queue
             WHERE recipient_ref = ? AND channel = ?
             ORDER BY id DESC
             LIMIT ?'
        );
        $stmt->bindValue(1, 'partner_creator:' . $creatorId);
        $stmt->bindValue(2, 'email');
        $stmt->bindValue(3, max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Generates personalized draft coupon (is_active = 0) and active referral link inside an open transaction.
     * Never duplicates or overwrites existing assignments.
     *
     * @return array{coupon_code: ?string, referral_code: ?string}
     */
    public static function provisionPartnerAssetsInTx(PDO $pdo, int $creatorId, ?int $adminUserId): array
    {
        $out = ['coupon_code' => null, 'referral_code' => null];
        if (!class_exists('PartnerReferralService') || !PartnerReferralService::tablesReady($pdo)) {
            return $out;
        }

        $sRows = $pdo->query(
            "SELECT setting_key, setting_value FROM partner_settings
             WHERE setting_key IN (
               'auto_coupon_enabled', 'auto_referral_enabled',
               'default_coupon_discount_type', 'default_coupon_discount_value',
               'default_coupon_min_cart', 'default_coupon_max_discount',
               'default_coupon_validity_days', 'default_coupon_usage_limit',
               'default_coupon_per_customer_limit'
             )"
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        $autoCoupon = trim((string) ($sRows['auto_coupon_enabled'] ?? '1')) !== '0';
        $autoReferral = trim((string) ($sRows['auto_referral_enabled'] ?? '1')) !== '0';

        // 1. Provision active referral link if none exists yet
        if ($autoReferral) {
            $anyRef = $pdo->prepare('SELECT 1 FROM partner_referral_links WHERE creator_id = ? LIMIT 1');
            $anyRef->execute([$creatorId]);
            if (!$anyRef->fetchColumn()) {
                $refCode = PartnerReferralService::generateUniqueCode($pdo);
                $pdo->prepare(
                    'INSERT INTO partner_referral_links
                     (creator_id, referral_code, is_active, created_by_admin_id, status_reason, created_at)
                     VALUES (?, ?, 1, ?, ?, UTC_TIMESTAMP())'
                )->execute([$creatorId, $refCode, $adminUserId, 'Auto-provisioned on approval']);
                $out['referral_code'] = $refCode;
            }
        }

        // 2. Provision Draft/Inactive personalized coupon if no active assignment exists
        if ($autoCoupon && class_exists('PartnerAttributionService') && PartnerAttributionService::tablesReady($pdo)) {
            $hasCoupon = $pdo->prepare('SELECT 1 FROM partner_coupon_assignments WHERE creator_id = ? AND is_active = 1 LIMIT 1');
            $hasCoupon->execute([$creatorId]);
            if (!$hasCoupon->fetchColumn()) {
                $pStmt = $pdo->prepare('SELECT full_name FROM partner_creator_profiles WHERE creator_id = ? LIMIT 1');
                $pStmt->execute([$creatorId]);
                $fullName = (string) ($pStmt->fetchColumn() ?: 'PARTNER');
                $couponCode = self::generateUniquePartnerCouponCode($pdo, $fullName);

                $rawType = (string) ($sRows['default_coupon_discount_type'] ?? 'percent');
                $dType = in_array($rawType, ['percent', 'fixed'], true)
                    ? $rawType
                    : 'percent';
                $rawVal = trim((string) ($sRows['default_coupon_discount_value'] ?? ''));
                $dVal = ($rawVal !== '' && is_numeric($rawVal) && (float) $rawVal > 0)
                    ? number_format((float) $rawVal, 2, '.', '')
                    : '0.00';

                $minCart = (isset($sRows['default_coupon_min_cart']) && trim((string) $sRows['default_coupon_min_cart']) !== '')
                    ? number_format((float) $sRows['default_coupon_min_cart'], 2, '.', '')
                    : null;
                $maxDisc = ($dType === 'percent' && isset($sRows['default_coupon_max_discount']) && trim((string) $sRows['default_coupon_max_discount']) !== '')
                    ? number_format((float) $sRows['default_coupon_max_discount'], 2, '.', '')
                    : null;
                $valDays = (isset($sRows['default_coupon_validity_days']) && ctype_digit((string) $sRows['default_coupon_validity_days']) && (int) $sRows['default_coupon_validity_days'] > 0)
                    ? (int) $sRows['default_coupon_validity_days']
                    : null;
                $startsAt = $valDays !== null ? date('Y-m-d H:i:s') : null;
                $endsAt = $valDays !== null ? date('Y-m-d H:i:s', time() + ($valDays * 86400)) : null;
                $usageLimit = (isset($sRows['default_coupon_usage_limit']) && ctype_digit((string) $sRows['default_coupon_usage_limit']) && (int) $sRows['default_coupon_usage_limit'] > 0)
                    ? (int) $sRows['default_coupon_usage_limit']
                    : null;
                $perCust = (isset($sRows['default_coupon_per_customer_limit']) && ctype_digit((string) $sRows['default_coupon_per_customer_limit']) && (int) $sRows['default_coupon_per_customer_limit'] > 0)
                    ? (int) $sRows['default_coupon_per_customer_limit']
                    : 1;

                // Always created as Draft/Inactive (is_active = 0) until admin reviews and activates
                $pdo->prepare(
                    'INSERT INTO coupons
                     (code, internal_name, discount_type, discount_value, min_cart_value, max_discount,
                      usage_limit, per_customer_limit, starts_at, ends_at, is_active, storefront_visible)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0)'
                )->execute([
                    $couponCode,
                    'Partner: ' . substr($fullName, 0, 80),
                    $dType,
                    $dVal,
                    $minCart,
                    $maxDisc,
                    $usageLimit,
                    $perCust,
                    $startsAt,
                    $endsAt,
                ]);
                $couponId = (int) $pdo->lastInsertId();

                $pdo->prepare(
                    'INSERT INTO partner_coupon_assignments
                     (creator_id, coupon_id, is_active, is_general_coupon_confirmed, assigned_by_admin_id, assignment_reason, assigned_at)
                     VALUES (?, ?, 1, 0, ?, ?, UTC_TIMESTAMP())'
                )->execute([$creatorId, $couponId, $adminUserId, 'Auto-provisioned draft coupon on approval']);
                $out['coupon_code'] = $couponCode;
            }
        }

        return $out;
    }

    /**
     * Explicit admin action to provision missing coupon or referral for an already-approved partner.
     *
     * @return array{ok: bool, message: string}
     */
    public static function provisionMissingAssets(int $creatorId, ?int $adminUserId = null): array
    {
        if ($creatorId <= 0 || !self::tablesReady()) {
            return ['ok' => false, 'message' => 'Invalid partner account.'];
        }
        try {
            return Database::transaction(static function (PDO $pdo) use ($creatorId, $adminUserId): array {
                $stmt = $pdo->prepare('SELECT status FROM partner_creators WHERE id = ? FOR UPDATE');
                $stmt->execute([$creatorId]);
                if ((string) ($stmt->fetchColumn() ?: '') !== 'active') {
                    return ['ok' => false, 'message' => 'Only active partners can be provisioned.'];
                }
                $res = self::provisionPartnerAssetsInTx($pdo, $creatorId, $adminUserId);
                if ($res['coupon_code'] === null && $res['referral_code'] === null) {
                    return ['ok' => false, 'message' => 'Partner already has an assigned coupon and referral record (or auto-provisioning is disabled).'];
                }
                AuditLog::write('partner.provision_assets', 'partner_creator', (string) $creatorId, $res, $adminUserId);

                return ['ok' => true, 'message' => 'Missing partner assets provisioned (draft coupon / referral link).'];
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Provisioning failed: ' . $e->getMessage()];
        }
    }

    private static function generateUniquePartnerCouponCode(PDO $pdo, string $fullName): string
    {
        $first = preg_split('/\s+/', trim($fullName))[0] ?? 'PARTNER';
        $prefix = strtoupper((string) preg_replace('/[^A-Za-z]/', '', $first));
        $prefix = substr($prefix, 0, 6);
        if (strlen($prefix) < 3) {
            $prefix = 'PARTNER';
        }
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $max = strlen($alphabet) - 1;
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $suffix = '';
            $bytes = random_bytes(4);
            for ($i = 0; $i < 4; $i++) {
                $suffix .= $alphabet[ord($bytes[$i]) % ($max + 1)];
            }
            $code = $prefix . $suffix;
            $chk = $pdo->prepare('SELECT 1 FROM coupons WHERE code = ? LIMIT 1');
            $chk->execute([$code]);
            if (!$chk->fetchColumn()) {
                return $code;
            }
        }

        throw new RuntimeException('Unable to generate a unique partner coupon code.');
    }
}
