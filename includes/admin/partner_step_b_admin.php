<?php

declare(strict_types=1);

/**
 * Partner Hub Step B — Admin Coupons, Referrals & Partner Orders Service.
 *
 * Compatible with PHP 7.3 and PHP 8.x.
 */
final class PartnerStepBAdminService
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
                   AND TABLE_NAME IN ('partner_coupon_assignments', 'partner_referral_links', 'partner_order_attributions')"
            );
            $stmt->execute();
            self::$tablesReady = ((int) $stmt->fetchColumn()) === 3;
        } catch (Throwable $e) {
            self::$tablesReady = false;
        }

        return self::$tablesReady;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function searchPartnerAssignments(array $filters, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        if (!self::tablesReady()) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
        }

        $where = [];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            if (ctype_digit($q)) {
                $where[] = '(c.id = ? OR p.full_name LIKE ? OR c.email LIKE ? OR cp.code LIKE ? OR prl.referral_code LIKE ?)';
                $params[] = (int) $q;
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
            } else {
                $where[] = '(p.full_name LIKE ? OR c.email LIKE ? OR cp.code LIKE ? OR prl.referral_code LIKE ?)';
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
            }
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && array_key_exists($status, PartnerAdminService::STATUS_LABELS)) {
            $where[] = 'c.status = ?';
            $params[] = $status;
        }

        $assignmentFilter = trim((string) ($filters['assignment'] ?? ''));
        if ($assignmentFilter === 'has_coupon') {
            $where[] = 'pca.id IS NOT NULL';
        } elseif ($assignmentFilter === 'no_coupon') {
            $where[] = 'pca.id IS NULL';
        } elseif ($assignmentFilter === 'has_referral') {
            $where[] = 'prl.id IS NOT NULL';
        } elseif ($assignmentFilter === 'no_referral') {
            $where[] = 'prl.id IS NULL';
        }

        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';
        $pdo = Database::pdo();

        $countSql = "SELECT COUNT(*)
                     FROM partner_creators c
                     INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
                     LEFT JOIN partner_coupon_assignments pca ON pca.creator_id = c.id AND pca.is_active = 1
                     LEFT JOIN coupons cp ON cp.id = pca.coupon_id
                     LEFT JOIN partner_referral_links prl ON prl.creator_id = c.id AND prl.is_active = 1
                     $whereSql";
        $cStmt = $pdo->prepare($countSql);
        $cStmt->execute($params);
        $total = (int) $cStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $sql = "SELECT c.id, c.email, c.status, c.approved_at, c.created_at,
                       p.full_name, p.city,
                       pca.id AS coupon_assignment_id, pca.coupon_id, pca.assigned_at AS coupon_assigned_at,
                       cp.code AS coupon_code, cp.discount_type, cp.discount_value,
                       cp.is_active AS coupon_is_active, cp.starts_at AS coupon_starts_at, cp.ends_at AS coupon_ends_at,
                       prl.id AS referral_link_id, prl.referral_code, prl.created_at AS referral_created_at,
                       (SELECT COUNT(*) FROM partner_order_attributions poa WHERE poa.creator_id = c.id) AS attributed_orders
                FROM partner_creators c
                INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
                LEFT JOIN partner_coupon_assignments pca ON pca.creator_id = c.id AND pca.is_active = 1
                LEFT JOIN coupons cp ON cp.id = pca.coupon_id
                LEFT JOIN partner_referral_links prl ON prl.creator_id = c.id AND prl.is_active = 1
                $whereSql
                ORDER BY c.id DESC
                LIMIT ? OFFSET ?";
        $lStmt = $pdo->prepare($sql);
        $idx = 1;
        foreach ($params as $val) {
            $lStmt->bindValue($idx++, $val);
        }
        $lStmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
        $lStmt->bindValue($idx++, $offset, PDO::PARAM_INT);
        $lStmt->execute();
        $rows = $lStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'rows' => is_array($rows) ? $rows : [],
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * Lists coupons not actively assigned to another partner.
     *
     * @return list<array<string, mixed>>
     */
    public static function availableCouponsForPartner(int $creatorId): array
    {
        if (!self::tablesReady()) {
            return [];
        }
        $stmt = Database::pdo()->prepare(
            'SELECT cp.id, cp.code, cp.internal_name, cp.discount_type, cp.discount_value, cp.is_active,
                    (SELECT COUNT(*) FROM partner_coupon_assignments hist WHERE hist.coupon_id = cp.id) AS prior_partner_links,
                    (SELECT COUNT(*) FROM coupon_usages cu WHERE cu.coupon_id = cp.id) AS prior_usages
             FROM coupons cp
             LEFT JOIN partner_coupon_assignments active_pca
               ON active_pca.coupon_id = cp.id AND active_pca.is_active = 1
             WHERE active_pca.id IS NULL OR active_pca.creator_id = ?
             ORDER BY cp.id DESC
             LIMIT 200'
        );
        $stmt->execute([$creatorId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function assignCoupon(
        int $creatorId,
        int $couponId,
        string $reason,
        bool $confirmGeneralCoupon,
        ?int $actingAdminUserId = null
    ): array {
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Partner coupon and referral tables are not installed yet.'];
        }
        if ($creatorId <= 0 || $couponId <= 0) {
            return ['ok' => false, 'message' => 'Select both an active partner and a valid coupon.'];
        }
        $reason = trim($reason);
        if (strlen($reason) < 3 || strlen($reason) > 500) {
            return ['ok' => false, 'message' => 'Enter an administrative reason (3 to 500 characters).'];
        }

        try {
            $result = Database::transaction(static function (PDO $pdo) use ($creatorId, $couponId, $reason, $confirmGeneralCoupon, $actingAdminUserId): array {
                $pStmt = $pdo->prepare('SELECT id, status FROM partner_creators WHERE id = ? FOR UPDATE');
                $pStmt->execute([$creatorId]);
                $partner = $pStmt->fetch(PDO::FETCH_ASSOC);
                if (!$partner) {
                    return ['ok' => false, 'message' => 'Partner not found.'];
                }
                if ((string) $partner['status'] !== 'active') {
                    return ['ok' => false, 'message' => 'Coupons can only be assigned to active approved partners.'];
                }

                $cStmt = $pdo->prepare('SELECT id, code, is_active FROM coupons WHERE id = ? FOR UPDATE');
                $cStmt->execute([$couponId]);
                $coupon = $cStmt->fetch(PDO::FETCH_ASSOC);
                if (!$coupon) {
                    return ['ok' => false, 'message' => 'Selected coupon not found.'];
                }

                $otherStmt = $pdo->prepare(
                    'SELECT creator_id FROM partner_coupon_assignments WHERE coupon_id = ? AND is_active = 1 FOR UPDATE'
                );
                $otherStmt->execute([$couponId]);
                $assignedTo = $otherStmt->fetchColumn();
                if ($assignedTo !== false && (int) $assignedTo !== $creatorId) {
                    return ['ok' => false, 'message' => 'This coupon is already actively assigned to Partner #' . (int) $assignedTo . '.'];
                }
                if ($assignedTo !== false && (int) $assignedTo === $creatorId) {
                    return ['ok' => false, 'message' => 'This coupon is already assigned to this partner.'];
                }

                // Check if this looks like an existing general-purpose coupon
                $histStmt = $pdo->prepare('SELECT COUNT(*) FROM partner_coupon_assignments WHERE coupon_id = ?');
                $histStmt->execute([$couponId]);
                $hadPartnerHistory = ((int) $histStmt->fetchColumn()) > 0;
                $usageStmt = $pdo->prepare('SELECT COUNT(*) FROM coupon_usages WHERE coupon_id = ?');
                $usageStmt->execute([$couponId]);
                $hadPriorUsages = ((int) $usageStmt->fetchColumn()) > 0;
                $isGeneral = !$hadPartnerHistory && $hadPriorUsages;
                if ($isGeneral && !$confirmGeneralCoupon) {
                    return [
                        'ok' => false,
                        'message' => 'This coupon already has general usage history. Check the explicit confirmation box to assign it to a partner.',
                    ];
                }

                $prevStmt = $pdo->prepare(
                    'SELECT id, coupon_id FROM partner_coupon_assignments WHERE creator_id = ? AND is_active = 1 FOR UPDATE'
                );
                $prevStmt->execute([$creatorId]);
                $prev = $prevStmt->fetch(PDO::FETCH_ASSOC);
                $prevCouponId = $prev ? (int) $prev['coupon_id'] : null;

                if ($prev) {
                    $pdo->prepare(
                        'UPDATE partner_coupon_assignments
                         SET is_active = 0, revoked_by_admin_id = ?, revocation_reason = ?, revoked_at = UTC_TIMESTAMP()
                         WHERE id = ?'
                    )->execute([$actingAdminUserId, 'Replaced by coupon #' . $couponId . ': ' . $reason, (int) $prev['id']]);
                }

                $pdo->prepare(
                    'INSERT INTO partner_coupon_assignments
                     (creator_id, coupon_id, is_active, is_general_coupon_confirmed, assigned_by_admin_id, assignment_reason, assigned_at)
                     VALUES (?, ?, 1, ?, ?, ?, UTC_TIMESTAMP())'
                )->execute([
                    $creatorId,
                    $couponId,
                    $confirmGeneralCoupon ? 1 : 0,
                    $actingAdminUserId,
                    $reason,
                ]);

                AuditLog::write(
                    'partner.coupon_assign',
                    'partner_creator',
                    (string) $creatorId,
                    [
                        'before' => ['coupon_id' => $prevCouponId],
                        'after' => ['coupon_id' => $couponId, 'coupon_code' => (string) $coupon['code']],
                        'reason' => $reason,
                        'general_confirmed' => $confirmGeneralCoupon,
                        'occurred_at_utc' => gmdate('Y-m-d H:i:s'),
                    ],
                    $actingAdminUserId
                );

                return ['ok' => true, 'message' => 'Coupon ' . (string) $coupon['code'] . ' assigned to Partner #' . $creatorId . '.'];
            });

            if (!empty($result['ok']) && class_exists('PartnerEmailRenderer')) {
                PartnerEmailRenderer::enqueueCouponReady($creatorId, $couponId);
            }

            return $result;
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Could not assign coupon: ' . $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function revokeCoupon(int $creatorId, string $reason, ?int $actingAdminUserId = null): array
    {
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Partner coupon and referral tables are not installed yet.'];
        }
        $reason = trim($reason);
        if (strlen($reason) < 3 || strlen($reason) > 500) {
            return ['ok' => false, 'message' => 'Enter an administrative reason (3 to 500 characters).'];
        }

        try {
            return Database::transaction(static function (PDO $pdo) use ($creatorId, $reason, $actingAdminUserId): array {
                $stmt = $pdo->prepare(
                    'SELECT id, coupon_id FROM partner_coupon_assignments WHERE creator_id = ? AND is_active = 1 FOR UPDATE'
                );
                $stmt->execute([$creatorId]);
                $active = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$active) {
                    return ['ok' => false, 'message' => 'Partner does not have an active assigned coupon.'];
                }

                $pdo->prepare(
                    'UPDATE partner_coupon_assignments
                     SET is_active = 0, revoked_by_admin_id = ?, revocation_reason = ?, revoked_at = UTC_TIMESTAMP()
                     WHERE id = ?'
                )->execute([$actingAdminUserId, $reason, (int) $active['id']]);

                AuditLog::write(
                    'partner.coupon_revoke',
                    'partner_creator',
                    (string) $creatorId,
                    [
                        'before' => ['coupon_id' => (int) $active['coupon_id']],
                        'after' => ['coupon_id' => null],
                        'reason' => $reason,
                        'occurred_at_utc' => gmdate('Y-m-d H:i:s'),
                    ],
                    $actingAdminUserId
                );

                return ['ok' => true, 'message' => 'Partner coupon assignment revoked.'];
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Could not revoke coupon: ' . $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function generateReferral(
        int $creatorId,
        string $reason,
        bool $regenerate = false,
        ?int $actingAdminUserId = null
    ): array {
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Partner coupon and referral tables are not installed yet.'];
        }
        $reason = trim($reason);
        if (strlen($reason) < 3 || strlen($reason) > 500) {
            return ['ok' => false, 'message' => 'Enter an administrative reason (3 to 500 characters).'];
        }

        try {
            return Database::transaction(static function (PDO $pdo) use ($creatorId, $reason, $regenerate, $actingAdminUserId): array {
                $pStmt = $pdo->prepare('SELECT id, status FROM partner_creators WHERE id = ? FOR UPDATE');
                $pStmt->execute([$creatorId]);
                $partner = $pStmt->fetch(PDO::FETCH_ASSOC);
                if (!$partner || (string) $partner['status'] !== 'active') {
                    return ['ok' => false, 'message' => 'Referral links can only be activated for active partners.'];
                }

                $curStmt = $pdo->prepare(
                    'SELECT id, referral_code FROM partner_referral_links WHERE creator_id = ? AND is_active = 1 FOR UPDATE'
                );
                $curStmt->execute([$creatorId]);
                $cur = $curStmt->fetch(PDO::FETCH_ASSOC);

                if ($cur && !$regenerate) {
                    return ['ok' => false, 'message' => 'Partner already has an active referral link (' . (string) $cur['referral_code'] . ').'];
                }

                $prevCode = $cur ? (string) $cur['referral_code'] : null;
                if ($cur) {
                    $pdo->prepare(
                        'UPDATE partner_referral_links
                         SET is_active = 0, disabled_by_admin_id = ?, status_reason = ?, disabled_at = UTC_TIMESTAMP()
                         WHERE id = ?'
                    )->execute([$actingAdminUserId, 'Regenerated: ' . $reason, (int) $cur['id']]);
                }

                $newCode = PartnerReferralService::generateUniqueCode($pdo);
                $pdo->prepare(
                    'INSERT INTO partner_referral_links
                     (creator_id, referral_code, is_active, created_by_admin_id, status_reason, created_at)
                     VALUES (?, ?, 1, ?, ?, UTC_TIMESTAMP())'
                )->execute([$creatorId, $newCode, $actingAdminUserId, $reason]);

                AuditLog::write(
                    $regenerate ? 'partner.referral_regenerate' : 'partner.referral_generate',
                    'partner_creator',
                    (string) $creatorId,
                    [
                        'before' => ['referral_code' => $prevCode],
                        'after' => ['referral_code' => $newCode],
                        'reason' => $reason,
                        'occurred_at_utc' => gmdate('Y-m-d H:i:s'),
                    ],
                    $actingAdminUserId
                );

                return ['ok' => true, 'message' => 'Referral link generated: ' . $newCode];
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Could not generate referral link: ' . $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function disableReferral(int $creatorId, string $reason, ?int $actingAdminUserId = null): array
    {
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Partner coupon and referral tables are not installed yet.'];
        }
        $reason = trim($reason);
        if (strlen($reason) < 3 || strlen($reason) > 500) {
            return ['ok' => false, 'message' => 'Enter an administrative reason (3 to 500 characters).'];
        }

        try {
            return Database::transaction(static function (PDO $pdo) use ($creatorId, $reason, $actingAdminUserId): array {
                $curStmt = $pdo->prepare(
                    'SELECT id, referral_code FROM partner_referral_links WHERE creator_id = ? AND is_active = 1 FOR UPDATE'
                );
                $curStmt->execute([$creatorId]);
                $cur = $curStmt->fetch(PDO::FETCH_ASSOC);
                if (!$cur) {
                    return ['ok' => false, 'message' => 'Partner does not have an active referral link.'];
                }

                $pdo->prepare(
                    'UPDATE partner_referral_links
                     SET is_active = 0, disabled_by_admin_id = ?, status_reason = ?, disabled_at = UTC_TIMESTAMP()
                     WHERE id = ?'
                )->execute([$actingAdminUserId, $reason, (int) $cur['id']]);

                AuditLog::write(
                    'partner.referral_disable',
                    'partner_creator',
                    (string) $creatorId,
                    [
                        'before' => ['referral_code' => (string) $cur['referral_code']],
                        'after' => ['referral_code' => null],
                        'reason' => $reason,
                        'occurred_at_utc' => gmdate('Y-m-d H:i:s'),
                    ],
                    $actingAdminUserId
                );

                return ['ok' => true, 'message' => 'Referral link disabled.'];
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Could not disable referral link: ' . $e->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function searchAttributedOrders(array $filters, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        if (!self::tablesReady()) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
        }

        $where = [];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(o.order_number LIKE ? OR p.full_name LIKE ? OR poa.coupon_code_snapshot LIKE ? OR poa.referral_code_snapshot LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $creatorId = isset($filters['creator_id']) ? (int) $filters['creator_id'] : 0;
        if ($creatorId > 0) {
            $where[] = 'poa.creator_id = ?';
            $params[] = $creatorId;
        }

        $source = trim((string) ($filters['source'] ?? ''));
        if (in_array($source, ['coupon', 'referral'], true)) {
            $where[] = 'poa.attribution_source = ?';
            $params[] = $source;
        }

        $paymentStatus = trim((string) ($filters['payment_status'] ?? ''));
        if ($paymentStatus !== '') {
            $where[] = 'o.payment_status = ?';
            $params[] = $paymentStatus;
        }

        $orderStatus = trim((string) ($filters['order_status'] ?? ''));
        if ($orderStatus !== '') {
            $where[] = 'o.status = ?';
            $params[] = $orderStatus;
        }

        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1) {
            $where[] = 'o.placed_at >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }

        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1) {
            $where[] = 'o.placed_at <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }

        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';
        $pdo = Database::pdo();

        $cStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM partner_order_attributions poa
             INNER JOIN orders o ON o.id = poa.order_id
             INNER JOIN partner_creator_profiles p ON p.creator_id = poa.creator_id
             $whereSql"
        );
        $cStmt->execute($params);
        $total = (int) $cStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $hasRefundItems = false;
        try {
            $hasRefundItems = (bool) $pdo->query("SHOW TABLES LIKE 'refund_request_items'")->fetchColumn();
        } catch (Throwable $e) {
            $hasRefundItems = false;
        }
        $refundSub = $hasRefundItems
            ? ", COALESCE((SELECT SUM(ROUND(rri.amount_inr * 100)) FROM refund_request_items rri INNER JOIN refund_requests rr ON rr.id = rri.refund_request_id WHERE rr.order_id = o.id AND LOWER(rr.status) = 'refunded'), 0) AS confirmed_refund_paise"
            : ', 0 AS confirmed_refund_paise';

        $sql = "SELECT poa.order_id, poa.creator_id, poa.attribution_source,
                       poa.coupon_id, poa.coupon_code_snapshot,
                       poa.referral_link_id, poa.referral_code_snapshot,
                       poa.attributed_at,
                       o.order_number, o.placed_at, o.subtotal, o.discount_total, o.grand_total, o.payment_status, o.status AS order_status,
                       p.full_name AS partner_name,
                       (SELECT rr.status FROM refund_requests rr WHERE rr.order_id = o.id ORDER BY rr.id DESC LIMIT 1) AS refund_status{$refundSub}
                FROM partner_order_attributions poa
                INNER JOIN orders o ON o.id = poa.order_id
                INNER JOIN partner_creator_profiles p ON p.creator_id = poa.creator_id
                $whereSql
                ORDER BY o.placed_at DESC, poa.order_id DESC
                LIMIT ? OFFSET ?";
        $lStmt = $pdo->prepare($sql);
        $idx = 1;
        foreach ($params as $val) {
            $lStmt->bindValue($idx++, $val);
        }
        $lStmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
        $lStmt->bindValue($idx++, $offset, PDO::PARAM_INT);
        $lStmt->execute();
        $rows = $lStmt->fetchAll(PDO::FETCH_ASSOC);
        if (is_array($rows)) {
            foreach ($rows as &$r) {
                $ost = strtolower(trim((string) ($r['order_status'] ?? '')));
                $pst = strtolower(trim((string) ($r['payment_status'] ?? '')));
                if ($ost === 'cancelled' || $ost === 'refunded' || $pst === 'refunded') {
                    $r['net_product_sales_paise'] = 0;
                } else {
                    $basePaise = max(0, (int) round(((float) ($r['subtotal'] ?? 0) - (float) ($r['discount_total'] ?? 0)) * 100));
                    $refPaise = max(0, (int) ($r['confirmed_refund_paise'] ?? 0));
                    $r['net_product_sales_paise'] = max(0, $basePaise - $refPaise);
                }
            }
            unset($r);
        }

        return [
            'rows' => is_array($rows) ? $rows : [],
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
        ];
    }
}
