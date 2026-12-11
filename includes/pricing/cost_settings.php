<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine — Phase 2.
 *
 * Cost + margin configuration with per-setting inheritance:
 *
 *   Charges (rate + basis), wastage, packaging and margin are stored as
 *   NULL-able overrides on category_pricing_settings / product_pricing_settings.
 *   A NULL column means "inherit" and an explicit 0 means "no cost" — the two
 *   are never conflated. Globals live in the settings table via AppSettings.
 *
 *   Resolution order per setting:
 *     product override -> category override -> global default
 *     (variant overrides where applicable, e.g. variant packaging charge)
 *
 * No selling price is computed or written here; this is configuration only.
 */
final class PricingCostSettings
{
    /** Charge key => admin label. Keep aligned with *_rate / *_basis columns. */
    public const CHARGES = [
        'labour' => 'Labour charges',
        'cutting' => 'Cutting and chopping',
        'washing' => 'Washing and cleaning',
        'utilities' => 'Electricity and water',
        'other' => 'Other charges',
    ];

    /** Calculation basis for weight/processing charges. */
    public const BASES = [
        'per_kg_purchased' => 'Per kg purchased',
        'per_kg_finished' => 'Per kg prepared',
        'per_packet' => 'Per packet',
    ];

    private const SETTINGS_KEY_PREFIX = 'pricing.cost.';
    private const NUMERIC_MAX = 999999999.99;

    /* ----------------------------------------------------------- globals */

    /**
     * Global defaults read from the settings table.
     * @return array<string, mixed>
     */
    public static function globalDefaults(): array
    {
        $out = ['charges' => []];
        foreach (self::CHARGES as $key => $_label) {
            $out['charges'][$key] = [
                'rate' => (float) self::setting(self::SETTINGS_KEY_PREFIX . $key . '_rate', '0'),
                'basis' => self::normalizeBasis(
                    (string) self::setting(self::SETTINGS_KEY_PREFIX . $key . '_basis', 'per_kg_finished')
                ),
            ];
        }
        $out['wastage_pct'] = (float) self::setting('pricing.wastage_pct', '0');
        $out['packaging_charge'] = (float) self::setting('pricing.packaging_charge', '0');
        $out['margin_pct'] = (float) self::setting('pricing.margin_pct', '0');
        $out['regular_price_markup_pct'] = (float) self::setting('pricing.regular_price_markup_pct', '25');

        return $out;
    }

    /**
     * Save global labour/prep charges, wastage and packaging defaults only.
     * Global margin is saved separately via {@see PricingMarginAdmin::saveGlobalMargin}.
     *
     * When margin_pct is omitted from input (e.g. Cost Settings “Save charges & wastage”),
     * existing margin is left untouched.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function saveGlobals(array $input): array
    {
        $errors = [];
        $batch = [];
        foreach (self::CHARGES as $key => $label) {
            [$rate, $rateErr] = self::parseNumber($input[$key . '_rate'] ?? '', $label, 0);
            if ($rateErr !== null) {
                $errors[$key . '_rate'] = $rateErr;
            }
            $basis = self::normalizeBasis((string) ($input[$key . '_basis'] ?? ''));
            if ($basis === '') {
                $errors[$key . '_basis'] = 'Please choose a calculation basis.';
            }
            if (!isset($errors[$key . '_rate'])) {
                $batch[self::SETTINGS_KEY_PREFIX . $key . '_rate'] = ['value' => self::formatNumber($rate ?? 0.0)];
            }
            if (!isset($errors[$key . '_basis'])) {
                $batch[self::SETTINGS_KEY_PREFIX . $key . '_basis'] = ['value' => $basis];
            }
        }

        [$wastage, $wErr] = self::parseWastage($input['wastage_pct'] ?? '');
        if ($wErr !== null) {
            $errors['wastage_pct'] = $wErr;
        } else {
            $batch['pricing.wastage_pct'] = ['value' => self::formatNumber($wastage ?? 0.0)];
        }

        [$packaging, $pErr] = self::parseNumber($input['packaging_charge'] ?? '', 'Packaging', 0);
        if ($pErr !== null) {
            $errors['packaging_charge'] = $pErr;
        } else {
            $batch['pricing.packaging_charge'] = ['value' => self::formatNumber($packaging ?? 0.0)];
        }

        if (array_key_exists('margin_pct', $input)) {
            [$margin, $mErr] = self::parseMargin($input['margin_pct']);
            if ($mErr !== null) {
                $errors['margin_pct'] = $mErr;
            } else {
                $batch['pricing.margin_pct'] = ['value' => self::formatNumber($margin ?? 0.0)];
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }
        Install::ensureConnection();
        $lpdo = Database::pdo();
        PricingWriteLock::acquire($lpdo);
        try {
            AppSettings::setMany($batch);
        } finally {
            PricingWriteLock::release($lpdo);
        }

        return ['ok' => true];
    }

    /* ------------------------------------------------------ override rows */

