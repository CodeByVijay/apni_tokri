<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine — Phase 3.
 *
 * Central, reusable read-only price calculator. Combines Phase 2 resolved
 * configuration (charges, wastage, packaging, margin inheritance) with the
 * product ingredient mapping and variant cost config to produce a full cost
 * breakdown, a suggested selling price and a current-price comparison.
 *
 * Quantity rules (Phase 2 semantics, single clear rule):
 *   - A base-recipe ingredient (variant_scope 0) contributes
 *       usable qty = configured qty × variant recipe_multiplier (default 1).
 *   - A variant-scoped ingredient row REPLACES the base row for the same
 *     material on that variant; a variant-scoped material with no base row is
 *     an additional ingredient. Variant-scoped quantities are final and are
 *     never multiplied.
 *   - Ingredient quantities are required USABLE quantities; wastage expands
 *     them into purchased quantities via qty / (1 - wastage/100).
 *
 * Nothing here writes product_variants.price / sale_price or stock.
 */
final class PricingCalculator
{
    /** Psychological rounding modes offered in Margin Settings. */
    public const ROUNDING_MODES = [
        'end59' => 'Round up to whole rupee ending in 5 or 9 (recommended)',
        'none' => 'No psychological rounding (up to nearest paise)',
        'rupee' => 'Round up to next whole rupee',
        'end90' => 'Round up to price ending in .90 (legacy)',
        'end99' => 'Round up to price ending in .99',
        'end9' => 'Round up to whole-rupee price ending in 9',
        'end5' => 'Round up to whole-rupee price ending in 5',
    ];

    public const DEFAULT_ROUNDING = 'end59';
    private const SETTING_ROUNDING = 'pricing.rounding_mode';
    private const EPS = 1e-9;

    /* --------------------------------------------------------- rounding */

    public static function roundingMode(): string
    {
        try {
            $mode = strtolower(trim((string) AppSettings::get(self::SETTING_ROUNDING, self::DEFAULT_ROUNDING)));
        } catch (Throwable $e) {
            $mode = self::DEFAULT_ROUNDING;
        }

        return isset(self::ROUNDING_MODES[$mode]) ? $mode : self::DEFAULT_ROUNDING;
    }

    /**
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function saveRoundingMode(string $mode): array
    {
        $mode = strtolower(trim($mode));
        if (!isset(self::ROUNDING_MODES[$mode])) {
            return ['ok' => false, 'errors' => ['rounding_mode' => 'Choose a valid rounding option.']];
        }
        AppSettings::set(self::SETTING_ROUNDING, $mode);
        if (Install::isSchemaReady()) {
            PricingReview::markOpenSuggestionsStale();
        }

        return ['ok' => true, 'message' => 'Price rounding saved — recalculate and review prices before publishing.'];
    }

    /** True when $amount is a whole rupee (no paise). */
    public static function isWholeRupee(float $amount): bool
    {
        $amount = round(max(0.0, $amount), 2);

        return abs($amount - round($amount)) < self::EPS;
    }

    /**
     * Smallest whole rupee ≥ $minPrice whose last digit is 5 or 9.
     * Never rounds down — preserves margin when used after target-margin price.
     */
    public static function roundUpWholeRupee59(float $minPrice): float
    {
        if ($minPrice <= 0) {
            return 0.0;
        }
        $rupees = (int) ceil($minPrice - self::EPS);
        while (true) {
            $last = $rupees % 10;
            if ($last === 5 || $last === 9) {
                return (float) $rupees;
            }
            ++$rupees;
        }
    }

