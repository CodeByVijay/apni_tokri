<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine — Phase 4.
 *
 * Persistent price review workflow: calculation results are stored as
 * suggestion rows, admins accept/reject/customise them, and an explicit
 * Save Prices step publishes approved prices through product_variants
 * price/sale_price — inside one transaction with structured price history.
 *
 * Invariants:
 *   - At most one ACTIVE row per variant: pending/accepted/rejected/custom.
 *     Older superseded rows become needs_recalculation tombstones (decisions
 *     preserved for reference); applied rows are permanent.
 *   - Nothing here ever publishes without PricingCalculator fingerprint
 *     re-verification at publish time.
 *   - Publishing never touches stock, sku or any non-price variant field.
 */
final class PricingReview
{
    public const STATUSES = [
        'pending' => 'Pending',
        'accepted' => 'Accepted',
        'rejected' => 'Rejected',
        'custom' => 'Custom',
        'applied' => 'Applied',
        'needs_recalculation' => 'Needs Recalculation',
        'needs_configuration' => 'Needs Configuration',
    ];
    /** Statuses the admin can still interact with (config rows only to view the error). */
    private const OPEN_STATUSES = ['pending', 'accepted', 'rejected', 'custom', 'needs_configuration'];
    private const ACTIVE_SALE_EPS = 0.004;

    /* ------------------------------------------- calculation + storage */

