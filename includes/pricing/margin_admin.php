<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine — Phase 2.
 *
 * Backend for the Margin Settings admin centre: global margin, per-category
 * and per-product margin overrides, and scoped bulk margin application.
 *
 * Margin semantics: gross margin on selling price (0% <= margin < 100%).
 * This class only maintains margin configuration — it never writes prices.
 */
final class PricingMarginAdmin
{
    /** @return array{value: float} */
    public static function globalMargin(): array
    {
        return ['value' => PricingCostSettings::globalDefaults()['margin_pct']];
    }

    /**
     * @param array<string, mixed> $input expects margin_pct
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function saveGlobalMargin(array $input): array
    {
        $margin = trim((string) ($input['margin_pct'] ?? ''));
        if ($margin === '' || !is_numeric($margin)) {
            return ['ok' => false, 'errors' => ['margin_pct' => 'Margin must be a number.']];
        }
        $value = (float) $margin;
        if ($value < 0 || $value >= 100) {
            return ['ok' => false, 'errors' => ['margin_pct' => 'Margin must be 0% or more and less than 100%.']];
        }
        AppSettings::set('pricing.margin_pct', rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.'));

        return ['ok' => true, 'message' => 'Global margin saved.'];
    }

    /** Markup applied above the approved sale price when publishing (display / compare-at). */
    public static function regularPriceMarkupPct(): float
    {
        return max(0.0, (float) AppSettings::get('pricing.regular_price_markup_pct', '25'));
    }

    /** Regular shelf (compare-at) price from approved sale: whole rupee, rounded up. */
    public static function regularPriceFromSale(float $salePrice): float
    {
        $sale = round(max(0.0, $salePrice), 2);
        $pct = self::regularPriceMarkupPct();
        $raw = $sale * (1.0 + $pct / 100.0);

        return (float) (int) ceil($raw - 1e-9);
    }