    /** @return array<string, mixed>|null raw override row or null */
    public static function categoryOverrides(int $categoryId): ?array
    {
        if ($categoryId <= 0) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM category_pricing_settings WHERE category_id = ? LIMIT 1');
        $stmt->execute([$categoryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return array<string, mixed>|null */
    public static function productOverrides(int $productId): ?array
    {
        if ($productId <= 0) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM product_pricing_settings WHERE product_id = ? LIMIT 1');
        $stmt->execute([$productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Parse override fields from form input. Blank = inherit (null); explicit
     * "0" is preserved as a real zero override.
     *
     * Input conventions per charge key: "<key>_rate" (blank/number) and
     * "<key>_basis". Scalars: wastage_pct, packaging_charge, margin_pct.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, values: array<string, mixed>, errors: array<string, string>}
     */
    public static function parseOverrides(array $input): array
    {
        $errors = [];
        $values = [];
        foreach (self::CHARGES as $key => $label) {
            $raw = $input[$key . '_rate'] ?? '';
            if (self::isBlank($raw)) {
                $values[$key . '_rate'] = null;
                $values[$key . '_basis'] = null;
                continue;
            }
            [$num, $err] = self::parseNumber($raw, $label, 0);
            if ($err !== null) {
                $errors[$key . '_rate'] = $err;
            } else {
                $values[$key . '_rate'] = $num;
            }
            $basis = self::normalizeBasis((string) ($input[$key . '_basis'] ?? ''));
            if ($basis === '') {
                $errors[$key . '_basis'] = 'Choose a calculation basis for the override.';
            } else {
                $values[$key . '_basis'] = $basis;
            }
        }

        foreach (['wastage_pct' => 'Wastage', 'packaging_charge' => 'Packaging'] as $field => $label) {
            $raw = $input[$field] ?? '';
            if (self::isBlank($raw)) {
                $values[$field] = null;
                continue;
            }
            [$num, $err] = self::parseNumber($raw, $label, 0);
            if ($err === null && $field === 'wastage_pct' && $num >= 100.0) {
                $err = 'Wastage must be below 100%.';
            }
            if ($err !== null) {
                $errors[$field] = $err;
            } else {
                $values[$field] = $num;
            }
        }

        $rawMargin = $input['margin_pct'] ?? '';
        if (self::isBlank($rawMargin)) {
            $values['margin_pct'] = null;
        } else {
            [$margin, $err] = self::parseMargin($rawMargin);
            if ($err !== null) {
                $errors['margin_pct'] = $err;
            } else {
                $values['margin_pct'] = $margin;
            }
        }

        return ['ok' => $errors === [], 'values' => $values, 'errors' => $errors];
    }

    /**
     * Upsert a category override row; deletes the row when every setting is
     * inherited so "reset to global" truly removes the override.
     * @param array<string, mixed> $input
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function saveCategoryOverrides(int $categoryId, array $input, ?int $adminId = null): array
    {
        return self::saveOverrides('category_pricing_settings', 'category_id', $categoryId, $input, $adminId);
    }

    /** @param array<string, mixed> $input */
    public static function saveProductOverrides(int $productId, array $input, ?int $adminId = null): array
    {
        return self::saveOverrides('product_pricing_settings', 'product_id', $productId, $input, $adminId);
    }

    /**
     * Set just the margin override for a category (used by the margin centre).
     * @param string|null $marginRaw blank clears the override (inherit)
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function saveCategoryMargin(int $categoryId, ?string $marginRaw, ?int $adminId = null): array
    {
        return self::saveMarginField('category_pricing_settings', 'category_id', $categoryId, $marginRaw, $adminId);
    }

    /** @return array{ok: bool, errors?: array<string, string>} */
    public static function saveProductMargin(int $productId, ?string $marginRaw, ?int $adminId = null): array
    {
        return self::saveMarginField('product_pricing_settings', 'product_id', $productId, $marginRaw, $adminId);
    }

    /* --------------------------------------------------------- resolution */

    /**
     * Resolve every cost setting for a product with its source.
     * @return array<string, mixed> keys: charges(key => rate/basis/source),
     *   wastage_pct, packaging_charge, margin_pct (each value+source),
     *   where source is 'global'|'category'|'product'.
     */
    public static function resolveForProduct(int $productId): array
    {
        $product = ProductRepository::find($productId);
        $categoryId = (int) ($product['category_id'] ?? 0);
        $cat = $categoryId > 0 ? self::categoryOverrides($categoryId) : null;

        return self::resolveFromRows(
            self::productOverrides($productId),
            $cat,
            self::globalDefaults()
        );
    }

    /**
     * Pure resolution variant for batch calculations — resolves every setting
     * for a product from pre-fetched override rows (product -> category ->
     * global). Same logic as resolveForProduct without the per-product queries.
     * @param array<string, mixed>|null $prod raw product_pricing_settings row
     * @param array<string, mixed>|null $cat raw category_pricing_settings row
     * @param array<string, mixed> $global globalDefaults()
     * @return array<string, mixed>
     */
    public static function resolveFromRows(?array $prod, ?array $cat, array $global): array
    {
        $resolved = ['charges' => []];
        foreach (self::CHARGES as $key => $_label) {
            $resolved['charges'][$key] = self::resolveCharge($key, $prod, $cat, $global);
        }
        foreach (['wastage_pct', 'packaging_charge', 'margin_pct'] as $field) {
            $resolved[$field] = self::resolveScalar($field, $prod, $cat, $global);
        }

        return $resolved;
    }

    /**
     * Pure margin resolution from pre-fetched rows (product -> category -> global).
     * @return array{value: float, source: string}
     */
    public static function resolveMarginFromRows(?array $prod, ?array $cat, array $global): array
    {
        return self::resolveScalar('margin_pct', $prod, $cat, $global);
    }

    /**
     * Pure packaging resolution from pre-fetched rows:
     *   variant (variant_cost_settings.packaging_charge) -> product -> category
     *   -> pack-size default matched on variant qty/unit -> global.
     * @param array<string, mixed>|null $vcost raw variant_cost_settings row
     * @param array<int, array<string, mixed>>|null $packDefaults pack-size default rows
     * @return array{value: float, source: string}
     */
    public static function resolvePackagingChargeFromRows(?array $vcost, ?array $prod, ?array $cat, array $global, ?array $packDefaults = null): array
    {
        if ($vcost !== null && $vcost['packaging_charge'] !== null) {
            return ['value' => (float) $vcost['packaging_charge'], 'source' => 'variant'];
        }
        if ($prod !== null && $prod['packaging_charge'] !== null) {
            return ['value' => (float) $prod['packaging_charge'], 'source' => 'product'];
        }
        if ($cat !== null && $cat['packaging_charge'] !== null) {
            return ['value' => (float) $cat['packaging_charge'], 'source' => 'category'];
        }
        if ($vcost !== null && $vcost['qty'] !== null && $vcost['qty_unit'] !== null) {
            $pack = self::packDefaultFor((float) $vcost['qty'], (string) $vcost['qty_unit'], $packDefaults);
            if ($pack !== null) {
                return ['value' => (float) $pack['charge'], 'source' => 'pack_default'];
            }
        }

        return ['value' => (float) $global['packaging_charge'], 'source' => 'global'];
    }

    /**
     * Effective margin for a product: product -> category -> global.
     * @return array{value: float, source: string}
     */
    public static function resolveMargin(int $productId): array
    {
        $product = ProductRepository::find($productId);
        $cat = null;
        if ($product && (int) ($product['category_id'] ?? 0) > 0) {
            $cat = self::categoryOverrides((int) $product['category_id']);
        }

        return self::resolveScalar('margin_pct', self::productOverrides($productId), $cat, self::globalDefaults());
    }

    /**
     * Packaging charge for a variant:
     *   variant override -> product override -> category override
     *   -> matching pack-size default (variant qty/unit, unit-converted)
     *   -> global packaging charge.
     * @return array{value: float, source: string}
     */
    public static function resolvePackagingCharge(int $variantId): array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT v.product_id, vc.qty, vc.qty_unit, vc.packaging_charge
             FROM product_variants v
             LEFT JOIN variant_cost_settings vc ON vc.variant_id = v.id
             WHERE v.id = ? LIMIT 1'
        );
        $stmt->execute([$variantId]);
        $variant = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$variant) {
            return ['value' => 0.0, 'source' => 'global'];
        }

        $productId = (int) $variant['product_id'];
        $product = ProductRepository::find($productId);
        $prod = self::productOverrides($productId);
        $categoryId = (int) ($product['category_id'] ?? 0);
        $cat = $categoryId > 0 ? self::categoryOverrides($categoryId) : null;

        return self::resolvePackagingChargeFromRows($variant, $prod, $cat, self::globalDefaults());
    }

    /* ------------------------------------------------------ pack defaults */

    /** @return array<int, array<string, mixed>> */
    public static function packDefaults(): array
    {
        if (!Install::isSchemaReady()) {
            return [];
        }
        try {
            $rows = Database::pdo()
                ->query('SELECT * FROM pricing_pack_defaults ORDER BY sort_order ASC, qty ASC')
                ->fetchAll(PDO::FETCH_ASSOC);

            return $rows ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Find the pack-size default whose qty+unit equals the given qty+unit
     * after unit conversion (250 g matches 0.25 kg etc.). Returns null when
     * units are incompatible or no size matches.
     * @param array<int, array<string, mixed>>|null $defaults pre-fetched rows for batch use
     * @return array<string, mixed>|null
     */
    public static function packDefaultFor(float $qty, string $unit, ?array $defaults = null): ?array
    {
        $base = PricingUnits::baseQty($qty, $unit);
        if ($base === null) {
            return null;
        }
        foreach ($defaults ?? self::packDefaults() as $row) {
            $rowBase = PricingUnits::baseQty((float) $row['qty'], (string) $row['qty_unit']);
            if ($rowBase !== null
                && PricingUnits::compatible((string) $row['qty_unit'], $unit)
                && abs($rowBase - $base) < 0.0005
            ) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Replace the pack-size default table wholesale from a posted row set.
     * @param array<int, array<string, mixed>> $rows qty, qty_unit, charge
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function savePackDefaults(array $rows): array
    {
        $clean = [];
        $seen = [];
        $errors = [];
        foreach ($rows as $i => $row) {
            $qty = self::parseNumber($row['qty'] ?? '', 'Pack size', 0.0001);
            if ($qty[1] !== null) {
                $errors['pack_' . $i] = $qty[1];
                continue;
            }
            $unit = PricingUnits::normalize((string) ($row['qty_unit'] ?? ''));
            if ($unit === '') {
                $errors['pack_' . $i] = 'Choose a valid pack unit.';
                continue;
            }
            [$charge, $cErr] = self::parseNumber($row['charge'] ?? '', 'Packaging charge', 0);
            if ($cErr !== null) {
                $errors['pack_' . $i] = $cErr;
                continue;
            }
            $key = round($qty[0], 3) . '|' . $unit;
            if (isset($seen[$key])) {
                $errors['pack_' . $i] = 'Duplicate pack size.';
                continue;
            }
            $seen[$key] = true;
            $clean[] = ['qty' => $qty[0], 'qty_unit' => $unit, 'charge' => $charge];
        }
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        Install::ensureConnection();
        $lpdo = Database::pdo();
        PricingWriteLock::acquire($lpdo);
        try {
            Database::transaction(function (PDO $pdo) use ($clean): void {
            $pdo->exec('DELETE FROM pricing_pack_defaults');
            $stmt = $pdo->prepare(
                'INSERT INTO pricing_pack_defaults (qty, qty_unit, charge, sort_order) VALUES (?, ?, ?, ?)'
            );
            $order = 10;
            foreach ($clean as $row) {
                $stmt->execute([$row['qty'], $row['qty_unit'], $row['charge'], $order]);
                $order += 10;
            }
        });
        } finally {
            PricingWriteLock::release($lpdo);
        }

        return ['ok' => true];
    }

    /* --------------------------------------------------------- internals */

    private static function setting(string $key, string $default): ?string
    {
        try {
            return AppSettings::get($key, $default);
        } catch (Throwable $e) {
            return $default;
        }
    }

    public static function normalizeBasis(string $basis): string
    {
        $b = strtolower(trim($basis));

        return isset(self::BASES[$b]) ? $b : '';
    }

    private static function isBlank(mixed $raw): bool
    {
        return $raw === null || trim((string) $raw) === '';
    }

    /**
     * @return array{0: ?float, 1: ?string} value and error message (null = ok)
     */
    private static function parseNumber(mixed $raw, string $label, float $min, ?float $max = null): array
    {
        $raw = trim((string) $raw);
        if ($raw === '' || !is_numeric($raw)) {
            return [null, $label . ' must be a number.'];
        }
        $num = (float) $raw;
        if ($num < $min) {
            return [null, $label . ' cannot be less than ' . self::formatNumber($min) . '.'];
        }
        if ($num > self::NUMERIC_MAX) {
            return [null, $label . ' is too large.'];
        }
        if ($max !== null && $num > $max) {
            return [null, $label . ' cannot exceed ' . self::formatNumber($max) . '.'];
        }

        return [$num, null];
    }

    /** Wastage is 0% inclusive and strictly below 100% (a 100% loss leaves nothing to sell). */
    private static function parseWastage(mixed $raw): array
    {
        [$num, $err] = self::parseNumber($raw, 'Wastage', 0);
        if ($err === null && $num >= 100.0) {
            return [null, 'Wastage must be below 100%.'];
        }

        return [$num, $err];
    }

    /** Margin is gross margin on selling price: 0% inclusive, 100% exclusive. */
    private static function parseMargin(mixed $raw): array
    {
        [$num, $err] = self::parseNumber($raw, 'Margin', 0);
        if ($err === null && $num !== null && $num >= 100) {
            return [null, 'Margin must be less than 100%.'];
        }

        return [$num, $err];
    }

    private static function formatNumber(float $num): string
    {
        $s = rtrim(rtrim(number_format($num, 4, '.', ''), '0'), '.');

        return $s === '' || $s === '-0' ? '0' : $s;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, errors?: array<string, string>}
     */
    private static function saveOverrides(string $table, string $ownerCol, int $ownerId, array $input, ?int $adminId): array
    {
        if ($ownerId <= 0) {
            return ['ok' => false, 'errors' => ['pricing' => 'Save the record first.']];
        }
        $parsed = self::parseOverrides($input);
        if (!$parsed['ok']) {
            return ['ok' => false, 'errors' => $parsed['errors']];
        }
        $values = $parsed['values'];
        $allNull = true;
        foreach ($values as $v) {
            if ($v !== null) {
                $allNull = false;
                break;
            }
        }
        $pdo = Database::pdo();
        PricingWriteLock::acquire($pdo);
        try {
            if ($allNull) {
                $pdo->prepare("DELETE FROM {$table} WHERE {$ownerCol} = ?")->execute([$ownerId]);

                return ['ok' => true];
            }

            $cols = array_keys($values);
            $insertCols = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $cols));
            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            $updates = implode(', ', array_map(
                static fn (string $c): string => '`' . $c . '` = VALUES(`' . $c . '`)',
                $cols
            ));
            $stmt = $pdo->prepare(
                "INSERT INTO {$table} ({$ownerCol}, {$insertCols}, updated_by) VALUES (?, {$placeholders}, ?)
                 ON DUPLICATE KEY UPDATE {$updates}, updated_by = VALUES(updated_by)"
            );
            $params = array_merge([$ownerId], array_values($values), [$adminId]);
            $stmt->execute($params);

            return ['ok' => true];
        } finally {
            PricingWriteLock::release($pdo);
        }
    }

    /** @return array{ok: bool, errors?: array<string, string>} */
    private static function saveMarginField(string $table, string $ownerCol, int $ownerId, ?string $marginRaw, ?int $adminId): array
    {
        $existing = $table === 'category_pricing_settings'
            ? self::categoryOverrides($ownerId)
            : self::productOverrides($ownerId);
        $input = [];
        foreach (self::CHARGES as $key => $_l) {
            $input[$key . '_rate'] = $existing[$key . '_rate'] ?? null;
            $input[$key . '_basis'] = $existing[$key . '_basis'] ?? null;
        }
        foreach (['wastage_pct', 'packaging_charge'] as $field) {
            $input[$field] = $existing[$field] ?? null;
        }
        $input['margin_pct'] = $marginRaw === null || trim($marginRaw) === '' ? null : trim($marginRaw);

        return self::saveOverrides($table, $ownerCol, $ownerId, $input, $adminId);
    }

    /**
     * @param array<string, mixed>|null $prod @param array<string, mixed>|null $cat
     * @return array{rate: float, basis: string, source: string}
     */
    private static function resolveCharge(string $key, ?array $prod, ?array $cat, array $global): array
    {
        foreach ([['product', $prod], ['category', $cat]] as [$source, $row]) {
            if ($row !== null && $row[$key . '_rate'] !== null) {
                return [
                    'rate' => (float) $row[$key . '_rate'],
                    'basis' => self::normalizeBasis((string) $row[$key . '_basis']) ?: $global['charges'][$key]['basis'],
                    'source' => $source,
                ];
            }
        }

        return [
            'rate' => (float) $global['charges'][$key]['rate'],
            'basis' => $global['charges'][$key]['basis'],
            'source' => 'global',
        ];
    }

    /** @return array{value: float, source: string} */
    private static function resolveScalar(string $field, ?array $prod, ?array $cat, array $global): array
    {
        if ($prod !== null && $prod[$field] !== null) {
            return ['value' => (float) $prod[$field], 'source' => 'product'];
        }
        if ($cat !== null && $cat[$field] !== null) {
            return ['value' => (float) $cat[$field], 'source' => 'category'];
        }

        return ['value' => (float) $global[$field], 'source' => 'global'];
    }
}