    /**
     * Round $minPrice upward to the configured price pattern. Only ever
     * rounds up — the result can never fall below the price that achieves
     * the target margin. Integer-paise math avoids float boundary bugs.
     */
    public static function roundUp(float $minPrice, string $mode): float
    {
        if ($minPrice <= 0) {
            return 0.0;
        }
        if ($mode === 'end59') {
            return self::roundUpWholeRupee59($minPrice);
        }
        $cents = (int) ceil($minPrice * 100 - self::EPS); // whole paise, rounded up
        switch ($mode) {
            case 'rupee':
                $cents = (int) (ceil($cents / 100 - self::EPS) * 100);
                break;
            case 'end90':
            case 'end99':
                $tail = $mode === 'end90' ? 90 : 99;
                $base = intdiv($cents, 100) * 100 + $tail;
                $cents = $base >= $cents ? $base : $base + 100;
                break;
            case 'end9':
            case 'end5':
                $tail = $mode === 'end9' ? 900 : 500;
                $base = intdiv($cents, 1000) * 1000 + $tail;
                $cents = $base >= $cents ? $base : $base + 1000;
                break;
            default: // 'none' — already whole paise
                break;
        }

        return $cents / 100;
    }

    /* ----------------------------------------------------- entry points */

    /**
     * Full calculation for one variant. Accepts an optional pre-built
     * context (internal use); callers normally pass only the variant id.
     * @return array<string, mixed>
     */
    public static function forVariant(int $variantId): array
    {
        $ctx = self::contextForVariant($variantId);
        if ($ctx === null) {
            return self::errorResult(0, $variantId, '', '', '', ['Variant not found.']);
        }

        return self::variantResult($ctx, $variantId);
    }

    /**
     * All variants of one product.
     * @return array{summary: array<string, int>, results: array<int, array<string, mixed>>}
     */
    public static function forProduct(int $productId): array
    {
        return self::forProducts([$productId]);
    }

    /**
     * Calculation for every variant of the given products, using one shared
     * context so bulk runs do not re-query settings per variant.
     * @param array<int, int> $productIds
     * @return array{summary: array<string, int>, results: array<int, array<string, mixed>>}
     */
    public static function forProducts(array $productIds): array
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        $results = [];
        if ($productIds === [] || !Install::isSchemaReady()) {
            return ['summary' => self::summary($results), 'results' => $results];
        }
        Install::ensureConnection();
        $ctx = self::context($productIds);
        foreach ($productIds as $pid) {
            if (!isset($ctx['products'][$pid])) {
                $results[] = self::errorResult($pid, 0, '', '', '', ['Product not found.']);
                continue;
            }
            $product = $ctx['products'][$pid];
            $variants = $ctx['variants'][$pid] ?? [];
            if ($variants === []) {
                $results[] = self::errorResult(
                    $pid, 0, (string) $product['name'], '', (string) ($product['sku'] ?? ''),
                    ['No variants configured for this product.']
                );
                continue;
            }
            foreach ($variants as $variant) {
                $results[] = self::variantResult($ctx, (int) $variant['id']);
            }
        }