    /**
     * @param array<string, mixed> $input expects regular_price_markup_pct
     * @return array{ok: bool, errors?: array<string, string>, message?: string}
     */
    public static function saveRegularPriceMarkup(array $input): array
    {
        $raw = trim((string) ($input['regular_price_markup_pct'] ?? ''));
        if ($raw === '' || !is_numeric($raw)) {
            return ['ok' => false, 'errors' => ['regular_price_markup_pct' => 'Markup must be a number.']];
        }
        $value = (float) $raw;
        if ($value < 0 || $value > 500) {
            return ['ok' => false, 'errors' => ['regular_price_markup_pct' => 'Markup must be between 0% and 500%.']];
        }
        AppSettings::set('pricing.regular_price_markup_pct', rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.'));
        if (Install::isSchemaReady()) {
            PricingReview::markOpenSuggestionsStale();
        }

        return ['ok' => true, 'message' => 'Regular price markup saved — recalculate and review prices before publishing.'];
    }

    /**
     * All categories with their stored margin override (null = inherit).
     * @return array<int, array<string, mixed>>
     */
    public static function categoriesWithMargin(): array
    {
        if (!Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->query(
            'SELECT c.id, c.name, c.parent_id, ps.margin_pct,
                    (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count
             FROM categories c
             LEFT JOIN category_pricing_settings ps ON ps.category_id = c.id
             ORDER BY c.name ASC'
        );

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Save one category's margin override (blank clears it back to inherit).
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function saveCategoryMargin(int $categoryId, string $marginRaw, ?int $adminId = null): array
    {
        if ($categoryId <= 0 || CategoryRepository::find($categoryId) === null) {
            return ['ok' => false, 'errors' => ['category' => 'Category not found.']];
        }
        $margin = trim($marginRaw);
        if ($margin !== '' && (!is_numeric($margin) || (float) $margin < 0 || (float) $margin >= 100)) {
            return ['ok' => false, 'errors' => ['margin' => 'Margin must be 0% or more and less than 100%.']];
        }

        return PricingCostSettings::saveCategoryMargin($categoryId, $margin === '' ? null : $margin, $adminId);
    }

    /**
     * Save one product's margin override (blank clears it back to inherit).
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function saveProductMargin(int $productId, string $marginRaw, ?int $adminId = null): array
    {
        if ($productId <= 0 || ProductRepository::find($productId) === null) {
            return ['ok' => false, 'errors' => ['product' => 'Product not found.']];
        }
        $margin = trim($marginRaw);
        if ($margin !== '' && (!is_numeric($margin) || (float) $margin < 0 || (float) $margin >= 100)) {
            return ['ok' => false, 'errors' => ['margin' => 'Margin must be 0% or more and less than 100%.']];
        }

        return PricingCostSettings::saveProductMargin($productId, $margin === '' ? null : $margin, $adminId);
    }

    /**
     * Searchable/paginated product list for the margin centre.
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function productsSearch(string $query, int $categoryId, int $page, int $perPage): array
    {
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
            $where[] = '(p.name LIKE ? OR p.sku LIKE ?)';
            $like = '%' . AdminServerList::escapeLike($q) . '%';
            $params[] = $like;
            $params[] = $like;
        }
        if ($categoryId > 0) {
            $where[] = 'p.category_id = ?';
            $params[] = $categoryId;
        }
        $whereSql = implode(' AND ', $where);
        $from = ' FROM products p
                  LEFT JOIN categories c ON c.id = p.category_id
                  LEFT JOIN product_pricing_settings ps ON ps.product_id = p.id
                  WHERE ' . $whereSql;
        $countStmt = $pdo->prepare('SELECT COUNT(*)' . $from);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $stmt = $pdo->prepare(
            'SELECT p.id, p.name, p.sku, p.category_id, c.name AS category_name, ps.margin_pct ' . $from .
            ' ORDER BY p.name ASC, p.id ASC LIMIT ? OFFSET ?'
        );
        $i = 1;
        foreach ($params as $param) {
            $stmt->bindValue($i++, $param);
        }
        $stmt->bindValue($i++, $perPage, PDO::PARAM_INT);
        $stmt->bindValue($i, ($page - 1) * $perPage, PDO::PARAM_INT);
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
     * Bulk margin application. Input:
     *   scope          'all' | 'category' | 'products'
     *   margin_pct     required for every scope ('' = clear overrides instead;
     *                  only valid for scope != 'all')
     *   category_ids[] required for scope=category
     *   product_ids[]  required for scope=products
     *   overwrite      '1' required to replace existing product overrides in
     *                  scope=products (default keeps them)
     *   reset_products '1' also clears product-level margins inside
     *                  scope=category categories (explicit reset)
     *   reset_lower    '1' clears all category + product margin overrides when
     *                  scope=all (explicit reset)
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, errors?: array<string, string>, affected?: int, message?: string}
     */
    public static function bulkApply(array $input, ?int $adminId = null): array
    {
        $scope = (string) ($input['scope'] ?? '');
        if (!in_array($scope, ['all', 'category', 'products'], true)) {
            return ['ok' => false, 'errors' => ['scope' => 'Choose where the margin should be applied.']];
        }

        $marginRaw = trim((string) ($input['margin_pct'] ?? ''));
        $clearing = $marginRaw === '';
        if ($clearing && $scope === 'all') {
            return ['ok' => false, 'errors' => ['margin_pct' => 'Enter a global margin value.']];
        }
        if (!$clearing) {
            if (!is_numeric($marginRaw) || (float) $marginRaw < 0 || (float) $marginRaw >= 100) {
                return ['ok' => false, 'errors' => ['margin_pct' => 'Margin must be 0% or more and less than 100%.']];
            }
            $margin = (float) $marginRaw;
        } else {
            $margin = null;
        }

        Install::ensureConnection();
        $pdo = Database::pdo();

        if ($scope === 'all') {
            $result = self::saveGlobalMargin(['margin_pct' => (string) $margin]);
            if (!$result['ok']) {
                return $result;
            }
            $cleared = 0;
            if (!empty($input['reset_lower'])) {
                $cleared = self::clearProductMargins(null, $pdo)
                    + self::clearCategoryMargins($pdo);
            }

            return [
                'ok' => true,
                'affected' => $cleared,
                'message' => 'Global margin updated'
                    . ($cleared > 0 ? ' and ' . $cleared . ' lower-level override(s) cleared.' : '.'),
            ];
        }

        if ($scope === 'category') {
            $categoryIds = self::ids($input['category_ids'] ?? []);
            if ($categoryIds === []) {
                return ['ok' => false, 'errors' => ['category_ids' => 'Select at least one category.']];
            }
            $affected = 0;
            $lpdo = Database::pdo();
            PricingWriteLock::acquire($lpdo);
            try {
                Database::transaction(function (PDO $pdo) use ($categoryIds, $margin, $input, $adminId, &$affected): void {
                foreach ($categoryIds as $cid) {
                    self::upsertMarginOnly('category_pricing_settings', 'category_id', $cid, $margin, $adminId, $pdo);
                    $affected++;
                }
                if (!empty($input['reset_products'])) {
                    $in = implode(',', array_fill(0, count($categoryIds), '?'));
                    $stmt = $pdo->prepare("SELECT id FROM products WHERE category_id IN ({$in})");
                    $stmt->execute($categoryIds);
                    $affected += self::clearProductMargins(
                        array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []),
                        $pdo
                    );
                }
            });
            } finally {
                PricingWriteLock::release($lpdo);
            }

            return [
                'ok' => true,
                'affected' => $affected,
                'message' => $margin === null
                    ? 'Category margin overrides cleared.'
                    : 'Margin applied to ' . count($categoryIds) . ' categor' . (count($categoryIds) === 1 ? 'y.' : 'ies.'),
            ];
        }

        // scope = products
        $productIds = self::ids($input['product_ids'] ?? []);
        if ($productIds === []) {
            return ['ok' => false, 'errors' => ['product_ids' => 'Select at least one product.']];
        }
        $productIds = ProductRepository::filterExistingProductIds($productIds);
        if ($productIds === []) {
            return ['ok' => false, 'errors' => ['product_ids' => 'Selected products were not found.']];
        }
        $overwrite = !empty($input['overwrite']);
        $affected = 0;
        $skipped = 0;
        $lpdo = Database::pdo();
        PricingWriteLock::acquire($lpdo);
        try {
            Database::transaction(function (PDO $pdo) use ($productIds, $margin, $clearing, $overwrite, $adminId, &$affected, &$skipped): void {
            $existing = self::productMarginOverrides($productIds, $pdo);
            foreach ($productIds as $pid) {
                $hasOverride = array_key_exists($pid, $existing) && $existing[$pid] !== null;
                if (!$clearing && !$overwrite && $hasOverride) {
                    $skipped++;
                    continue;
                }
                if ($clearing && !$hasOverride) {
                    $skipped++;
                    continue;
                }
                self::upsertMarginOnly('product_pricing_settings', 'product_id', $pid, $margin, $adminId, $pdo);
                $affected++;
            }
        });
        } finally {
            PricingWriteLock::release($lpdo);
        }

        $verb = $margin === null ? 'cleared for' : 'applied to';
        $msg = 'Margin ' . $verb . ' ' . $affected . ' product' . ($affected === 1 ? '' : 's') . '.';
        if ($skipped > 0) {
            $msg .= ' ' . $skipped . ' skipped (existing override preserved).';
        }

        return ['ok' => true, 'affected' => $affected, 'message' => $msg];
    }

    /* --------------------------------------------------------- internals */

    /** @return array<int, int> */
    private static function ids(mixed $raw): array
    {
        if (!is_array($raw)) {
            $raw = [$raw];
        }
        $ids = [];
        foreach ($raw as $v) {
            $id = (int) $v;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /** @return array<int, ?float> product_id => margin override */
    private static function productMarginOverrides(array $productIds, PDO $pdo): array
    {
        if ($productIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($productIds), '?'));
        $stmt = $pdo->prepare("SELECT product_id, margin_pct FROM product_pricing_settings WHERE product_id IN ({$in})");
        $stmt->execute($productIds);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(int) $row['product_id']] = $row['margin_pct'] === null ? null : (float) $row['margin_pct'];
        }

        return $out;
    }

    /**
     * Set only margin_pct on an override row, preserving other override
     * columns. Deletes rows that end up fully inherited.
     */
    private static function upsertMarginOnly(string $table, string $ownerCol, int $ownerId, ?float $margin, ?int $adminId, PDO $pdo): void
    {
        $stmt = $pdo->prepare(
            "INSERT INTO {$table} ({$ownerCol}, margin_pct, updated_by) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE margin_pct = VALUES(margin_pct), updated_by = VALUES(updated_by)"
        );
        $stmt->execute([$ownerId, $margin, $adminId]);
        self::deleteFullyInheritedRows($table, $ownerCol, [$ownerId], $pdo);
    }

    private static function clearProductMargins(?array $productIds, PDO $pdo): int
    {
        $sql = 'UPDATE product_pricing_settings SET margin_pct = NULL';
        $params = [];
        if ($productIds !== null) {
            if ($productIds === []) {
                return 0;
            }
            $sql .= ' WHERE product_id IN (' . implode(',', array_fill(0, count($productIds), '?')) . ')';
            $params = $productIds;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $cleared = $stmt->rowCount();
        self::deleteFullyInheritedRows('product_pricing_settings', 'product_id', $productIds, $pdo);

        return $cleared;
    }

    private static function clearCategoryMargins(PDO $pdo): int
    {
        $stmt = $pdo->prepare('UPDATE category_pricing_settings SET margin_pct = NULL');
        $stmt->execute();
        $cleared = $stmt->rowCount();
        self::deleteFullyInheritedRows('category_pricing_settings', 'category_id', null, $pdo);

        return $cleared;
    }

    /** Remove override rows where every column is NULL (fully inherited). */
    private static function deleteFullyInheritedRows(string $table, string $ownerCol, ?array $ids, PDO $pdo): void
    {
        $allNull = 'labour_rate IS NULL AND cutting_rate IS NULL AND washing_rate IS NULL
            AND utilities_rate IS NULL AND other_rate IS NULL
            AND wastage_pct IS NULL AND packaging_charge IS NULL AND margin_pct IS NULL';
        $sql = "DELETE FROM {$table} WHERE {$allNull}";
        $params = [];
        if ($ids !== null) {
            if ($ids === []) {
                return;
            }
            $sql .= " AND {$ownerCol} IN (" . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = $ids;
        }
        $pdo->prepare($sql)->execute($params);
    }
}
