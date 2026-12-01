<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine — Phase 5.
 *
 * Daily purchase rate operations: manual bulk updates, combined CSV
 * export/import with validation + preview, and affected-product calculation.
 *
 * This service NEVER writes rates itself outside RawMaterialRepository::save —
 * rate validation, rate history rows, outdated-suggestion marking and audit
 * entries all stay in one place. Database::transaction() is nesting-safe, so
 * the per-material save participates in the batch transaction here.
 */
final class PricingRateUpdates
{
    public const MAX_ROWS = 500;
    public const MAX_FILE_BYTES = 524288; // 512 KiB — rates CSVs are tiny
    public const PREVIEW_TTL = 1800;      // 30 minutes to confirm an import preview
    public const REQUIRED_HEADERS = ['raw_material_code', 'raw_material_name', 'purchase_unit', 'current_rate', 'new_rate'];

    /* ---------------------------------------------------- validation */

    /**
     * Mirror of RawMaterialRepository::save rate rules so bulk rows can be
     * validated before any write begins.
     * @return array{rate: float|null, error: string|null}
     */
    public static function validateRateValue(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '' || !is_numeric($raw)) {
            return ['rate' => null, 'error' => 'Enter a valid rate (numbers only).'];
        }
        $rate = round((float) $raw, 2);
        if ($rate < 0) {
            return ['rate' => null, 'error' => 'Rate cannot be negative.'];
        }
        if ($rate > RawMaterialRepository::RATE_MAX) {
            return ['rate' => null, 'error' => 'Rate is too large.'];
        }

