<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine — Phase 1.
 * Raw materials (purchased ingredients/items) with current purchase rate
 * and append-only rate history. Rates feed future cost-based pricing phases;
 * they never touch product selling prices directly.
 */
final class RawMaterialRepository
{
    /** Purchase units offered in the admin form (unit => label). */
    public const PURCHASE_UNITS = [
        'kg' => 'Kilogram (kg)',
        'g' => 'Gram (g)',
        'litre' => 'Litre (L)',
        'ml' => 'Millilitre (ml)',
        'piece' => 'Piece',
    ];

    public const RATE_MAX = 999999999.99;

    /** @return array<string, string> */
    public static function units(): array
    {
        return self::PURCHASE_UNITS;
    }

    public static function isValidUnit(string $unit): bool
    {
        return isset(self::PURCHASE_UNITS[$unit]);
    }

    public static function unitLabel(string $unit): string
    {
        return self::PURCHASE_UNITS[$unit] ?? $unit;
    }

    /** Normalized uniqueness key for names (lowercase, collapsed whitespace). */
    public static function nameKey(string $name): string
    {
        $key = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);

        return function_exists('mb_strtolower') ? mb_strtolower($key, 'UTF-8') : strtolower($key);
    }

    /** Uppercase code; letters, digits, hyphen and underscore only. */
    public static function normalizeCode(string $code): string
    {
        $code = strtoupper(trim($code));
        $code = preg_replace('/[^A-Z0-9\-_]+/', '', str_replace(' ', '-', $code)) ?? '';

        return substr($code, 0, 64);
    }

    /** Suggested unique code derived from the material name (e.g. "Red Onion" -> RED-ONION). */
    public static function codeFromName(string $name, ?int $excludeId = null): string
    {
        $base = self::normalizeCode($name);
        if ($base === '') {
            $base = 'RM';
        }
        $candidate = $base;
        $i = 2;
        while (self::codeTaken($candidate, $excludeId) && $i < 1000) {
            $candidate = substr($base, 0, 60) . '-' . $i;
            $i++;
        }

        return $candidate;
    }

    public static function codeTaken(string $code, ?int $excludeId = null): bool
    {
        Install::ensureConnection();
        $sql = 'SELECT COUNT(*) FROM raw_materials WHERE code = ?';
        $params = [$code];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn() > 0;
    }

    public static function nameTaken(string $nameKey, ?int $excludeId = null): bool
    {
        Install::ensureConnection();
        $sql = 'SELECT COUNT(*) FROM raw_materials WHERE name_key = ?';
        $params = [$nameKey];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn() > 0;
    }

    public static function find(int $id): ?array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT * FROM raw_materials WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Every raw material (active and inactive) for select dropdowns —
     * Phase 2 ingredient mapping needs inactive materials visible so that
     * existing mappings can still be displayed and removed.
     * @return array<int, array<string, mixed>>
     */
    public static function listAll(): array
    {
        if (!Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->query(
            'SELECT id, name, code, purchase_unit, purchase_rate, is_active
             FROM raw_materials ORDER BY name ASC, id ASC'
        );

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param string|null $status 'active' | 'inactive' | null
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function searchForAdmin(
        string $query,
        ?string $status,
        int $page,
        int $perPage,
        string $sortColumn = 'name',
        string $sortDirection = 'asc'
    ): array {
        if (!Install::isSchemaReady()) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $where = ['1=1'];
        $params = [];
        $q = trim($query);
        if ($q !== '') {
            $like = '%' . AdminServerList::escapeLike($q) . '%';
            $where[] = '(rm.name LIKE ? OR rm.code LIKE ?)';
            $params[] = $like;
            $params[] = $like;
        }
        if ($status === 'active') {
            $where[] = 'rm.is_active = 1';
        } elseif ($status === 'inactive') {
            $where[] = 'rm.is_active = 0';
        }
        $whereSql = implode(' AND ', $where);
        $sortMap = [
            'name' => 'rm.name',
            'code' => 'rm.code',
            'purchase_rate' => 'rm.purchase_rate',
            'updated_at' => 'rm.updated_at',
            'is_active' => 'rm.is_active',
        ];
        $orderSql = AdminServerList::orderBySql($sortColumn, $sortDirection, $sortMap, 'name');
        $from = ' FROM raw_materials rm WHERE ' . $whereSql;
        $countStmt = $pdo->prepare('SELECT COUNT(*)' . $from);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;
        $stmt = $pdo->prepare(
            'SELECT rm.*' . $from . ' ORDER BY ' . $orderSql . ', rm.id ASC LIMIT ? OFFSET ?'
        );
        $i = 1;
        foreach ($params as $p) {
            $stmt->bindValue($i++, $p);
        }
        $stmt->bindValue($i++, $perPage, PDO::PARAM_INT);
        $stmt->bindValue($i, $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * @param array<string, mixed> $input name, code, purchase_unit, purchase_rate, is_active
     * @return array{ok: bool, id?: int, errors?: array<string, string>, message?: string}
     */
    public static function save(?int $id, array $input): array
    {
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        if ($name === '') {
            $errors['name'] = 'Raw material name is required.';
        } elseif (mb_strlen($name) > 191) {
            $errors['name'] = 'Name is too long (maximum 191 characters).';
        }

        $code = self::normalizeCode((string) ($input['code'] ?? ''));
        if ($code === '' && $id === null && $name !== '') {
            $code = self::codeFromName($name);
        }
        if ($code === '') {
            $errors['code'] = 'Raw material code is required.';
        } elseif (!preg_match('/^[A-Z0-9][A-Z0-9\-_]{0,63}$/', $code)) {
            $errors['code'] = 'Use letters, numbers, hyphens and underscores only.';
        }

        $unit = strtolower(trim((string) ($input['purchase_unit'] ?? '')));
        if (!self::isValidUnit($unit)) {
            $errors['purchase_unit'] = 'Select a valid purchase unit.';
        }

        $rateRaw = trim((string) ($input['purchase_rate'] ?? ''));
        $rate = null;
        if ($rateRaw === '') {
            $errors['purchase_rate'] = 'Purchase rate is required.';
        } elseif (!is_numeric($rateRaw)) {
            $errors['purchase_rate'] = 'Enter a valid rate (numbers only).';
        } else {
            $rate = round((float) $rateRaw, 2);
            if ($rate < 0) {
                $errors['purchase_rate'] = 'Rate cannot be negative.';
            } elseif ($rate > self::RATE_MAX) {
                $errors['purchase_rate'] = 'Rate is too large.';
            }
        }

        $isActive = !empty($input['is_active']) ? 1 : 0;
        $existing = $id !== null ? self::find($id) : null;
        if ($id !== null && $existing === null) {
            return ['ok' => false, 'message' => 'Raw material not found.'];
        }

        $nameKey = self::nameKey($name);
        if ($name !== '' && self::nameTaken($nameKey, $id)) {
            $errors['name'] = 'A raw material with this name already exists.';
        }
        if ($code !== '' && self::codeTaken($code, $id)) {
            $errors['code'] = 'This code is already in use.';
        }
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        $adminId = AdminAuth::id();
        Install::ensureConnection();
        $pdo = Database::pdo();

        try {
            PricingWriteLock::acquire($pdo);

            return Database::transaction(static function () use (
                $id, $existing, $name, $nameKey, $code, $unit, $rate, $isActive, $adminId, $pdo, $input
            ): array {
                if ($id === null) {
                    $pdo->prepare(
                        'INSERT INTO raw_materials (name, name_key, code, purchase_unit, purchase_rate, is_active, created_by, updated_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([$name, $nameKey, $code, $unit, $rate, $isActive, $adminId, $adminId]);
                    $newId = (int) $pdo->lastInsertId();
                    $pdo->prepare(
                        'INSERT INTO raw_material_rates (raw_material_id, previous_rate, new_rate, purchase_unit, note, admin_user_id)
                         VALUES (?, NULL, ?, ?, ?, ?)'
                    )->execute([$newId, $rate, $unit, 'Initial rate', $adminId]);
                    AuditLog::write('raw_material.create', 'raw_material', (string) $newId, ['code' => $code]);

                    return ['ok' => true, 'id' => $newId];
                }

                $pdo->prepare(
                    'UPDATE raw_materials SET name = ?, name_key = ?, code = ?, purchase_unit = ?, purchase_rate = ?,
                     is_active = ?, updated_by = ?, updated_at = NOW() WHERE id = ?'
                )->execute([$name, $nameKey, $code, $unit, $rate, $isActive, $adminId, $id]);

                $oldRate = (float) ($existing['purchase_rate'] ?? 0);
                $oldUnit = (string) ($existing['purchase_unit'] ?? '');
                $pricingInputsChanged = false;
                if (abs($oldRate - $rate) > 0.000001 || $oldUnit !== $unit) {
                    // Phase 5: bulk/CSV workflows pass origin metadata; defaults
                    // keep the original single-material edit behavior unchanged.
                    $rateSourceRaw = (string) ($input['rate_source'] ?? 'manual');
                    $rateSource = in_array($rateSourceRaw, ['manual', 'csv'], true) ? $rateSourceRaw : 'manual';
                    $rateImportId = isset($input['rate_import_id']) && (int) $input['rate_import_id'] > 0
                        ? (int) $input['rate_import_id'] : null;
                    $rateNote = trim((string) ($input['rate_note'] ?? '')) !== ''
                        ? mb_substr(trim((string) $input['rate_note']), 0, 255) : 'Rate updated';
                    $pdo->prepare(
                        'INSERT INTO raw_material_rates (raw_material_id, previous_rate, new_rate, purchase_unit, note, source, import_id, admin_user_id)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([$id, $oldRate, $rate, $unit, $rateNote, $rateSource, $rateImportId, $adminId]);
                    $pricingInputsChanged = true;
                }
                if ((int) ($existing['is_active'] ?? 0) !== $isActive) {
                    $pricingInputsChanged = true;
                }
                // Phase 4: price calculations depending on this material are now
                // outdated — mark open suggestions before anyone can publish them.
                if ($pricingInputsChanged && class_exists('PricingReview')) {
                    PricingReview::markAffectedByMaterial($id);
                }
                AuditLog::write('raw_material.update', 'raw_material', (string) $id, ['code' => $code]);

                return ['ok' => true, 'id' => $id];
            });
        } catch (Throwable $e) {
            error_log('RawMaterialRepository::save: ' . $e->getMessage());
            if (str_contains($e->getMessage(), 'uq_raw_materials_code')) {
                return ['ok' => false, 'errors' => ['code' => 'This code is already in use.']];
            }
            if (str_contains($e->getMessage(), 'uq_raw_materials_name_key')) {
                return ['ok' => false, 'errors' => ['name' => 'A raw material with this name already exists.']];
            }

            return ['ok' => false, 'message' => 'Could not save raw material.'];
        } finally {
            PricingWriteLock::release($pdo);
        }
    }

    /**
     * Atomically create multiple raw materials in one transaction.
     * Every row is validated by the same save() logic used for individual
     * creation — if any row is invalid, nothing is written at all.
     * In-batch duplicate names are detected because validation queries see
     * the uncommitted inserts of earlier rows inside the outer transaction.
     *
     * @param list<array<string, mixed>> $rows each: name, purchase_unit, purchase_rate
     * @return array{ok: bool, created?: int, errors?: array<string, string>, message?: string}
     */
    public static function saveBulk(array $rows): array
    {
        if (!Permission::can('pricing.manage')) {
            return ['ok' => false, 'message' => 'You do not have permission to manage raw materials.'];
        }
        // Drop fully blank rows up front.
        $clean = [];
        foreach ($rows as $i => $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $unit = trim((string) ($row['purchase_unit'] ?? ''));
            $rate = trim((string) ($row['purchase_rate'] ?? ''));
            if ($name === '' && $unit === '' && $rate === '') {
                continue;
            }
            $clean[] = ['index' => $i, 'name' => $name, 'purchase_unit' => $unit, 'purchase_rate' => $rate, 'is_active' => 1];
        }
        if ($clean === []) {
            return ['ok' => false, 'errors' => ['form' => 'Add at least one ingredient with a name, unit and rate.']];
        }
        if (count($clean) > 50) {
            return ['ok' => false, 'errors' => ['form' => 'Add at most 50 ingredients at a time.']];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        PricingWriteLock::acquire($pdo);
        $ownTx = !$pdo->inTransaction();
        try {
            if ($ownTx) {
                $pdo->beginTransaction();
            }
            $errors = [];
            $created = 0;
            foreach ($clean as $pos => $row) {
                $label = 'Ingredient ' . ($pos + 1);
                $res = self::save(null, [
                    'name' => $row['name'],
                    'purchase_unit' => $row['purchase_unit'],
                    'purchase_rate' => $row['purchase_rate'],
                    'is_active' => $row['is_active'],
                    'rate_source' => 'manual',
                    'rate_note' => 'Initial rate',
                ]);
                if (empty($res['ok'])) {
                    foreach ((array) ($res['errors'] ?? []) as $field => $msg) {
                        $errors['row_' . $row['index'] . '_' . $field] = $label . ': ' . $msg;
                    }
                    if (isset($res['message']) && (array) ($res['errors'] ?? []) === []) {
                        $errors['row_' . $row['index']] = $label . ': ' . (string) $res['message'];
                    }
                    break;
                }
                $created++;
            }
            if ($errors !== []) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return ['ok' => false, 'errors' => $errors];
            }
            if ($ownTx) {
                $pdo->commit();
            }
            AuditLog::write('raw_material.bulk_create', 'raw_material', '', ['count' => $created]);
            return ['ok' => true, 'created' => $created];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('RawMaterialRepository::saveBulk: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Could not save the ingredients — nothing was added.'];
        } finally {
            PricingWriteLock::release($pdo);
        }
    }

    /** @return array{ok: bool, message: string} */
    public static function setActive(int $id, bool $active): array
    {
        $row = self::find($id);
        if ($row === null) {
            return ['ok' => false, 'message' => 'Raw material not found.'];
        }
        if ((int) $row['is_active'] === ($active ? 1 : 0)) {
            return ['ok' => true, 'message' => 'No change needed.'];
        }
        try {
            Database::pdo()->prepare(
                'UPDATE raw_materials SET is_active = ?, updated_by = ?, updated_at = NOW() WHERE id = ?'
            )->execute([$active ? 1 : 0, AdminAuth::id(), $id]);
            AuditLog::write(
                $active ? 'raw_material.activate' : 'raw_material.deactivate',
                'raw_material',
                (string) $id,
                ['code' => (string) $row['code']]
            );
            if (class_exists('PricingReview')) {
                PricingReview::markAffectedByMaterial($id);
            }

            return ['ok' => true, 'message' => $active ? 'Raw material activated.' : 'Raw material deactivated.'];
        } catch (Throwable $e) {
            error_log('RawMaterialRepository::setActive: ' . $e->getMessage());

            return ['ok' => false, 'message' => 'Could not update status.'];
        }
    }

    /** Purchase rate history (newest first). @return list<array<string, mixed>> */
    public static function rateHistory(int $materialId, int $limit = 25): array
    {
        if ($materialId <= 0) {
            return [];
        }
        Install::ensureConnection();
        $limit = max(1, min(100, $limit));
        $stmt = Database::pdo()->prepare(
            'SELECT r.*, u.name AS admin_name
             FROM raw_material_rates r
             LEFT JOIN admin_users u ON u.id = r.admin_user_id
             WHERE r.raw_material_id = ?
             ORDER BY r.created_at DESC, r.id DESC
             LIMIT ' . $limit
        );
        $stmt->execute([$materialId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
