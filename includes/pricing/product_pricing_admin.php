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
}