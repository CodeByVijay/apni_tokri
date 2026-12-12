<?php

declare(strict_types=1);

/**
 * Smart Pricing — Dynamic Override Audit.
 *
 * Compares explicit category, product, ingredient and variant overrides
 * against their true inherited values using PricingCostSettings and
 * PricingCalculator (never hardcoded defaults).
 *
 * Preserves NULL (inherit) vs explicit 0.00 distinction.
 */
final class PricingOverrideAudit
{
    /**
     * @return array{
     *   standard: list<string>,
     *   category_rows: list<array<string, mixed>>,
     *   rows: list<array<string, mixed>>,
     *   stats: array{products: int, variant_conflicts: int, product_overrides: int, ingredient_overrides: int, category_overrides: int, redundant: int, review: int}
     * }
     */
    public static function collect(?PDO $pdo = null): array
    {
        $pdo = $pdo ?? Database::pdo();
        $global = PricingCostSettings::globalDefaults();
        $packDefaults = PricingCostSettings::packDefaults();

        $catRowsRaw = $pdo->query(
            'SELECT cps.*, c.name AS category_name
             FROM category_pricing_settings cps
             JOIN categories c ON c.id = cps.category_id
             ORDER BY c.name'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $catById = [];
        foreach ($catRowsRaw as $cr) {
            $catById[(int) $cr['category_id']] = $cr;
        }

        $standard = self::buildStandardSummary($global, $packDefaults, $catRowsRaw);

        $globalResolved = PricingCostSettings::resolveFromRows(null, null, $global);
        $categoryRows = [];
        $stats = [
            'products' => 0,
            'variant_conflicts' => 0,
            'product_overrides' => 0,
            'ingredient_overrides' => 0,
            'category_overrides' => 0,
            'redundant' => 0,
            'review' => 0,
        ];

        foreach ($catRowsRaw as $cr) {
            $notes = self::compareSettingsRow($cr, $globalResolved, 'category');
            if ($notes === []) {
                continue;
            }
            $stats['category_overrides']++;
            foreach ($notes as $n) {
                $stats[$n['verdict'] === 'redundant' ? 'redundant' : 'review']++;
            }
            $categoryRows[] = [
                'category_id' => (int) $cr['category_id'],
                'category_name' => (string) ($cr['category_name'] ?? ''),
                'notes' => $notes,
            ];
        }

        $products = $pdo->query(
            'SELECT p.id, p.name, p.category_id, c.name AS category_name
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE EXISTS (SELECT 1 FROM product_ingredients i WHERE i.product_id = p.id)
                OR EXISTS (SELECT 1 FROM product_pricing_settings pps WHERE pps.product_id = p.id)
                OR EXISTS (
                    SELECT 1 FROM variant_cost_settings vc
                    JOIN product_variants pv ON pv.id = vc.variant_id
                    WHERE pv.product_id = p.id
                      AND (vc.packaging_charge IS NOT NULL OR vc.prep_charge IS NOT NULL OR vc.other_charge IS NOT NULL)
                )
             ORDER BY p.name'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $stats['products'] = count($products);

        $prodRowsRaw = $pdo->query('SELECT * FROM product_pricing_settings')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $prodById = [];
        foreach ($prodRowsRaw as $pr) {
            $prodById[(int) $pr['product_id']] = $pr;
        }

        $ingRowsRaw = $pdo->query(
            'SELECT i.product_id, i.variant_scope, i.wastage_pct, rm.name AS material_name
             FROM product_ingredients i
             JOIN raw_materials rm ON rm.id = i.raw_material_id
             WHERE i.wastage_pct IS NOT NULL
             ORDER BY i.product_id, i.sort_order, i.id'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $ingByProd = [];
        foreach ($ingRowsRaw as $ir) {
            $ingByProd[(int) $ir['product_id']][] = $ir;
        }

        $variantStmt = $pdo->prepare(
            'SELECT v.id, v.name, vc.packaging_charge, vc.prep_charge, vc.other_charge, vc.qty, vc.qty_unit
             FROM product_variants v
             LEFT JOIN variant_cost_settings vc ON vc.variant_id = v.id
             WHERE v.product_id = ?
             ORDER BY v.sort_order, v.id'
        );

        $rows = [];
        foreach ($products as $prod) {
            $pid = (int) $prod['id'];
            $catId = (int) ($prod['category_id'] ?? 0);
            $catRow = $catId > 0 ? ($catById[$catId] ?? null) : null;
            $prodRow = $prodById[$pid] ?? null;

            $inheritedForProduct = PricingCostSettings::resolveFromRows(null, $catRow, $global);
            $effectiveForProduct = PricingCostSettings::resolveFromRows($prodRow, $catRow, $global);

            // Product-level overrides
            $prodNotes = $prodRow !== null
                ? self::compareSettingsRow($prodRow, $inheritedForProduct, 'product')
                : [];
            if ($prodNotes !== []) {
                $stats['product_overrides']++;
                foreach ($prodNotes as $n) {
                    $stats[$n['verdict'] === 'redundant' ? 'redundant' : 'review']++;
                }
                $rows[] = [
                    'scope' => 'product',
                    'product_id' => $pid,
                    'product_name' => (string) $prod['name'],
                    'category' => (string) ($prod['category_name'] ?? ''),
                    'variant_id' => 0,
                    'variant_name' => 'All variants (product level)',
                    'pack_qty' => '',
                    'notes' => $prodNotes,
                    'total_cost' => null,
                    'prep_in_total' => 0.0,
                    'other_in_total' => 0.0,
                    'packaging' => null,
                    'margin' => $effectiveForProduct['margin_pct'] ?? null,
                ];
            }

            // Ingredient-level wastage overrides
            foreach ($ingByProd[$pid] ?? [] as $ing) {
                $ingWastage = (float) $ing['wastage_pct'];
                $inhWastage = $effectiveForProduct['wastage_pct'];
                $isRedundant = abs($ingWastage - (float) $inhWastage['value']) < 0.005;
                $verdict = $isRedundant ? 'redundant' : 'review';
                $stats['ingredient_overrides']++;
                $stats[$verdict]++;
                $scopeLabel = (int) $ing['variant_scope'] > 0 ? 'variant #' . (int) $ing['variant_scope'] : 'base recipe';
                $rows[] = [
                    'scope' => 'ingredient',
                    'product_id' => $pid,
                    'product_name' => (string) $prod['name'],
                    'category' => (string) ($prod['category_name'] ?? ''),
                    'variant_id' => (int) $ing['variant_scope'],
                    'variant_name' => 'Ingredient: ' . (string) $ing['material_name'] . ' (' . $scopeLabel . ')',
                    'pack_qty' => '',
                    'notes' => [[
                        'field' => 'ingredient_wastage_pct',
                        'label' => 'wastage_pct',
                        'value_display' => self::fmtNum($ingWastage) . '%',
                        'inherited_display' => self::fmtNum((float) $inhWastage['value']) . '%',
                        'inherited_source' => (string) $inhWastage['source'],
                        'verdict' => $verdict,
                    ]],
                    'total_cost' => null,
                    'prep_in_total' => 0.0,
                    'other_in_total' => 0.0,
                    'packaging' => null,
                    'margin' => $effectiveForProduct['margin_pct'] ?? null,
                ];
            }

            // Variant-level overrides
            $variantStmt->execute([$pid]);
            foreach ($variantStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $vr) {
                $vid = (int) $vr['id'];
                $notes = [];
                $prep = $vr['prep_charge'] !== null ? (float) $vr['prep_charge'] : null;
                $other = $vr['other_charge'] !== null ? (float) $vr['other_charge'] : null;
                $pack = $vr['packaging_charge'] !== null ? (float) $vr['packaging_charge'] : null;

                if ($prep !== null) {
                    $verdict = abs($prep - 0.0) < 0.005 ? 'redundant' : 'review';
                    $notes[] = [
                        'field' => 'prep_charge',
                        'label' => 'prep_charge',
                        'value_display' => '₹' . number_format($prep, 2),
                        'inherited_display' => '₹0.00',
                        'inherited_source' => 'default (none)',
                        'verdict' => $verdict,
                    ];
                }
                if ($other !== null) {
                    $verdict = abs($other - 0.0) < 0.005 ? 'redundant' : 'review';
                    $notes[] = [
                        'field' => 'other_charge',
                        'label' => 'other_charge',
                        'value_display' => '₹' . number_format($other, 2),
                        'inherited_display' => '₹0.00',
                        'inherited_source' => 'default (none)',
                        'verdict' => $verdict,
                    ];
                }
                if ($pack !== null) {
                    $vcostWithoutPack = $vr;
                    $vcostWithoutPack['packaging_charge'] = null;
                    $inhPack = PricingCostSettings::resolvePackagingChargeFromRows(
                        $vcostWithoutPack,
                        $prodRow,
                        $catRow,
                        $global,
                        $packDefaults
                    );
                    $verdict = abs($pack - (float) $inhPack['value']) < 0.005 ? 'redundant' : 'review';
                    $notes[] = [
                        'field' => 'packaging_charge',
                        'label' => 'packaging_charge',
                        'value_display' => '₹' . number_format($pack, 2),
                        'inherited_display' => '₹' . number_format((float) $inhPack['value'], 2),
                        'inherited_source' => (string) $inhPack['source'],
                        'verdict' => $verdict,
                    ];
                }

                if ($notes === []) {
                    continue;
                }

                $calc = PricingCalculator::forVariant($vid);
                $stats['variant_conflicts']++;
                foreach ($notes as $n) {
                    $stats[$n['verdict'] === 'redundant' ? 'redundant' : 'review']++;
                }

                $rows[] = [
                    'scope' => 'variant',
                    'product_id' => $pid,
                    'product_name' => (string) $prod['name'],
                    'category' => (string) ($prod['category_name'] ?? ''),
                    'variant_id' => $vid,
                    'variant_name' => (string) $vr['name'],
                    'pack_qty' => trim((string) ($vr['qty'] ?? '') . ' ' . (string) ($vr['qty_unit'] ?? '')),
                    'notes' => $notes,
                    'total_cost' => $calc['total_cost'] ?? null,
                    'prep_in_total' => $calc['prep_charge'] ?? 0.0,
                    'other_in_total' => $calc['other_charge'] ?? 0.0,
                    'packaging' => $calc['packaging_charge'] ?? null,
                    'margin' => $effectiveForProduct['margin_pct'] ?? null,
                ];
            }
        }

        return [
            'standard' => $standard,
            'category_rows' => $categoryRows,
            'rows' => $rows,
            'stats' => $stats,
        ];
    }

    /**
     * @param array<string, mixed> $row category_pricing_settings or product_pricing_settings row
     * @param array<string, mixed> $inherited Output of PricingCostSettings::resolveFromRows(...)
     * @return list<array<string, mixed>>
     */
    private static function compareSettingsRow(array $row, array $inherited, string $level): array
    {
        $notes = [];

        if (isset($row['wastage_pct']) && $row['wastage_pct'] !== null) {
            $val = (float) $row['wastage_pct'];
            $inh = $inherited['wastage_pct'];
            $verdict = abs($val - (float) $inh['value']) < 0.005 ? 'redundant' : 'review';
            $notes[] = [
                'field' => 'wastage_pct',
                'label' => $level . ' wastage_pct',
                'value_display' => self::fmtNum($val) . '%',
                'inherited_display' => self::fmtNum((float) $inh['value']) . '%',
                'inherited_source' => (string) $inh['source'],
                'verdict' => $verdict,
            ];
        }

        if (isset($row['packaging_charge']) && $row['packaging_charge'] !== null) {
            $val = (float) $row['packaging_charge'];
            $inh = $inherited['packaging_charge'];
            $verdict = abs($val - (float) $inh['value']) < 0.005 ? 'redundant' : 'review';
            $notes[] = [
                'field' => 'packaging_charge',
                'label' => $level . ' packaging_charge',
                'value_display' => '₹' . number_format($val, 2),
                'inherited_display' => '₹' . number_format((float) $inh['value'], 2),
                'inherited_source' => (string) $inh['source'],
                'verdict' => $verdict,
            ];
        }

        if (isset($row['margin_pct']) && $row['margin_pct'] !== null) {
            $val = (float) $row['margin_pct'];
            $inh = $inherited['margin_pct'];
            $verdict = abs($val - (float) $inh['value']) < 0.005 ? 'redundant' : 'review';
            $notes[] = [
                'field' => 'margin_pct',
                'label' => $level . ' margin_pct',
                'value_display' => self::fmtNum($val) . '%',
                'inherited_display' => self::fmtNum((float) $inh['value']) . '%',
                'inherited_source' => (string) $inh['source'],
                'verdict' => $verdict,
            ];
        }

        foreach (PricingCostSettings::CHARGES as $key => $_label) {
            if (!isset($row[$key . '_rate']) || $row[$key . '_rate'] === null) {
                continue;
            }
            $val = (float) $row[$key . '_rate'];
            $basis = PricingCostSettings::normalizeBasis((string) ($row[$key . '_basis'] ?? ''));
            $inh = $inherited['charges'][$key];
            if ($basis === '') {
                $basis = (string) $inh['basis'];
            }
            $sameRate = abs($val - (float) $inh['rate']) < 0.005;
            $sameBasis = $basis === (string) $inh['basis'];
            $verdict = ($sameRate && $sameBasis) ? 'redundant' : 'review';
            $notes[] = [
                'field' => $key . '_rate',
                'label' => $level . ' ' . $key,
                'value_display' => '₹' . number_format($val, 2) . ' (' . (PricingCostSettings::BASES[$basis] ?? $basis) . ')',
                'inherited_display' => '₹' . number_format((float) $inh['rate'], 2) . ' (' . (PricingCostSettings::BASES[$inh['basis']] ?? $inh['basis']) . ')',
                'inherited_source' => (string) $inh['source'],
                'verdict' => $verdict,
            ];
        }

        return $notes;
    }

    /**
     * @param array<string, mixed> $global
     * @param array<int, array<string, mixed>> $packDefaults
     * @param array<int, array<string, mixed>> $catRowsRaw
     * @return list<string>
     */
    private static function buildStandardSummary(array $global, array $packDefaults, array $catRowsRaw): array
    {
        $out = [
            'Wastage: ' . self::fmtNum((float) $global['wastage_pct']) . '% (global)',
            'Packaging: ₹' . number_format((float) $global['packaging_charge'], 2) . '/packet (global'
                . ($packDefaults !== [] ? '; ' . count($packDefaults) . ' pack-size default' . (count($packDefaults) === 1 ? '' : 's') : '')
                . ')',
        ];
        foreach (PricingCostSettings::CHARGES as $key => $label) {
            $c = $global['charges'][$key];
            $basisLabel = PricingCostSettings::BASES[$c['basis']] ?? (string) $c['basis'];
            $out[] = $label . ': ₹' . number_format((float) $c['rate'], 2) . ' (' . strtolower($basisLabel) . ', global)';
        }
        $out[] = 'Variant prep/other: ₹0.00 (default when unset)';
        $out[] = 'Target margin: ' . self::fmtNum((float) $global['margin_pct']) . '% (global)';

        foreach ($catRowsRaw as $cr) {
            if ($cr['margin_pct'] !== null) {
                $out[] = (string) $cr['category_name'] . ' margin: ' . self::fmtNum((float) $cr['margin_pct']) . '% (category)';
            }
        }

        return $out;
    }

    private static function fmtNum(float $num): string
    {
        $s = rtrim(rtrim(number_format($num, 2, '.', ''), '0'), '.');

        return $s === '' || $s === '-0' ? '0' : $s;
    }
}
