<?php

declare(strict_types=1);

/**
 * Automatic quantity multiplier: pack net weight ÷ applicable base recipe weight.
 *
 * Manual overrides are inferred by comparing stored multiplier values to the
 * computed suggestion (no separate persistence column).
 */
final class RecipeQuantityMultiplier
{
    public const COMPARE_EPSILON = 0.00005;

    /**
     * @param list<array<string, mixed>> $ingredientRows
     * @return list<array<string, mixed>>
     */
    public static function effectiveIngredientsForVariant(array $ingredientRows, int $variantId): array
    {
        /** @var array<int, array{variant?: array<string, mixed>, base?: array<string, mixed>}> $byMaterial */
        $byMaterial = [];
        foreach ($ingredientRows as $row) {
            $mid = (int) ($row['raw_material_id'] ?? 0);
            if ($mid <= 0) {
                continue;
            }
            $scope = (int) ($row['variant_scope'] ?? $row['variant_id'] ?? 0);
            if ($scope === $variantId) {
                $byMaterial[$mid]['variant'] = $row;
            } elseif ($scope === 0) {
                $byMaterial[$mid]['base'] = $row;
            }
        }
        $effective = [];
        foreach ($byMaterial as $group) {
            $row = $group['variant'] ?? $group['base'] ?? null;
            if ($row !== null) {
                $effective[] = $row;
            }
        }

        return $effective;
    }

    /**
     * Sum usable ingredient qty for a variant in one conversion family (mass, volume, count).
     * Returns [total in family base unit, family name] or null when incomplete/invalid.
     *
     * @param list<array<string, mixed>> $ingredientRows
     * @return array{0: float, 1: string}|null
     */
    public static function recipeWeightBase(array $ingredientRows, int $variantId): ?array
    {
        $effective = self::effectiveIngredientsForVariant($ingredientRows, $variantId);
        if ($effective === []) {
            return null;
        }

        $family = null;
        $baseUnit = null;
        $total = 0.0;

        foreach ($effective as $row) {
            $qtyRaw = $row['qty'] ?? null;
            if ($qtyRaw === null || $qtyRaw === '') {
                return null;
            }
            $qty = (float) $qtyRaw;
            if ($qty <= 0 || !is_finite($qty)) {
                return null;
            }
            $unit = PricingUnits::normalize((string) ($row['qty_unit'] ?? ''));
            if ($unit === '') {
                return null;
            }
            $rowFamily = PricingUnits::family($unit);
            if ($rowFamily === null) {
                return null;
            }
            if ($family === null) {
                $family = $rowFamily;
                $baseUnit = self::familyBaseUnit($family);
                if ($baseUnit === null) {
                    return null;
                }
            } elseif ($family !== $rowFamily) {
                return null;
            }
            $converted = PricingUnits::convert($qty, $unit, $baseUnit);
            if ($converted === null) {
                return null;
            }
            $total += $converted;
        }

        if ($total <= 0) {
            return null;
        }

        return [$total, $family];
    }

    /**
     * @return array{0: float, 1: string}|null [qty in family base unit, family]
     */
    public static function packWeightBase(?float $qty, ?string $unit): ?array
    {
        if ($qty === null || $qty <= 0 || !is_finite($qty)) {
            return null;
        }
        $u = PricingUnits::normalize((string) $unit);
        if ($u === '') {
            return null;
        }
        $family = PricingUnits::family($u);
        if ($family === null) {
            return null;
        }
        $baseUnit = self::familyBaseUnit($family);
        if ($baseUnit === null) {
            return null;
        }
        $converted = PricingUnits::convert($qty, $u, $baseUnit);
        if ($converted === null || $converted <= 0) {
            return null;
        }

        return [$converted, $family];
    }

    public static function suggestMultiplier(?float $packQty, ?string $packUnit, array $ingredientRows, int $variantId): ?float
    {
        $pack = self::packWeightBase($packQty, $packUnit);
        $recipe = self::recipeWeightBase($ingredientRows, $variantId);
        if ($pack === null || $recipe === null) {
            return null;
        }
        if ($pack[1] !== $recipe[1]) {
            return null;
        }
        if ($recipe[0] <= 0) {
            return null;
        }

        return $pack[0] / $recipe[0];
    }

    public static function formatMultiplier(?float $value): string
    {
        if ($value === null || !is_finite($value) || $value <= 0) {
            return '';
        }
        $rounded = round($value, 6);
        $s = sprintf('%.6F', $rounded);

        return rtrim(rtrim($s, '0'), '.');
    }

    public static function parseStoredMultiplier(mixed $raw): ?float
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $f = (float) $raw;

        return ($f > 0 && is_finite($f)) ? $f : null;
    }

    public static function isManualOverride(?float $stored, ?float $auto): bool
    {
        if ($stored === null) {
            return false;
        }
        if ($auto === null) {
            return true;
        }

        return abs($stored - $auto) > self::COMPARE_EPSILON;
    }

    private static function familyBaseUnit(string $family): ?string
    {
        return match ($family) {
            'mass' => 'g',
            'volume' => 'ml',
            'count' => 'piece',
            default => null,
        };
    }
}