        return ['rate' => $rate, 'error' => null];
    }

    /* ------------------------------------------------- manual bulk save */

    /**
     * Save several changed rates atomically.
     *
     * @param array<int, float> $rates         material_id => new rate (already validated)
     * @param array<int, float> $expectedRates material_id => rate shown to the admin (stale protection)
     * @return array{ok: bool, updated: int, errors: array<int, string>, conflicts: array<int, string>, material_ids: list<int>}
     */
    public static function bulkSave(array $rates, array $expectedRates, int $adminId, string $source = 'manual', ?int $importId = null, string $note = ''): array
    {
        $out = ['ok' => false, 'updated' => 0, 'errors' => [], 'conflicts' => [], 'material_ids' => []];
        if (!Permission::canModule('pricing')) {
            $out['errors'][] = 'You do not have permission to update purchase rates.';

            return $out;
        }
        if ($rates === [] || !Install::isSchemaReady()) {
            $out['errors'][] = 'No rates to save.';

            return $out;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();

        // Owns the transaction only when not nested inside a larger one
        // (CSV import wraps the rate writes + import log atomically).
        $ownTx = !$pdo->inTransaction();
        try {
            PricingWriteLock::acquire($pdo);
        } catch (RuntimeException $e) {
            $out['errors'][] = $e->getMessage();

            return $out;
        }
        try {
            if ($ownTx) {
                $pdo->beginTransaction();
            }
            // Pass 1 — lock every material and validate BEFORE writing anything,
            // so a conflict or error aborts cleanly even inside an outer transaction.
            $conflicts = [];
            $errors = [];
            $plan = [];
            foreach ($rates as $materialId => $newRate) {
                $materialId = (int) $materialId;
                // Lock the material row — a concurrent admin update serializes here.
                $stmt = $pdo->prepare('SELECT * FROM raw_materials WHERE id = ? FOR UPDATE');
                $stmt->execute([$materialId]);
                $material = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$material) {
                    $errors[] = "Material #{$materialId}: no longer exists.";
                    continue;
                }
                $label = (string) $material['name'];
                $liveRate = round((float) $material['purchase_rate'], 2);
                $expected = isset($expectedRates[$materialId]) ? round((float) $expectedRates[$materialId], 2) : null;
                if ($expected !== null && abs($liveRate - $expected) > 0.000001) {
                    $conflicts[] = sprintf(
                        '%s: rate has changed since you loaded it (expected ₹%s, now ₹%s).',
                        $label,
                        number_format($expected, 2),
                        number_format($liveRate, 2)
                    );
                    continue;
                }
                if (abs($liveRate - (float) $newRate) <= 0.000001) {
                    continue; // unchanged — nothing to write
                }
                $plan[] = [$material, (float) $newRate];
            }

            if ($conflicts !== [] || $errors !== []) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $out['conflicts'] = $conflicts;
                $out['errors'] = $errors;

                return $out;
            }

            // Pass 2 — every row validated and locked; write them all.
            $updatedIds = [];
            foreach ($plan as [$material, $newRate]) {
                $materialId = (int) $material['id'];
                $save = RawMaterialRepository::save($materialId, [
                    'name' => (string) $material['name'],
                    'code' => (string) $material['code'],
                    'purchase_unit' => (string) $material['purchase_unit'],
                    'purchase_rate' => number_format($newRate, 2, '.', ''),
                    'is_active' => (int) $material['is_active'],
                    'rate_source' => $source,
                    'rate_import_id' => $importId,
                    'rate_note' => $note !== '' ? $note : ($source === 'csv' ? 'CSV import' : 'Daily rate update'),
                ]);
                if (empty($save['ok'])) {
                    throw new RuntimeException(
                        (string) $material['name'] . ': ' . implode(' ', $save['errors'] ?? ['save failed'])
                    );
                }
                $updatedIds[] = $materialId;
            }

            if ($ownTx) {
                $pdo->commit();
            }
            $out['ok'] = true;
            $out['updated'] = count($updatedIds);
            $out['material_ids'] = $updatedIds;

            return $out;
        } catch (Throwable $e) {
            if ($pdo->inTransaction() && $ownTx) {
                $pdo->rollBack();
            }
            error_log('PricingRateUpdates::bulkSave: ' . $e->getMessage());
            $out['errors'][] = 'Bulk rate update failed — nothing was saved.';
            if (!$ownTx && $pdo->inTransaction()) {
                // Nested inside an outer transaction: partial writes cannot be
                // rolled back here — the caller must roll back the whole unit.
                throw $e;
            }

            return $out;
        } finally {
            PricingWriteLock::release($pdo);
        }
    }

    /* ------------------------------------------------------- CSV export */

    /**
     * Combined rates CSV — admin fills only the new_rate column.
     * @param array<int, array<string, mixed>> $materials
     */
    public static function streamExport(array $materials): void
    {
        ReportCsvExport::streamDownload(
            'veggie-tokri-purchase-rates-' . date('Y-m-d') . '.csv',
            self::REQUIRED_HEADERS,
            self::exportRows($materials)
        );
    }

    /**
     * Row generator for the combined purchase-rate CSV (split out so the
     * export content can be tested without streaming headers).
     * @param list<array<string, mixed>> $materials
     * @return list<list<string>>
     */
    public static function exportRows(array $materials): array
    {
        $rows = [];
        foreach ($materials as $m) {
            $rows[] = [
                (string) $m['code'],
                (string) $m['name'],
                (string) $m['purchase_unit'],
                number_format((float) $m['purchase_rate'], 2, '.', ''),
                '',
            ];
        }
        return $rows;
    }

    /* ------------------------------------------------------- CSV import */

    /**
     * Parse an uploaded CSV file. Uses fgetcsv — quoted values, standard
     * line endings and UTF-8 BOM are handled correctly.
     * @return array{ok: bool, rows?: list<array<string, string>>, error?: string}
     */
    public static function parseCsvFile(string $path): array
    {
        if (!is_file($path) || filesize($path) === 0) {
            return ['ok' => false, 'error' => 'The uploaded file is empty.'];
        }
        if ((int) filesize($path) > self::MAX_FILE_BYTES) {
            return ['ok' => false, 'error' => 'The file is too large (maximum 512 KB).'];
        }
        $fh = fopen($path, 'r');
        if ($fh === false) {
            return ['ok' => false, 'error' => 'Could not read the uploaded file.'];
        }
        $rows = [];
        $headers = null;
        $line = 0;
        try {
            while (($data = fgetcsv($fh, 0, ',', '"', '')) !== false) {
                $line++;
                if ($line === 1 && isset($data[0])) {
                    // Strip UTF-8 BOM from the first cell.
                    $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $data[0]);
                }
                if ($data === [null] || $data === []) {
                    continue;
                }
                if ($headers === null) {
                    $headers = array_map(static fn ($h): string => strtolower(trim((string) $h)), $data);
                    $missing = array_diff(self::REQUIRED_HEADERS, $headers);
                    if ($missing !== []) {
                        return ['ok' => false, 'error' => 'Missing required column(s): ' . implode(', ', $missing) . '. Use the exported CSV as the template.'];
                    }
                    continue;
                }
                $row = [];
                foreach ($headers as $i => $h) {
                    $row[$h] = trim((string) ($data[$i] ?? ''));
                }
                if (implode('', $row) === '') {
                    continue; // fully blank line
                }
                $row['_line'] = (string) $line;
                $rows[] = $row;
                if (count($rows) > self::MAX_ROWS) {
                    return ['ok' => false, 'error' => 'Too many rows (maximum ' . self::MAX_ROWS . ').'];
                }
            }
        } finally {
            fclose($fh);
        }
        if ($headers === null) {
            return ['ok' => false, 'error' => 'The file has no header row.'];
        }
        if ($rows === []) {
            return ['ok' => false, 'error' => 'The file contains no data rows.'];
        }

        return ['ok' => true, 'rows' => $rows];
    }

    /**
     * Validate parsed CSV rows against the live database. No writes happen here.
     *
     * @param list<array<string, string>> $rows
     * @return array{rows: list<array<string, mixed>>, counts: array<string, int>, blocked: bool}
     */
    public static function validateImportRows(array $rows): array
    {
        Install::ensureConnection();
        $pdo = Database::pdo();
        $materialsByCode = [];
        foreach (RawMaterialRepository::listAll() as $m) {
            $materialsByCode[strtoupper((string) $m['code'])] = $m;
        }

        $out = [];
        $counts = ['total' => 0, 'changed' => 0, 'unchanged' => 0, 'blank' => 0, 'invalid' => 0, 'stale' => 0];
        $seenCodes = [];
        foreach ($rows as $row) {
            $counts['total']++;
            $code = strtoupper(trim((string) ($row['raw_material_code'] ?? '')));
            $newRaw = trim((string) ($row['new_rate'] ?? ''));
            $item = [
                'line' => (int) ($row['_line'] ?? 0),
                'code' => $code,
                'name' => (string) ($row['raw_material_name'] ?? ''),
                'unit' => (string) ($row['purchase_unit'] ?? ''),
                'current_rate' => null,
                'imported_rate' => null,
                'material_id' => null,
                'status' => 'invalid',
                'reason' => '',
            ];

            if ($newRaw === '') {
                $item['status'] = 'blank';
                $item['reason'] = 'No new rate — row skipped.';
                $counts['blank']++;
                $out[] = $item;
                continue;
            }
            if ($code === '') {
                $item['reason'] = 'Missing raw material code.';
                $counts['invalid']++;
                $out[] = $item;
                continue;
            }
            if (isset($seenCodes[$code])) {
                $item['reason'] = 'Duplicate raw material code (first occurrence on line ' . $seenCodes[$code] . ').';
                $counts['invalid']++;
                $out[] = $item;
                continue;
            }
            $seenCodes[$code] = (int) ($row['_line'] ?? 0);
            $material = $materialsByCode[$code] ?? null;
            if ($material === null) {
                $item['reason'] = 'Unknown raw material code. Materials are never created from CSV.';
                $counts['invalid']++;
                $out[] = $item;
                continue;
            }
            $item['material_id'] = (int) $material['id'];
            $item['name'] = (string) $material['name'];
            $item['current_rate'] = (float) $material['purchase_rate'];
            if ((int) $material['is_active'] !== 1) {
                $item['reason'] = 'Raw material is inactive — reactivate it in Raw Materials first.';
                $counts['invalid']++;
                $out[] = $item;
                continue;
            }
            if (strtolower(trim((string) ($row['purchase_unit'] ?? ''))) !== strtolower((string) $material['purchase_unit'])) {
                $item['reason'] = 'Purchase unit does not match (' . (string) $material['purchase_unit'] . ' expected).';
                $counts['invalid']++;
                $out[] = $item;
                continue;
            }
            // Stale export detection: the file's current_rate must match the live rate.
            $fileCurrent = trim((string) ($row['current_rate'] ?? ''));
            if ($fileCurrent !== '' && is_numeric($fileCurrent)
                && abs(round((float) $fileCurrent, 2) - round((float) $material['purchase_rate'], 2)) > 0.000001) {
                $item['status'] = 'stale';
                $item['reason'] = 'Rate has changed since this CSV was exported (now ₹' . number_format((float) $material['purchase_rate'], 2) . ').';
                $counts['stale']++;
                $out[] = $item;
                continue;
            }
            $validated = self::validateRateValue($newRaw);
            if ($validated['error'] !== null) {
                $item['reason'] = 'Invalid purchase rate: ' . $validated['error'];
                $counts['invalid']++;
                $out[] = $item;
                continue;
            }
            $newRate = (float) $validated['rate'];
            $item['imported_rate'] = $newRate;
            if (abs($newRate - round((float) $material['purchase_rate'], 2)) <= 0.000001) {
                $item['status'] = 'unchanged';
                $item['reason'] = 'Same as the current rate — no change.';
                $counts['unchanged']++;
                $out[] = $item;
                continue;
            }
            $item['status'] = 'changed';
            $item['reason'] = '';
            $counts['changed']++;
            $out[] = $item;
        }
        // Default policy: any invalid or stale row blocks the whole import.
        $blocked = $counts['invalid'] > 0 || $counts['stale'] > 0;

        return ['rows' => $out, 'counts' => $counts, 'blocked' => $blocked];
    }

    /** Store a validated preview server-side; returns the opaque token. */
    public static function storePreview(array $preview, string $filename): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $token = bin2hex(random_bytes(16));
        if (!isset($_SESSION['pricing_rate_imports']) || !is_array($_SESSION['pricing_rate_imports'])) {
            $_SESSION['pricing_rate_imports'] = [];
        }
        // Keep at most 5 previews; drop the oldest.
        if (count($_SESSION['pricing_rate_imports']) >= 5) {
            $_SESSION['pricing_rate_imports'] = array_slice($_SESSION['pricing_rate_imports'], -4, null, true);
        }
        $_SESSION['pricing_rate_imports'][$token] = [
            'preview' => $preview,
            'filename' => mb_substr($filename, 0, 191),
            'created' => time(),
        ];

        return $token;
    }

    /** @return array<string, mixed>|null */
    public static function loadPreview(string $token): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $entry = $_SESSION['pricing_rate_imports'][$token] ?? null;
        if (!is_array($entry) || (time() - (int) ($entry['created'] ?? 0)) > self::PREVIEW_TTL) {
            return null;
        }

        return $entry;
    }

    public static function dropPreview(string $token): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        unset($_SESSION['pricing_rate_imports'][$token]);
    }

    /**
     * Confirm a preview: revalidate every row against the live database, then
     * commit atomically — import log row + rate updates in one transaction.
     * Revalidation means a second confirm of the same token finds the rates
     * unchanged and reports zero changes (duplicate submissions cannot
     * double-apply anything).
     *
     * @return array{ok: bool, message: string, updated?: int, import_id?: int, material_ids?: list<int>, errors?: list<string>}
     */
    public static function commitImport(array $previewRows, string $filename, int $adminId): array
    {
        if (!Permission::canModule('pricing')) {
            return ['ok' => false, 'message' => 'You do not have permission to import rates.'];
        }
        // Rebuild the validation against live data — never trust the preview snapshot.
        $freshRows = [];
        foreach ($previewRows as $row) {
            $freshRows[] = [
                '_line' => (string) ($row['line'] ?? ''),
                'raw_material_code' => (string) ($row['code'] ?? ''),
                'raw_material_name' => (string) ($row['name'] ?? ''),
                'purchase_unit' => (string) ($row['unit'] ?? ''),
                'current_rate' => $row['current_rate'] !== null ? number_format((float) $row['current_rate'], 2, '.', '') : '',
                'new_rate' => $row['imported_rate'] !== null ? number_format((float) $row['imported_rate'], 2, '.', '') : '',
            ];
        }
        // Rows that were blank in the original file stay blank — they carry no rate.
        foreach ($freshRows as $i => $fr) {
            if (($previewRows[$i]['status'] ?? '') === 'blank') {
                $freshRows[$i]['new_rate'] = '';
            }
        }
        $fresh = self::validateImportRows($freshRows);
        $counts = $fresh['counts'];
        if ($fresh['blocked']) {
            return [
                'ok' => false,
                'message' => 'Import blocked — validation errors or stale rates were found on revalidation. Export a fresh CSV and try again.',
                'errors' => array_values(array_filter(array_map(static fn ($r): string => (string) ($r['reason'] ?? ''), $fresh['rows']))),
            ];
        }
        $rates = [];
        $expected = [];
        foreach ($fresh['rows'] as $row) {
            if ($row['status'] !== 'changed') {
                continue;
            }
            $rates[(int) $row['material_id']] = (float) $row['imported_rate'];
            $expected[(int) $row['material_id']] = (float) $row['current_rate'];
        }

        Install::ensureConnection();
        $pdo = Database::pdo();
        try {
            $pdo->beginTransaction();
            $pdo->prepare(
                'INSERT INTO pricing_imports (filename, admin_user_id, total_rows, changed_rows, unchanged_rows, blank_rows, invalid_rows, status)
                 VALUES (?, ?, ?, ?, ?, ?, 0, ?)'
            )->execute([
                mb_substr($filename, 0, 191),
                $adminId,
                $counts['total'],
                $counts['changed'],
                $counts['unchanged'] + $counts['blank'],
                $counts['blank'],
                'completed',
            ]);
            $importId = (int) $pdo->lastInsertId();
            // bulkSave participates in this outer transaction (nesting-aware).
            $save = self::bulkSave($rates, $expected, $adminId, 'csv', $importId, 'CSV import');
            if (empty($save['ok']) && $rates !== []) {
                throw new RuntimeException('Rate save failed: ' . implode(' ', array_merge($save['errors'], $save['conflicts'])));
            }
            AuditLog::write('pricing.rates_imported', 'pricing_imports', (string) $importId, [
                'filename' => $filename,
                'changed' => $counts['changed'],
                'total' => $counts['total'],
            ], $adminId);
            $pdo->commit();

            return [
                'ok' => true,
                'message' => $counts['changed'] . ' rate' . ($counts['changed'] === 1 ? '' : 's') . ' imported.',
                'updated' => $counts['changed'],
                'import_id' => $importId,
                'material_ids' => $save['material_ids'] ?? [],
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('PricingRateUpdates::commitImport: ' . $e->getMessage());

            return ['ok' => false, 'message' => 'Import failed — nothing was saved. ' . $e->getMessage()];
        }
    }

    /* ------------------------------------------- affected product calc */

    /**
     * Distinct product ids using any of the given materials.
     * @param array<int, int> $materialIds
     * @return list<int>
     */
    public static function affectedProductIds(array $materialIds): array
    {
        $materialIds = array_values(array_unique(array_filter(array_map('intval', $materialIds), static fn (int $i): bool => $i > 0)));
        if ($materialIds === [] || !Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $in = implode(',', array_fill(0, count($materialIds), '?'));
        $stmt = Database::pdo()->prepare(
            "SELECT DISTINCT product_id FROM product_ingredients WHERE raw_material_id IN ({$in}) ORDER BY product_id"
        );
        $stmt->execute($materialIds);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * Calculate every affected product exactly once through the shared
     * PricingReview persistence — decisions are preserved when inputs are
     * unchanged and outdated reviewed rows are marked by the same logic.
     *
     * @param array<int, int> $materialIds
     * @return array{products: int, variants: int, errors: int, product_ids: list<int>}
     */
    public static function calculateAffected(array $materialIds, int $adminId): array
    {
        $productIds = self::affectedProductIds($materialIds);
        $variants = 0;
        $errors = 0;
        foreach ($productIds as $pid) {
            $r = PricingReview::calculateProduct($pid, $adminId);
            $variants += (int) ($r['calc']['summary']['variants'] ?? 0);
            $errors += (int) ($r['calc']['summary']['errors'] ?? 0);
        }

        return ['products' => count($productIds), 'variants' => $variants, 'errors' => $errors, 'product_ids' => $productIds];
    }

    /* ------------------------------------------------ history queries */

    /**
     * Paginated purchase rate history with filters.
     *
     * @param array<string, mixed> $f keys: material, source, from, to, admin, page, per_page
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public static function rateHistory(array $f): array
    {
        if (!Install::isSchemaReady()) {
            return ['rows' => [], 'total' => 0];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $where = ['1=1'];
        $params = [];
        if (!empty($f['material'])) {
            $where[] = 'rr.raw_material_id = ?';
            $params[] = (int) $f['material'];
        }
        if (!empty($f['source']) && in_array($f['source'], ['manual', 'csv'], true)) {
            $where[] = 'rr.source = ?';
            $params[] = (string) $f['source'];
        }
        if (!empty($f['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['from'])) {
            $where[] = 'rr.created_at >= ?';
            $params[] = (string) $f['from'] . ' 00:00:00';
        }
        if (!empty($f['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['to'])) {
            $where[] = 'rr.created_at <= ?';
            $params[] = (string) $f['to'] . ' 23:59:59';
        }
        if (!empty($f['admin'])) {
            $where[] = 'rr.admin_user_id = ?';
            $params[] = (int) $f['admin'];
        }
        $whereSql = implode(' AND ', $where);
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM raw_material_rates rr WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $page = max(1, (int) ($f['page'] ?? 1));
        $perPage = min(100, max(5, (int) ($f['per_page'] ?? 20)));
        $offset = ($page - 1) * $perPage;
        $stmt = $pdo->prepare(
            "SELECT rr.*, rm.name AS material_name, rm.code AS material_code, au.name AS admin_name, au.email AS admin_email
             FROM raw_material_rates rr
             LEFT JOIN raw_materials rm ON rm.id = rr.raw_material_id
             LEFT JOIN admin_users au ON au.id = rr.admin_user_id
             WHERE {$whereSql} ORDER BY rr.id DESC LIMIT {$perPage} OFFSET {$offset}"
        );
        $stmt->execute($params);

        return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /** Paginated CSV import log. */
    public static function importHistory(int $page, int $perPage): array
    {
        if (!Install::isSchemaReady()) {
            return ['rows' => [], 'total' => 0];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $total = (int) $pdo->query('SELECT COUNT(*) FROM pricing_imports')->fetchColumn();
        $page = max(1, $page);
        $perPage = min(100, max(5, $perPage));
        $offset = ($page - 1) * $perPage;
        $stmt = $pdo->query(
            "SELECT pi.*, au.name AS admin_name, au.email AS admin_email
             FROM pricing_imports pi
             LEFT JOIN admin_users au ON au.id = pi.admin_user_id
             ORDER BY pi.id DESC LIMIT {$perPage} OFFSET {$offset}"
        );

        return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /** Rate rows belonging to one import (for the import detail view). */
    public static function ratesForImport(int $importId): array
    {
        if ($importId <= 0 || !Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT rr.*, rm.name AS material_name, rm.code AS material_code
             FROM raw_material_rates rr
             LEFT JOIN raw_materials rm ON rm.id = rr.raw_material_id
             WHERE rr.import_id = ? ORDER BY rr.id'
        );
        $stmt->execute([$importId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
