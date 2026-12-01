<?php

declare(strict_types=1);

/**
 * Live/disposable DB audit: product + variant cost overrides vs standard globals.
 *
 * CLI: php8.3 scripts/audit-pricing-overrides.php
 *      php8.3 scripts/audit-pricing-overrides.php --json
 *      php8.3 scripts/audit-pricing-overrides.php --apply-approved  (requires PRICING_OVERRIDE_APPLY=1)
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

Install::ensureConnection();
$pdo = Database::pdo();

$standard = [
    'wastage_pct' => 15.0,
    'packaging_charge' => 10.0,
    'labour_rate' => 5.0,
    'labour_basis' => 'per_packet',
    'cutting_rate' => 2.0,
    'cutting_basis' => 'per_kg_purchased',
    'washing_rate' => 0.0,
    'washing_basis' => 'per_kg_purchased',
    'utilities_rate' => 0.0,
    'utilities_basis' => 'per_kg_finished',
    'other_rate' => 3.0,
    'other_basis' => 'per_packet',
    'margin_pct' => 10.0,
    'prep_charge' => 0.0,
    'variant_other_charge' => 0.0,
    'variant_packaging_charge' => null, // inherit pack_default / global
];

$rtcCategorySlugs = ['ready-to-cook', 'ready_to_cook', 'ready-to-cook-meals'];
$jsonOut = in_array('--json', $argv, true);
$apply = in_array('--apply-approved', $argv, true) && getenv('PRICING_OVERRIDE_APPLY') === '1';

$globals = PricingCostSettings::globalDefaults();
$packDefaults = PricingCostSettings::packDefaults();
$categories = $pdo->query('SELECT id, name, slug FROM categories ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) ?: [];
$catById = [];
foreach ($categories as $c) {
    $catById[(int) $c['id']] = $c;
}
$catOverrides = [];
foreach ($catById as $cid => $_) {
    $catOverrides[$cid] = PricingCostSettings::categoryOverrides($cid);
}

$products = $pdo->query(
    'SELECT p.id, p.name, p.category_id
     FROM products p
     WHERE EXISTS (SELECT 1 FROM product_ingredients i WHERE i.product_id = p.id)
     ORDER BY p.name'
)->fetchAll(PDO::FETCH_ASSOC) ?: [];

$report = [
    'generated_at' => date('c'),
    'database' => (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
    'globals_effective' => $globals,
    'standard' => $standard,
    'products' => [],
    'summary' => [
        'configured_products' => count($products),
        'products_with_conflicts' => 0,
        'variants_with_conflicts' => 0,
        'redundant_overrides' => 0,
        'intentional_overrides' => 0,
        'apply_eligible' => 0,
    ],
];

$chargeKeys = array_keys(PricingCostSettings::CHARGES);

foreach ($products as $prod) {
    $pid = (int) $prod['id'];
    $catId = (int) ($prod['category_id'] ?? 0);
    $cat = $catOverrides[$catId] ?? null;
    $prodOvr = PricingCostSettings::productOverrides($pid);
    $resolved = PricingCostSettings::resolveForProduct($pid);
    $marginExpected = 10.0;
    foreach ($rtcCategorySlugs as $slug) {
        if ($catId > 0 && isset($catById[$catId]) && (string) ($catById[$catId]['slug'] ?? '') === $slug) {
            $marginExpected = 15.0;
            break;
        }
    }
    // Also RTC by category name heuristic
    if ($marginExpected === 10.0 && $catId > 0 && isset($catById[$catId])) {
        $cname = strtolower((string) $catById[$catId]['name']);
        if (str_contains($cname, 'ready') && str_contains($cname, 'cook')) {
            $marginExpected = 15.0;
        }
    }

    $productConflicts = [];
    foreach (['wastage_pct', 'packaging_charge', 'margin_pct'] as $field) {
        $src = (string) ($resolved[$field]['source'] ?? '');
        if ($src === 'product') {
            $val = (float) ($resolved[$field]['value'] ?? 0);
            $exp = $field === 'margin_pct' ? $marginExpected : (float) $standard[$field];
            if ($field === 'margin_pct' && abs($val - $exp) > 0.001) {
                $productConflicts[] = ['field' => $field, 'value' => $val, 'expected' => $exp, 'source' => $src, 'verdict' => 'review'];
            } elseif ($field !== 'margin_pct' && abs($val - $exp) > 0.001) {
                $productConflicts[] = ['field' => $field, 'value' => $val, 'expected' => $exp, 'source' => $src, 'verdict' => 'review'];
            } elseif ($field !== 'margin_pct' && abs($val - $exp) <= 0.001) {
                $productConflicts[] = ['field' => $field, 'value' => $val, 'expected' => $exp, 'source' => $src, 'verdict' => 'redundant_product_override'];
            }
        }
    }
    foreach ($chargeKeys as $ck) {
        $src = (string) ($resolved['charges'][$ck]['source'] ?? '');
        if ($src === 'product') {
            $rate = (float) ($resolved['charges'][$ck]['rate'] ?? 0);
            $basis = (string) ($resolved['charges'][$ck]['basis'] ?? '');
            $expRate = (float) $standard[$ck . '_rate'];
            $expBasis = (string) $standard[$ck . '_basis'];
            $match = abs($rate - $expRate) <= 0.001 && $basis === $expBasis;
            $productConflicts[] = [
                'field' => $ck,
                'rate' => $rate,
                'basis' => $basis,
                'expected_rate' => $expRate,
                'expected_basis' => $expBasis,
                'source' => $src,
                'verdict' => $match ? 'redundant_product_override' : 'review',
            ];
        }
    }

    $variants = $pdo->prepare(
        'SELECT v.id, v.name, v.sku, vc.*
         FROM product_variants v
         LEFT JOIN variant_cost_settings vc ON vc.variant_id = v.id
         WHERE v.product_id = ?
         ORDER BY v.sort_order, v.id'
    );
    $variants->execute([$pid]);
    $variantRows = $variants->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $variantConflicts = [];
    $calcBefore = [];
    $calcAfter = [];

    foreach ($variantRows as $vr) {
        $vid = (int) $vr['id'];
        $vc = $vr;
        unset($vc['id'], $vc['name'], $vc['sku']);
        $conflicts = [];
        $applyFields = [];

        if ($vc['prep_charge'] !== null && (float) $vc['prep_charge'] > 0) {
            $val = (float) $vc['prep_charge'];
            $verdict = abs($val - (float) $standard['prep_charge']) <= 0.001 ? 'redundant' : 'review';
            if ($val === 5.0 && (float) $standard['prep_charge'] === 0.0) {
                $verdict = 'redundant_legacy_prep';
                $applyFields['prep_charge'] = 'clear';
            }
            $conflicts[] = ['field' => 'prep_charge', 'value' => $val, 'expected' => 0.0, 'verdict' => $verdict];
        }
        if ($vc['other_charge'] !== null && (float) $vc['other_charge'] > 0) {
            $val = (float) $vc['other_charge'];
            $verdict = 'review';
            if ($val === 5.0) {
                $verdict = 'redundant_legacy_other';
                $applyFields['other_charge'] = 'clear';
            } elseif ($val === 3.0) {
                $verdict = 'redundant_dup_global_other';
                $applyFields['other_charge'] = 'clear';
            }
            $conflicts[] = ['field' => 'other_charge', 'value' => $val, 'expected' => 0.0, 'verdict' => $verdict];
        }
        if ($vc['packaging_charge'] !== null) {
            $val = (float) $vc['packaging_charge'];
            $packRes = PricingCostSettings::resolvePackagingCharge($vid);
            $inherit = (float) $packRes['value'];
            $verdict = abs($val - $inherit) <= 0.001 ? 'redundant' : 'intentional_or_review';
            if (abs($val - 10.0) <= 0.001 && $packRes['source'] === 'pack_default') {
                $verdict = 'redundant_dup_packaging';
                $applyFields['packaging_charge'] = 'clear';
            }
            $conflicts[] = [
                'field' => 'packaging_charge',
                'value' => $val,
                'inherited_would_be' => $inherit,
                'inherit_source' => $packRes['source'],
                'verdict' => $verdict,
            ];
        }

        if ($conflicts !== []) {
            $variantConflicts[] = [
                'variant_id' => $vid,
                'variant_name' => (string) $vr['name'],
                'sku' => (string) ($vr['sku'] ?? ''),
                'qty' => $vc['qty'] ?? null,
                'qty_unit' => $vc['qty_unit'] ?? null,
                'conflicts' => $conflicts,
                'apply_fields' => $applyFields,
            ];
            $report['summary']['variants_with_conflicts']++;
            foreach ($conflicts as $c) {
                if (str_starts_with((string) $c['verdict'], 'redundant')) {
                    $report['summary']['redundant_overrides']++;
                } else {
                    $report['summary']['intentional_overrides']++;
                }
            }
            if ($applyFields !== []) {
                $report['summary']['apply_eligible']++;
            }
        }

        $before = PricingCalculator::forVariant($vid);
        $calcBefore[] = [
            'variant_id' => $vid,
            'name' => $vr['name'],
            'total_cost' => $before['total_cost'] ?? null,
            'prep' => $before['prep_charge'] ?? 0,
            'other' => $before['other_charge'] ?? 0,
            'packaging_source' => $before['packaging_charge']['source'] ?? '',
        ];
    }

    if ($productConflicts !== [] || $variantConflicts !== []) {
        $report['summary']['products_with_conflicts']++;
    }

    $report['products'][] = [
        'product_id' => $pid,
        'product_name' => (string) $prod['name'],
        'category_id' => $catId,
        'category_name' => $catId > 0 && isset($catById[$catId]) ? (string) $catById[$catId]['name'] : '',
        'margin_expected_pct' => $marginExpected,
        'margin_resolved' => $resolved['margin_pct'] ?? null,
        'product_level_conflicts' => $productConflicts,
        'variants' => $variantConflicts,
        'cost_before' => $calcBefore,
    ];
}

if ($apply) {
    $superId = (int) ($pdo->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
    $cleared = 0;
    foreach ($report['products'] as &$pRow) {
        $pid = (int) $pRow['product_id'];
        $vcostBatch = [];
        foreach ($pRow['variants'] as $vRow) {
            $vid = (int) $vRow['variant_id'];
            $existing = ProductCosting::variantCostsForAdmin($pid)[$vid] ?? [];
            if ($existing === []) {
                continue;
            }
            $changed = false;
            foreach ($vRow['apply_fields'] as $field => $action) {
                if ($action === 'clear' && array_key_exists($field, $existing)) {
                    $existing[$field] = null;
                    $changed = true;
                }
            }
            if ($changed) {
                $vcostBatch[$vid] = [
                    'qty' => (string) ($existing['qty'] ?? ''),
                    'qty_unit' => (string) ($existing['qty_unit'] ?? ''),
                    'recipe_multiplier' => (string) ($existing['recipe_multiplier'] ?? ''),
                    'packaging_charge' => (string) ($existing['packaging_charge'] ?? ''),
                    'prep_charge' => (string) ($existing['prep_charge'] ?? ''),
                    'other_charge' => (string) ($existing['other_charge'] ?? ''),
                ];
            }
        }
        if ($vcostBatch !== []) {
            ProductCosting::saveVariantCosts($pid, $vcostBatch, array_keys($vcostBatch));
            $cleared += count($vcostBatch);
            PricingReview::calculateProduct($pid, $superId);
            foreach ($vcostBatch as $vid => $_) {
                $after = PricingCalculator::forVariant((int) $vid);
                $pRow['cost_after'][] = [
                    'variant_id' => (int) $vid,
                    'total_cost' => $after['total_cost'] ?? null,
                    'prep' => $after['prep_charge'] ?? 0,
                    'other' => $after['other_charge'] ?? 0,
                ];
            }
        }
    }
    unset($pRow);
    $report['apply'] = ['variants_cleared' => $cleared];
}

$outPath = dirname(__DIR__) . '/storage/audit-pricing-overrides-' . date('Y-m-d-His') . '.json';
file_put_contents($outPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

if ($jsonOut) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
} else {
    echo 'Audit written: ' . $outPath . PHP_EOL;
    echo 'DB: ' . $report['database'] . PHP_EOL;
    echo 'Configured products: ' . $report['summary']['configured_products'] . PHP_EOL;
    echo 'Products with conflicts: ' . $report['summary']['products_with_conflicts'] . PHP_EOL;
    echo 'Variants with conflicts: ' . $report['summary']['variants_with_conflicts'] . PHP_EOL;
    echo 'Redundant overrides: ' . $report['summary']['redundant_overrides'] . PHP_EOL;
    echo 'Apply-eligible variants: ' . $report['summary']['apply_eligible'] . PHP_EOL;
    foreach ($report['products'] as $p) {
        if ($p['variants'] === [] && $p['product_level_conflicts'] === []) {
            continue;
        }
        echo PHP_EOL . '## ' . $p['product_name'] . ' (id ' . $p['product_id'] . ')' . PHP_EOL;
        foreach ($p['variants'] as $v) {
            echo '  - ' . $v['variant_name'] . ' #' . $v['variant_id'];
            foreach ($v['conflicts'] as $c) {
                echo ' | ' . $c['field'] . '=' . json_encode($c['value'] ?? $c['rate'] ?? '') . ' [' . $c['verdict'] . ']';
            }
            echo PHP_EOL;
        }
    }
}