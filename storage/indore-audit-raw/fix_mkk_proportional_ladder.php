<?php

declare(strict_types=1);

/**
 * MKK (PID 54) — proportional pack ladder + publish all review rows.
 * Preserves 2S if ≥ target margin; larger packs ≥ proportional price (max 5% per-100g discount).
 */

$root = dirname(__DIR__, 2);
$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
if ($email === '' || $pass === '') {
    exit(1);
}

require_once $root . '/storage/indore-audit-raw/launch_matrix_data.php';
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';
require_once $root . '/storage/indore-audit-raw/catalogue_legacy_packs.php';
require_once $root . '/storage/indore-audit-raw/wastage_policy.php';

$http = new ProdHttp('https://veggietokri.com');
$http->login($email, $pass);
$pid = 54;
$margin = marginForPidW($pid);
$editUrl = '/admin/products/edit.php?id=' . $pid;

$http->post($editUrl, encodePairs([
    ['action', 'review_calculate'],
    ['id', (string) $pid],
    ['_csrf_token', $http->csrf ?? ''],
]));
usleep(400000);

$html = $http->get($editUrl . '#pricing')['body'];
$pairs = serializeForm($html);
$variants = variantsFromPairs($pairs);
$packToSku = [];
if (preg_match_all('/name="variant_name\[\]"[^>]*value="([^"]*)"/', $html, $vn)
    && preg_match_all('/name="variant_sku\[\]"[^>]*value="([^"]*)"/', $html, $vs)) {
    foreach ($vn[1] as $i => $name) {
        $key = packNorm($name);
        $skuVal = trim($vs[1][$i] ?? '');
        if ($key !== '' && $skuVal !== '') {
            $packToSku[$key] = strtoupper($skuVal);
        }
    }
}

$packG = static function (string $sku, string $name) use ($pid): float {
    $g = resolvePackGramsAudit($pid, $sku, $name);

    return $g !== null ? (float) $g : 0.0;
};

function resolvePackGramsAudit(int $pid, string $sku, string $variantName): ?int
{
    global $LAUNCH_RTC, $LEGACY_PUBLISHED_PACKS;
    $sk = normSkuKey($sku);
    if (isset($LAUNCH_RTC[$pid])) {
        foreach ($LAUNCH_RTC[$pid]['variants'] as $v) {
            if (normSkuKey((string) $v['sku']) === $sk) {
                return (int) $v['g'];
            }
        }
    }
    foreach ($LEGACY_PUBLISHED_PACKS as $lp) {
        if ((int) $lp['pid'] === $pid && isset($lp['sku']) && normSkuKey((string) $lp['sku']) === $sk) {
            return (int) $lp['g'];
        }
    }

    return null;
}

$steps = [];
if (preg_match_all('/data-review-row="(\d+)"/', $html, $ids)) {
    foreach ($ids[1] as $sid) {
        $chunk = '';
        if (preg_match('#<tr class="at-pricing-review-row"[^>]*data-review-row="' . preg_quote($sid, '#') . '"[^>]*>.*?</tr>#is', $html, $m)) {
            $chunk = $m[0];
        }
        $variant = '';
        if (preg_match('#at-pricing-ident__variant[^>]*>([^<]+)#', $chunk, $vm)) {
            $variant = trim(html_entity_decode($vm[1]));
        }
        $sku = '';
        if (preg_match('#at-pricing-ident__sku[^>]*>([^<]+)#i', $chunk, $skm)) {
            $sku = strtoupper(trim($skm[1]));
        }
        if ($sku === '' && $variant !== '') {
            $sku = $packToSku[packNorm($variant)] ?? '';
        }
        $cost = null;
        if (preg_match('#data-label="Total cost"[^>]*>.*?₹([0-9,]+(?:\.[0-9]+)?)#is', $chunk, $cm)) {
            $cost = (float) str_replace(',', '', $cm[1]);
        }
        $cur = 0.0;
        foreach ($variants as $v) {
            if (normSkuKey((string) $v['sku']) === normSkuKey($sku)) {
                $cur = (float) ($v['sale'] !== '' ? $v['sale'] : $v['price']);
                break;
            }
        }
        $pg = $packG($sku, $variant);
        if ($pg <= 0) {
            continue;
        }
        $steps[] = [
            'sid' => (int) $sid,
            'sku' => $sku,
            'pack_g' => $pg,
            'cost' => $cost,
            'current' => $cur,
        ];
    }
}