    /**
     * Persist calculator results as suggestion rows.
     *
     * @param array<int, array<string, mixed>> $results PricingCalculator results
     * @return array{inserted: int, kept: int, superseded: int, errors: int}
     */
    public static function storeResults(array $results, int $adminId): array
    {
        $out = ['inserted' => 0, 'kept' => 0, 'superseded' => 0, 'errors' => 0];
        if ($results === [] || !Install::isSchemaReady() || !Permission::canModule('pricing')) {
            return $out;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();

        foreach ($results as $r) {
            $variantId = (int) ($r['variant_id'] ?? 0);
            $productId = (int) ($r['product_id'] ?? 0);
            if ($variantId <= 0 || $productId <= 0) {
                continue;
            }
            $fingerprint = (string) ($r['input_fingerprint'] ?? '');
            $isOk = ($r['status'] ?? 'error') === 'ok';

            $stmt = $pdo->prepare(
                "SELECT * FROM price_suggestions
                 WHERE variant_id = ? AND status IN ('pending','accepted','rejected','custom','needs_configuration')
                 ORDER BY id DESC LIMIT 1"
            );
            $stmt->execute([$variantId]);
            $open = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

            // Unchanged inputs: keep the existing row (and its decision).
            if ($open !== null
                && $fingerprint !== ''
                && (string) $open['input_fingerprint'] === $fingerprint
                && (string) $open['status'] !== 'needs_configuration'
                && $isOk
            ) {
                $out['kept']++;
                continue;
            }
            // Config error fingerprint match: also keep (same error state).
            if ($open !== null
                && $fingerprint !== ''
                && (string) $open['input_fingerprint'] === $fingerprint
                && (string) $open['status'] === 'needs_configuration'
                && !$isOk
            ) {
                $out['kept']++;
                continue;
            }

            if ($open !== null) {
                if ($open['status'] === 'pending' || $open['status'] === 'needs_configuration') {
                    // Never reviewed — safe to replace in place.
                    self::updateRow((int) $open['id'], $r);
                    $out['superseded']++;
                    continue;
                }
                // Reviewed rows become tombstones preserving the decision.
                $pdo->prepare("UPDATE price_suggestions SET status = 'needs_recalculation' WHERE id = ?")
                    ->execute([(int) $open['id']]);
                $out['superseded']++;
            }

            self::insertRow($r);
            if ($isOk) {
                $out['inserted']++;
            } else {
                $out['errors']++;
            }
        }

        return $out;
    }

    /** Calculate a scope with PricingCalculator and persist the results. */
    public static function calculateScope(string $scope, int $id, int $adminId): array
    {
        $calc = match ($scope) {
            'all' => PricingCalculator::forAllConfigured(),
            'category' => PricingCalculator::forCategory($id),
            'products' => PricingCalculator::forProducts([$id]),
            'material' => PricingCalculator::affectedByMaterial($id),
            default => ['summary' => ['variants' => 0, 'ok' => 0, 'errors' => 0], 'results' => []],
        };
        $stored = self::storeResults($calc['results'], $adminId);

        return ['calc' => $calc, 'stored' => $stored];
    }

    /** Calculate one product and persist. Used by the product edit tab. */
    public static function calculateProduct(int $productId, int $adminId): array
    {
        $calc = PricingCalculator::forProduct($productId);
        $stored = self::storeResults($calc['results'], $adminId);

        return ['calc' => $calc, 'stored' => $stored];
    }

    /** @param array<string, mixed> $r calculator result */
    private static function insertRow(array $r): void
    {
        $isOk = ($r['status'] ?? 'error') === 'ok';
        Database::pdo()->prepare(
            'INSERT INTO price_suggestions
             (product_id, variant_id, product_name, variant_name, sku,
              regular_price, sale_price, current_price, total_cost, target_margin_pct,
              suggested_price, rounding_mode, input_fingerprint, result_json, error_text, status, calculated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())'
        )->execute([
            (int) $r['product_id'],
            (int) $r['variant_id'],
            mb_substr((string) ($r['product_name'] ?? ''), 0, 191),
            mb_substr((string) ($r['variant_name'] ?? ''), 0, 191),
            ($r['sku'] ?? '') !== '' ? mb_substr((string) $r['sku'], 0, 64) : null,
            $r['current_regular_price'] !== null ? round((float) $r['current_regular_price'], 2) : null,
            $r['current_sale_price'] !== null ? round((float) $r['current_sale_price'], 2) : null,
            $r['current_price'] !== null ? round((float) $r['current_price'], 2) : null,
            $r['total_cost'] !== null ? round((float) $r['total_cost'], 4) : null,
            $r['target_margin_pct'] !== null ? round((float) $r['target_margin_pct'], 2) : null,
            $r['suggested_price'] !== null ? round((float) $r['suggested_price'], 2) : null,
            $isOk ? (string) ($r['rounding_mode'] ?? '') : null,
            (string) ($r['input_fingerprint'] ?? '') !== '' ? (string) $r['input_fingerprint'] : null,
            json_encode(self::snapshotResult($r), JSON_UNESCAPED_UNICODE),
            $isOk ? null : implode("\n", (array) ($r['errors'] ?? [])),
            $isOk ? 'pending' : 'needs_configuration',
        ]);
    }

    /** @param array<string, mixed> $r calculator result */
    private static function updateRow(int $id, array $r): void
    {
        $isOk = ($r['status'] ?? 'error') === 'ok';
        Database::pdo()->prepare(
            'UPDATE price_suggestions SET
              product_name = ?, variant_name = ?, sku = ?,
              regular_price = ?, sale_price = ?, current_price = ?, total_cost = ?, target_margin_pct = ?,
              suggested_price = ?, rounding_mode = ?, input_fingerprint = ?, result_json = ?, error_text = ?,
              status = ?, custom_price = NULL, custom_reason = NULL, below_target = 0,
              sale_resolution = NULL, reviewed_by = NULL, reviewed_at = NULL, calculated_at = NOW()
             WHERE id = ?'
        )->execute([
            mb_substr((string) ($r['product_name'] ?? ''), 0, 191),
            mb_substr((string) ($r['variant_name'] ?? ''), 0, 191),
            ($r['sku'] ?? '') !== '' ? mb_substr((string) $r['sku'], 0, 64) : null,
            $r['current_regular_price'] !== null ? round((float) $r['current_regular_price'], 2) : null,
            $r['current_sale_price'] !== null ? round((float) $r['current_sale_price'], 2) : null,
            $r['current_price'] !== null ? round((float) $r['current_price'], 2) : null,
            $r['total_cost'] !== null ? round((float) $r['total_cost'], 4) : null,
            $r['target_margin_pct'] !== null ? round((float) $r['target_margin_pct'], 2) : null,
            $r['suggested_price'] !== null ? round((float) $r['suggested_price'], 2) : null,
            $isOk ? (string) ($r['rounding_mode'] ?? '') : null,
            (string) ($r['input_fingerprint'] ?? '') !== '' ? (string) $r['input_fingerprint'] : null,
            json_encode(self::snapshotResult($r), JSON_UNESCAPED_UNICODE),
            $isOk ? null : implode("\n", (array) ($r['errors'] ?? [])),
            $isOk ? 'pending' : 'needs_configuration',
            $id,
        ]);
    }

    /**
     * Slim breakdown snapshot kept in result_json — enough for a meaningful
     * historical review without duplicating whole product/material records.
     * @param array<string, mixed> $r
     */
    private static function snapshotResult(array $r): array
    {
        $ingredients = [];
        foreach ((array) ($r['ingredients'] ?? []) as $ing) {
            $ingredients[] = [
                'name' => $ing['name'] ?? '',
                'usable_qty' => $ing['usable_qty'] ?? null,
                'qty_unit' => $ing['qty_unit'] ?? '',
                'wastage_pct' => $ing['wastage_pct'] ?? null,
                'purchased_qty' => $ing['purchased_qty'] ?? null,
                'purchase_rate' => $ing['purchase_rate'] ?? null,
                'purchase_unit' => $ing['purchase_unit'] ?? null,
                'cost' => $ing['cost'] ?? null,
                'scope' => $ing['scope'] ?? '',
            ];
        }
        $charges = [];
        foreach ((array) ($r['charges'] ?? []) as $key => $ch) {
            $charges[$key] = [
                'label' => $ch['label'] ?? $key,
                'rate' => $ch['rate'] ?? 0,
                'basis' => $ch['basis'] ?? '',
                'source' => $ch['source'] ?? '',
                'amount' => $ch['amount'] ?? null,
            ];
        }

        return [
            'ingredients' => $ingredients,
            'charges' => $charges,
            'raw_material_cost' => $r['raw_material_cost'] ?? null,
            'wastage_cost' => $r['wastage_cost'] ?? null,
            'processing_cost' => $r['processing_cost'] ?? null,
            'packaging_charge' => $r['packaging_charge'] ?? null,
            'prep_charge' => $r['prep_charge'] ?? null,
            'other_charge' => $r['other_charge'] ?? null,
            'unrounded_price' => $r['unrounded_price'] ?? null,
            'margin_source' => $r['margin_source'] ?? null,
            'warnings' => array_values((array) ($r['warnings'] ?? [])),
        ];
    }

    /* ------------------------------------------------------- decisions */

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id <= 0 || !Install::isSchemaReady()) {
            return null;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT * FROM price_suggestions WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Record a review decision. Actions: accept | reject | custom | undo |
     * sale_resolution. Never publishes anything.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, errors?: array<string, string>, message?: string, row?: array<string, mixed>}
     */
    public static function decide(int $id, string $action, array $payload, int $adminId): array
    {
        if (!Permission::canModule('pricing')) {
            return ['ok' => false, 'errors' => ['form' => 'You do not have permission to review prices.']];
        }
        $row = self::find($id);
        if ($row === null) {
            return ['ok' => false, 'errors' => ['form' => 'Suggestion not found.']];
        }
        $status = (string) $row['status'];
        if ($action === 'undo') {
            if (!in_array($status, ['accepted', 'rejected', 'custom'], true)) {
                return ['ok' => false, 'errors' => ['form' => 'Only a pending decision can be undone.']];
            }
            Database::pdo()->prepare(
                "UPDATE price_suggestions SET status = 'pending', custom_price = NULL, custom_reason = NULL,
                 below_target = 0, reviewed_by = NULL, reviewed_at = NULL WHERE id = ?"
            )->execute([$id]);

            return ['ok' => true, 'message' => 'Decision cleared — back to pending.', 'row' => self::find($id)];
        }
        if ($action === 'sale_resolution') {
            return ['ok' => false, 'errors' => ['form' => 'Sale price conflict resolution is no longer used — recalculate and publish instead.']];
        }
        if (!in_array($status, self::OPEN_STATUSES, true)) {
            return ['ok' => false, 'errors' => ['form' => 'This suggestion can no longer be reviewed — recalculate first.']];
        }
        if ($status === 'needs_configuration' || $row['suggested_price'] === null) {
            return ['ok' => false, 'errors' => ['form' => 'Fix the configuration errors before reviewing.']];
        }

        if ($action === 'accept' || $action === 'reject') {
            $new = $action === 'accept' ? 'accepted' : 'rejected';
            Database::pdo()->prepare(
                'UPDATE price_suggestions SET status = ?, custom_price = NULL, custom_reason = NULL, below_target = 0,
                 reviewed_by = ?, reviewed_at = NOW() WHERE id = ?'
            )->execute([$new, $adminId, $id]);

            return ['ok' => true, 'message' => $action === 'accept'
                ? 'Suggestion accepted for review — not published yet. Select this row and use Save prices to publish.'
                : 'Suggestion rejected — current selling price unchanged.', 'row' => self::find($id)];
        }

        if ($action === 'custom') {
            return self::decideCustom($row, $payload, $adminId);
        }

        return ['ok' => false, 'errors' => ['form' => 'Unknown review action.']];
    }

