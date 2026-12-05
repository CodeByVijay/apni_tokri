<?php

declare(strict_types=1);

/**
 * Admin product edit — cost & pricing save pipeline (Quick Setup expansion + persists).
 */
final class ProductPricingAdmin
{
    /**
     * Expand Quick Setup into POST ingredient arrays when simple_mode is set.
     * Does not write to the database.
     *
     * @return array{errors: array<string, string>}
     */
    public static function applySimpleModeToPost(int $productId, array &$post): array
    {
        if (empty($post['simple_mode'])) {
            return ['errors' => []];
        }
        $errors = [];
        $savedVariantIds = [];
        $svNames = [];
        foreach (ProductRepository::variants($productId) as $sv) {
            $vid = (int) ($sv['id'] ?? 0);
            if ($vid > 0) {
                $savedVariantIds[] = $vid;
                $svNames[$vid] = (string) ($sv['name'] ?? '');
            }
        }
        $vcostInput = ProductCosting::variantCostsFromPost($post);
        self::applyDefaultPackQuantities($vcostInput, $svNames);
        $post['vcost'] = self::vcostPostFromRows($vcostInput);

        $existingRows = ProductCosting::ingredientsForAdmin($productId);
        $simpleState = ProductCosting::simpleModeState($existingRows);
        $lineupPost = ProductIngredientSync::postIntList($post[ProductIngredientSync::LINEUP_POST] ?? []);
        if (count($lineupPost) > 1) {
            $errors['simple_material'] = 'Pack-weight shortcut works for a single ingredient only. Remove extra ingredients or enter quantities manually in the recipe table.';

            return ['errors' => $errors];
        }
        $simpleMaterial = (int) ($post['simple_material'] ?? 0);
        if (!$simpleState['eligible'] || count(ProductIngredientSync::lineupMaterialIds($existingRows)) > 1) {
            $errors['simple_material'] = 'Pack-weight shortcut works for a single ingredient only. Remove extra ingredients or enter quantities manually in the recipe table.';

            return ['errors' => $errors];
        }
        $exp = ProductCosting::expandSimpleRows(
            $simpleMaterial,
            trim((string) ($post['simple_wastage'] ?? '')),
            $vcostInput,
            $savedVariantIds,
            $svNames
        );
        if (empty($exp['ok'])) {
            return ['errors' => array_merge($errors, (array) ($exp['errors'] ?? []))];
        }
        $post['ing_material'] = [];
        $post['ing_qty'] = [];
        $post['ing_unit'] = [];
        $post['ing_wastage'] = [];
        $post['ing_scope'] = [];
        foreach ((array) ($exp['rows'] ?? []) as $er) {
            $post['ing_material'][] = (string) $er['raw_material_id'];
            $post['ing_qty'][] = (string) $er['qty'];
            $post['ing_unit'][] = (string) $er['qty_unit'];
            $post['ing_wastage'][] = (string) $er['wastage_pct'];
            $post['ing_scope'][] = (string) $er['variant_id'];
        }

        return ['errors' => $errors];
    }

    /**
     * Validate and persist ingredients, variant costs, and product overrides.
     *
     * @return array{ok: bool, errors?: array<string, string>}
     */
    /**
     * True when posted costing / recipe fields differ from what is already stored.
     * Used to skip re-validation on unrelated general-only edits when pricing_present.
     */
    public static function postedCostingDiffersFromStored(int $productId, array $post): bool
    {
        if ($productId <= 0) {
            return true;
        }
        if (!empty($post['simple_mode'])) {
            $simpleMaterial = (int) ($post['simple_material'] ?? 0);
            $simpleWastage = trim((string) ($post['simple_wastage'] ?? ''));
            $rows = ProductCosting::ingredientsForAdmin($productId);
            $state = ProductCosting::simpleModeState($rows);
            if (!empty($state['eligible'])) {
                $storedMid = (int) ($state['material_id'] ?? 0);
                if ($simpleMaterial > 0 && $simpleMaterial !== $storedMid) {
                    return true;
                }
                $storedWastage = '';
                foreach ($rows as $row) {
                    if ((int) ($row['raw_material_id'] ?? 0) === $storedMid && (int) ($row['variant_id'] ?? 0) === 0) {
                        $w = $row['wastage_pct'] ?? null;
                        $storedWastage = $w === null || $w === '' ? '' : self::normDecimal($w);
                        break;
                    }
                }
                if ($simpleWastage !== '' && self::normDecimal($simpleWastage) !== $storedWastage) {
                    return true;
                }
            } else {
                return true;
            }
        }

        $variantIds = [];
        $variantNames = [];
        foreach (ProductRepository::variants($productId) as $sv) {
            $vid = (int) ($sv['id'] ?? 0);
            if ($vid > 0) {
                $variantIds[] = $vid;
                $variantNames[$vid] = (string) ($sv['name'] ?? '');
            }
        }

        $storedLineup = ProductIngredientSync::lineupMaterialIds(ProductCosting::ingredientsForAdmin($productId));
        $postLineup = ProductIngredientSync::postIntList($post[ProductIngredientSync::LINEUP_POST] ?? []);
        if ($postLineup !== [] && $postLineup !== $storedLineup) {
            return true;
        }

        $postIngredients = ProductIngredientSync::mergeIngredientRowsFromPost($post, $variantIds);
        $storedIngredients = self::storedIngredientRowsForCompare($productId);
        if (self::ingredientFingerprint($postIngredients) !== self::ingredientFingerprint($storedIngredients)) {
            return true;
        }

        $postVcost = ProductCosting::variantCostsFromPost($post);
        self::applyDefaultPackQuantities($postVcost, $variantNames);
        if (self::variantCostFingerprint($postVcost, $variantIds)
            !== self::variantCostFingerprint(self::storedVariantCostsForCompare($productId), $variantIds)) {
            return true;
        }

        $parsed = PricingCostSettings::parseOverrides($post);
        if (!empty($parsed['ok'])) {
            if (self::overrideFingerprint((array) $parsed['values'])
                !== self::overrideFingerprint(self::storedOverrideValues($productId))) {
                return true;
            }
        } else {
            return true;
        }

        return false;
    }