usort($steps, static fn (array $a, array $b): float => $a['pack_g'] <=> $b['pack_g']);

$prices = [];
$prevPrice = 0.0;
$prevPack = 0.0;
$volumeDiscount = 0.95;

foreach ($steps as $i => $s) {
    $cost = $s['cost'];
    if ($cost === null) {
        continue;
    }
    $target = roundUp59W($cost / (1.0 - $margin / 100.0));
    if ($i === 0) {
        $final = max($target, $s['current']);
        if ($final < $target) {
            $final = $target;
        }
    } else {
        $proportional = $prevPrice * ($s['pack_g'] / $prevPack) * $volumeDiscount;
        $final = max($target, roundUp59W($proportional));
        if ($final <= $prevPrice) {
            $final = roundUp59W($prevPrice * ($s['pack_g'] / $prevPack));
        }
        if ($final <= $prevPrice) {
            $final = roundUp59W($prevPrice + 15);
        }
    }
    $prices[normSkuKey($s['sku'])] = [
        'sid' => $s['sid'],
        'sku' => $s['sku'],
        'old' => $s['current'],
        'new' => $final,
        'cost' => $cost,
        'pack_g' => $s['pack_g'],
    ];
    $prevPrice = $final;
    $prevPack = $s['pack_g'];
}

$publishIds = [];
$sales = [];
foreach ($prices as $row) {
    $http->post($editUrl, encodePairs([
        ['id', (string) $pid],
        ['suggestion_id', (string) $row['sid']],
        ['action', 'review_custom'],
        ['custom_price', (string) (int) round($row['new'])],
        ['_csrf_token', $http->csrf ?? ''],
    ]));
    $publishIds[] = $row['sid'];
    $sales[normSkuKey($row['sku'])] = $row['new'];
    echo json_encode($row, JSON_UNESCAPED_UNICODE) . "\n";
}

if ($publishIds !== []) {
    $parts = http_build_query(['_csrf_token' => $http->csrf ?? '', 'action' => 'review_publish', 'id' => (string) $pid]);
    foreach ($publishIds as $sid) {
        $parts .= '&ids[]=' . $sid;
    }
    $http->post($editUrl, $parts);
}

$page = $http->get($editUrl);
$pairs = serializeForm($page['body']);
$variants = variantsFromPairs($pairs);
foreach ($variants as &$v) {
    $k = normSkuKey((string) $v['sku']);
    if (isset($sales[$k])) {
        $v['price'] = (string) (int) round($sales[$k]);
        $v['sale'] = '';
    }
}
unset($v);
$varPairs = dropPrefix($pairs, ['pricing_present', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'variant_']);
foreach ($variants as $v) {
    $varPairs[] = ['variant_id[]', (string) $v['id']];
    $varPairs[] = ['variant_name[]', (string) $v['name']];
    $varPairs[] = ['variant_sku[]', (string) $v['sku']];
    $varPairs[] = ['variant_price[]', (string) $v['price']];
    $varPairs[] = ['variant_sale[]', (string) ($v['sale'] ?? '')];
    $varPairs[] = ['variant_stock[]', (string) $v['stock']];
    $varPairs[] = ['variant_low[]', '5'];
    $varPairs[] = ['variant_max[]', ''];
    $varPairs[] = ['variant_min[]', ''];
    $varPairs[] = ['variant_is_active[]', '1'];
}
$varPairs = setPair($varPairs, 'action', 'save_variants');
$varPairs = setPair($varPairs, 'id', (string) $pid);
$varPairs = setPair($varPairs, '_csrf_token', $http->csrf ?? '');
$http->post($editUrl, encodePairs($varPairs));

file_put_contents(
    $root . '/storage/indore-audit-raw/mkk-ladder-corrections-' . date('Y-m-d') . '.json',
    json_encode(array_values($prices), JSON_PRETTY_PRINT)
);

echo "MKK ladder published\n";