    /**
     * Custom price validation — the server is the only authority for profit
     * and margin figures (client-side preview is advisory only).
     * @param array<string, mixed> $row
     * @param array<string, mixed> $payload
     * @return array{ok: bool, errors?: array<string, string>, message?: string, row?: array<string, mixed>}
     */
    private static function decideCustom(array $row, array $payload, int $adminId): array
    {
        $raw = trim((string) ($payload['custom_price'] ?? ''));
        if ($raw === '' || !is_numeric($raw)) {
            return ['ok' => false, 'errors' => ['custom_price' => 'Enter a valid selling price.']];
        }
        $price = round((float) $raw, 2);
        if ($price <= 0.0) {
            return ['ok' => false, 'errors' => ['custom_price' => 'Custom price must be greater than zero.']];
        }
        if (!PricingCalculator::isWholeRupee($price)) {
            return ['ok' => false, 'errors' => ['custom_price' => 'Custom selling price must be a whole rupee (no paise), e.g. ₹25 or ₹99.']];
        }
        $price = (float) (int) round($price);
        if ($price > 99999999.99) {
            return ['ok' => false, 'errors' => ['custom_price' => 'Custom price is too large.']];
        }
        $cost = (float) $row['total_cost'];
        $target = (float) $row['target_margin_pct'];
        if ($price < $cost) {
            return ['ok' => false, 'errors' => ['custom_price' => sprintf(
                'Custom price ₹%s is below the total cost ₹%s — selling at a loss is not allowed.',
                number_format($price, 2),
                number_format($cost, 2)
            )]];
        }
        $profit = $price - $cost;
        $margin = ($profit / $price) * 100.0;
        $belowTarget = $margin < $target - 1e-9;
        $reason = trim((string) ($payload['custom_reason'] ?? ''));
        $confirmed = !empty($payload['confirm_below_target']);
        if ($belowTarget) {
            if (!$confirmed) {
                return ['ok' => false, 'errors' => ['custom_price' => sprintf(
                    'Your target margin is %s%%, but this selling price provides only %s%%. Confirm below target to continue.',
                    rtrim(rtrim(number_format($target, 2, '.', ''), '0'), '.'),
                    number_format($margin, 2)
                )], 'below_target' => true, 'margin' => $margin, 'profit' => $profit];
            }
            if ($reason === '') {
                return ['ok' => false, 'errors' => ['custom_reason' => 'Enter a reason for approving below the target margin.']];
            }
        }

        Database::pdo()->prepare(
            "UPDATE price_suggestions SET status = 'custom', custom_price = ?, custom_reason = ?, below_target = ?,
             reviewed_by = ?, reviewed_at = NOW() WHERE id = ?"
        )->execute([
            $price,
            $belowTarget ? mb_substr($reason, 0, 255) : null,
            $belowTarget ? 1 : 0,
            $adminId,
            (int) $row['id'],
        ]);

        return [
            'ok' => true,
            'message' => sprintf(
                'Custom price ₹%s saved — profit ₹%s/packet (%s%% margin).',
                number_format($price, 2),
                number_format($profit, 2),
                number_format($margin, 2)
            ),
            'row' => self::find((int) $row['id']),
            'margin' => $margin,
            'profit' => $profit,
        ];
    }

