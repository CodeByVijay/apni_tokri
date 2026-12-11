<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine — Phase 2.
 *
 * Product-side costing configuration:
 *   - product_ingredients  : raw material / combo ingredient mapping.
 *     variant_id NULL = base recipe (applies to every variant, scaled by the
 *     variant's recipe_multiplier); a specific variant_id overrides the base
 *     row for the same material on that variant.
 *   - variant_cost_settings: finished qty/unit, recipe multiplier, packaging
 *     and variant-specific charges per variant.
 *
 * Configuration only — nothing here touches product selling prices.
 */
final class ProductCosting
{
    /** Wastage override range (%). */
    private const WASTAGE_MAX = 100.0;
    private const NUMERIC_MAX = 999999999.99;

    /* ------------------------------------------------------- ingredients */

    /**
     * Ingredient rows for the product edit screen, joined with material
     * details so admins always see the shared purchase rate and status.
     * @return array<int, array<string, mixed>>
     */
    public static function ingredientsForAdmin(int $productId): array
    {
        if ($productId <= 0 || !Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT i.*, rm.name AS material_name, rm.code AS material_code,
                    rm.purchase_unit AS material_unit, rm.purchase_rate AS material_rate,
                    rm.is_active AS material_active,
                    v.name AS scope_variant_name
             FROM product_ingredients i
             JOIN raw_materials rm ON rm.id = i.raw_material_id
             LEFT JOIN product_variants v ON v.id = i.variant_id
             WHERE i.product_id = ?
             ORDER BY i.sort_order ASC, i.id ASC'
        );
        $stmt->execute([$productId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Parse ingredient rows from POST. Arrays:
     *   ing_material[], ing_qty[], ing_unit[], ing_wastage[], ing_scope[]
     * scope is '' for the base recipe or a variant id.
     * @return array<int, array<string, mixed>>
     */
    public static function ingredientsFromPost(array $post): array
    {
        $materials = $post['ing_material'] ?? [];
        if (!is_array($materials)) {
            return [];
        }
        $qtys = self::postArray($post['ing_qty'] ?? []);
        $units = self::postArray($post['ing_unit'] ?? []);
        $wastages = self::postArray($post['ing_wastage'] ?? []);
        $scopes = self::postArray($post['ing_scope'] ?? []);
        $rows = [];
        foreach ($materials as $i => $materialId) {
            $materialId = trim((string) $materialId);
            $qty = trim((string) ($qtys[$i] ?? ''));
            $unit = trim((string) ($units[$i] ?? ''));
            $wastage = trim((string) ($wastages[$i] ?? ''));
            if ($qty === '' && $wastage === '') {
                $unit = '';
            }
            $scope = trim((string) ($scopes[$i] ?? ''));
            // Skip untouched template rows (empty first row before cloning).
            if ($materialId === '' && $qty === '' && $unit === '' && $wastage === '') {
                continue;
            }
            if ($materialId === '') {
                continue;
            }
            $rows[] = [
                'raw_material_id' => (int) $materialId,
                'qty' => $qty,
                'qty_unit' => $unit,
                'wastage_pct' => $wastage,
                'variant_id' => $scope === '' ? 0 : (int) $scope,
            ];
        }

        return $rows;
    }

    /**
     * Validate and replace all ingredient rows for a product (transactional).
     * @param array<int, array<string, mixed>> $rows rows from ingredientsFromPost
     * @param array<int, int> $allowedVariantIds variant ids owned by the product
     * @return array{ok: bool, errors?: array<string, string>}
     */
    /**
     * Whether the ingredient rows represent a single-material product that is
     * eligible for simple fresh-cut setup. Zero rows = eligible (fresh setup).
     *
     * @param array<int, array<string, mixed>> $rows rows from self::ingredients()
     * @return array{eligible: bool, material_id: int|null}
     */
    public static function simpleModeState(array $rows): array
    {
        $materials = [];
        foreach ($rows as $row) {
            $materials[(int) ($row['raw_material_id'] ?? 0)] = true;
        }
        if (count($materials) > 1) {
            return ['eligible' => false, 'material_id' => null];
        }
        $mid = $materials === [] ? null : (int) array_key_first($materials);

        return ['eligible' => true, 'material_id' => $mid];
    }

    public const SETUP_SINGLE = 'single';
    public const SETUP_MULTI = 'multi';

    /** Category slugs that default new costing setups to multi-ingredient mode. */
    public const MULTI_INGREDIENT_CATEGORY_SLUGS = [
        'ready-to-cook-combos',
    ];

    public static function productCategoryId(int $productId): int
    {
        if ($productId <= 0 || !Install::isSchemaReady()) {
            return 0;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT category_id FROM products WHERE id = ? LIMIT 1');
        $stmt->execute([$productId]);
        $cid = $stmt->fetchColumn();

        return $cid === false ? 0 : (int) $cid;
    }

    public static function categoryPrefersMultiIngredient(int $categoryId): bool
    {
        if ($categoryId <= 0 || !Install::isSchemaReady()) {
            return false;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT slug FROM categories WHERE id = ? LIMIT 1');
        $stmt->execute([$categoryId]);
        $slug = strtolower(trim((string) ($stmt->fetchColumn() ?: '')));

        return $slug !== '' && in_array($slug, self::MULTI_INGREDIENT_CATEGORY_SLUGS, true);
    }

    /**
     * Saved recipes with 2+ materials always stay in multi mode; never auto-shrink.
     *
     * @param array<int, array<string, mixed>> $ingredientRows rows from ingredientsForAdmin
     */
    public static function resolveSetupMode(int $productId, array $ingredientRows, int $categoryId, ?string $postedMode = null): string
    {
        $materialIds = [];
        foreach ($ingredientRows as $row) {
            $mid = (int) ($row['raw_material_id'] ?? 0);
            if ($mid > 0) {
                $materialIds[$mid] = true;
            }
        }
        if (count($materialIds) > 1) {
            return self::SETUP_MULTI;
        }
        if ($postedMode === self::SETUP_SINGLE || $postedMode === self::SETUP_MULTI) {
            return $postedMode;
        }
        if ($categoryId <= 0 && $productId > 0) {
            $categoryId = self::productCategoryId($productId);
        }
        if (self::categoryPrefersMultiIngredient($categoryId)) {
            return self::SETUP_MULTI;
        }

        return self::SETUP_SINGLE;
    }

    /** @return list<string> Customer-facing ingredient names from product attributes (display only). */
    public static function attributeIngredientNames(array $attributes): array
    {
        foreach ($attributes as $a) {
            $key = strtolower(trim((string) ($a['attr_key'] ?? $a['label'] ?? '')));
            if ($key !== 'ingredients' && !str_contains($key, 'ingredient')) {
                continue;
            }
            $raw = trim((string) ($a['attr_value'] ?? $a['value'] ?? ''));
            if ($raw === '') {
                return [];
            }
            $parts = preg_split('/\s*(?:,|;|&|\band\b)\s*/iu', $raw) ?: [];
            $out = [];
            foreach ($parts as $p) {
                $p = trim((string) $p);
                if ($p !== '') {
                    $out[] = $p;
                }
            }

            return array_values(array_unique($out));
        }

        return [];
    }

    /**
     * Suggest raw materials for attribute names — never auto-create materials.
     *
     * @param array<int, array<string, mixed>> $materials RawMaterialRepository::listAll()
     * @return list<array{name: string, material_id: int|null, material_label: string|null, match: string}>
     */
    public static function suggestMaterialsForNames(array $names, array $materials): array
    {
        $byNorm = [];
        foreach ($materials as $m) {
            $mid = (int) ($m['id'] ?? 0);
            if ($mid <= 0) {
                continue;
            }
            $label = trim((string) ($m['name'] ?? ''));
            $norm = strtolower($label);
            if ($norm !== '') {
                $byNorm[$norm] = ['id' => $mid, 'label' => $label];
            }
        }
        $suggestions = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }
            $norm = strtolower($name);
            $hit = $byNorm[$norm] ?? null;
            $match = 'none';
            if ($hit !== null) {
                $match = 'exact';
            } else {
                foreach ($byNorm as $mn => $row) {
                    if (str_contains($mn, $norm) || str_contains($norm, $mn)) {
                        $hit = $row;
                        $match = 'partial';
                        break;
                    }
                }
            }
            $suggestions[] = [
                'name' => $name,
                'material_id' => $hit !== null ? (int) $hit['id'] : null,
                'material_label' => $hit !== null ? (string) $hit['label'] : null,
                'match' => $match,
            ];
        }

        return $suggestions;
    }

    /**
     * Expand simple fresh-cut input into ordinary variant-scope ingredient rows.
     * Business rule (approved): for a single-ingredient fresh-cut product the
     * usable ingredient quantity equals the confirmed finished pack quantity;
     * the calculator then applies wastage to determine the purchased quantity.
     * Pack quantities are never guessed — every variant must have an explicit
     * pack quantity in the same submission.
     *
     * @param array<int, array<string, mixed>> $vcostRows variant_id => vcost input rows (qty, qty_unit, ...)
     * @param list<int> $variantIds all variant ids of the product
     * @return array{ok: bool, rows?: list<array<string, mixed>>, errors?: array<string, string>}
     */
    public static function expandSimpleRows(int $materialId, string $wastageRaw, array $vcostRows, array $variantIds, array $variantNames = []): array
    {
        if ($materialId <= 0) {
            return ['ok' => false, 'errors' => ['simple_material' => 'Choose the vegetable or ingredient this product is made from.']];
        }
        $material = null;
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare('SELECT id, name, purchase_unit, is_active FROM raw_materials WHERE id = ?');
            $stmt->execute([$materialId]);
            $material = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $material = null;
        }
        if ($material === null) {
            return ['ok' => false, 'errors' => ['simple_material' => 'Choose a valid vegetable or ingredient.']];
        }
        if ((int) $material['is_active'] !== 1) {
            return ['ok' => false, 'errors' => ['simple_material' => (string) $material['name'] . ' is inactive — reactivate it in Raw Materials first.']];
        }
        $errors = [];
        $rows = [];
        foreach ($variantIds as $vid) {
            $vid = (int) $vid;
            $vc = $vcostRows[$vid] ?? [];
            $pqty = trim((string) ($vc['qty'] ?? ''));
            $punit = trim((string) ($vc['qty_unit'] ?? ''));
            $vname = trim((string) ($variantNames[$vid] ?? ('pack size #' . $vid)));
            if ($pqty === '' || (float) $pqty <= 0.0) {
                $errors['simple_qty_' . $vid] = 'Enter the finished pack quantity for ' . $vname . ' — simple setup needs the actual pack quantity.';
                continue;
            }
            $conv = PricingUnits::convert((float) $pqty, $punit, (string) $material['purchase_unit']);
            if ($conv === null) {
                $errors['simple_qty_' . $vid] = $vname . ': pack quantity is in ' . $punit . ' but ' . (string) $material['name'] . ' is purchased by ' . (string) $material['purchase_unit'] . ' — use matching units or update the purchase unit in Raw Materials.';
                continue;
            }
            $rows[] = [
                'raw_material_id' => $materialId,
                'qty' => (float) $pqty,
                'qty_unit' => $punit,
                'wastage_pct' => $wastageRaw,
                'scope' => 'variant',
                'variant_id' => $vid,
            ];
        }
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        return ['ok' => true, 'rows' => $rows];
    }

    public static function saveIngredients(int $productId, array $rows, array $allowedVariantIds): array
    {
        if ($productId <= 0) {
            return ['ok' => false, 'errors' => ['ingredients' => 'Save the product first.']];
        }
        $allowed = array_flip(array_map('intval', $allowedVariantIds));
        $errors = [];
        $clean = [];
        $seen = [];

        if ($rows !== []) {
            Install::ensureConnection();
            $materialIds = [];
            foreach ($rows as $row) {
                $mid = (int) ($row['raw_material_id'] ?? 0);
                if ($mid > 0) {
                    $materialIds[$mid] = true;
                }
            }
            $materials = self::materialsByIds(array_keys($materialIds));
            $existingKeys = self::existingIngredientKeys($productId);

            foreach ($rows as $i => $row) {
                $label = 'Ingredient ' . ($i + 1);
                $mid = (int) ($row['raw_material_id'] ?? 0);
                if ($mid <= 0) {
                    $errors['ing_' . $i] = $label . ': choose a raw material.';
                    continue;
                }
                $material = $materials[$mid] ?? null;
                if ($material === null) {
                    $errors['ing_' . $i] = $label . ': raw material not found.';
                    continue;
                }

                $variantId = (int) ($row['variant_id'] ?? 0);
                if ($variantId < 0 || ($variantId > 0 && !isset($allowed[$variantId]))) {
                    $errors['ing_' . $i] = $label . ': invalid variant scope.';
                    continue;
                }
                $key = $mid . '|' . $variantId;
                if (isset($seen[$key])) {
                    $errors['ing_' . $i] = $label . ': duplicate ingredient.';
                    continue;
                }
                $seen[$key] = true;

                // New mappings must target active materials; an existing row
                // mapped to a now-inactive material is kept (shown flagged).
                if (!(int) $material['is_active'] && !isset($existingKeys[$key])) {
                    $errors['ing_' . $i] = $label . ': "' . $material['name'] . '" is inactive and cannot be newly mapped.';
                    continue;
                }

                $qtyRaw = trim((string) ($row['qty'] ?? ''));
                $unitRaw = trim((string) ($row['qty_unit'] ?? ''));
                $wastageRaw = $row['wastage_pct'] ?? '';
                $wastageFilled = $wastageRaw !== null && trim((string) $wastageRaw) !== '';
                if ($qtyRaw === '' && $unitRaw === '' && !$wastageFilled) {
                    $clean[] = [
                        'raw_material_id' => $mid,
                        'variant_id' => $variantId > 0 ? $variantId : null,
                        'qty' => null,
                        'qty_unit' => null,
                        'wastage_pct' => null,
                    ];
                    continue;
                }
                if ($qtyRaw === '' xor $unitRaw === '') {
                    $errors['ing_' . $i] = $label . ': enter both quantity and unit, or leave both blank until costing is ready.';
                    continue;
                }

                [$qty, $qtyErr] = self::num($qtyRaw, 'quantity', 0.0001);
                if ($qtyErr !== null) {
                    $errors['ing_' . $i] = $label . ': ' . $qtyErr;
                    continue;
                }
                $unit = PricingUnits::normalize($unitRaw);
                if ($unit === '') {
                    $errors['ing_' . $i] = $label . ': choose a valid quantity unit.';
                    continue;
                }
                $purchaseUnit = PricingUnits::normalize((string) ($material['purchase_unit'] ?? ''));
                if ($purchaseUnit !== '' && !PricingUnits::compatible($unit, $purchaseUnit)) {
                    $errors['ing_' . $i] = $label . ': ' . (string) $material['name'] . ' is purchased by ' . $material['purchase_unit'] . ' — enter its quantity in ' . $material['purchase_unit'] . ', or update its purchase unit in Raw Materials if you buy it by weight or volume.';
                    continue;
                }

                $wastage = $wastageRaw;
                if ($wastage === null || trim((string) $wastage) === '') {
                    $wastageVal = null;
                } else {
                    [$wastageVal, $wErr] = self::num($wastage, 'wastage', 0);
                    if ($wErr === null && $wastageVal !== null && $wastageVal >= self::WASTAGE_MAX) {
                        $wErr = 'Wastage must be below ' . rtrim(rtrim(number_format(self::WASTAGE_MAX, 4, '.', ''), '0'), '.') . '%.';
                    }
                    if ($wErr !== null) {
                        $errors['ing_' . $i] = $label . ': ' . $wErr;
                        continue;
                    }
                }

                $clean[] = [
                    'raw_material_id' => $mid,
                    'variant_id' => $variantId > 0 ? $variantId : null,
                    'qty' => $qty,
                    'qty_unit' => $unit,
                    'wastage_pct' => $wastageVal,
                ];
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        Install::ensureConnection();
        $lpdo = Database::pdo();
        PricingWriteLock::acquire($lpdo);
        try {
            Database::transaction(function (PDO $pdo) use ($productId, $clean): void {
            $pdo->prepare('DELETE FROM product_ingredients WHERE product_id = ?')->execute([$productId]);
            $stmt = $pdo->prepare(
                'INSERT INTO product_ingredients
                    (product_id, raw_material_id, variant_id, variant_scope, qty, qty_unit, wastage_pct, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $order = 10;
            foreach ($clean as $row) {
                $stmt->execute([
                    $productId,
                    $row['raw_material_id'],
                    $row['variant_id'],
                    $row['variant_id'] ?? 0,
                    $row['qty'],
                    $row['qty_unit'],
                    $row['wastage_pct'],
                    $order,
                ]);
                $order += 10;
            }
        });
        } finally {
            PricingWriteLock::release($lpdo);
        }

        return ['ok' => true];
    }

    /* ------------------------------------------------------ variant costs */

    /**
     * Variant cost config keyed by variant_id for the product edit screen.
     * @return array<int, array<string, mixed>>
     */
    public static function variantCostsForAdmin(int $productId): array
    {
        if ($productId <= 0 || !Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT vc.*, v.name AS variant_name
             FROM variant_cost_settings vc
             JOIN product_variants v ON v.id = vc.variant_id
             WHERE v.product_id = ?'
        );
        $stmt->execute([$productId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(int) $row['variant_id']] = $row;
        }

        return $out;
    }

    /**
     * Parse vcost[<variantId>][field] arrays from POST.
     * @return array<int, array<string, mixed>> keyed by variant id
     */
    public static function variantCostsFromPost(array $post): array
    {
        $rows = $post['vcost'] ?? [];
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $variantId => $row) {
            $vid = (int) $variantId;
            if ($vid <= 0 || !is_array($row)) {
                continue;
            }
            $out[$vid] = [
                'qty' => trim((string) ($row['qty'] ?? '')),
                'qty_unit' => trim((string) ($row['qty_unit'] ?? '')),
                'recipe_multiplier' => trim((string) ($row['recipe_multiplier'] ?? '')),
                'packaging_charge' => trim((string) ($row['packaging_charge'] ?? '')),
                'prep_charge' => trim((string) ($row['prep_charge'] ?? '')),
                'other_charge' => trim((string) ($row['other_charge'] ?? '')),
            ];
        }

        return $out;
    }

    /**
     * Upsert variant cost rows for the given posted set. Rows that are fully
     * blank clear any existing config for that variant. Only variant ids the
     * product actually owns are accepted — anything else is ignored.
     * @param array<int, array<string, mixed>> $rows from variantCostsFromPost
     * @param array<int, int> $allowedVariantIds saved variant ids for the product
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function saveVariantCosts(int $productId, array $rows, array $allowedVariantIds): array
    {
        if ($productId <= 0) {
            return ['ok' => false, 'errors' => ['variant_costs' => 'Save the product first.']];
        }
        $allowed = array_flip(array_map('intval', $allowedVariantIds));
        $errors = [];
        $toWrite = [];
        foreach ($rows as $variantId => $row) {
            if (!isset($allowed[$variantId])) {
                continue;
            }
            $blank = true;
            foreach ($row as $v) {
                if (trim((string) $v) !== '') {
                    $blank = false;
                    break;
                }
            }
            if ($blank) {
                $toWrite[$variantId] = null;
                continue;
            }

            $qtyRaw = trim((string) ($row['qty'] ?? ''));
            $unitRaw = trim((string) ($row['qty_unit'] ?? ''));
            if ($qtyRaw === '' && $unitRaw === '') {
                $qty = null;
                $unit = null;
            } else {
                [$qty, $err] = self::num($qtyRaw, 'quantity', 0.0001);
                if ($err !== null) {
                    $errors['vcost_' . $variantId] = 'Variant quantity: ' . $err;
                    continue;
                }
                $unit = PricingUnits::normalize($unitRaw);
                if ($unit === '') {
                    $errors['vcost_' . $variantId] = 'Variant quantity unit is invalid.';
                    continue;
                }
            }

            $clean = ['qty' => $qty ?? null, 'qty_unit' => $unit ?? null];
            $ok = true;
            foreach ([
                'recipe_multiplier' => 'Recipe multiplier',
                'packaging_charge' => 'Packaging charge',
                'prep_charge' => 'Preparation charge',
                'other_charge' => 'Other charge',
            ] as $field => $label) {
                $raw = trim((string) ($row[$field] ?? ''));
                if ($raw === '') {
                    $clean[$field] = null;
                    continue;
                }
                [$num, $err] = self::num($raw, $label, $field === 'recipe_multiplier' ? 0.0001 : 0);
                if ($err !== null) {
                    $errors['vcost_' . $variantId] = $label . ': ' . $err;
                    $ok = false;
                    break;
                }
                $clean[$field] = $num;
            }
            if ($ok) {
                $toWrite[$variantId] = $clean;
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        Install::ensureConnection();
        $lpdo = Database::pdo();
        PricingWriteLock::acquire($lpdo);
        try {
            Database::transaction(function (PDO $pdo) use ($toWrite): void {
            $del = $pdo->prepare('DELETE FROM variant_cost_settings WHERE variant_id = ?');
            $ins = $pdo->prepare(
                'INSERT INTO variant_cost_settings
                    (variant_id, qty, qty_unit, recipe_multiplier, packaging_charge, prep_charge, other_charge)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    qty = VALUES(qty), qty_unit = VALUES(qty_unit),
                    recipe_multiplier = VALUES(recipe_multiplier),
                    packaging_charge = VALUES(packaging_charge),
                    prep_charge = VALUES(prep_charge), other_charge = VALUES(other_charge)'
            );
            foreach ($toWrite as $variantId => $row) {
                if ($row === null) {
                    $del->execute([$variantId]);
                } else {
                    $ins->execute([
                        $variantId,
                        $row['qty'],
                        $row['qty_unit'],
                        $row['recipe_multiplier'],
                        $row['packaging_charge'],
                        $row['prep_charge'],
                        $row['other_charge'],
                    ]);
                }
            }
        });
        } finally {
            PricingWriteLock::release($lpdo);
        }

        return ['ok' => true];
    }

    /* --------------------------------------------------------- internals */

    /** @return array<int, array<string, mixed>> */
    private static function materialsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::pdo()->prepare(
            "SELECT id, name, purchase_unit, purchase_rate, is_active FROM raw_materials WHERE id IN ({$in})"
        );
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(int) $row['id']] = $row;
        }

        return $out;
    }

    /** @return array<string, true> keys "materialId|variantId" currently stored */
    private static function existingIngredientKeys(int $productId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT raw_material_id, variant_scope FROM product_ingredients WHERE product_id = ?'
        );
        $stmt->execute([$productId]);
        $keys = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $keys[(int) $row['raw_material_id'] . '|' . (int) $row['variant_scope']] = true;
        }

        return $keys;
    }

    /** @return array<int, string> */
    private static function postArray(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return array{0: ?float, 1: ?string} */
    private static function num(mixed $raw, string $label, float $min, ?float $max = null): array
    {
        $raw = trim((string) $raw);
        if ($raw === '' || !is_numeric($raw)) {
            return [null, ucfirst($label) . ' must be a number.'];
        }
        $num = (float) $raw;
        if ($num < $min) {
            return [null, ucfirst($label) . ' must be at least ' . rtrim(rtrim(number_format($min, 4, '.', ''), '0'), '.') . '.'];
        }
        if ($max !== null && $num > $max) {
            return [null, ucfirst($label) . ' cannot exceed ' . rtrim(rtrim(number_format($max, 4, '.', ''), '0'), '.') . '.'];
        }
        if ($num > self::NUMERIC_MAX) {
            return [null, ucfirst($label) . ' is too large.'];
        }

        return [$num, null];
    }
}