    public static function savePricingConfig(int $productId, array $post, int $adminId): array
    {
        if ($productId <= 0) {
            return ['ok' => false, 'errors' => ['pricing' => 'Save the product first.']];
        }
        $errors = self::applySimpleModeToPost($productId, $post)['errors'];
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        $savedVariantIds = [];
        foreach (ProductRepository::variants($productId) as $sv) {
            $savedVariantIds[] = (int) ($sv['id'] ?? 0);
        }
        $pricingErrors = [];
        try {
            $mergedIngredients = ProductIngredientSync::mergeIngredientRowsFromPost($post, $savedVariantIds);
            foreach ([
                ProductCosting::saveIngredients($productId, $mergedIngredients, $savedVariantIds),
                ProductCosting::saveVariantCosts($productId, ProductCosting::variantCostsFromPost($post), $savedVariantIds),
                PricingCostSettings::saveProductOverrides($productId, $post, $adminId > 0 ? $adminId : null),
            ] as $pr) {
                if (empty($pr['ok'])) {
                    $pricingErrors = array_merge($pricingErrors, $pr['errors'] ?? ['pricing' => 'Pricing settings could not be saved.']);
                }
            }
        } catch (RuntimeException $e) {
            error_log('ProductPricingAdmin::savePricingConfig: ' . $e->getMessage());
            $pricingErrors['pricing'] = str_contains($e->getMessage(), 'Another pricing update')
                ? 'Another pricing update is in progress — wait a few seconds and try again.'
                : 'Cost and pricing could not be saved. Please try again.';
        } catch (Throwable $e) {
            error_log('ProductPricingAdmin::savePricingConfig: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $pricingErrors['pricing'] = 'Cost and pricing could not be saved. Check pack quantities and try again.';
        }

        if ($pricingErrors !== []) {
            return ['ok' => false, 'errors' => $pricingErrors];
        }

        return ['ok' => true];
    }

    /**
     * Fill blank pack qty/unit from variant names (e.g. "250 g", "1kg").
     *
     * @param array<int, array<string, mixed>> $vcostRows
     * @param array<int, string> $variantNames
     */
    public static function applyDefaultPackQuantities(array &$vcostRows, array $variantNames): void
    {
        foreach ($variantNames as $vid => $vname) {
            $vc = $vcostRows[$vid] ?? [];
            $qty = trim((string) ($vc['qty'] ?? ''));
            $unit = trim((string) ($vc['qty_unit'] ?? ''));
            if ($qty !== '' && $unit !== '') {
                continue;
            }
            $guess = self::guessPackFromVariantName($vname);
            if ($guess === null) {
                continue;
            }
            if ($qty === '') {
                $vc['qty'] = $guess['qty'];
            }
            if ($unit === '') {
                $vc['qty_unit'] = $guess['unit'];
            }
            if (trim((string) ($vc['recipe_multiplier'] ?? '')) === '') {
                $vc['recipe_multiplier'] = '1';
            }
            $vcostRows[$vid] = $vc;
        }
    }

    /** @return array{qty: string, unit: string}|null */
    public static function guessPackFromVariantName(string $name): ?array
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(g|kg|ml|l|litre|piece)\b/i', $name, $m)) {
            $unit = strtolower($m[2]);
            if ($unit === 'l') {
                $unit = 'litre';
            }

            return ['qty' => $m[1], 'unit' => $unit];
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int|string, array<string, string>>
     */
    private static function vcostPostFromRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $vid => $row) {
            $out[$vid] = array_map(static fn ($v): string => trim((string) $v), $row);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function storedIngredientRowsForCompare(int $productId): array
    {
        $rows = [];
        foreach (ProductCosting::ingredientsForAdmin($productId) as $row) {
            $rows[] = [
                'raw_material_id' => (int) ($row['raw_material_id'] ?? 0),
                'variant_id' => (int) ($row['variant_id'] ?? 0),
                'qty' => $row['qty'] ?? null,
                'qty_unit' => $row['qty_unit'] ?? null,
                'wastage_pct' => $row['wastage_pct'] ?? null,
            ];
        }

        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private static function storedVariantCostsForCompare(int $productId): array
    {
        $out = [];
        foreach (ProductCosting::variantCostsForAdmin($productId) as $vid => $row) {
            $out[$vid] = [
                'qty' => $row['qty'] ?? null,
                'qty_unit' => $row['qty_unit'] ?? null,
                'recipe_multiplier' => $row['recipe_multiplier'] ?? null,
                'packaging_charge' => $row['packaging_charge'] ?? null,
                'prep_charge' => $row['prep_charge'] ?? null,
                'other_charge' => $row['other_charge'] ?? null,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function storedOverrideValues(int $productId): array
    {
        $row = PricingCostSettings::productOverrides($productId);
        if ($row === null) {
            return [];
        }
        $values = [];
        foreach (PricingCostSettings::CHARGES as $key => $_label) {
            $values[$key . '_rate'] = $row[$key . '_rate'] ?? null;
            $values[$key . '_basis'] = $row[$key . '_basis'] ?? null;
        }
        foreach (['wastage_pct', 'packaging_charge', 'margin_pct'] as $field) {
            $values[$field] = $row[$field] ?? null;
        }

        return $values;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function ingredientFingerprint(array $rows): string
    {
        $norm = [];
        foreach ($rows as $row) {
            $qtyNorm = self::normDecimal($row['qty'] ?? '');
            $wastageNorm = self::normDecimal($row['wastage_pct'] ?? '');
            $unitNorm = PricingUnits::normalize((string) ($row['qty_unit'] ?? ''));
            if ($qtyNorm === '' && $wastageNorm === '') {
                $unitNorm = '';
            }
            $norm[] = [
                (int) ($row['raw_material_id'] ?? 0),
                (int) ($row['variant_id'] ?? 0),
                $qtyNorm,
                $unitNorm,
                $wastageNorm,
            ];
        }
        usort($norm, static function (array $a, array $b): int {
            return [$a[0], $a[1]] <=> [$b[0], $b[1]];
        });

        return json_encode($norm, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param list<int> $variantIds
     */
    private static function variantCostFingerprint(array $rows, array $variantIds): string
    {
        $norm = [];
        foreach ($variantIds as $vid) {
            $row = $rows[$vid] ?? [];
            $norm[$vid] = [
                self::normDecimal($row['qty'] ?? ''),
                PricingUnits::normalize((string) ($row['qty_unit'] ?? '')),
                self::normDecimal($row['recipe_multiplier'] ?? ''),
                self::normDecimal($row['packaging_charge'] ?? ''),
                self::normDecimal($row['prep_charge'] ?? ''),
                self::normDecimal($row['other_charge'] ?? ''),
            ];
        }
        ksort($norm);

        return json_encode($norm, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $values */
    private static function overrideFingerprint(array $values): string
    {
        $norm = [];
        foreach (PricingCostSettings::CHARGES as $key => $_label) {
            $rate = $values[$key . '_rate'] ?? null;
            $basis = $values[$key . '_basis'] ?? null;
            $norm[$key] = [
                $rate === null ? '' : self::normDecimal($rate),
                $basis === null ? '' : PricingCostSettings::normalizeBasis((string) $basis),
            ];
        }
        foreach (['wastage_pct', 'packaging_charge', 'margin_pct'] as $field) {
            $raw = $values[$field] ?? null;
            $norm[$field] = $raw === null ? '' : self::normDecimal($raw);
        }

        return json_encode($norm, JSON_THROW_ON_ERROR);
    }

    private static function normDecimal(mixed $raw): string
    {
        $s = trim((string) $raw);
        if ($s === '') {
            return '';
        }
        if (!is_numeric($s)) {
            return $s;
        }
        $f = (float) $s;

        return rtrim(rtrim(number_format($f, 6, '.', ''), '0'), '.');
    }
}