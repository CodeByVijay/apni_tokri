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
        ?int $actingAdminUserId = null,
        array $options = []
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
            $result = Database::transaction(static function (PDO $pdo) use ($creatorId, $targetStatus, $reason, $actingAdminUserId, $options): array {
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

                if ($targetStatus === 'rejected' && self::hasReconsiderationSchema($pdo)) {
                    $partnerFeedback = trim((string) ($options['partner_feedback'] ?? ''));
                    $sched = self::computeReconsiderationSchedule($pdo, $options);
                    if (!$sched['ok']) {
                        throw new RuntimeException($sched['message']);
                    }
                    $pdo->prepare(
                        'UPDATE partner_creators
                         SET rejection_feedback = ?,
                             rejected_at = UTC_TIMESTAMP(),
                             reconsideration_eligible_at = ?,
                             reconsideration_blocked = ?
                         WHERE id = ?'
                    )->execute([
                        $partnerFeedback !== '' ? $partnerFeedback : null,
                        $sched['eligible_at'],
                        $sched['blocked'],
                        $creatorId,
                    ]);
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

                if ($currentStatus === 'pending' && $targetStatus === 'active' && $locked['approved_at'] === null
                    && MetaAdsSettings::environment() === 'production') {
                    MetaPartnerEvents::firstActivation($pdo, $creatorId);
                }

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
            if (!empty($result['ok']) && ($result['to_status'] ?? '') === 'rejected'
                && class_exists('PartnerEmailRenderer')) {
                PartnerEmailRenderer::enqueueRejectionNotice($creatorId);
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
            'partner_hub_base_url' => '',
            'reconsideration_wait_days' => '15',
            'referral_validity_days' => '0',
            'commission_enabled' => '0',
            'default_commission_percent' => '',
            'commission_holding_days' => '7',
            'payout_enabled' => '0',
            'min_withdrawal_inr' => '200',
            'payout_processing_days' => '',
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
               'storefront_canonical_url', 'partner_hub_base_url', 'reconsideration_wait_days',
               'referral_validity_days',
               'commission_enabled', 'default_commission_percent', 'commission_holding_days',
               'payout_enabled', 'min_withdrawal_inr', 'payout_processing_days',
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
            if (array_key_exists('payout_processing_days', $stepCSettings)) {
                $procDays = trim((string) $stepCSettings['payout_processing_days']);
                if (strlen($procDays) > 20) {
                    return ['ok' => false, 'message' => 'Payout processing timeframe must be 20 characters or fewer.'];
                }
                $newValues['payout_processing_days'] = $procDays;
            }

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
            if (array_key_exists('partner_hub_base_url', $stepCSettings)) {
                $phUrl = rtrim(trim((string) $stepCSettings['partner_hub_base_url']), '/');
                if ($phUrl !== '') {
                    $phCheck = self::validatePartnerHubBaseUrl($phUrl, $storefrontCanonicalUrl);
                    if (!$phCheck['ok']) {
                        return ['ok' => false, 'message' => $phCheck['message']];
                    }
                    $phUrl = $phCheck['url'];
                }
                $newValues['partner_hub_base_url'] = $phUrl;
            }
            if (array_key_exists('reconsideration_wait_days', $stepCSettings)) {
                $waitRaw = trim((string) $stepCSettings['reconsideration_wait_days']);
                if ($waitRaw !== '-1' && (!ctype_digit($waitRaw) || (int) $waitRaw < 0 || (int) $waitRaw > 365)) {
                    return ['ok' => false, 'message' => 'Default reconsideration waiting period must be between 0 and 365 days, or -1 to disallow further requests.'];
                }
                $newValues['reconsideration_wait_days'] = $waitRaw;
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

    public static function hasReconsiderationSchema(?PDO $pdo = null): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $db = $pdo ?? Database::pdo();
            $hasTable = (bool) $db->query("SHOW TABLES LIKE 'partner_reconsideration_requests'")->fetchColumn();
            $hasCol = (int) $db->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partner_creators' AND COLUMN_NAME = 'reconsideration_eligible_at'"
            )->fetchColumn() > 0;
            $cached = $hasTable && $hasCol;
        } catch (Throwable $e) {
            $cached = false;
        }

        return $cached;
    }

    /**
     * Compute UTC eligible timestamp / blocked flag from admin waiting-period options.
     *
     * @param array<string, mixed> $options
     * @return array{ok: bool, message: string, blocked: int, eligible_at: ?string, mode: string}
     */
    public static function computeReconsiderationSchedule(PDO $pdo, array $options): array
    {
        $mode = trim((string) ($options['wait_mode'] ?? 'default'));
        $nowUtc = time();

        if ($mode === '' || $mode === 'default') {
            $st = $pdo->prepare("SELECT setting_value FROM partner_settings WHERE setting_key = 'reconsideration_wait_days' LIMIT 1");
            $st->execute();
            $defDays = trim((string) ($st->fetchColumn() ?: '15'));
            if ($defDays === '-1') {
                return ['ok' => true, 'message' => '', 'blocked' => 1, 'eligible_at' => null, 'mode' => 'never'];
            }
            $days = max(0, min(365, (int) $defDays));
            return [
                'ok' => true,
                'message' => '',
                'blocked' => 0,
                'eligible_at' => gmdate('Y-m-d H:i:s', $nowUtc + ($days * 86400)),
                'mode' => 'default_' . $days . 'd',
            ];
        }

        if ($mode === 'immediately') {
            return ['ok' => true, 'message' => '', 'blocked' => 0, 'eligible_at' => gmdate('Y-m-d H:i:s', $nowUtc), 'mode' => 'immediately'];
        }
        if (in_array($mode, ['7d', '15d', '30d'], true)) {
            $days = (int) rtrim($mode, 'd');
            return ['ok' => true, 'message' => '', 'blocked' => 0, 'eligible_at' => gmdate('Y-m-d H:i:s', $nowUtc + ($days * 86400)), 'mode' => $mode];
        }
        if ($mode === 'custom_days') {
            $daysRaw = trim((string) ($options['custom_days'] ?? ''));
            if ($daysRaw === '' || !ctype_digit($daysRaw) || (int) $daysRaw < 0 || (int) $daysRaw > 365) {
                return ['ok' => false, 'message' => 'Custom waiting days must be between 0 and 365.', 'blocked' => 0, 'eligible_at' => null, 'mode' => $mode];
            }
            $days = (int) $daysRaw;
            return ['ok' => true, 'message' => '', 'blocked' => 0, 'eligible_at' => gmdate('Y-m-d H:i:s', $nowUtc + ($days * 86400)), 'mode' => 'custom_days_' . $days];
        }
        if ($mode === 'custom_datetime') {
            $dtStr = trim((string) ($options['custom_datetime_ist'] ?? ''));
            if ($dtStr === '') {
                return ['ok' => false, 'message' => 'Enter a valid IST date and time for custom reconsideration eligibility.', 'blocked' => 0, 'eligible_at' => null, 'mode' => $mode];
            }
            try {
                $dt = new DateTimeImmutable($dtStr, new DateTimeZone('Asia/Kolkata'));
                $utcStr = $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                return ['ok' => true, 'message' => '', 'blocked' => 0, 'eligible_at' => $utcStr, 'mode' => 'custom_datetime'];
            } catch (Throwable $e) {
                return ['ok' => false, 'message' => 'Invalid custom date and time format.', 'blocked' => 0, 'eligible_at' => null, 'mode' => $mode];
            }
        }
        if ($mode === 'never') {
            return ['ok' => true, 'message' => '', 'blocked' => 1, 'eligible_at' => null, 'mode' => 'never'];
        }

        return ['ok' => false, 'message' => 'Invalid reconsideration waiting period option.', 'blocked' => 0, 'eligible_at' => null, 'mode' => $mode];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function reconsiderationHistory(int $creatorId): array
    {
        if ($creatorId <= 0 || !self::hasReconsiderationSchema()) {
            return [];
        }
        $stmt = Database::pdo()->prepare(
            'SELECT r.*, u.name AS reviewed_by_name, u.email AS reviewed_by_email
             FROM partner_reconsideration_requests r
             LEFT JOIN admin_users u ON u.id = r.reviewed_by_admin_id
             WHERE r.creator_id = ?
             ORDER BY r.id DESC'
        );
        $stmt->execute([$creatorId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Review a pending reconsideration request (approve or reject with waiting period).
     *
     * @param array<string, mixed> $waitOptions
     * @return array{ok: bool, message: string}
     */
    public static function reviewReconsideration(
        int $requestId,
        string $decision,
        string $reason,
        string $partnerFeedback = '',
        string $internalNotes = '',
        array $waitOptions = [],
        ?int $actingAdminUserId = null
    ): array {
        if (!self::hasReconsiderationSchema()) {
            return ['ok' => false, 'message' => 'Reconsideration schema is not installed yet.'];
        }
        $decision = strtolower(trim($decision));
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            return ['ok' => false, 'message' => 'Invalid reconsideration decision.'];
        }
        $reason = trim($reason);
        if (strlen($reason) < 3) {
            return ['ok' => false, 'message' => 'Please provide an administrative reason (at least 3 characters).'];
        }
        $partnerFeedback = trim($partnerFeedback);
        $internalNotes = trim($internalNotes);

        try {
            $res = Database::transaction(static function (PDO $pdo) use ($requestId, $decision, $reason, $partnerFeedback, $internalNotes, $waitOptions, $actingAdminUserId): array {
                $rStmt = $pdo->prepare('SELECT * FROM partner_reconsideration_requests WHERE id = ? FOR UPDATE');
                $rStmt->execute([$requestId]);
                $req = $rStmt->fetch(PDO::FETCH_ASSOC);
                if (!$req) {
                    return ['ok' => false, 'message' => 'Reconsideration request not found.'];
                }
                if ((string) $req['status'] !== 'pending') {
                    return ['ok' => false, 'message' => 'This reconsideration request has already been reviewed.'];
                }

                $creatorId = (int) $req['creator_id'];
                $cStmt = $pdo->prepare('SELECT id, status, auth_version, approved_at FROM partner_creators WHERE id = ? FOR UPDATE');
                $cStmt->execute([$creatorId]);
                $creator = $cStmt->fetch(PDO::FETCH_ASSOC);
                if (!$creator) {
                    return ['ok' => false, 'message' => 'Partner account not found.'];
                }
                if ((string) $creator['status'] !== 'rejected') {
                    return ['ok' => false, 'message' => 'Reconsideration can only be reviewed while the account is in Rejected status.'];
                }

                $newVersion = (int) ($creator['auth_version'] ?? 1) + 1;

                if ($decision === 'approved') {
                    $pdo->prepare(
                        'UPDATE partner_reconsideration_requests
                         SET status = ?, admin_internal_notes = ?, partner_feedback = ?, reviewed_by_admin_id = ?, reviewed_at = UTC_TIMESTAMP()
                         WHERE id = ?'
                    )->execute(['approved', $internalNotes !== '' ? $internalNotes : null, $partnerFeedback !== '' ? $partnerFeedback : null, $actingAdminUserId, $requestId]);

                    $pdo->prepare(
                        'UPDATE partner_creators
                         SET status = ?, auth_version = ?, status_updated_at = UTC_TIMESTAMP(),
                             approved_at = COALESCE(approved_at, UTC_TIMESTAMP()),
                             reconsideration_eligible_at = NULL, reconsideration_blocked = 0
                         WHERE id = ?'
                    )->execute(['active', $newVersion, $creatorId]);

                    $planStmt = $pdo->prepare("SELECT id FROM partner_membership_plans WHERE plan_key = 'basic' AND is_enabled = 1 LIMIT 1");
                    $planStmt->execute();
                    $planId = (int) $planStmt->fetchColumn();
                    if ($planId > 0) {
                        $pdo->prepare(
                            'INSERT INTO partner_creator_memberships (creator_id, plan_id, starts_at, ends_at)
                             VALUES (?, ?, UTC_TIMESTAMP(), NULL)
                             ON DUPLICATE KEY UPDATE plan_id = VALUES(plan_id), ends_at = NULL'
                        )->execute([$creatorId, $planId]);
                    }
                    self::provisionPartnerAssetsInTx($pdo, $creatorId, $actingAdminUserId);

                    AuditLog::write(
                        'partner.reconsideration_approved',
                        'partner_creator',
                        (string) $creatorId,
                        ['request_id' => $requestId, 'reason' => $reason, 'internal_notes' => $internalNotes],
                        $actingAdminUserId
                    );

                    if ($creator['approved_at'] === null && MetaAdsSettings::environment() === 'production') {
                        MetaPartnerEvents::firstActivation($pdo, $creatorId);
                    }

                    return ['ok' => true, 'message' => 'Reconsideration approved. Partner account is now Active.', 'creator_id' => $creatorId, 'decision' => 'approved'];
                }

                $sched = self::computeReconsiderationSchedule($pdo, $waitOptions);
                if (!$sched['ok']) {
                    throw new RuntimeException($sched['message']);
                }

                $pdo->prepare(
                    'UPDATE partner_reconsideration_requests
                     SET status = ?, admin_internal_notes = ?, partner_feedback = ?, waiting_mode = ?, next_eligible_at = ?, reviewed_by_admin_id = ?, reviewed_at = UTC_TIMESTAMP()
                     WHERE id = ?'
                )->execute([
                    'rejected',
                    $internalNotes !== '' ? $internalNotes : null,
                    $partnerFeedback !== '' ? $partnerFeedback : null,
                    $sched['mode'],
                    $sched['eligible_at'],
                    $actingAdminUserId,
                    $requestId,
                ]);

                $pdo->prepare(
                    'UPDATE partner_creators
                     SET rejection_feedback = ?, rejected_at = UTC_TIMESTAMP(),
                         reconsideration_eligible_at = ?, reconsideration_blocked = ?, auth_version = ?
                     WHERE id = ?'
                )->execute([
                    $partnerFeedback !== '' ? $partnerFeedback : null,
                    $sched['eligible_at'],
                    $sched['blocked'],
                    $newVersion,
                    $creatorId,
                ]);

                AuditLog::write(
                    'partner.reconsideration_rejected',
                    'partner_creator',
                    (string) $creatorId,
                    [
                        'request_id' => $requestId,
                        'reason' => $reason,
                        'waiting_mode' => $sched['mode'],
                        'next_eligible_at_utc' => $sched['eligible_at'],
                        'blocked' => $sched['blocked'],
                    ],
                    $actingAdminUserId
                );

                return ['ok' => true, 'message' => 'Reconsideration request rejected and waiting period updated.', 'creator_id' => $creatorId, 'decision' => 'rejected', 'request_id' => $requestId];
            });

            if (!empty($res['ok']) && class_exists('PartnerEmailRenderer')) {
                $cid = (int) ($res['creator_id'] ?? 0);
                if (($res['decision'] ?? '') === 'approved' && $cid > 0) {
                    PartnerEmailRenderer::enqueueApprovalWelcome($cid);
                } elseif (($res['decision'] ?? '') === 'rejected' && $cid > 0) {
                    PartnerEmailRenderer::enqueueReconsiderationRejected($cid, (int) ($res['request_id'] ?? 0));
                }
            }

            return $res;
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Manual admin override of a rejected partner's reconsideration eligibility / unlock.
     *
     * @return array{ok: bool, message: string}
     */
    public static function overrideReconsiderationSchedule(
        int $creatorId,
        string $mode,
        string $customDatetimeIst,
        string $reason,
        ?int $actingAdminUserId = null
    ): array {
        if (!self::hasReconsiderationSchema()) {
            return ['ok' => false, 'message' => 'Reconsideration schema is not installed yet.'];
        }
        $reason = trim($reason);
        if (strlen($reason) < 3) {
            return ['ok' => false, 'message' => 'Please provide a mandatory administrative reason (at least 3 characters).'];
        }

        try {
            return Database::transaction(static function (PDO $pdo) use ($creatorId, $mode, $customDatetimeIst, $reason, $actingAdminUserId): array {
                $cStmt = $pdo->prepare('SELECT id, status, reconsideration_eligible_at, reconsideration_blocked FROM partner_creators WHERE id = ? FOR UPDATE');
                $cStmt->execute([$creatorId]);
                $before = $cStmt->fetch(PDO::FETCH_ASSOC);
                if (!$before) {
                    return ['ok' => false, 'message' => 'Partner account not found.'];
                }
                if ((string) $before['status'] !== 'rejected') {
                    return ['ok' => false, 'message' => 'Reconsideration schedule only applies to Rejected partner accounts.'];
                }

                $sched = self::computeReconsiderationSchedule($pdo, [
                    'wait_mode' => $mode === 'unlock' ? 'immediately' : $mode,
                    'custom_datetime_ist' => $customDatetimeIst,
                ]);
                if (!$sched['ok']) {
                    return ['ok' => false, 'message' => $sched['message']];
                }

                $pdo->prepare(
                    'UPDATE partner_creators
                     SET reconsideration_eligible_at = ?, reconsideration_blocked = ?
                     WHERE id = ?'
                )->execute([$sched['eligible_at'], $sched['blocked'], $creatorId]);

                AuditLog::write(
                    'partner.reconsideration_override',
                    'partner_creator',
                    (string) $creatorId,
                    [
                        'before' => [
                            'reconsideration_eligible_at' => $before['reconsideration_eligible_at'],
                            'reconsideration_blocked' => $before['reconsideration_blocked'],
                        ],
                        'after' => [
                            'reconsideration_eligible_at' => $sched['eligible_at'],
                            'reconsideration_blocked' => $sched['blocked'],
                        ],
                        'reason' => $reason,
                    ],
                    $actingAdminUserId
                );

                return ['ok' => true, 'message' => 'Reconsideration eligibility updated successfully.'];
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Unable to update reconsideration schedule: ' . $e->getMessage()];
        }
    }

    /**
     * Validate Partner Hub Base URL: HTTPS in production and restricted to approved application origins.
     *
     * @return array{ok: bool, message: string, url: string}
     */
    public static function validatePartnerHubBaseUrl(string $url, string $storefrontCanonicalUrl = ''): array
    {
        $url = rtrim(trim($url), '/');
        if ($url === '') {
            return ['ok' => true, 'message' => '', 'url' => ''];
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (strlen($url) > 255
            || !filter_var($url, FILTER_VALIDATE_URL)
            || !in_array($scheme, ['http', 'https'], true)
            || $host === '') {
            return ['ok' => false, 'message' => 'Enter a valid Partner Hub Base URL (e.g. https://veggietokri.com/Partner_Hub).', 'url' => ''];
        }

        $isLocalHost = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if (!$isLocalHost && $scheme !== 'https') {
            return ['ok' => false, 'message' => 'Partner Hub Base URL must use HTTPS for non-local domains.', 'url' => ''];
        }

        // Collect approved origin hosts from storefront canonical URL & app base_url
        $approvedHosts = [];
        if ($storefrontCanonicalUrl !== '') {
            $sfHost = strtolower((string) (parse_url($storefrontCanonicalUrl, PHP_URL_HOST) ?? ''));
            if ($sfHost !== '') {
                $approvedHosts[] = $sfHost;
            }
        }
        if (class_exists('App')) {
            $cfg = App::config();
            $appBaseHost = strtolower((string) (parse_url((string) ($cfg['app']['base_url'] ?? ''), PHP_URL_HOST) ?? ''));
            if ($appBaseHost !== '') {
                $approvedHosts[] = $appBaseHost;
            }
        }
        $approvedHosts = array_values(array_unique(array_filter($approvedHosts)));
        if ($approvedHosts !== [] && !$isLocalHost) {
            $originAllowed = false;
            foreach ($approvedHosts as $ah) {
                $baseDomain = preg_replace('/^www\./', '', $ah);
                if ($host === $ah || $host === $baseDomain || substr($host, -strlen('.' . $baseDomain)) === '.' . $baseDomain) {
                    $originAllowed = true;
                    break;
                }
            }
            if (!$originAllowed) {
                return ['ok' => false, 'message' => 'Partner Hub Base URL host must belong to an approved application origin (' . implode(', ', $approvedHosts) . ').', 'url' => ''];
            }
        }

        return ['ok' => true, 'message' => '', 'url' => $url];
    }

    /**
     * Normalize email for partner uniqueness checks.
     */
    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * Normalize Indian mobile number to +91XXXXXXXXXX, or '' if invalid.
     */
    public static function normalizeIndianMobile(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile);
        if (!is_string($digits)) {
            return '';
        }
        if (strlen($digits) === 12 && strpos($digits, '91') === 0) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && strpos($digits, '0') === 0) {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) !== 10 || !in_array($digits[0], ['6', '7', '8', '9'], true)) {
            return '';
        }

        return '+91' . $digits;
    }

    /**
     * Admin edit of partner profile fields with audit logging.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, message: string}
     */
    public static function updatePartnerProfile(int $creatorId, array $input, string $reason, ?int $actingAdminUserId = null): array
    {
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Partner Hub tables are not installed yet.'];
        }
        $reason = trim($reason);
        if (strlen($reason) < 3) {
            return ['ok' => false, 'message' => 'Please provide an administrative reason (at least 3 characters).'];
        }
        $fullName = trim((string) ($input['full_name'] ?? ''));
        $category = trim((string) ($input['category'] ?? ''));
        $city = trim((string) ($input['city'] ?? ''));
        $socialDetails = trim((string) ($input['social_details'] ?? ''));

        if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 120) {
            return ['ok' => false, 'message' => 'Full name must be between 2 and 120 characters.'];
        }
        if ($category === '' || mb_strlen($category) > 40) {
            return ['ok' => false, 'message' => 'Creator category is required (max 40 characters).'];
        }
        if (mb_strlen($city) < 2 || mb_strlen($city) > 80) {
            return ['ok' => false, 'message' => 'City must be between 2 and 80 characters.'];
        }
        if (mb_strlen($socialDetails) > 255) {
            return ['ok' => false, 'message' => 'Social media profile must be 255 characters or fewer.'];
        }

        try {
            $result = Database::transaction(static function (PDO $pdo) use ($creatorId, $fullName, $category, $city, $socialDetails, $reason, $actingAdminUserId): array {
                $stmt = $pdo->prepare(
                    'SELECT c.id, p.full_name, p.category, p.city, p.social_details
                     FROM partner_creators c
                     INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
                     WHERE c.id = ? FOR UPDATE'
                );
                $stmt->execute([$creatorId]);
                $before = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$before) {
                    return ['ok' => false, 'message' => 'Partner account not found.'];
                }

                $upd = $pdo->prepare(
                    'UPDATE partner_creator_profiles
                     SET full_name = ?, category = ?, city = ?, social_details = ?
                     WHERE creator_id = ?'
                );
                $upd->execute([$fullName, $category, $city, $socialDetails, $creatorId]);

                AuditLog::write(
                    'partner.profile_updated',
                    'partner_creator',
                    (string) $creatorId,
                    [
                        'before' => $before,
                        'after' => [
                            'full_name' => $fullName,
                            'category' => $category,
                            'city' => $city,
                            'social_details' => $socialDetails,
                        ],
                        'reason' => $reason,
                        'occurred_at_utc' => gmdate('Y-m-d H:i:s'),
                    ],
                    $actingAdminUserId
                );

                return ['ok' => true, 'message' => 'Partner profile updated successfully.'];
            });

            return $result;
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Unable to update partner profile: ' . $e->getMessage()];
        }
    }

    /**
     * Admin-assisted partner email/mobile change with uniqueness, verification confirmation, session revocation & audit log.
     *
     * @return array{ok: bool, message: string}
     */
    public static function adminChangePartnerContact(
        int $creatorId,
        string $newEmail,
        string $newMobile,
        string $reason,
        bool $verificationConfirmed,
        ?int $actingAdminUserId = null
    ): array {
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Partner Hub tables are not installed yet.'];
        }
        if (!$verificationConfirmed) {
            return ['ok' => false, 'message' => 'Confirm partner identity and contact ownership verification before applying changes.'];
        }
        $reason = trim($reason);
        if (strlen($reason) < 3) {
            return ['ok' => false, 'message' => 'Please provide a mandatory administrative reason (at least 3 characters).'];
        }
        $normEmail = self::normalizeEmail($newEmail);
        $normMobile = self::normalizeIndianMobile($newMobile);
        if ($normEmail === '' || strlen($normEmail) > 254 || !filter_var($normEmail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'message' => 'Enter a valid email address.'];
        }
        if ($normMobile === '') {
            return ['ok' => false, 'message' => 'Enter a valid 10-digit Indian mobile number.'];
        }

        try {
            return Database::transaction(static function (PDO $pdo) use ($creatorId, $normEmail, $normMobile, $reason, $actingAdminUserId): array {
                $stmt = $pdo->prepare('SELECT id, email, mobile, auth_version FROM partner_creators WHERE id = ? FOR UPDATE');
                $stmt->execute([$creatorId]);
                $before = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$before) {
                    return ['ok' => false, 'message' => 'Partner account not found.'];
                }

                if ($before['email'] === $normEmail && $before['mobile'] === $normMobile) {
                    return ['ok' => false, 'message' => 'Email and mobile are already set to those values.'];
                }

                $dupStmt = $pdo->prepare(
                    'SELECT id FROM partner_creators WHERE id <> ? AND (email = ? OR mobile = ?) LIMIT 1'
                );
                $dupStmt->execute([$creatorId, $normEmail, $normMobile]);
                if ($dupStmt->fetchColumn()) {
                    return ['ok' => false, 'message' => 'Another partner account already uses this email or mobile number.'];
                }

                $pdo->prepare(
                    'UPDATE partner_creators
                     SET email = ?, mobile = ?, auth_version = auth_version + 1
                     WHERE id = ?'
                )->execute([$normEmail, $normMobile, $creatorId]);

                // Revoke outstanding password reset tokens on identity change
                $pdo->prepare('DELETE FROM partner_password_resets WHERE creator_id = ?')->execute([$creatorId]);

                // Keep pending queued emails aligned with the updated email address
                if ($before['email'] !== $normEmail) {
                    try {
                        $pdo->prepare(
                            "UPDATE notification_queue
                             SET recipient = ?
                             WHERE recipient_ref = ? AND status = 'pending'"
                        )->execute([$normEmail, 'partner_creator:' . $creatorId]);
                    } catch (Throwable $qe) {
                        // notification_queue may not be present in minimal environments
                    }
                }

                AuditLog::write(
                    'partner.contact_changed',
                    'partner_creator',
                    (string) $creatorId,
                    [
                        'before' => ['email' => $before['email'], 'mobile' => $before['mobile']],
                        'after' => ['email' => $normEmail, 'mobile' => $normMobile],
                        'reason' => $reason,
                        'sessions_revoked' => true,
                        'occurred_at_utc' => gmdate('Y-m-d H:i:s'),
                    ],
                    $actingAdminUserId
                );

                return ['ok' => true, 'message' => 'Partner contact details updated. Active sessions and reset tokens have been revoked.'];
            });
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return ['ok' => false, 'message' => 'Another partner account already uses this email or mobile number.'];
            }

            return ['ok' => false, 'message' => 'Unable to update contact details: ' . $e->getMessage()];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Unable to update contact details: ' . $e->getMessage()];
        }
    }

    /**
     * Generate a secure one-time password reset link for a partner (admin-assisted recovery).
     *
     * @return array{ok: bool, message: string, reset_url?: string}
     */
    public static function adminGeneratePasswordReset(int $creatorId, string $reason, ?int $actingAdminUserId = null): array
    {
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Partner Hub tables are not installed yet.'];
        }
        $reason = trim($reason);
        if (strlen($reason) < 3) {
            return ['ok' => false, 'message' => 'Please provide an administrative reason (at least 3 characters).'];
        }

        try {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $expiresAt = gmdate('Y-m-d H:i:s', time() + 3600);

            $res = Database::transaction(static function (PDO $pdo) use ($creatorId, $tokenHash, $expiresAt, $reason, $actingAdminUserId): array {
                $stmt = $pdo->prepare('SELECT id, email, status FROM partner_creators WHERE id = ? FOR UPDATE');
                $stmt->execute([$creatorId]);
                $creator = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$creator) {
                    return ['ok' => false, 'message' => 'Partner account not found.'];
                }

                $pdo->prepare('DELETE FROM partner_password_resets WHERE creator_id = ?')->execute([$creatorId]);
                $pdo->prepare(
                    'INSERT INTO partner_password_resets (creator_id, token_hash, expires_at) VALUES (?, UNHEX(?), DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 60 MINUTE))'
                )->execute([$creatorId, $tokenHash]);

                AuditLog::write(
                    'partner.password_reset_generated',
                    'partner_creator',
                    (string) $creatorId,
                    ['reason' => $reason, 'expires_at_utc' => $expiresAt],
                    $actingAdminUserId
                );

                $portalBase = class_exists('PartnerEmailRenderer')
                    ? PartnerEmailRenderer::resolvePortalBaseUrl($pdo)
                    : '';

                return ['ok' => true, 'portal_base' => $portalBase];
            });

            if (!$res['ok']) {
                return $res;
            }
            $portalBase = rtrim((string) ($res['portal_base'] ?? ''), '/');
            $hubFallback = '/' . (class_exists('PartnerBrandingService') ? basename(PartnerBrandingService::partnerHubRoot()) : 'veggie_tokri_partner_hub');
            $resetUrl = ($portalBase !== '' ? $portalBase : $hubFallback) . '/reset-password.php?token=' . rawurlencode($token);

            return [
                'ok' => true,
                'message' => 'One-time password reset link generated (valid for 60 minutes). Share securely with the partner.',
                'reset_url' => $resetUrl,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Unable to generate password reset link: ' . $e->getMessage()];
        }
    }

    /**
     * Check whether a partner account has any retained order, commission, ledger, or payout dependencies.
     *
     * @return array{eligible: bool, reasons: list<string>, counts: array<string, int>}
     */
    public static function checkDeletionEligibility(int $creatorId, ?PDO $pdo = null): array
    {
        $db = $pdo ?? Database::pdo();
        $checks = [
            'partner_order_attributions' => 'attributed orders',
            'partner_commissions' => 'commission records',
            'partner_commission_ledger' => 'financial ledger entries',
            'partner_payout_requests' => 'payout requests',
        ];
        $counts = [];
        $reasons = [];

        foreach ($checks as $table => $label) {
            $exists = (bool) $db->query("SHOW TABLES LIKE '" . $table . "'")->fetchColumn();
            if (!$exists) {
                $counts[$table] = 0;
                continue;
            }
            $st = $db->prepare("SELECT COUNT(*) FROM `{$table}` WHERE creator_id = ?");
            $st->execute([$creatorId]);
            $cnt = (int) $st->fetchColumn();
            $counts[$table] = $cnt;
            if ($cnt > 0) {
                $reasons[] = $cnt . ' ' . $label;
            }
        }

        return [
            'eligible' => $reasons === [],
            'reasons' => $reasons,
            'counts' => $counts,
        ];
    }

    /**
     * Permanently delete an eligible partner account with zero order/financial history.
     *
     * @return array{ok: bool, message: string}
     */
    public static function deletePartnerAccount(
        int $creatorId,
        string $confirmEmail,
        string $reason,
        ?int $actingAdminUserId = null
    ): array {
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Partner Hub tables are not installed yet.'];
        }
        $reason = trim($reason);
        if (strlen($reason) < 5) {
            return ['ok' => false, 'message' => 'Please provide a detailed administrative reason (at least 5 characters) for permanent deletion.'];
        }
        $confirmEmail = self::normalizeEmail($confirmEmail);

        try {
            return Database::transaction(static function (PDO $pdo) use ($creatorId, $confirmEmail, $reason, $actingAdminUserId): array {
                $stmt = $pdo->prepare(
                    'SELECT c.id, c.email, c.mobile, c.status, p.full_name
                     FROM partner_creators c
                     LEFT JOIN partner_creator_profiles p ON p.creator_id = c.id
                     WHERE c.id = ? FOR UPDATE'
                );
                $stmt->execute([$creatorId]);
                $creator = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$creator) {
                    return ['ok' => false, 'message' => 'Partner account not found.'];
                }

                if ($confirmEmail === '' || self::normalizeEmail((string) $creator['email']) !== $confirmEmail) {
                    return ['ok' => false, 'message' => 'Confirmation email does not match the partner account email.'];
                }

                $elig = self::checkDeletionEligibility($creatorId, $pdo);
                if (!$elig['eligible']) {
                    return [
                        'ok' => false,
                        'message' => 'Permanent deletion is blocked because this partner has ' . implode(', ', $elig['reasons']) . '. Deactivate/disable the account instead.',
                    ];
                }

                // Cancel any pending/processing queued emails for this partner
                try {
                    $pdo->prepare(
                        "UPDATE notification_queue
                         SET status = 'cancelled', last_error = 'Partner account deleted'
                         WHERE recipient_ref = ? AND status IN ('pending', 'processing')"
                    )->execute(['partner_creator:' . $creatorId]);
                } catch (Throwable $qe) {
                    // ignore if notification_queue absent
                }

                // Safely revoke/delete unused personal coupons; NEVER delete shared or used coupons
                if ((bool) $pdo->query("SHOW TABLES LIKE 'partner_coupon_assignments'")->fetchColumn()) {
                    $cStmt = $pdo->prepare('SELECT DISTINCT coupon_id FROM partner_coupon_assignments WHERE creator_id = ?');
                    $cStmt->execute([$creatorId]);
                    $couponIds = $cStmt->fetchAll(PDO::FETCH_COLUMN);

                    $pdo->prepare('DELETE FROM partner_coupon_assignments WHERE creator_id = ?')->execute([$creatorId]);

                    foreach ($couponIds as $cidRaw) {
                        $cid = (int) $cidRaw;
                        if ($cid <= 0) {
                            continue;
                        }
                        $otherAssign = $pdo->prepare('SELECT 1 FROM partner_coupon_assignments WHERE coupon_id = ? LIMIT 1');
                        $otherAssign->execute([$cid]);
                        if ($otherAssign->fetchColumn()) {
                            continue;
                        }
                        $ordUse = $pdo->prepare('SELECT 1 FROM orders WHERE coupon_id = ? LIMIT 1');
                        $ordUse->execute([$cid]);
                        if ($ordUse->fetchColumn()) {
                            continue;
                        }
                        $cRow = $pdo->prepare('SELECT id, used_count, is_active FROM coupons WHERE id = ? LIMIT 1');
                        $cRow->execute([$cid]);
                        $coupon = $cRow->fetch(PDO::FETCH_ASSOC);
                        if ($coupon && (int) ($coupon['used_count'] ?? 0) === 0) {
                            $pdo->prepare('DELETE FROM coupons WHERE id = ? AND used_count = 0')->execute([$cid]);
                        }
                    }
                }

                foreach ([
                    'partner_password_resets',
                    'partner_referral_links',
                    'partner_payout_details',
                    'partner_reconsideration_requests',
                    'partner_contact_verifications',
                    'partner_creator_memberships',
                    'partner_creator_profiles',
                ] as $childTable) {
                    if ((bool) $pdo->query("SHOW TABLES LIKE '" . $childTable . "'")->fetchColumn()) {
                        $pdo->prepare("DELETE FROM `{$childTable}` WHERE creator_id = ?")->execute([$creatorId]);
                    }
                }

                $pdo->prepare('DELETE FROM partner_creators WHERE id = ?')->execute([$creatorId]);

                AuditLog::write(
                    'partner.account_deleted',
                    'partner_creator',
                    (string) $creatorId,
                    [
                        'before' => [
                            'email' => $creator['email'],
                            'mobile' => $creator['mobile'],
                            'status' => $creator['status'],
                            'full_name' => $creator['full_name'] ?? null,
                        ],
                        'reason' => $reason,
                        'occurred_at_utc' => gmdate('Y-m-d H:i:s'),
                    ],
                    $actingAdminUserId
                );

                return ['ok' => true, 'message' => 'Partner account permanently deleted and audit log preserved.'];
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Unable to delete partner account: ' . $e->getMessage()];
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