    /** Bulk decision for a list of suggestion ids. Returns per-action counts. */
    public static function bulkDecide(array $ids, string $action, int $adminId): array
    {
        $done = 0;
        $failed = 0;
        $firstError = null;
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($id <= 0) {
                continue;
            }
            $res = self::decide($id, $action, [], $adminId);
            if (!empty($res['ok'])) {
                $done++;
            } else {
                $failed++;
                $firstError = $firstError ?? implode(' ', $res['errors'] ?? []);
            }
        }

        return ['ok' => $failed === 0, 'done' => $done, 'failed' => $failed, 'error' => $firstError];
    }

    /* --------------------------------------------------------- queries */

    /**
     * Latest non-tombstone suggestion per variant, with filters.
     *
     * @param array<string, mixed> $f keys: q, cat, material, direction, status, error_only, page, per_page
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public static function listLatest(array $f): array
    {
        if (!Install::isSchemaReady()) {
            return ['rows' => [], 'total' => 0];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();

        $where = ['s.id IN (SELECT MAX(id) FROM price_suggestions GROUP BY variant_id)'];
        $params = [];
        $joins = ' LEFT JOIN products p ON p.id = s.product_id';
        if (!empty($f['material'])) {
            $joins .= ' JOIN product_ingredients pi ON pi.product_id = s.product_id AND pi.raw_material_id = ' . (int) $f['material'];
        }
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(s.product_name LIKE ? OR s.variant_name LIKE ? OR s.sku LIKE ?)';
            $like = '%' . AdminServerList::escapeLike($q) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if (!empty($f['cat'])) {
            $where[] = 'p.category_id = ?';
            $params[] = (int) $f['cat'];
        }
        $status = (string) ($f['status'] ?? '');
        if ($status !== '' && isset(self::STATUSES[$status])) {
            $where[] = 's.status = ?';
            $params[] = $status;
        }
        if (!empty($f['error_only'])) {
            $where[] = "s.status = 'needs_configuration'";
        }
        $direction = (string) ($f['direction'] ?? '');
        if (in_array($direction, ['increase', 'decrease', 'unchanged'], true)) {
            if ($direction === 'increase') {
                $where[] = 's.suggested_price IS NOT NULL AND s.current_price IS NOT NULL AND s.suggested_price > s.current_price + 0.004';
            } elseif ($direction === 'decrease') {
                $where[] = 's.suggested_price IS NOT NULL AND s.current_price IS NOT NULL AND s.suggested_price < s.current_price - 0.004';
            } else {
                $where[] = 's.suggested_price IS NOT NULL AND s.current_price IS NOT NULL AND ABS(s.suggested_price - s.current_price) <= 0.004';
            }
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) $pdo->query('SELECT COUNT(*) FROM price_suggestions')->fetchColumn();
        $countStmt = $pdo->prepare("SELECT COUNT(DISTINCT s.id) FROM price_suggestions s{$joins} WHERE {$whereSql}");
        $countStmt->execute($params);
        $count = (int) $countStmt->fetchColumn();

        $page = max(1, (int) ($f['page'] ?? 1));
        $perPage = min(100, max(5, (int) ($f['per_page'] ?? 20)));
        $offset = ($page - 1) * $perPage;
        $stmt = $pdo->prepare(
            "SELECT DISTINCT s.*, p.category_id FROM price_suggestions s{$joins}
             WHERE {$whereSql} ORDER BY s.product_name, s.variant_name, s.id LIMIT {$perPage} OFFSET {$offset}"
        );
        $stmt->execute($params);

        return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $count];
    }

    /** Latest open rows for one product (for the product edit tab). */
    public static function forProduct(int $productId): array
    {
        if ($productId <= 0 || !Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "SELECT s.* FROM price_suggestions s
             INNER JOIN (SELECT variant_id, MAX(id) maxid FROM price_suggestions
                         WHERE product_id = ? GROUP BY variant_id) t
               ON t.maxid = s.id
             ORDER BY s.id"
        );
        $stmt->execute([$productId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Compact summary over the latest rows per variant (same row set as
     * listLatest without filters).
     * @return array<string, int>
     */
    public static function summaryCounts(): array
    {
        $out = [
            'total' => 0, 'increase' => 0, 'decrease' => 0, 'unchanged' => 0,
            'errors' => 0, 'pending_review' => 0, 'ready' => 0, 'applied' => 0,
        ];
        if (!Install::isSchemaReady()) {
            return $out;
        }
        Install::ensureConnection();
        $rows = Database::pdo()->query(
            "SELECT s.status, s.suggested_price, s.current_price FROM price_suggestions s
             INNER JOIN (SELECT variant_id, MAX(id) maxid FROM price_suggestions
                         GROUP BY variant_id) t ON t.maxid = s.id"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $r) {
            $out['total']++;
            $st = (string) $r['status'];
            if ($st === 'needs_configuration') {
                $out['errors']++;
            } elseif ($st === 'applied') {
                $out['applied']++;
            }
            if (in_array($st, ['pending', 'needs_configuration'], true)) {
                $out['pending_review']++;
            }
            if (in_array($st, ['accepted', 'custom'], true)) {
                $out['ready']++;
            }
            if ($r['suggested_price'] !== null && $r['current_price'] !== null) {
                $diff = (float) $r['suggested_price'] - (float) $r['current_price'];
                if (abs($diff) <= self::ACTIVE_SALE_EPS) {
                    $out['unchanged']++;
                } elseif ($diff > 0) {
                    $out['increase']++;
                } else {
                    $out['decrease']++;
                }
            }
        }

        return $out;
    }

    /**
     * Proactively mark open non-rejected suggestions for products using the
     * material as needs_recalculation. Called when a purchase rate changes.
     * Rejected rows stay rejected — they can never publish anyway.
     */
    /** Mark interactive suggestions stale after publish inputs change (e.g. regular price markup). */
    public static function markOpenSuggestionsStale(): int
    {
        if (!Install::isSchemaReady()) {
            return 0;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            "UPDATE price_suggestions SET status = 'needs_recalculation'
             WHERE status IN ('pending','accepted','rejected','custom')"
        );
        $stmt->execute();

        return $stmt->rowCount();
    }

    public static function markAffectedByMaterial(int $materialId): int
    {
        if ($materialId <= 0 || !Install::isSchemaReady()) {
            return 0;
        }
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                "UPDATE price_suggestions s
                 JOIN product_ingredients pi ON pi.product_id = s.product_id AND pi.raw_material_id = ?
                 SET s.status = 'needs_recalculation'
                 WHERE s.status IN ('pending','accepted','custom')"
            );
            $stmt->execute([$materialId]);

            return $stmt->rowCount();
        } catch (Throwable $e) {
            error_log('PricingReview::markAffectedByMaterial failed: ' . $e->getMessage());

            return 0;
        }
    }

    /* ---------------------------------------------- price field policy */

    /**
     * Approved sale price → regular/sale pair for publication.
     * Sale price is always the approved selling price; regular price is sale × (1 + markup%).
     *
     * @return array{sale_price: float, regular_price: float, markup_pct: float, margin_pct: ?float}
     */
    public static function publicationPair(float $approvedSale, ?float $totalCost = null): array
    {
        $sale = round(max(0.0, $approvedSale), 2);
        $regular = PricingMarginAdmin::regularPriceFromSale($sale);
        $markup = PricingMarginAdmin::regularPriceMarkupPct();
        $margin = null;
        if ($totalCost !== null && $sale > 0) {
            $margin = (($sale - $totalCost) / $sale) * 100.0;
        }

        return [
            'sale_price' => $sale,
            'regular_price' => $regular,
            'markup_pct' => $markup,
            'margin_pct' => $margin,
        ];
    }

    /**
     * Publication field write policy (replaces legacy Case A/B/C).
     *
     * @return array{ok: bool, case: string, price?: float, sale_price?: ?float, error?: string}
     */
    public static function resolvePriceWrite(float $regular, ?float $sale, float $approved, ?string $resolution = null): array
    {
        if ($resolution === 'skip') {
            return ['ok' => false, 'case' => 'skip', 'error' => 'Skipped by admin choice.'];
        }
        $pair = self::publicationPair($approved);
        if ($pair['regular_price'] + self::ACTIVE_SALE_EPS < $pair['sale_price']) {
            return ['ok' => false, 'case' => 'invalid', 'error' => 'Regular price markup must be higher than the sale price.'];
        }

        return [
            'ok' => true,
            'case' => 'publish',
            'price' => $pair['regular_price'],
            'sale_price' => $pair['sale_price'],
        ];
    }

    /** The price the admin approved: custom price or suggested price. */
    public static function approvedPrice(array $row): ?float
    {
        if ((string) $row['status'] === 'custom' && $row['custom_price'] !== null) {
            return (float) $row['custom_price'];
        }
        if ((string) $row['status'] === 'accepted' && $row['suggested_price'] !== null) {
            return (float) $row['suggested_price'];
        }

        return null;
    }

    /* ------------------------------------------------------- publishing */

    /** @param array<string, mixed> $row */
    private static function rowLabel(array $row): string
    {
        $label = trim((string) ($row['product_name'] ?? '') . ' – ' . (string) ($row['variant_name'] ?? ''), ' –');

        return $label !== '' ? $label : 'Suggestion #' . (int) ($row['id'] ?? 0);
    }

    /** @param array<string, mixed> $row */
    private static function nonPublishableReason(array $row): string
    {
        $status = (string) ($row['status'] ?? '');

        return match ($status) {
            'rejected' => 'rejected by admin',
            'applied' => 'already applied',
            'needs_recalculation' => 'inputs changed since review — recalculate first',
            'needs_configuration' => 'configuration is incomplete or invalid',
            default => 'not approved (status ' . (self::STATUSES[$status] ?? $status) . ')',
        };
    }

    /**
     * Record an invalid publication row either as a batch error (explicit
     * selection semantics) or as a skipped row (dynamic one-click semantics).
     *
     * @param array<int, string> $errors
     * @param array<int, array{id: int, label: string, reason: string}> $skipped
     */
    private static function publicationIssue(array &$errors, array &$skipped, bool $skipInvalid, int $id, string $label, string $reason): void
    {
        if ($skipInvalid) {
            $skipped[] = ['id' => $id, 'label' => $label, 'reason' => $reason];
            return;
        }
        $errors[] = $label . ': ' . $reason;
    }

    /**
     * Validate locked suggestion rows and prepare the shared write plan.
     * Every input is re-verified against the current calculator fingerprint.
     *
     * @param array<int, array<string, mixed>> $rows keyed by suggestion id
     * @param array<int, int> $outdatedIds
     * @return array{plan: array<int, array<string, mixed>>, errors: array<int, string>, skipped: array<int, array{id: int, label: string, reason: string}>}
     */
    private static function buildPublicationPlan(PDO $pdo, array $rows, bool $skipInvalid, array &$outdatedIds): array
    {
        $errors = [];
        $skipped = [];
        $plan = [];
        foreach ($rows as $id => $row) {
            $id = (int) $id;
            $label = self::rowLabel($row);
            $status = (string) $row['status'];
            if ($status === 'applied') {
                self::publicationIssue($errors, $skipped, $skipInvalid, $id, $label, 'already applied.');
                continue;
            }
            if (!in_array($status, ['accepted', 'custom'], true)) {
                self::publicationIssue($errors, $skipped, $skipInvalid, $id, $label, 'not approved (status ' . (self::STATUSES[$status] ?? $status) . ').');
                continue;
            }
            $approved = self::approvedPrice($row);
            if ($approved === null || $approved <= 0.0) {
                self::publicationIssue($errors, $skipped, $skipInvalid, $id, $label, 'no valid approved price.');
                continue;
            }
            // Lock the variant row — concurrent manual price edits wait here.
            $vStmt = $pdo->prepare('SELECT * FROM product_variants WHERE id = ? FOR UPDATE');
            $vStmt->execute([(int) $row['variant_id']]);
            $variant = $vStmt->fetch(PDO::FETCH_ASSOC);
            if (!$variant) {
                self::publicationIssue($errors, $skipped, $skipInvalid, $id, $label, 'variant no longer exists.');
                continue;
            }
            // Re-verify inputs server-side: fingerprint must match.
            $recalc = PricingCalculator::forVariant((int) $row['variant_id']);
            $fresh = (string) ($recalc['input_fingerprint'] ?? '');
            if ($fresh === '' || $fresh !== (string) $row['input_fingerprint']) {
                $outdatedIds[] = $id;
                self::publicationIssue($errors, $skipped, $skipInvalid, $id, $label, 'inputs changed since review — marked Needs Recalculation.');
                continue;
            }
            if (($recalc['status'] ?? 'error') !== 'ok') {
                self::publicationIssue($errors, $skipped, $skipInvalid, $id, $label, 'current configuration is invalid.');
                continue;
            }
            if ((float) $recalc['total_cost'] > $approved && (string) $row['status'] === 'custom') {
                self::publicationIssue($errors, $skipped, $skipInvalid, $id, $label, 'custom price is below the current total cost.');
                continue;
            }
            if ((string) ($row['sale_resolution'] ?? '') === 'skip') {
                if ($skipInvalid) {
                    $skipped[] = ['id' => $id, 'label' => $label, 'reason' => 'skipped by admin choice.'];
                }
                continue;
            }
            $write = self::resolvePriceWrite(
                (float) $variant['price'],
                $variant['sale_price'] !== null ? (float) $variant['sale_price'] : null,
                $approved,
                $row['sale_resolution'] !== null && $row['sale_resolution'] !== '' ? (string) $row['sale_resolution'] : null
            );
            if (empty($write['ok'])) {
                self::publicationIssue($errors, $skipped, $skipInvalid, $id, $label, (string) ($write['error'] ?? 'price conflict.'));
                continue;
            }
            $plan[$id] = ['row' => $row, 'variant' => $variant, 'write' => $write, 'approved' => $approved, 'recalc' => $recalc];
        }

        return ['plan' => $plan, 'errors' => $errors, 'skipped' => $skipped];
    }

    /**
     * Apply a validated publication plan inside the caller's transaction.
     * Price fields only — stock, sku, limits and product data are never touched.
     *
     * @param array<int, array<string, mixed>> $plan
     */
    private static function applyPublicationPlan(PDO $pdo, array $plan, int $adminId): int
    {
        $applied = 0;
        foreach ($plan as $id => $p) {
            $row = $p['row'];
            $variant = $p['variant'];
            $write = $p['write'];
            $approved = (float) $p['approved'];
            $cost = (float) $row['total_cost'];
            $approvedMargin = $approved > 0 ? (($approved - $cost) / $approved) * 100.0 : null;

            $newRegular = round((float) $write['price'], 2);
            $newSale = $write['sale_price'] !== null ? round((float) $write['sale_price'], 2) : null;
            $saleActive = $newSale !== null && $newSale > 0.0 && $newSale < $newRegular;
            $newEffective = $saleActive ? $newSale : $newRegular;
            if (abs($newEffective - $approved) > 0.005) {
                throw new RuntimeException('Effective price mismatch for variant ' . (int) $row['variant_id']);
            }

            $pdo->prepare('UPDATE product_variants SET price = ?, sale_price = ? WHERE id = ?')
                ->execute([$newRegular, $newSale, (int) $row['variant_id']]);

            $prevPrices = catalogue_variant_prices($variant);
            $pdo->prepare(
                'INSERT INTO price_history
                 (product_id, variant_id, suggestion_id, product_name, variant_name, sku,
                  prev_regular_price, prev_sale_price, prev_effective_price,
                  new_regular_price, new_sale_price, new_effective_price,
                  total_cost, target_margin_pct, approved_margin_pct, suggested_price, approved_price,
                  approval_type, custom_reason, updated_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                (int) $row['product_id'],
                (int) $row['variant_id'],
                $id,
                mb_substr((string) $row['product_name'], 0, 191),
                mb_substr((string) $row['variant_name'], 0, 191),
                $row['sku'] !== null && $row['sku'] !== '' ? mb_substr((string) $row['sku'], 0, 64) : null,
                round((float) $variant['price'], 2),
                $variant['sale_price'] !== null ? round((float) $variant['sale_price'], 2) : null,
                round((float) $prevPrices['display'], 2),
                $newRegular,
                $newSale,
                round($newEffective, 2),
                round($cost, 4),
                $row['target_margin_pct'] !== null ? round((float) $row['target_margin_pct'], 2) : null,
                $approvedMargin !== null ? round($approvedMargin, 4) : null,
                $row['suggested_price'] !== null ? round((float) $row['suggested_price'], 2) : null,
                round($approved, 2),
                (string) $row['status'] === 'custom' ? 'custom' : 'accepted',
                $row['custom_reason'] !== null && $row['custom_reason'] !== '' ? mb_substr((string) $row['custom_reason'], 0, 255) : null,
                $adminId,
            ]);

            $pdo->prepare("UPDATE price_suggestions SET status = 'applied', applied_at = NOW(), applied_price = ? WHERE id = ?")
                ->execute([round($approved, 2), $id]);
            $applied++;
        }

        return $applied;
    }

    /** @param array<int, array<string, mixed>> $plan */
    private static function auditPublicationPlan(array $plan, int $adminId): void
    {
        foreach ($plan as $id => $p) {
            AuditLog::write('pricing.price_published', 'product_variant', (string) $p['row']['variant_id'], [
                'suggestion_id' => $id,
                'product_id' => (int) $p['row']['product_id'],
                'approved_price' => $p['approved'],
                'case' => $p['write']['case'],
                'approval_type' => (string) $p['row']['status'] === 'custom' ? 'custom' : 'accepted',
            ], $adminId);
        }
    }

    /** @param array<int, int> $outdatedIds */
    private static function markOutdatedSuggestions(PDO $pdo, array $outdatedIds): void
    {
        foreach (array_unique($outdatedIds) as $oid) {
            $pdo->prepare("UPDATE price_suggestions SET status = 'needs_recalculation' WHERE id = ? AND status IN ('accepted','custom','pending')")
                ->execute([(int) $oid]);
        }
    }

    /**
     * Publish approved suggestions. Atomic: any invalid/outdated row aborts
     * the whole batch. Requires the pricing.publish permission.
     *
     * @param array<int, int> $ids
     * @return array{ok: bool, applied: int, errors: array<int, string>, message: string}
     */
    public static function publish(array $ids, int $adminId): array
    {
        $fail = static function (array $errors, string $message): array {
            return ['ok' => false, 'applied' => 0, 'errors' => $errors, 'message' => $message];
        };
        if (!Permission::can('pricing.publish')) {
            return $fail(['You do not have permission to publish selling prices.'], 'Permission denied.');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return $fail(['No suggestions selected.'], 'Nothing to save.');
        }
        if (!Install::isSchemaReady()) {
            return $fail(['Database is not ready.'], 'Nothing to save.');
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $in = implode(',', array_fill(0, count($ids), '?'));

        try {
            PricingWriteLock::acquire($pdo);
        } catch (RuntimeException $e) {
            return $fail([$e->getMessage()], 'Another pricing update is in progress.');
        }
        try {
            $pdo->beginTransaction();

            // Lock the suggestion rows so two admins cannot publish twice.
            $stmt = $pdo->prepare("SELECT * FROM price_suggestions WHERE id IN ({$in}) ORDER BY id FOR UPDATE");
            $stmt->execute($ids);
            $rows = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $rows[(int) $row['id']] = $row;
            }
            $errors = [];
            foreach ($ids as $id) {
                if (!isset($rows[$id])) {
                    $errors[] = "Suggestion #{$id} no longer exists.";
                }
            }
            $plan = [];
            $outdatedIds = [];
            if ($errors === []) {
                $prepared = self::buildPublicationPlan($pdo, $rows, false, $outdatedIds);
                $plan = $prepared['plan'];
                $errors = $prepared['errors'];
            }

            if ($errors !== []) {
                $pdo->rollBack();
                // The outdated marking must survive the rollback — it is the
                // protection, not part of the aborted write batch.
                self::markOutdatedSuggestions($pdo, $outdatedIds);

                return $fail($errors, 'No prices were saved — fix the issues below and try again.');
            }
            if ($plan === []) {
                $pdo->rollBack();

                return $fail(['No publishable prices in the selection (skipped or invalid).'], 'Nothing to save.');
            }

            $applied = self::applyPublicationPlan($pdo, $plan, $adminId);
            $pdo->commit();

            self::auditPublicationPlan($plan, $adminId);
            CatalogueGateway::reset();

            return [
                'ok' => true,
                'applied' => $applied,
                'errors' => [],
                'message' => $applied . ' selling price' . ($applied === 1 ? '' : 's') . ' published.',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('PricingReview::publish failed: ' . $e->getMessage());

            return $fail(['Unexpected error — no prices were saved.'], 'Save failed.');
        } finally {
            PricingWriteLock::release($pdo);
        }
    }

    /**
     * One-click product workflow: accept every valid pending suggestion and
     * publish it together with already approved accepted/custom suggestions.
     * Non-eligible rows are skipped with reasons; the accepted/published subset
     * is written in one transaction, so a publication failure also rolls back
     * the acceptance metadata.
     *
     * @return array{ok: bool, applied: int, accepted: int, eligible: int,
     *               errors: array<int, string>, skipped: array<int, array{id: int, label: string, reason: string}>, message: string}
     */
    public static function acceptAndPublishProduct(int $productId, int $adminId): array
    {
        $fail = static function (array $errors, string $message, array $skipped = []): array {
            return ['ok' => false, 'applied' => 0, 'accepted' => 0, 'eligible' => 0, 'errors' => $errors, 'skipped' => $skipped, 'message' => $message];
        };
        if (!Permission::canModule('pricing') || !Permission::can('pricing.publish')) {
            return $fail(['You do not have permission to accept and publish selling prices.'], 'Permission denied.');
        }
        if ($productId <= 0 || !Install::isSchemaReady()) {
            return $fail(['Product or pricing database is not available.'], 'Nothing to save.');
        }
        Install::ensureConnection();
        $pdo = Database::pdo();

        try {
            PricingWriteLock::acquire($pdo);
        } catch (RuntimeException $e) {
            return $fail([$e->getMessage()], 'Another pricing update is in progress.');
        }

        try {
            $pdo->beginTransaction();

            $productStmt = $pdo->prepare('SELECT id FROM products WHERE id = ? FOR UPDATE');
            $productStmt->execute([$productId]);
            if (!$productStmt->fetch(PDO::FETCH_ASSOC)) {
                $pdo->rollBack();
                return $fail(['Product not found.'], 'Nothing to save.');
            }

            // Lock the latest suggestion row for every variant of this product.
            $stmt = $pdo->prepare(
                "SELECT s.* FROM price_suggestions s
                 INNER JOIN (SELECT variant_id, MAX(id) maxid FROM price_suggestions
                             WHERE product_id = ? GROUP BY variant_id) t
                   ON t.maxid = s.id
                 ORDER BY s.id FOR UPDATE"
            );
            $stmt->execute([$productId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $candidates = [];
            $originalStatuses = [];
            $skipped = [];
            foreach ($rows as $row) {
                $sid = (int) $row['id'];
                $label = self::rowLabel($row);
                $status = (string) $row['status'];
                $approved = self::approvedPrice($row);
                if ($status === 'pending') {
                    if ($row['suggested_price'] !== null && (float) $row['suggested_price'] > 0.0) {
                        $candidates[$sid] = $row;
                        $originalStatuses[$sid] = 'pending';
                    } else {
                        $skipped[] = ['id' => $sid, 'label' => $label, 'reason' => 'no valid suggested price.'];
                    }
                    continue;
                }
                if (in_array($status, ['accepted', 'custom'], true)) {
                    if ($approved !== null && $approved > 0.0) {
                        $candidates[$sid] = $row;
                        $originalStatuses[$sid] = $status;
                    } else {
                        $skipped[] = ['id' => $sid, 'label' => $label, 'reason' => 'no valid approved price.'];
                    }
                    continue;
                }
                $skipped[] = ['id' => $sid, 'label' => $label, 'reason' => self::nonPublishableReason($row)];
            }

            if ($candidates === []) {
                $pdo->rollBack();
                return $fail(['No eligible valid suggestions exist for this product.'], 'Nothing to save.', $skipped);
            }

            // Validate pending rows as if accepted, but do not persist that
            // acceptance until we know they are part of the publishable plan.
            $validationRows = [];
            foreach ($candidates as $sid => $row) {
                if ($originalStatuses[$sid] === 'pending') {
                    $row['status'] = 'accepted';
                }
                $validationRows[$sid] = $row;
            }
            $outdatedIds = [];
            $prepared = self::buildPublicationPlan($pdo, $validationRows, true, $outdatedIds);
            $plan = $prepared['plan'];
            $skipped = array_merge($skipped, $prepared['skipped']);

            if ($prepared['errors'] !== []) {
                // Defensive: skip mode should not produce errors, but never publish partially.
                $pdo->rollBack();
                self::markOutdatedSuggestions($pdo, $outdatedIds);
                return $fail($prepared['errors'], 'No prices were saved — fix the issues below and try again.', $skipped);
            }
            if ($plan === []) {
                $pdo->rollBack();
                self::markOutdatedSuggestions($pdo, $outdatedIds);
                return $fail(['No eligible valid suggestions could be published.'], 'Nothing to save.', $skipped);
            }

            // Acceptance is part of the same transaction as publication.
            $accepted = 0;
            $acceptStmt = $pdo->prepare(
                "UPDATE price_suggestions SET status = 'accepted', custom_price = NULL, custom_reason = NULL,
                 below_target = 0, reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND status = 'pending'"
            );
            foreach ($plan as $sid => $_planRow) {
                if (($originalStatuses[$sid] ?? '') !== 'pending') {
                    continue;
                }
                $acceptStmt->execute([$adminId, $sid]);
                if ($acceptStmt->rowCount() !== 1) {
                    throw new RuntimeException('Suggestion acceptance changed concurrently for #' . (int) $sid);
                }
                $accepted++;
            }

            $applied = self::applyPublicationPlan($pdo, $plan, $adminId);
            $pdo->commit();

            // Stale rows were not part of the write batch. Marking them after
            // commit preserves the protection without rolling back valid rows.
            self::markOutdatedSuggestions($pdo, $outdatedIds);
            self::auditPublicationPlan($plan, $adminId);
            CatalogueGateway::reset();

            return [
                'ok' => true,
                'applied' => $applied,
                'accepted' => $accepted,
                'eligible' => count($plan),
                'errors' => [],
                'skipped' => $skipped,
                'message' => $applied . ' variant price' . ($applied === 1 ? '' : 's') . ' accepted and published successfully.',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('PricingReview::acceptAndPublishProduct failed: ' . $e->getMessage());

            return $fail(['Unexpected error — no prices or review decisions were saved.'], 'Save failed.');
        } finally {
            PricingWriteLock::release($pdo);
        }
    }
}