        return ['summary' => self::summary($results), 'results' => $results];
    }

    /** @return array{summary: array<string, int>, results: array<int, array<string, mixed>>} */
    public static function forCategory(int $categoryId): array
    {
        if ($categoryId <= 0 || !Install::isSchemaReady()) {
            return ['summary' => self::summary([]), 'results' => []];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT id FROM products WHERE category_id = ? ORDER BY id');
        $stmt->execute([$categoryId]);

        return self::forProducts(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    }

    /**
     * Every product that uses the given raw material — the set affected by a
     * purchase-rate change.
     * @return array{summary: array<string, int>, results: array<int, array<string, mixed>>}
     */
    public static function affectedByMaterial(int $materialId): array
    {
        if ($materialId <= 0 || !Install::isSchemaReady()) {
            return ['summary' => self::summary([]), 'results' => []];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT DISTINCT product_id FROM product_ingredients WHERE raw_material_id = ? ORDER BY product_id'
        );
        $stmt->execute([$materialId]);

        return self::forProducts(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    }

    /**
     * Every product with pricing configuration — at least one ingredient row
     * or pricing override row.
     * @return array{summary: array<string, int>, results: array<int, array<string, mixed>>}
     */
    public static function forAllConfigured(): array
    {
        if (!Install::isSchemaReady()) {
            return ['summary' => self::summary([]), 'results' => []];
        }
        Install::ensureConnection();
        $ids = Database::pdo()->query(
            'SELECT DISTINCT product_id FROM product_ingredients
             UNION SELECT DISTINCT product_id FROM product_pricing_settings'
        )->fetchAll(PDO::FETCH_COLUMN);

        return self::forProducts(array_map('intval', $ids ?: []));
    }

    /**
     * Pricing configuration coverage across the catalogue.
     *
     * Eligible products are published products with at least one variant.
     * "Configured" matches forAllConfigured() semantics (at least one
     * ingredient row or pricing settings row). "Partial" means configured
     * but the calculation currently produces errors ("needs configuration").
     * The worklist lists NOT-configured products — products with zero pricing
     * configuration never produce suggestions and are excluded from review.
     *
     * @return array{total: int, configured: int, partial: int, not_configured: int,
     *               error_variants: int, worklist: list<array<string, mixed>>, worklist_total: int}
     */
    public static function configurationCoverage(int $page = 1, int $perPage = 20): array
    {
        $empty = ['total' => 0, 'configured' => 0, 'partial' => 0, 'not_configured' => 0,
                  'error_variants' => 0, 'worklist' => [], 'worklist_total' => 0];
        if (!Install::isSchemaReady()) {
            return $empty;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $products = $pdo->query(
            "SELECT p.id, p.name, c.name AS category_name,
                    (SELECT COUNT(*) FROM product_variants pv WHERE pv.product_id = p.id) AS variant_count
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.status = 'published'
             HAVING variant_count > 0
             ORDER BY p.name"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($products === []) {
            return $empty;
        }
        // "Configured" means ingredient-mapped — a product with only margin or
        // cost overrides but no ingredients cannot be costed, so it is NOT set up.
        $configuredIds = array_map('intval', $pdo->query(
            'SELECT DISTINCT product_id FROM product_ingredients'
        )->fetchAll(PDO::FETCH_COLUMN) ?: []);
        $configuredSet = array_fill_keys($configuredIds, true);

        $unconfigured = [];
        $configuredCount = 0;
        foreach ($products as $prod) {
            if (isset($configuredSet[(int) $prod['id']])) {
                $configuredCount++;
            } else {
                $unconfigured[] = $prod;
            }
        }

        // Error analysis only for configured products — unconfigured ones
        // are never calculated, so they cannot have calculation errors.
        $partial = 0;
        $errorVariants = 0;
        if ($configuredIds !== []) {
            $calc = self::forProducts($configuredIds);
            $errProducts = [];
            foreach ((array) $calc['results'] as $pid => $variants) {
                foreach ((array) $variants as $vr) {
                    if (($vr['status'] ?? 'error') !== 'ok') {
                        $errorVariants++;
                        $errProducts[(int) $pid] = true;
                    }
                }
            }
            $partial = count($errProducts);
        }

        $page = max(1, $page);
        $perPage = min(100, max(5, $perPage));
        $worklist = array_slice($unconfigured, ($page - 1) * $perPage, $perPage);

        return [
            'total' => count($products),
            'configured' => $configuredCount,
            'partial' => $partial,
            'not_configured' => count($unconfigured),
            'error_variants' => $errorVariants,
            'worklist' => array_values($worklist),
            'worklist_total' => count($unconfigured),
        ];
    }

    /* ------------------------------------------------------- the maths */

    /**
     * @param array<string, mixed> $ctx context from self::context()
     * @return array<string, mixed>
     */
    private static function variantResult(array $ctx, int $variantId): array
    {
        $variant = $ctx['variantsById'][$variantId] ?? null;
        if ($variant === null) {
            return self::errorResult(0, $variantId, '', '', '', ['Variant not found.']);
        }
        $productId = (int) $variant['product_id'];
        $product = $ctx['products'][$productId] ?? null;
        if ($product === null) {
            return self::errorResult($productId, $variantId, '', (string) $variant['name'], (string) ($variant['sku'] ?? ''), ['Product not found.']);
        }
        $pname = (string) $product['name'];
        $vname = (string) $variant['name'];
        $sku = (string) ($variant['sku'] ?? '');
        $label = $pname . ($vname !== '' ? ' – ' . $vname : '');
        $errors = [];
        $warnings = [];

        $prod = $ctx['prodOverrides'][$productId] ?? null;
        $categoryId = (int) ($product['category_id'] ?? 0);
        $cat = $categoryId > 0 ? ($ctx['catOverrides'][$categoryId] ?? null) : null;
        $global = $ctx['globals'];
        $resolved = PricingCostSettings::resolveFromRows($prod, $cat, $global);
        $marginRes = $resolved['margin_pct'];
        $vcost = $ctx['vcost'][$variantId] ?? null;

        $multiplier = 1.0;
        if ($vcost !== null && $vcost['recipe_multiplier'] !== null) {
            $multiplier = (float) $vcost['recipe_multiplier'];
            if ($multiplier <= 0) {
                $errors[] = 'Recipe multiplier must be greater than zero.';
                $multiplier = 1.0;
            }
        }

        $attrRows = $ctx['productAttributes'][$productId] ?? [];
        foreach (ProductIngredientSync::costingIntegrityErrors($productId, $attrRows) as $integrityMsg) {
            $errors[] = $integrityMsg;
        }

        /* ---- ingredients ---- */
        $ingredients = [];
        $rawMaterialCost = 0.0;
        $usableMaterialCost = 0.0;
        $wastageCost = 0.0;
        $purchasedKg = 0.0;
        $nonMassNames = [];
        $rows = $ctx['ingredients'][$productId] ?? [];
        if ($rows === []) {
            $errors[] = 'No raw material has been configured for this product.';
        }
        // Group: material_id => ['base' => row?, 'variant' => row?]
        $byMaterial = [];
        foreach ($rows as $r) {
            $mid = (int) $r['raw_material_id'];
            $scope = (int) $r['variant_scope'];
            if ($scope === $variantId) {
                $byMaterial[$mid]['variant'] = $r;
            } elseif ($scope === 0) {
                $byMaterial[$mid]['base'] = $r;
            }
        }
        foreach ($byMaterial as $mid => $group) {
            $row = $group['variant'] ?? $group['base'] ?? null;
            if ($row === null) {
                continue;
            }
            $scope = isset($group['variant']) ? 'variant' : 'base';
            $material = $ctx['materials'][$mid] ?? null;
            $iname = $material !== null ? (string) $material['name'] : ('Material #' . $mid);
            $ing = [
                'raw_material_id' => $mid,
                'name' => $iname,
                'scope' => $scope,
                'errors' => [],
            ];
            if ($material === null) {
                $ing['errors'][] = $iname . ': raw material record is missing.';
            } elseif ((int) $material['is_active'] !== 1) {
                $ing['errors'][] = $iname . ': material is inactive — reactivate it or remove the mapping.';
            }
            if ($material !== null && (float) $material['purchase_rate'] === 0.0) {
                $warnings[] = $iname . ': purchase rate is ₹0 — verify it is intentional.';
            }

            $baseQty = $row['qty'] !== null ? (float) $row['qty'] : null;
            $unit = PricingUnits::normalize((string) ($row['qty_unit'] ?? ''));
            if ($baseQty === null || $baseQty <= 0) {
                $ing['errors'][] = $iname . ': ingredient quantity is missing or not positive.';
            }
            if ($unit === '') {
                $ing['errors'][] = $iname . ': ingredient quantity unit is missing or invalid.';
            }
            $wastage = $row['wastage_pct'] !== null
                ? (float) $row['wastage_pct']
                : (float) $resolved['wastage_pct']['value'];
            if ($wastage >= 100.0) {
                $ing['errors'][] = $iname . ': wastage must be below 100%.';
            } elseif ($wastage < 0.0) {
                $ing['errors'][] = $iname . ': wastage cannot be negative.';
            }

            $usableQty = $baseQty !== null ? $baseQty * ($scope === 'base' ? $multiplier : 1.0) : null;
            $purchaseQty = null;
            $purchasedPu = null;
            $cost = null;
            if ($unit !== '' && PricingUnits::family($unit) !== 'mass') {
                $nonMassNames[] = $iname;
            }
            if ($material !== null && $usableQty !== null && $unit !== '' && $wastage < 100.0 && $wastage >= 0.0) {
                $purchaseUnit = PricingUnits::normalize((string) $material['purchase_unit']);
                $usablePu = PricingUnits::convert($usableQty, $unit, $purchaseUnit);
                if ($usablePu === null) {
                    $ing['errors'][] = $iname . ': quantity is in ' . $unit . ' but this material is purchased by ' . (string) $material['purchase_unit'] . ' — update the quantity unit or the purchase unit so they match.';
                } else {
                    $purchasedPu = $usablePu / (1.0 - $wastage / 100.0);
                    $purchaseQty = PricingUnits::convert($purchasedPu, $purchaseUnit, $unit);
                    $rate = (float) $material['purchase_rate'];
                    $cost = $purchasedPu * $rate;
                    $usableCost = $usablePu * $rate;
                    $rawMaterialCost += $cost;
                    $usableMaterialCost += $usableCost;
                    $wastageCost += $cost - $usableCost;
                    if (PricingUnits::family($unit) === 'mass') {
                        $purchasedKg += (float) PricingUnits::convert($purchasedPu, $purchaseUnit, 'kg');
                    }
                }
            }

            $ing['usable_qty'] = $usableQty;
            $ing['qty_unit'] = $unit !== '' ? $unit : (string) ($row['qty_unit'] ?? '');
            $ing['recipe_multiplier'] = $scope === 'base' ? $multiplier : 1.0;
            $ing['wastage_pct'] = $wastage;
            $ing['purchased_qty'] = $purchaseQty;
            $ing['purchase_unit'] = $material['purchase_unit'] ?? null;
            $ing['purchase_rate'] = $material !== null ? (float) $material['purchase_rate'] : null;
            $ing['cost'] = $cost;
            foreach ($ing['errors'] as $e) {
                $errors[] = $e;
            }
            $ingredients[] = $ing;
        }

        /* ---- processing charges ---- */
        $finishedKg = null;
        $finishedWeightError = false;
        if ($vcost !== null && $vcost['qty'] !== null && $vcost['qty_unit'] !== null) {
            $fk = PricingUnits::convert((float) $vcost['qty'], (string) $vcost['qty_unit'], 'kg');
            if ($fk !== null) {
                $finishedKg = $fk;
            } else {
                $finishedWeightError = true; // configured but not a mass unit
            }
        }

        $charges = [];
        $processingCost = 0.0;
        foreach ($resolved['charges'] as $key => $c) {
            $rate = (float) $c['rate'];
            $basis = (string) $c['basis'];
            $amount = null;
            if ($rate === 0.0) {
                $amount = 0.0; // explicit zero is always valid
            } elseif ($basis === 'per_packet') {
                $amount = $rate;
            } elseif ($basis === 'per_kg_purchased') {
                if ($purchasedKg <= 0.0) {
                    $errors[] = PricingCostSettings::CHARGES[$key] . ': rate is set but total purchased raw weight is unavailable (add weight-based ingredients).';
                } else {
                    $amount = $rate * $purchasedKg;
                }
            } elseif ($basis === 'per_kg_finished') {
                if ($finishedKg === null) {
                    $errors[] = PricingCostSettings::CHARGES[$key] . ': rate is set but the finished pack weight is '
                        . ($finishedWeightError ? 'not a weight unit — configure the variant pack quantity in g or kg.' : 'not configured on the variant.');
                } else {
                    $amount = $rate * $finishedKg;
                }
            } else {
                $errors[] = PricingCostSettings::CHARGES[$key] . ': unknown calculation basis "' . $basis . '".';
            }
            if ($amount !== null) {
                $processingCost += $amount;
            }
            $charges[$key] = [
                'label' => PricingCostSettings::CHARGES[$key],
                'rate' => $rate,
                'basis' => $basis,
                'source' => $c['source'],
                'amount' => $amount,
            ];
        }

        // Approved business rule: weight-based charges apply to weight-based
        // ingredients only — never silently. Surface excluded materials.
        if ($nonMassNames !== []) {
            foreach ($charges as $cKey => $cRow) {
                if ((float) $cRow['rate'] > 0.0 && $cRow['basis'] === 'per_kg_purchased') {
                    $warnings[] = $cRow['label'] . ' is charged on weight-based ingredients only; not included: '
                        . implode(', ', $nonMassNames) . ' (per-kg weight cannot be measured for these).';
                    break;
                }
            }
        }

        /* ---- packaging + variant charges ---- */
        $packRes = PricingCostSettings::resolvePackagingChargeFromRows($vcost, $prod, $cat, $global, $ctx['packDefaults']);
        $packaging = (float) $packRes['value'];
        $prepCharge = $vcost !== null && $vcost['prep_charge'] !== null ? (float) $vcost['prep_charge'] : 0.0;
        $otherCharge = $vcost !== null && $vcost['other_charge'] !== null ? (float) $vcost['other_charge'] : 0.0;

        /* ---- totals + margin ---- */
        $margin = (float) $marginRes['value'];
        if ($margin < 0.0 || $margin >= 100.0) {
            $errors[] = 'Profit margin must be 0% or more and less than 100%.';
        }
        $totalCost = $rawMaterialCost + $processingCost + $packaging + $prepCharge + $otherCharge;
        if ($totalCost <= 0.0 && $errors === []) {
            $errors[] = 'Total cost is zero — a selling price cannot be suggested.';
        }

        $unrounded = null;
        $suggested = null;
        $suggestedProfit = null;
        $suggestedMargin = null;
        if ($errors === [] && $margin < 100.0) {
            $unrounded = $totalCost / (1.0 - $margin / 100.0);
            $suggested = self::roundUp($unrounded, $ctx['rounding']);
            $suggestedProfit = $suggested - $totalCost;
            $suggestedMargin = $suggested > 0 ? ($suggestedProfit / $suggested) * 100.0 : 0.0;
        }

        /* ---- current price comparison ---- */
        $prices = catalogue_variant_prices($variant);
        $current = $prices['display'];
        $currentProfit = $current - $totalCost;
        $currentMargin = $current > 0 ? ($currentProfit / $current) * 100.0 : null;
        $diff = $suggested !== null ? $suggested - $current : null;
        $diffPct = $diff !== null && $current > 0 ? ($diff / $current) * 100.0 : null;
        $direction = null;
        if ($diff !== null) {
            $direction = abs($diff) < 0.005 ? 'unchanged' : ($diff > 0 ? 'increase' : 'decrease');
        }

        // Deterministic fingerprint of every input this calculation used.
        // Compared before publishing so a suggestion can never be applied
        // against changed rates, settings, recipe or selling prices.
        $fpMaterials = [];
        foreach ($rows as $r) {
            $mid = (int) $r['raw_material_id'];
            if (isset($ctx['materials'][$mid])) {
                $fpMaterials[$mid] = $ctx['materials'][$mid];
            }
        }
        $fingerprint = hash('sha256', (string) json_encode([
            'v' => 2,
            'ingredients' => $rows,
            'vcost' => $vcost,
            'prod_overrides' => $prod,
            'cat_overrides' => $cat,
            'globals' => $global,
            'pack_defaults' => $ctx['packDefaults'],
            'rounding' => $ctx['rounding'],
            'regular_price_markup_pct' => PricingMarginAdmin::regularPriceMarkupPct(),
            'materials' => $fpMaterials,
            'category_id' => $categoryId,
            'variant_price' => (string) ($variant['price'] ?? ''),
            'variant_sale' => (string) ($variant['sale_price'] ?? ''),
        ]));

        return [
            'product_id' => $productId,
            'variant_id' => $variantId,
            'product_name' => $pname,
            'variant_name' => $vname,
            'sku' => $sku,
            'status' => $errors === [] ? 'ok' : 'error',
            'input_fingerprint' => $fingerprint,
            'errors' => array_map(static fn (string $e): string => $label . ': ' . $e, $errors),
            'warnings' => array_map(static fn (string $w): string => $label . ': ' . $w, $warnings),
            'ingredients' => $ingredients,
            'charges' => $charges,
            'raw_material_cost' => $rawMaterialCost,
            'usable_material_cost' => $usableMaterialCost,
            'wastage_cost' => $wastageCost,
            'purchased_weight_kg' => $purchasedKg,
            'finished_weight_kg' => $finishedKg,
            'processing_cost' => $processingCost,
            'packaging_charge' => ['value' => $packaging, 'source' => $packRes['source']],
            'prep_charge' => $prepCharge,
            'other_charge' => $otherCharge,
            'recipe_multiplier' => $multiplier,
            'total_cost' => $totalCost,
            'target_margin_pct' => $margin,
            'margin_source' => $marginRes['source'],
            'unrounded_price' => $unrounded,
            'rounding_mode' => $ctx['rounding'],
            'suggested_price' => $suggested,
            'suggested_profit' => $suggestedProfit,
            'suggested_margin_pct' => $suggestedMargin,
            'current_price' => $current,
            'current_regular_price' => $prices['regular'],
            'current_sale_price' => $variant['sale_price'] !== null ? (float) $variant['sale_price'] : null,
            'current_on_sale' => $prices['on_sale'],
            'current_profit' => $currentProfit,
            'current_margin_pct' => $currentMargin,
            'price_diff' => $diff,
            'price_diff_pct' => $diffPct,
            'price_direction' => $direction,
        ];
    }

    /* ------------------------------------------------------- context */

    /**
     * Shared context for a batch of products: one query per table.
     * @param array<int, int> $productIds
     * @return array<string, mixed>
     */
    private static function context(array $productIds): array
    {
        $pdo = Database::pdo();
        $in = implode(',', array_fill(0, count($productIds), '?'));

        $ctx = [
            'products' => [],
            'variants' => [],
            'variantsById' => [],
            'ingredients' => [],
            'productAttributes' => [],
            'materials' => [],
            'vcost' => [],
            'prodOverrides' => [],
            'catOverrides' => [],
            'globals' => PricingCostSettings::globalDefaults(),
            'packDefaults' => PricingCostSettings::packDefaults(),
            'rounding' => self::roundingMode(),
        ];

        $stmt = $pdo->prepare("SELECT * FROM products WHERE id IN ({$in})");
        $stmt->execute($productIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $ctx['products'][(int) $row['id']] = $row;
        }

        $stmt = $pdo->prepare("SELECT * FROM product_variants WHERE product_id IN ({$in}) ORDER BY sort_order, id");
        $stmt->execute($productIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $ctx['variants'][(int) $row['product_id']][] = $row;
            $ctx['variantsById'][(int) $row['id']] = $row;
        }

        $stmt = $pdo->prepare("SELECT product_id, attr_key, attr_value FROM product_attributes WHERE product_id IN ({$in}) ORDER BY sort_order, id");
        $stmt->execute($productIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $ctx['productAttributes'][(int) $row['product_id']][] = $row;
        }

        $stmt = $pdo->prepare(
            "SELECT i.*, rm.name AS m_name, rm.purchase_unit AS m_unit,
                    rm.purchase_rate AS m_rate, rm.is_active AS m_active
             FROM product_ingredients i
             JOIN raw_materials rm ON rm.id = i.raw_material_id
             WHERE i.product_id IN ({$in})
             ORDER BY i.sort_order, i.id"
        );
        $stmt->execute($productIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $ctx['ingredients'][(int) $row['product_id']][] = $row;
            $mid = (int) $row['raw_material_id'];
            $ctx['materials'][$mid] = [
                'id' => $mid,
                'name' => $row['m_name'],
                'purchase_unit' => $row['m_unit'],
                'purchase_rate' => $row['m_rate'],
                'is_active' => $row['m_active'],
            ];
        }

        $stmt = $pdo->prepare(
            "SELECT vc.* FROM variant_cost_settings vc
             JOIN product_variants v ON v.id = vc.variant_id
             WHERE v.product_id IN ({$in})"
        );
        $stmt->execute($productIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $ctx['vcost'][(int) $row['variant_id']] = $row;
        }

        $stmt = $pdo->prepare("SELECT * FROM product_pricing_settings WHERE product_id IN ({$in})");
        $stmt->execute($productIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $ctx['prodOverrides'][(int) $row['product_id']] = $row;
        }

        $categoryIds = [];
        foreach ($ctx['products'] as $p) {
            $cid = (int) ($p['category_id'] ?? 0);
            if ($cid > 0) {
                $categoryIds[$cid] = true;
            }
        }
        if ($categoryIds !== []) {
            $catIds = array_keys($categoryIds);
            $cin = implode(',', array_fill(0, count($catIds), '?'));
            $stmt = $pdo->prepare("SELECT * FROM category_pricing_settings WHERE category_id IN ({$cin})");
            $stmt->execute($catIds);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $ctx['catOverrides'][(int) $row['category_id']] = $row;
            }
        }

        return $ctx;
    }

    /** @return array<string, mixed>|null */
    private static function contextForVariant(int $variantId): ?array
    {
        if ($variantId <= 0 || !Install::isSchemaReady()) {
            return null;
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT product_id FROM product_variants WHERE id = ? LIMIT 1');
        $stmt->execute([$variantId]);
        $productId = (int) ($stmt->fetchColumn() ?: 0);
        if ($productId <= 0) {
            return null;
        }
        $ctx = self::context([$productId]);
        if (!isset($ctx['variantsById'][$variantId])) {
            return null;
        }

        return $ctx;
    }

    /* --------------------------------------------------------- helpers */

    /** @param array<int, string> $errors */
    private static function errorResult(int $productId, int $variantId, string $pname, string $vname, string $sku, array $errors): array
    {
        $label = trim($pname . ($vname !== '' ? ' – ' . $vname : ''));

        return [
            'product_id' => $productId,
            'variant_id' => $variantId,
            'product_name' => $pname,
            'variant_name' => $vname,
            'sku' => $sku,
            'status' => 'error',
            'input_fingerprint' => null,
            'errors' => array_map(
                static fn (string $e): string => $label !== '' ? $label . ': ' . $e : $e,
                $errors
            ),
            'warnings' => [],
            'ingredients' => [],
            'charges' => [],
            'raw_material_cost' => null,
            'usable_material_cost' => null,
            'wastage_cost' => null,
            'purchased_weight_kg' => null,
            'finished_weight_kg' => null,
            'processing_cost' => null,
            'packaging_charge' => null,
            'prep_charge' => null,
            'other_charge' => null,
            'recipe_multiplier' => null,
            'total_cost' => null,
            'target_margin_pct' => null,
            'margin_source' => null,
            'unrounded_price' => null,
            'rounding_mode' => null,
            'suggested_price' => null,
            'suggested_profit' => null,
            'suggested_margin_pct' => null,
            'current_price' => null,
            'current_regular_price' => null,
            'current_sale_price' => null,
            'current_on_sale' => false,
            'current_profit' => null,
            'current_margin_pct' => null,
            'price_diff' => null,
            'price_diff_pct' => null,
            'price_direction' => null,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $results
     * @return array<string, int>
     */
    private static function summary(array $results): array
    {
        $ok = 0;
        $err = 0;
        foreach ($results as $r) {
            if (($r['status'] ?? 'error') === 'ok') {
                $ok++;
            } else {
                $err++;
            }
        }

        return ['variants' => count($results), 'ok' => $ok, 'errors' => $err];
    }
}
