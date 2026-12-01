<?php

declare(strict_types=1);

/**
 * Unit conversion helper for the smart pricing engine.
 *
 * Supported conversions:
 *   kg <-> g (mass)
 *   litre <-> ml (volume)
 *   piece <-> piece (count)
 *
 * Incompatible conversions (e.g. kg -> litre, piece -> g) return null from
 * convert() so callers can surface a validation error instead of silently
 * assuming a density or average piece weight.
 */
final class PricingUnits
{
    /** @var array<string, array<string, float>> family => unit => factor to base unit */
    private const FAMILIES = [
        'mass' => ['g' => 1.0, 'kg' => 1000.0],
        'volume' => ['ml' => 1.0, 'litre' => 1000.0],
        'count' => ['piece' => 1.0, 'serving' => 1.0],
    ];

    /** Canonical units accepted by forms and storage. */
    public const UNITS = ['g', 'kg', 'ml', 'litre', 'piece', 'serving'];

    /** @var array<string, string> common spellings -> canonical unit */
    private const ALIASES = [
        'gram' => 'g', 'grams' => 'g', 'gm' => 'g', 'gms' => 'g',
        'kilo' => 'kg', 'kilogram' => 'kg', 'kilograms' => 'kg', 'kgs' => 'kg',
        'l' => 'litre', 'ltr' => 'litre', 'liter' => 'litre', 'litres' => 'litre', 'liters' => 'litre',
        'pc' => 'piece', 'pcs' => 'piece', 'pieces' => 'piece',
        'servings' => 'serving', 'serve' => 'serving', 'serves' => 'serving',
    ];

    public static function normalize(string $unit): string
    {
        $u = strtolower(trim($unit));
        if ($u === '') {
            return '';
        }
        if (isset(self::ALIASES[$u])) {
            return self::ALIASES[$u];
        }

        return in_array($u, self::UNITS, true) ? $u : '';
    }

    public static function isValid(string $unit): bool
    {
        return self::normalize($unit) !== '';
    }

    /** Returns the conversion family (mass|volume|count) or null for unknown units. */
    public static function family(string $unit): ?string
    {
        $u = self::normalize($unit);
        if ($u === '') {
            return null;
        }
        foreach (self::FAMILIES as $family => $units) {
            if (array_key_exists($u, $units)) {
                return $family;
            }
        }

        return null;
    }

    public static function compatible(string $from, string $to): bool
    {
        $f = self::family($from);

        return $f !== null && $f === self::family($to);
    }

    /**
     * Convert $qty from $from to $to. Returns null for unknown or
     * incompatible units; never guesses a density or piece weight.
     */
    public static function convert(float $qty, string $from, string $to): ?float
    {
        $f = self::normalize($from);
        $t = self::normalize($to);
        if ($f === '' || $t === '') {
            return null;
        }
        $family = self::family($f);
        if ($family === null || $family !== self::family($t)) {
            return null;
        }
        $units = self::FAMILIES[$family];

        return $qty * $units[$f] / $units[$t];
    }

    /**
     * Normalize a qty+unit pair to the family's base unit so values expressed
     * in different units can be compared (used to match pack-size defaults).
     * Returns null when the unit is unknown.
     */
    public static function baseQty(float $qty, string $unit): ?float
    {
        return self::convert($qty, $unit, self::baseUnit($unit) ?? '');
    }

    public static function baseUnit(string $unit): ?string
    {
        $family = self::family($unit);
        if ($family === null) {
            return null;
        }
        foreach (self::FAMILIES[$family] as $u => $factor) {
            if ($factor === 1.0) {
                return $u;
            }
        }

        return null;
    }
}
