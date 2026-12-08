<?php

declare(strict_types=1);

final class PushAdminRecipients
{
    /**
     * Admin user IDs eligible to receive admin push for the given event.
     *
     * @return list<int>
     */
    public static function eligibleAdminUserIds(string $eventType): array
    {
        if (!Install::isSchemaReady()) {
            return [];
        }
        if ($eventType !== 'admin.test' && !PushAdminSettings::eventEnabled($eventType)) {
            return [];
        }
        if (!PushAdminSettings::adminPushEnabled() && $eventType !== 'admin.test') {
            return [];
        }
        $cfg = PushAdminSettings::recipientsConfig();
        try {
            Install::ensureConnection();
            $pdo = Database::pdo();
            if ($cfg['mode'] === 'admins' && $cfg['admin_user_ids'] !== []) {
                return self::filterAdminsWithReceivePermission($pdo, self::filterActiveAdmins($pdo, $cfg['admin_user_ids']));
            }
            if ($cfg['mode'] === 'roles' && $cfg['role_ids'] !== []) {
                $placeholders = implode(',', array_fill(0, count($cfg['role_ids']), '?'));
                $stmt = $pdo->prepare(
                    "SELECT DISTINCT ur.user_id FROM admin_user_roles ur
                     INNER JOIN admin_users u ON u.id = ur.user_id AND u.is_active = 1
                     WHERE ur.role_id IN ({$placeholders})"
                );
                $stmt->execute($cfg['role_ids']);

                return self::filterAdminsWithReceivePermission(
                    $pdo,
                    self::filterActiveAdmins(
                        $pdo,
                        array_map(static fn ($v) => (int) $v, $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [])
                    )
                );
            }
            $perms = $cfg['permission_slugs'];
            if ($cfg['mode'] === 'all_receive_permission') {
                $perms = ['push.admin.receive'];
            }
            if ($perms === []) {
                return [];
            }
            $placeholders = implode(',', array_fill(0, count($perms), '?'));
            $stmt = $pdo->prepare(
                "SELECT DISTINCT u.id FROM admin_users u
                 INNER JOIN admin_user_roles ur ON ur.user_id = u.id
                 INNER JOIN admin_role_permissions rp ON rp.role_id = ur.role_id
                 INNER JOIN admin_permissions p ON p.id = rp.permission_id
                 WHERE u.is_active = 1 AND p.slug IN ({$placeholders})"
            );
            $stmt->execute($perms);
            $ids = array_map(static fn ($v) => (int) $v, $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

            return self::filterAdminsWithReceivePermission($pdo, self::filterActiveAdmins($pdo, $ids));
        } catch (Throwable $e) {
            error_log('PushAdminRecipients::eligibleAdminUserIds');

            return [];
        }
    }

    /**
     * @param list<int> $adminUserIds
     * @return list<array<string, mixed>>
     */
    public static function activeDevicesForAdmins(array $adminUserIds): array
    {
        $adminUserIds = array_values(array_unique(array_filter(array_map('intval', $adminUserIds))));
        if ($adminUserIds === [] || !PushSchema::tableReady('device_push_registrations')) {
            return [];
        }
        $active = FirebaseProjectManager::activeProject(false);
        if ($active === null) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($adminUserIds), '?'));
        try {
            Install::ensureConnection();
            $params = array_merge($adminUserIds, [(int) $active['id'], 'active']);
            $stmt = Database::pdo()->prepare(
                "SELECT d.id, d.admin_user_id, d.platform, d.fcm_token, d.target_type, d.permission_status
                 FROM device_push_registrations d
                 WHERE d.admin_user_id IN ({$placeholders})
                   AND d.firebase_project_id = ?
                   AND d.status = ?
                   AND d.customer_id IS NULL"
            );
            $stmt->execute($params);

            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * @param PDO $pdo
     * @param list<int> $ids
     * @return list<int>
     */
    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function filterAdminsWithReceivePermission(PDO $pdo, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "SELECT DISTINCT u.id FROM admin_users u
             INNER JOIN admin_user_roles ur ON ur.user_id = u.id
             INNER JOIN admin_role_permissions rp ON rp.role_id = ur.role_id
             INNER JOIN admin_permissions p ON p.id = rp.permission_id
             WHERE u.is_active = 1 AND p.slug = 'push.admin.receive' AND u.id IN ({$placeholders})"
        );
        $stmt->execute($ids);

        return array_map(static fn ($v) => (int) $v, $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function filterActiveAdmins(PDO $pdo, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT id FROM admin_users WHERE is_active = 1 AND id IN ({$placeholders})");
        $stmt->execute($ids);

        return array_map(static fn ($v) => (int) $v, $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

}