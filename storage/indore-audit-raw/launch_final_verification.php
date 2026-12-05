<?php

declare(strict_types=1);

/**
 * Post-final-config verification report (production read via export + admin scrape).
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_attributes_data.php';
require_once $root . '/storage/indore-audit-raw/launch_seo_data.php';
require_once $root . '/storage/indore-audit-raw/launch_matrix_data.php';
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';

$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

$exportJson = $root . '/storage/indore-audit-raw/catalogue-sheets-post-launch-config.json';
if (!is_readable($exportJson)) {
    fwrite(STDERR, "Run regenerate_launch_csvs_from_production.php first\n");
    exit(1);
}
$sheets = json_decode(file_get_contents($exportJson), true);

$pidByCode = [];
$nameByPid = [];
$statusByPid = [];
foreach ($sheets['Products'] ?? [] as $i => $p) {
    if ($i === 0) {
        continue;
    }
    $id = (int) ($p[0] ?? 0);
    if ($id > 0) {
        $pidByCode[$p[1] ?? ''] = $id;
        $nameByPid[$id] = (string) ($p[2] ?? '');
        $statusByPid[$id] = (string) ($p[6] ?? '');
    }
}

$matrixSkus = [];
foreach ($LAUNCH_SINGLES as $s) {
    $matrixSkus[normSkuKey($s['sku'])] = ['pid' => (int) $s['pid'], 'sku' => $s['sku']];
}
foreach ($LAUNCH_RTC as $pid => $def) {
    foreach ($def['variants'] as $v) {
        $matrixSkus[normSkuKey($v['sku'])] = ['pid' => (int) $pid, 'sku' => $v['sku']];
    }
}

$variantRows = [];
foreach ($sheets['Variants'] ?? [] as $i => $v) {
    if ($i === 0) {
        continue;
    }
    $code = (string) ($v[0] ?? '');
    $sku = strtoupper(trim((string) ($v[2] ?? '')));
    $variantRows[] = [
        'code' => $code,
        'name' => (string) ($v[1] ?? ''),
        'sku' => $sku,
        'stock' => (int) ($v[5] ?? 0),
        'price' => (string) ($v[3] ?? ''),
    ];
}

$std6 = launchStandardAttributeKeys();
$attrByPid = [];
foreach ($sheets['Attributes'] ?? [] as $i => $a) {
    if ($i === 0 || !preg_match('/^P-(\d+)$/', (string) $a[0], $m)) {
        continue;
    }
    $pid = (int) $m[1];
    $attrByPid[$pid][] = (string) $a[1];
}

$launchPids = launchAttributeProductIds();
$report = [
    'generated_at' => date('c'),
    'launch_products' => count($launchPids),
    'matrix_variants' => count($matrixSkus),
    'issues' => [],
    'summary' => [],
];

$stockFail = [];
$skuMissing = [];
foreach ($matrixSkus as $key => $meta) {
    $found = false;
    foreach ($variantRows as $vr) {
        if (normSkuKey($vr['sku']) === $key) {
            $found = true;
            if ($vr['stock'] !== 100) {
                $stockFail[] = $vr['sku'] . ' stock=' . $vr['stock'];
            }
            break;
        }
    }
    if (!$found) {
        $skuMissing[] = $meta['sku'];
    }
}

$attrFail = [];
foreach ($launchPids as $pid) {
    $keys = $attrByPid[$pid] ?? [];
    foreach ($std6 as $s) {
        if (!in_array($s, $keys, true)) {
            $attrFail[] = "PID $pid missing $s";
        }
    }
}

$http = new ProdHttp(rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/'));
$http->login($email, $pass);
$pricingFail = [];
$ingredientDup = [];
foreach ($launchPids as $pid) {
    $html = $http->get('/admin/products/edit.php?id=' . $pid . '#pricing')['body'];
    $reviewCount = preg_match_all('/data-review-row="/', $html);
    if ($reviewCount < 1) {
        $pricingFail[] = $pid;
    }
    $seoPage = $http->get('/admin/products/edit.php?id=' . $pid)['body'];
    if (!preg_match('/name="meta_title"[^>]*value="([^"]+)"/', $seoPage, $mt)) {
        $report['issues'][] = "PID $pid meta_title not found in form";
    } else {
        $exp = launchSeoForProduct($pid);
        $savedTitle = html_entity_decode(trim($mt[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($savedTitle !== $exp['meta_title']) {
            $report['issues'][] = "PID $pid meta_title mismatch";
        }
    }
    $ingCount = substr_count($seoPage, 'name="attr_label[]"');
    $labels = [];
    if (preg_match_all('/name="attr_label\[\]"[^>]*value="([^"]*)"/', $seoPage, $lm)) {
        $labels = $lm[1];
    }
    $ingLabels = array_filter($labels, static fn (string $k): bool => strcasecmp($k, 'Ingredients') === 0);
    if (count($ingLabels) > 1) {
        $ingredientDup[] = $pid;
    }
    usleep(80000);
}

if ($skuMissing !== []) {
    $report['issues'][] = 'Matrix SKUs missing from export: ' . implode(', ', $skuMissing);
}
if ($stockFail !== []) {
    $report['issues'][] = 'Matrix stock not 100: ' . implode('; ', array_slice($stockFail, 0, 20));
}
if ($attrFail !== []) {
    $report['issues'][] = 'Attribute gaps: ' . implode('; ', array_slice($attrFail, 0, 10));
}
if ($pricingFail !== []) {
    $report['issues'][] = 'No pricing review rows for PIDs: ' . implode(', ', $pricingFail);
}
if ($ingredientDup !== []) {
    $report['issues'][] = 'Duplicate Ingredients attribute rows: PIDs ' . implode(', ', $ingredientDup);
}

$draftPublished = [];
foreach ($launchPids as $pid) {
    $st = strtolower($statusByPid[$pid] ?? '');
    if ($st === 'published' && in_array($pid, [60, 61, 62, 63, 64, 65, 66, 67, 9, 10, 38, 47], true)) {
        $draftPublished[] = $pid;
    }
}

$report['summary'] = [
    'matrix_variants_stock_100' => count($matrixSkus) - count($stockFail) - count($skuMissing),
    'matrix_variants_total' => count($matrixSkus),
    'cost_rows_csv' => count(file($root . '/docs/INDORE_LAUNCH_FINAL_COSTING.csv')) - 1,
    'launch_drafts_still_draft' => count(array_filter($launchPids, static fn (int $p): bool => ($statusByPid[$p] ?? '') === 'draft')),
    'inappropriately_published_new' => $draftPublished,
    'issue_count' => count($report['issues']),
];

$out = $root . '/docs/INDORE_LAUNCH_FINAL_PRODUCTION_VERIFICATION.json';
file_put_contents($out, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

$md = $root . '/docs/INDORE_LAUNCH_FINAL_PRODUCTION_VERIFICATION.md';
$lines = [
    '# Indore launch — final production verification',
    '',
    '**Generated:** ' . date('Y-m-d H:i:s T'),
    '',
    '## Summary',
    '',
    '- Launch products verified: **' . count($launchPids) . '**',
    '- Launch matrix variants: **' . count($matrixSkus) . '** (stock 100 target: **' . $report['summary']['matrix_variants_stock_100'] . '**)',
    '- Costing CSV rows: **' . $report['summary']['cost_rows_csv'] . '** (expect 78)',
    '- Draft launch products still draft: **' . $report['summary']['launch_drafts_still_draft'] . '**',
    '- Open issues: **' . $report['summary']['issue_count'] . '**',
    '',
];
if ($report['issues'] !== []) {
    $lines[] = '## Issues';
    $lines[] = '';
    foreach ($report['issues'] as $issue) {
        $lines[] = '- ' . $issue;
    }
} else {
    $lines[] = '## Issues';
    $lines[] = '';
    $lines[] = '- None blocking.';
}
$lines[] = '';
$lines[] = '## Artifacts';
$lines[] = '';
$lines[] = '- `storage/indore-audit-raw/production-catalogue-post-launch-config-2026-12-05.xlsx`';
$lines[] = '- `docs/INDORE_LAUNCH_FINAL_COSTING.csv`';
$lines[] = '- `docs/INDORE_LAUNCH_FINAL_PRICE_APPROVAL.csv`';
file_put_contents($md, implode("\n", $lines) . "\n");

echo json_encode($report['summary'], JSON_PRETTY_PRINT) . "\n";
echo "Wrote $out\nWrote $md\n";