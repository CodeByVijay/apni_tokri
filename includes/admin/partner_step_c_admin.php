<?php

declare(strict_types=1);

/**
 * Partner Hub Step C — Admin Commissions & Payouts Queries.
 *
 * Compatible with PHP 7.3 and PHP 8.x.
 */
final class PartnerStepCAdminService
{
    public static function tablesReady(?PDO $pdo = null): bool
    {
        return PartnerCommissionService::tablesReady($pdo);
    }

    /** @return array<string, int> */
    public static function commissionSummaryPaise(): array
    {
        $out = [
            'pending' => 0,
            'on_hold' => 0,
            'available' => 0,
            'paid' => 0,
            'reversed' => 0,
        ];
        if (!self::tablesReady()) {
            return $out;
        }
        $rows = Database::pdo()->query(
            'SELECT status,
                    COALESCE(SUM(GREATEST(0, commission_paise - reversed_paise)), 0) AS net_paise,
                    COALESCE(SUM(reversed_paise), 0) AS rev_paise
             FROM partner_commissions
             GROUP BY status'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $st = (string) ($r['status'] ?? '');
            $out['reversed'] += (int) ($r['rev_paise'] ?? 0);
            if (isset($out[$st])) {
                $out[$st] += (int) ($r['net_paise'] ?? 0);
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function searchCommissions(array $filters, int $page, int $perPage): array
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
            $where[] = '(o.order_number LIKE ? OR p.full_name LIKE ? OR c.email LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $status = trim((string) ($filters['status'] ?? ''));
        if (in_array($status, ['pending', 'on_hold', 'available', 'reserved', 'paid', 'cancelled', 'reversed'], true)) {
            $where[] = 'pc.status = ?';
            $params[] = $status;
        }
        $from = trim((string) ($filters['from'] ?? ''));
        if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1) {
            $where[] = 'pc.created_at >= ?';
            $params[] = $from . ' 00:00:00';
        }
        $to = trim((string) ($filters['to'] ?? ''));
        if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1) {
            $where[] = 'pc.created_at <= ?';
            $params[] = $to . ' 23:59:59';
        }

        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';
        $pdo = Database::pdo();

        $cStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM partner_commissions pc
             INNER JOIN orders o ON o.id = pc.order_id
             INNER JOIN partner_creators c ON c.id = pc.creator_id
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             $whereSql"
        );
        $cStmt->execute($params);
        $total = (int) $cStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $lStmt = $pdo->prepare(
            "SELECT pc.*, o.order_number, p.full_name AS partner_name
             FROM partner_commissions pc
             INNER JOIN orders o ON o.id = pc.order_id
             INNER JOIN partner_creators c ON c.id = pc.creator_id
             INNER JOIN partner_creator_profiles p ON p.creator_id = c.id
             $whereSql
             ORDER BY pc.created_at DESC, pc.id DESC
             LIMIT ? OFFSET ?"
        );
        $idx = 1;
        foreach ($params as $v) {
            $lStmt->bindValue($idx++, $v);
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

    /** @return array{ok: bool, message: string} */
    public static function savePartnerRateOverride(int $creatorId, string $percent, string $reason, ?int $adminUserId): array
    {
        if (!self::tablesReady()) {
            return ['ok' => false, 'message' => 'Partner commission and payout tables are not installed yet.'];
        }
        if ($creatorId <= 0) {
            return ['ok' => false, 'message' => 'Select a valid partner.'];
        }
        $reason = trim($reason);
        if (strlen($reason) < 3 || strlen($reason) > 500) {
            return ['ok' => false, 'message' => 'Enter a reason (3 to 500 characters).'];
        }
        $percent = trim($percent);
        if ($percent === '') {
            Database::pdo()->prepare('DELETE FROM partner_commission_overrides WHERE creator_id = ?')->execute([$creatorId]);
            AuditLog::write('partner.rate_override_clear', 'partner_creator', (string) $creatorId, ['reason' => $reason], $adminUserId);

            return ['ok' => true, 'message' => 'Partner commission override cleared (using global default).'];
        }
        if (!is_numeric($percent) || (float) $percent < 0 || (float) $percent > 100) {
            return ['ok' => false, 'message' => 'Commission percentage must be between 0 and 100.'];
        }
        $rate = number_format((float) $percent, 2, '.', '');
        Database::pdo()->prepare(
            'INSERT INTO partner_commission_overrides (creator_id, commission_percent, reason, updated_by_admin_id)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE commission_percent = VALUES(commission_percent), reason = VALUES(reason), updated_by_admin_id = VALUES(updated_by_admin_id)'
        )->execute([$creatorId, $rate, $reason, $adminUserId]);
        AuditLog::write('partner.rate_override_set', 'partner_creator', (string) $creatorId, ['rate_percent' => $rate, 'reason' => $reason], $adminUserId);

        return ['ok' => true, 'message' => "Partner #{$creatorId} commission override saved ({$rate}%)."];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function searchPayouts(array $filters, int $page, int $perPage): array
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
            $where[] = '(pr.request_number LIKE ? OR p.full_name LIKE ? OR pr.transaction_reference LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $status = trim((string) ($filters['status'] ?? ''));
        if (in_array($status, ['pending', 'approved', 'rejected', 'paid'], true)) {
            $where[] = 'pr.status = ?';
            $params[] = $status;
        }

        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';
        $pdo = Database::pdo();
        $cStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM partner_payout_requests pr
             INNER JOIN partner_creator_profiles p ON p.creator_id = pr.creator_id
             $whereSql"
        );
        $cStmt->execute($params);
        $total = (int) $cStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $lStmt = $pdo->prepare(
            "SELECT pr.*, p.full_name AS partner_name
             FROM partner_payout_requests pr
             INNER JOIN partner_creator_profiles p ON p.creator_id = pr.creator_id
             $whereSql
             ORDER BY FIELD(pr.status, 'pending', 'approved', 'paid', 'rejected'), pr.requested_at DESC
             LIMIT ? OFFSET ?"
        );
        $idx = 1;
        foreach ($params as $v) {
            $lStmt->bindValue($idx++, $v);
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
}
