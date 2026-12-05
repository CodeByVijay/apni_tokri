<?php

declare(strict_types=1);

/**
 * Indore launch production cleanup (regular/compare-at, legacy availability, coupons).
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS; optional VT_CLEANUP_DRY=1
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_matrix_data.php';
require_once $root . '/includes/spreadsheet/simple_xlsx.php';

$base = rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/');
$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_CLEANUP_DRY') === '1';
$auditDir = $root . '/storage/indore-audit-raw';
$logPath = $auditDir . '/launch-cleanup-log-' . date('Y-m-d-His') . '.jsonl';

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';

// ProdHttp::post expects urlencoded body string

function logCleanup(string $path, array $row): void
{
    $row['ts'] = date('c');
    file_put_contents($path, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

/** @return array<string, float> sku_key => regular (= sale, no genuine ref) */
function loadRegularTargets(): array
{
    global $root;
    $path = $root . '/docs/INDORE_LAUNCH_REGULAR_PRICE_15PCT_PREVIEW.csv';
    $out = [];
    if (($fh = fopen($path, 'r')) === false) {
        return $out;
    }
    $hdr = fgetcsv($fh);
    while (($r = fgetcsv($fh)) !== false) {
        $sku = normSkuKey((string) ($r[0] ?? ''));
        $target = (float) ($r[6] ?? 0); // preview_if_no_genuine_reference_equal_sale
        if ($sku !== '' && $target > 0) {
            $out[$sku] = $target;
        }
    }
    fclose($fh);

    return $out;
}

/** @return array<string, true> */
function matrixSkuKeys(): array
{
    global $LAUNCH_SINGLES, $LAUNCH_RTC;
    $m = [];
    foreach ($LAUNCH_SINGLES as $s) {
        $m[normSkuKey((string) $s['sku'])] = true;
    }
    foreach ($LAUNCH_RTC as $d) {
        foreach ($d['variants'] as $v) {
            $m[normSkuKey((string) $v['sku'])] = true;
        }
    }

    return $m;
}

/** @return array<int, array<string, int>> pid => sku_key => preferred sort */
function matrixSortOrder(): array
{
    global $LAUNCH_SINGLES, $LAUNCH_RTC;
    $byPid = [];
    foreach ($LAUNCH_SINGLES as $s) {
        $pid = (int) $s['pid'];
        $byPid[$pid] = $byPid[$pid] ?? [];
        $byPid[$pid][normSkuKey((string) $s['sku'])] = count($byPid[$pid]) + 1;
    }
    foreach ($LAUNCH_RTC as $pid => $d) {
        $byPid[(int) $pid] = $byPid[(int) $pid] ?? [];
        foreach ($d['variants'] as $v) {
            $byPid[(int) $pid][normSkuKey((string) $v['sku'])] = count($byPid[(int) $pid]) + 1;
        }
    }

    return $byPid;
}


/** @param list<array{id:string,name:string,sku:string,price:string,sale:string,stock:string}> $rows */
function applyVariantRowsToPairsCleanup(array $pairs, array $rows): array
{
    $pairs = dropPrefix($pairs, ['variant_']);
    foreach ($rows as $r) {
        $pairs[] = ['variant_id[]', (string) ($r['id'] ?? '')];
        $pairs[] = ['variant_name[]', (string) ($r['name'] ?? '')];
        $pairs[] = ['variant_sku[]', (string) ($r['sku'] ?? '')];
        $pairs[] = ['variant_price[]', (string) ($r['price'] ?? '0')];
        $pairs[] = ['variant_sale[]', (string) ($r['sale'] ?? '')];
        $pairs[] = ['variant_stock[]', (string) ($r['stock'] ?? '0')];
        $pairs[] = ['variant_low[]', '5'];
        $pairs[] = ['variant_max[]', ''];
        $pairs[] = ['variant_min[]', ''];
        $pairs[] = ['variant_is_active[]', !empty($r['is_active']) ? '1' : '0'];
    }

    return $pairs;
}

$http = new ProdHttp($base);
$http->login($email, $pass);

// --- Backup ---
$backupX = $http->post('/admin/products/bulk-export.php', encodePairs([
    ['_csrf_token', $http->csrf ?? ''],
    ['action', 'export'],
    ['scope', 'all'],
    ['export_format', 'xlsx'],
]));
$preXlsx = $auditDir . '/pre-cleanup-backup-' . date('Y-m-d') . '.xlsx';
file_put_contents($preXlsx, $backupX['body']);
$marginsBefore = $http->get('/admin/pricing/margins.php');
preg_match('/name="regular_price_markup_pct"[^>]*value="([^"]*)"/', $marginsBefore['body'], $mb);
$markupBefore = (float) ($mb[1] ?? 0);
file_put_contents($auditDir . '/pre-cleanup-margins.html', $marginsBefore['body']);
logCleanup($logPath, ['step' => 'backup', 'markup_before' => $markupBefore, 'xlsx' => $preXlsx]);

$couponsBefore = $http->get('/admin/coupons/index.php');
file_put_contents($auditDir . '/pre-cleanup-coupons.html', $couponsBefore['body']);

$matrixKeys = matrixSkuKeys();
$regularTargets = loadRegularTargets();
$sortMap = matrixSortOrder();
$results = ['variants' => [], 'markup' => null, 'coupons' => []];

