<?php

declare(strict_types=1);

/**
 * Verify customer-facing content rules on a live JSON bulk export.
 * Usage: php verify_customer_content_all.php [path-to-export.json]
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/customer_facing_content_specs.php';

$jsonPath = $argv[1] ?? ($root . '/storage/indore-audit-raw/live-catalogue-export-final-content.json');
if (!is_file($jsonPath)) {
    fwrite(STDERR, "Missing export: $jsonPath\n");
    exit(1);
}

$json = json_decode((string) file_get_contents($jsonPath), true);
$hdr = array_shift($json['Products']);
$products = [];
foreach ($json['Products'] as $row) {
    $a = array_combine($hdr, array_pad($row, count($hdr), ''));
    $products[(int) $a['export_product_id']] = $a;
}
$hdrA = array_shift($json['Attributes']);
$attrs = [];
foreach ($json['Attributes'] as $row) {
    $a = array_combine($hdrA, array_pad($row, count($hdrA), ''));
    $attrs[$a['product_code']][$a['attribute_label']] = $a['attribute_value'];
}
$hdrS = array_shift($json['SEO']);
$seoByCode = [];
foreach ($json['SEO'] as $row) {
    $a = array_combine($hdrS, array_pad($row, count($hdrS), ''));
    $code = (string) ($a['product_code'] ?? '');
    if ($code !== '') {
        $seoByCode[$code] = $a;
    }
}

$bad = [];
foreach (finalizedFortySixProductIds() as $pid) {
    $p = $products[$pid] ?? null;
    if ($p === null) {
        $bad[] = ['pid' => $pid, 'issue' => 'missing_product'];
        continue;
    }
    $code = $p['product_code'];
    $ing = trim($attrs[$code]['Ingredients'] ?? '');
    $text = strtolower($p['full_description'] . ' ' . $p['short_description'] . ' ' . $ing);
    $flags = [];
    if ($ing === '') {
        $flags[] = 'missing_ingredients_attribute';
    }
    if (preg_match('/\(aloo\)|\(phool|pods \(whole\)|preserve the existing|provisional refrigerated|validated washing|cross-contact|subject to final approved/i', $text)) {
        $flags[] = 'internal_or_placeholder_wording';
    }
    if (stripos($text, 'Apni Tokri') !== false) {
        $flags[] = 'wrong_brand';
    }
    if (preg_match('/green peas with pods/i', $text)) {
        $flags[] = 'pods_material_name';
    }
    $meta = trim($seoByCode[$code]['meta_description'] ?? '');
    if ($meta === '') {
        $flags[] = 'empty_meta_description';
    }
    if ($flags !== []) {
        $bad[] = ['pid' => $pid, 'name' => $p['product_name'], 'flags' => $flags, 'ingredients' => $ing];
    }
}

$out = $root . '/docs/PRODUCT_CONTENT_CLEANUP_VERIFICATION_2026-12-05.csv';
$fh = fopen($out, 'w');
fputcsv($fh, ['product_id', 'product_name', 'status', 'ingredients_attribute', 'flags']);
foreach (finalizedFortySixProductIds() as $pid) {
    $row = null;
    foreach ($bad as $b) {
        if ((int) $b['pid'] === $pid) {
            $row = $b;
            break;
        }
    }
    $p = $products[$pid] ?? ['product_name' => '', 'status' => ''];
    $code = $p['product_code'] ?? '';
    fputcsv($fh, [
        $pid,
        $p['product_name'] ?? '',
        $p['status'] ?? '',
        $attrs[$code]['Ingredients'] ?? '',
        $row ? implode(';', $row['flags'] ?? [$row['issue']]) : 'ok',
    ]);
}
fclose($fh);

echo 'Wrote ' . $out . PHP_EOL;
echo count($bad) . " products with issues\n";
exit($bad === [] ? 0 : 1);