// --- Global regular markup 45 → 15 (future publish rule only) ---
if (!$dry) {
    $saveMarkup = $http->post('/admin/pricing/margins.php', encodePairs([
        ['margin_action', 'save_regular_markup'],
        ['regular_price_markup_pct', '15'],
        ['_csrf_token', $http->csrf ?? ''],
    ]));
    logCleanup($logPath, ['step' => 'save_regular_markup', 'to' => 15, 'http' => $saveMarkup['code']]);
    $results['markup'] = ['before' => $markupBefore, 'after' => 15, 'http' => $saveMarkup['code']];
}

// --- Launch products: regular cleanup + legacy is_active=0 + sort ---
foreach (allLaunchProductIds() as $pid) { // from launch_production_configure.php
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    if ($page['code'] !== 200 || !str_contains($page['body'], 'at-product-edit-form')) {
        logCleanup($logPath, ['product_id' => $pid, 'error' => 'edit_unavailable']);
        continue;
    }
    $pairs = serializeForm($page['body']);
    $variants = variantsFromPairs($pairs);
    $legacySort = 500;
    $updated = [];
    foreach ($variants as &$v) {
        $skuKey = normSkuKey((string) ($v['sku'] ?? ''));
        $isMatrix = $skuKey !== '' && isset($matrixKeys[$skuKey]);
        $reg = (string) ($v['price'] ?? '');
        $sale = (string) ($v['sale'] ?? '');
        $eff = (float) $reg;
        if ($sale !== '' && is_numeric($sale) && (float) $sale > 0 && (float) $sale < (float) $reg) {
            $eff = (float) $sale;
        }
        if ($isMatrix && isset($regularTargets[$skuKey])) {
            $target = (string) (int) round($regularTargets[$skuKey]);
            $v['price'] = $target;
            $v['sale'] = '';
            $v['is_active'] = 1;
            $v['sort'] = $sortMap[$pid][$skuKey] ?? 1;
        } else {
            $v['is_active'] = $isMatrix ? 1 : 0;
            $v['sort'] = $isMatrix ? ($sortMap[$pid][$skuKey] ?? 1) : ++$legacySort;
        }
        $updated[] = [
            'sku' => $v['sku'],
            'matrix' => $isMatrix,
            'price' => $v['price'],
            'sale' => $v['sale'],
            'is_active' => $v['is_active'],
            'sort' => $v['sort'],
            'prev_eff' => $eff,
        ];
    }
    unset($v);
    usort($variants, static fn (array $a, array $b): int => ($a['sort'] ?? 999) <=> ($b['sort'] ?? 999));

    $varPairs = applyVariantRowsToPairsCleanup(
        dropPrefix($pairs, ['pricing_present', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'variant_']),
        array_map(static fn (array $r): array => [
            'id' => $r['id'],
            'name' => $r['name'],
            'sku' => $r['sku'],
            'price' => $r['price'],
            'sale' => $r['sale'],
            'stock' => $r['stock'],
            'is_active' => $r['is_active'] ?? 1,
        ], $variants)
    );
    $varPairs = setPair($varPairs, 'action', 'save_variants');
    $varPairs = setPair($varPairs, 'id', (string) $pid);
    $varPairs = setPair($varPairs, '_csrf_token', $http->csrf ?? '');

    if (!$dry) {
        $res = $http->post($editUrl, encodePairs($varPairs));
        $ok = in_array($res['code'], [302, 303], true)
            || str_contains($res['body'], 'Variants and stock saved');
        logCleanup($logPath, ['product_id' => $pid, 'step' => 'save_variants', 'ok' => $ok, 'http' => $res['code']]);
    }
    $results['variants'][$pid] = $updated;
    usleep(200000);
}

// --- Disable 30% coupon VTAFG73X (id 5) ---
foreach ([5 => 'VTAFG73X'] as $cid => $code) {
    $cedit = $http->get('/admin/coupons/edit.php?id=' . $cid);
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?>' . $cedit['body']);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);
    $cpairs = [];
    foreach ($xp->query("//form[contains(@class,'at-coupon-form')]//input|//form[contains(@class,'at-coupon-form')]//select|//form[contains(@class,'at-coupon-form')]//textarea") as $el) {
        /** @var DOMElement $el */
        $name = $el->getAttribute('name');
        if ($name === '' || $el->hasAttribute('disabled')) {
            continue;
        }
        $type = strtolower($el->tagName) === 'input' ? strtolower($el->getAttribute('type') ?: 'text') : 'text';
        if (in_array($type, ['submit', 'button', 'file'], true)) {
            continue;
        }
        if (in_array($type, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked')) {
            continue;
        }
        $cpairs[] = [$name, $el->hasAttribute('value') ? $el->getAttribute('value') : ''];
    }
    $cpairs = setPair($cpairs, 'id', (string) $cid);
    $cpairs = setPair($cpairs, 'is_active', '0');
    $cpairs = setPair($cpairs, '_csrf_token', $http->csrf ?? '');
    if (!$dry) {
        $cr = $http->post('/admin/coupons/edit.php?id=' . $cid, encodePairs($cpairs));
        logCleanup($logPath, ['step' => 'coupon_disable', 'id' => $cid, 'code' => $code, 'http' => $cr['code']]);
        $results['coupons'][$code] = ['action' => 'disabled', 'http' => $cr['code']];
    }
}

file_put_contents($auditDir . '/launch-cleanup-results-' . date('Y-m-d') . '.json', json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "Done. Log: $logPath\n";