<?php

declare(strict_types=1);

/**
 * Price remaining active catalogue (legacy + selected non-launch published).
 * Preserves 78 matrix SKUs from INDORE_LAUNCH_PUBLISHED_PRICING.csv.
 *
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS; VT_CAT_DRY=1 optional
 */

$root = dirname(__DIR__, 2);
$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_CAT_DRY') === '1';
$auditDir = $root . '/storage/indore-audit-raw';
$logPath = $auditDir . '/catalogue-pricing-log-' . date('Y-m-d-His') . '.jsonl';
$reportRows = [];
$blockers = [];

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

require_once $root . '/storage/indore-audit-raw/launch_matrix_data.php';
require_once $root . '/storage/indore-audit-raw/catalogue_legacy_packs.php';
require_once $root . '/storage/indore-audit-raw/catalogue_non_launch_rtc.php';
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';
require_once $root . '/includes/spreadsheet/simple_xlsx.php';

function catLog(string $path, array $row): void
{
    $row['ts'] = date('c');
    file_put_contents($path, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

function roundUp59(float $min): float
{
    if ($min <= 0) {
        return 0.0;
    }
    $rupees = (int) ceil($min - 1e-9);
    while ($rupees % 10 !== 5 && $rupees % 10 !== 9) {
        ++$rupees;
    }

    return (float) $rupees;
}

function marginForPid(int $pid): float
{
    static $daily = [3, 5, 12, 60, 61];
    static $leafy = [36, 37, 63, 64];
    static $herbs = [2, 4, 38, 47, 62, 67];
    static $rtc = [6, 8, 9, 10, 11, 19, 20, 21, 54, 55, 56, 65, 66, 7, 17, 18, 57];
    if (in_array($pid, $daily, true)) {
        return 25.0;
    }
    if (in_array($pid, $leafy, true) || in_array($pid, $herbs, true) || in_array($pid, $rtc, true)) {
        return 35.0;
    }

    return 30.0;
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

/** @return array<string, float> */
function lockedMatrixSalePrices(string $root): array
{
    $out = [];
    $path = $root . '/docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv';
    if (!is_file($path)) {
        return $out;
    }
    $fh = fopen($path, 'r');
    fgetcsv($fh);
    while (($r = fgetcsv($fh)) !== false) {
        $sk = normSkuKey((string) ($r[3] ?? ''));
        if ($sk !== '') {
            $out[$sk] = (float) ($r[9] ?? 0);
        }
    }
    fclose($fh);

    return $out;
}

/** @return ?int grams for variant on pid */
function resolveVariantGrams(int $pid, string $sku, string $variantName): ?int
{
    global $LAUNCH_SINGLES, $LAUNCH_RTC, $LEGACY_PUBLISHED_PACKS;
    $sk = normSkuKey($sku);
    foreach ($LAUNCH_SINGLES as $s) {
        if ((int) $s['pid'] === $pid && normSkuKey((string) $s['sku']) === $sk) {
            return (int) $s['g'];
        }
    }
    if (isset($LAUNCH_RTC[$pid])) {
        foreach ($LAUNCH_RTC[$pid]['variants'] as $v) {
            if (normSkuKey((string) $v['sku']) === $sk) {
                return (int) $v['g'];
            }
        }
    }
    $pn = packNorm($variantName);
    foreach ($LEGACY_PUBLISHED_PACKS as $lp) {
        if ((int) $lp['pid'] !== $pid) {
            continue;
        }
        if (isset($lp['sku']) && normSkuKey((string) $lp['sku']) === $sk) {
            return (int) $lp['g'];
        }
        if (isset($lp['pack']) && packNorm((string) $lp['pack']) === $pn) {
            return (int) $lp['g'];
        }
    }
    $nl = $GLOBALS['CATALOGUE_NON_LAUNCH_RTC'][$pid] ?? null;
    if ($nl !== null) {
        foreach ($nl['variants'] ?? [] as $v) {
            if (normSkuKey((string) ($v['sku'] ?? '')) === $sk) {
                return (int) $v['g'];
            }
        }
    }

    return null;
}

/** @return list<array<string,mixed>> */
function parseReviewRowsCatalogue(string $html, int $productId): array
{
    $rows = [];
    if (!preg_match_all('/data-review-row="(\d+)"/', $html, $ids)) {
        return $rows;
    }
    $nameToSku = [];
    if (preg_match_all('/name="variant_name\[\]"[^>]*value="([^"]*)"/', $html, $vn)
        && preg_match_all('/name="variant_sku\[\]"[^>]*value="([^"]*)"/', $html, $vs)) {
        foreach ($vn[1] as $i => $name) {
            $key = packNorm($name);
            $skuVal = trim($vs[1][$i] ?? '');
            if ($key !== '' && $skuVal !== '') {
                $nameToSku[$key] = strtoupper($skuVal);
            }
        }
    }
    global $LAUNCH_SINGLES, $LAUNCH_RTC;
    $packSku = [];
    foreach ($LAUNCH_SINGLES as $s) {
        $packSku[(int) $s['pid']][packNorm((string) $s['variant'])] = strtoupper((string) $s['sku']);
    }
    foreach ($LAUNCH_RTC as $pid => $def) {
        foreach ($def['variants'] as $v) {
            $packSku[(int) $pid][packNorm((string) $v['name'])] = strtoupper((string) $v['sku']);
        }
    }
    foreach ($ids[1] as $sid) {
        $chunk = '';
        if (preg_match('#<tr class="at-pricing-review-row"[^>]*data-review-row="' . preg_quote($sid, '#') . '"[^>]*>.*?</tr>#is', $html, $m)) {
            $chunk = $m[0];
        }
        $variant = '';
        if (preg_match('#at-pricing-ident__variant[^>]*>([^<]+)#', $chunk, $vm)) {
            $variant = trim(html_entity_decode($vm[1]));
        }
        $status = 'unknown';
        if (preg_match('#at-status[^>]*>([^<]+)#', $chunk, $sm)) {
            $status = strtolower(trim(html_entity_decode($sm[1])));
        }
        $sku = '';
        if (preg_match('#at-pricing-ident__sku[^>]*>([^<]+)#i', $chunk, $skm)) {
            $sku = strtoupper(trim($skm[1]));
        }
        if ($sku === '' && $variant !== '') {
            $pn = packNorm($variant);
            $sku = $nameToSku[$pn] ?? ($packSku[$productId][$pn] ?? '');
        }
        $parseMoney = static function (string $label) use ($chunk): ?float {
            if (preg_match('#data-label="' . preg_quote($label, '#') . '"[^>]*>.*?at-pricing-money[^>]*>₹([0-9,]+(?:\.[0-9]+)?|—)#is', $chunk, $mm)) {
                $v = trim($mm[1]);

                return $v === '—' ? null : (float) str_replace(',', '', $v);
            }

            return null;
        };
        $rows[] = [
            'suggestion_id' => (int) $sid,
            'product_id' => $productId,
            'variant_name' => $variant,
            'sku' => $sku,
            'sku_key' => $sku !== '' ? normSkuKey($sku) : '',
            'status' => $status,
            'total_cost_inr' => $parseMoney('Total cost'),
            'suggested_inr' => $parseMoney('Suggested price'),
            'current_price' => $parseMoney('Current price'),
        ];
    }

    return $rows;
}

function ingredientsSummaryFromPairs(array $pairs): string
{
  $parts = [];
    $simpleMat = '';
    foreach ($pairs as [$k, $v]) {
        if ($k === 'simple_material') {
            $simpleMat = $v;
        }
    }
    if ($simpleMat !== '') {
        return 'simple_material_id=' . $simpleMat;
    }
    $mats = [];
    foreach ($pairs as [$k, $v]) {
        if ($k === 'ing_material[]') {
            $mats[] = $v;
        }
    }

    return $mats === [] ? '' : 'ingredients:' . implode(',', $mats);
}

/** @param array<string, float> $saleBySkuKey non-matrix published sale prices */
function equalizeLegacyRegularPrices(ProdHttp $http, int $pid, array $saleBySkuKey, array $saleByPack, array $matrixKeys, bool $dry): void
{
    if (($saleBySkuKey === [] && $saleByPack === []) || $dry) {
        return;
    }
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    $pairs = serializeForm($page['body']);
    $variants = variantsFromPairs($pairs);
    $changed = false;
    foreach ($variants as &$v) {
        $sk = normSkuKey((string) ($v['sku'] ?? ''));
        if ($sk !== '' && isset($matrixKeys[$sk])) {
            continue;
        }
        $pn = packNorm((string) ($v['name'] ?? ''));
        $target = null;
        if ($sk !== '' && isset($saleBySkuKey[$sk])) {
            $target = $saleBySkuKey[$sk];
        } elseif (isset($saleByPack[$pn])) {
            $target = $saleByPack[$pn];
        }
        if ($target === null) {
            continue;
        }
        $v['price'] = (string) (int) round($target);
        $v['sale'] = '';
        $changed = true;
    }
    unset($v);
    if (!$changed) {
        return;
    }
    $varPairs = dropPrefix($pairs, ['pricing_present', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'variant_']);
    foreach ($variants as $v) {
        $varPairs[] = ['variant_id[]', (string) ($v['id'] ?? '')];
        $varPairs[] = ['variant_name[]', (string) ($v['name'] ?? '')];
        $varPairs[] = ['variant_sku[]', (string) ($v['sku'] ?? '')];
        $varPairs[] = ['variant_price[]', (string) ($v['price'] ?? '0')];
        $varPairs[] = ['variant_sale[]', (string) ($v['sale'] ?? '')];
        $varPairs[] = ['variant_stock[]', (string) ($v['stock'] ?? '0')];
        $varPairs[] = ['variant_low[]', '5'];
        $varPairs[] = ['variant_max[]', ''];
        $varPairs[] = ['variant_min[]', ''];
        $varPairs[] = ['variant_is_active[]', '1'];
    }
    $varPairs = setPair($varPairs, 'action', 'save_variants');
    $varPairs = setPair($varPairs, 'id', (string) $pid);
    $varPairs = setPair($varPairs, '_csrf_token', $http->csrf ?? '');
    $http->post($editUrl, encodePairs($varPairs));
}

function effSale(float $reg, ?float $sale): float
{
    return ($sale !== null && $sale > 0 && $sale < $reg) ? $sale : $reg;
}

function isPlaceholder(float $reg, ?float $sale): bool
{
    foreach ([19.0, 20.0, 99.0] as $p) {
        if (abs($reg - $p) < 0.01) {
            return true;
        }
        if ($sale !== null && abs($sale - $p) < 0.01) {
            return true;
        }
    }

    return false;
}

/** @return array<int, true> */
function targetProductIds(): array
{
    global $LEGACY_PUBLISHED_PACKS, $CATALOGUE_NON_LAUNCH_RTC;
    $ids = [];
    foreach ($LEGACY_PUBLISHED_PACKS as $lp) {
        $ids[(int) $lp['pid']] = true;
    }
    foreach (array_keys($CATALOGUE_NON_LAUNCH_RTC) as $pid) {
        $ids[(int) $pid] = true;
    }

    return $ids;
}

function applyRtcPricingPairs(array $pricePairs, array $def, array $skuToId, array $variants): array
{
    $baseline = (float) ($def['baseline_g'] ?? 1);
    $pricePairs = dropPrefix($pricePairs, ['ing_material', 'ing_qty', 'ing_unit', 'ing_wastage', 'ing_scope', 'simple_']);
    foreach ($def['ings'] as $ing) {
        [$mid, $grams, $wst] = $ing;
        $pricePairs[] = ['ing_material[]', (string) $mid];
        $pricePairs[] = ['ing_qty[]', (string) $grams];
        $pricePairs[] = ['ing_unit[]', 'g'];
        $pricePairs[] = ['ing_wastage[]', (string) $wst];
        $pricePairs[] = ['ing_scope[]', '0'];
    }
    foreach ($variants as $v) {
        $sk = normSkuKey((string) ($v['sku'] ?? ''));
        $vid = $skuToId[$sk] ?? 0;
        if ($vid <= 0) {
            continue;
        }
        $g = resolveVariantGrams((int) ($def['pid'] ?? 0), (string) $v['sku'], (string) $v['name']);
        if ($g === null) {
            continue;
        }
        $mult = $baseline > 0 ? round($g / $baseline, 6) : 1.0;
        $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty]', (string) $g);
        $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty_unit]', 'g');
        $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][recipe_multiplier]', (string) $mult);
    }

    return $pricePairs;
}

$matrixKeys = matrixSkuKeys();
$lockedSales = lockedMatrixSalePrices($root);
$pids = array_keys(targetProductIds());
sort($pids);
$onlyPids = getenv('VT_CAT_PIDS') ?: '';
if ($onlyPids !== '') {
    $allow = array_flip(array_map('intval', preg_split('/\s*,\s*/', $onlyPids)));
    $pids = array_values(array_filter($pids, static fn (int $p): bool => isset($allow[$p])));
}

$http = new ProdHttp(rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/'));
$http->login($email, $pass);

$backup = $http->post('/admin/products/bulk-export.php', encodePairs([
    ['_csrf_token', $http->csrf ?? ''],
    ['action', 'export'],
    ['scope', 'all'],
    ['export_format', 'xlsx'],
]));
file_put_contents($auditDir . '/pre-catalogue-pricing-backup-' . date('Y-m-d') . '.xlsx', $backup['body']);
catLog($logPath, ['step' => 'backup']);

foreach ($pids as $pid) {
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $margin = marginForPid($pid);
    if (!$dry) {
        $http->post('/admin/pricing/margins.php', encodePairs([
            ['margin_action', 'save_product'],
            ['product_id', (string) $pid],
            ['margin_pct', (string) rtrim(rtrim(number_format($margin, 2, '.', ''), '0'), '.')],
            ['_csrf_token', $http->csrf ?? ''],
        ]));
    }

    $page = $http->get($editUrl . '#pricing');
    $pairs = serializeForm($page['body']);
    $variants = variantsFromPairs($pairs);
    $skuToId = [];
    foreach ($variants as $v) {
        $sk = normSkuKey((string) ($v['sku'] ?? ''));
        if ($sk !== '' && $v['id'] !== '') {
            $skuToId[$sk] = (int) $v['id'];
        }
    }

    $pricePairs = dropPrefix($pairs, ['ing_']);
    $pricePairs = setPair($pricePairs, 'action', 'save_pricing_calc');
    $pricePairs = setPair($pricePairs, 'pricing_save_mode', 'save_pricing_calc');
    $pricePairs = setPair($pricePairs, 'pricing_present', '1');
    $pricePairs = setPair($pricePairs, 'id', (string) $pid);
    $pricePairs = setPair($pricePairs, '_csrf_token', $http->csrf ?? '');

    $rtc = $LAUNCH_RTC[$pid] ?? null;
    $nonLaunchRtc = $GLOBALS['CATALOGUE_NON_LAUNCH_RTC'][$pid] ?? null;
    $singles = singlesForPid($pid);

    if ($nonLaunchRtc !== null) {
        $nonLaunchRtc['pid'] = $pid;
        $rtcVariants = [];
        foreach ($variants as $v) {
            $rtcVariants[] = ['name' => $v['name'], 'sku' => $v['sku']];
        }
        $pricePairs = applyRtcPricingPairs($pricePairs, $nonLaunchRtc, $skuToId, $rtcVariants);
    } elseif ($rtc !== null) {
        $pricePairs = dropPrefix($pricePairs, ['simple_']);
        if (($rtc['mode'] ?? '') === 'bhindi') {
            $pricePairs = setPair($pricePairs, 'simple_mode', '1');
            $pricePairs = setPair($pricePairs, 'simple_material', (string) (int) $rtc['material']);
            $pricePairs = setPair($pricePairs, 'simple_wastage', (string) $rtc['w']);
            foreach ($variants as $v) {
                $vid = (int) ($v['id'] ?? 0);
                if ($vid <= 0) {
                    continue;
                }
                $g = resolveVariantGrams($pid, (string) $v['sku'], (string) $v['name']);
                if ($g === null) {
                    continue;
                }
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty]', (string) $g);
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty_unit]', 'g');
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][recipe_multiplier]', '1');
            }
        } else {
            $baseline = (float) ($rtc['baseline_g'] ?? 1);
            $pricePairs = dropPrefix($pricePairs, ['ing_material', 'ing_qty', 'ing_unit', 'ing_wastage', 'ing_scope']);
            foreach ($rtc['ings'] as $ing) {
                [$mid, $grams, $wst] = $ing;
                $pricePairs[] = ['ing_material[]', (string) $mid];
                $pricePairs[] = ['ing_qty[]', (string) $grams];
                $pricePairs[] = ['ing_unit[]', 'g'];
                $pricePairs[] = ['ing_wastage[]', (string) $wst];
                $pricePairs[] = ['ing_scope[]', '0'];
            }
            foreach ($variants as $v) {
                $vid = (int) ($v['id'] ?? 0);
                if ($vid <= 0) {
                    continue;
                }
                $g = resolveVariantGrams($pid, (string) $v['sku'], (string) $v['name']);
                if ($g === null) {
                    continue;
                }
                $mult = $baseline > 0 ? round($g / $baseline, 6) : 1.0;
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty]', (string) $g);
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty_unit]', 'g');
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][recipe_multiplier]', (string) $mult);
            }
        }
    } elseif ($singles !== []) {
        $mat = (int) ($singles[0]['material'] ?? 0);
        $w = (string) ($singles[0]['w'] ?? '8');
        $pricePairs = setPair($pricePairs, 'simple_mode', '1');
        $pricePairs = setPair($pricePairs, 'simple_material', (string) $mat);
        $pricePairs = setPair($pricePairs, 'simple_wastage', $w);
        foreach ($variants as $v) {
            $vid = (int) ($v['id'] ?? 0);
            if ($vid <= 0) {
                continue;
            }
            $g = resolveVariantGrams($pid, (string) $v['sku'], (string) $v['name']);
            if ($g === null) {
                continue;
            }
            $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty]', (string) $g);
            $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty_unit]', 'g');
            $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][recipe_multiplier]', '1');
        }
    } else {
        $blockers[] = ['product_id' => $pid, 'reason' => 'no_recipe_template'];
        continue;
    }

    if (!$dry) {
        $http->post($editUrl, encodePairs($pricePairs));
        $http->post($editUrl, encodePairs([
            ['action', 'review_calculate'],
            ['id', (string) $pid],
            ['_csrf_token', $http->csrf ?? ''],
        ]));
    }

    $verify = $http->get($editUrl . '#pricing');
    $verifyPairs = serializeForm($verify['body']);
    $ingredientsNote = ingredientsSummaryFromPairs($verifyPairs);
    $reviews = parseReviewRowsCatalogue($verify['body'], $pid);
    $toPublish = [];
    $publishedSales = [];
    $publishedSalesByPack = [];

    foreach ($reviews as $row) {
        $skuKey = $row['sku_key'];
        if ($skuKey === '') {
            $pn = packNorm($row['variant_name']);
            foreach ($variants as $v) {
                if (packNorm((string) $v['name']) === $pn) {
                    $skuKey = normSkuKey((string) $v['sku']);
                    $row['sku'] = (string) $v['sku'];
                    break;
                }
            }
            if ($skuKey === '' && $pn !== '') {
                foreach ($variants as $v) {
                    if (packNorm((string) $v['name']) === $pn) {
                        $skuKey = 'PACK:' . $pid . ':' . $pn;
                        break;
                    }
                }
            }
        }
        $isMatrix = $skuKey !== '' && isset($matrixKeys[$skuKey]);
        if ($isMatrix) {
            continue;
        }
        if (str_contains($row['status'], 'needs configuration')) {
            $blockers[] = ['product_id' => $pid, 'sku' => $row['sku'], 'variant' => $row['variant_name'], 'reason' => 'needs_configuration'];
            continue;
        }
        $cost = $row['total_cost_inr'];
        if ($cost === null) {
            continue;
        }
        $targetSale = roundUp59($cost / (1.0 - $margin / 100.0));
        $cur = $row['current_price'] ?? $targetSale;
        $prevReg = $cur;
        $finalSale = $targetSale;
        if (!isPlaceholder($cur, null) && $cur >= $cost && $cur >= $targetSale && (($cur - $cost) / $cur * 100) >= $margin - 0.5) {
            $finalSale = (float) (int) round($cur);
        }
        if (isPlaceholder($cur, null) || $cur < $cost) {
            $finalSale = $targetSale;
        }
        $sid = (int) $row['suggestion_id'];
        if (!$dry) {
            $suggested = $row['suggested_inr'];
            if ($suggested !== null && abs($suggested - $finalSale) < 0.01) {
                $http->post($editUrl, encodePairs([
                    ['id', (string) $pid],
                    ['suggestion_id', (string) $sid],
                    ['action', 'review_decide_accept'],
                    ['_csrf_token', $http->csrf ?? ''],
                ]));
            } else {
                $http->post($editUrl, encodePairs([
                    ['id', (string) $pid],
                    ['suggestion_id', (string) $sid],
                    ['action', 'review_custom'],
                    ['custom_price', (string) (int) $finalSale],
                    ['_csrf_token', $http->csrf ?? ''],
                ]));
            }
            $toPublish[] = $sid;
        }
        $gm = $finalSale > 0 ? round((($finalSale - $cost) / $finalSale) * 100, 2) : null;
        if ($skuKey !== '') {
            $publishedSales[$skuKey] = $finalSale;
        }
        $publishedSalesByPack[packNorm($row['variant_name'])] = $finalSale;
        $reportRows[] = [
            'product_id' => $pid,
            'sku' => $row['sku'],
            'variant' => $row['variant_name'],
            'ingredients' => $ingredientsNote,
            'total_cost' => $cost,
            'prev_effective' => $cur,
            'new_sale' => $finalSale,
            'target_margin' => $margin,
            'actual_margin' => $gm,
            'gross_profit' => round($finalSale - $cost, 2),
            'status' => $dry ? 'dry' : 'pending_publish',
        ];
    }

    if ($toPublish !== [] && !$dry) {
        $parts = http_build_query(['_csrf_token' => $http->csrf ?? '', 'action' => 'review_publish', 'id' => (string) $pid]);
        foreach ($toPublish as $sid) {
            $parts .= '&ids[]=' . rawurlencode((string) $sid);
        }
        $pub = $http->post($editUrl, $parts);
        catLog($logPath, ['product_id' => $pid, 'published' => count($toPublish), 'http' => $pub['code']]);
        equalizeLegacyRegularPrices($http, $pid, $publishedSales, $publishedSalesByPack, $matrixKeys, $dry);
        foreach ($reportRows as &$rr) {
            if ((int) $rr['product_id'] !== $pid || ($rr['status'] ?? '') !== 'pending_publish') {
                continue;
            }
            $rr['status'] = 'published';
        }
        unset($rr);
    }
    usleep(250000);
}

if ($onlyPids === '') {
    foreach ([7, 17, 18, 57] as $pid) {
        $blockers[] = ['product_id' => $pid, 'reason' => 'recipe_not_confirmed_on_production — manual owner recipe approval required'];
    }
}

file_put_contents($auditDir . '/catalogue-pricing-blockers.json', json_encode($blockers, JSON_PRETTY_PRINT));

$csv = $root . '/docs/INDORE_CATALOGUE_REMAINING_PRICING_REPORT.csv';
$fh = fopen($csv, 'w');
fputcsv($fh, ['product_id', 'sku', 'variant', 'ingredients_summary', 'total_cost_inr', 'previous_effective_sale', 'new_sale_inr', 'target_margin_pct', 'actual_gross_margin_pct', 'gross_profit_per_pack', 'status']);
foreach ($reportRows as $r) {
    fputcsv($fh, [
        $r['product_id'], $r['sku'], $r['variant'], $r['ingredients'] ?? '',
        $r['total_cost'], $r['prev_effective'], $r['new_sale'], $r['target_margin'],
        $r['actual_margin'], $r['gross_profit'], $r['status'],
    ]);
}
fclose($fh);

// --- Verification export ---
$postX = $http->post('/admin/products/bulk-export.php', encodePairs([
    ['_csrf_token', $http->csrf ?? ''],
    ['action', 'export'],
    ['scope', 'all'],
    ['export_format', 'xlsx'],
]));
$postPath = $auditDir . '/post-catalogue-pricing-export-' . date('Y-m-d') . '.xlsx';
file_put_contents($postPath, $postX['body']);
$sheets = SimpleXlsx::read($postPath);
$matrixDrift = [];
$legacyBelowCost = [];
foreach ($sheets['Variants'] ?? [] as $i => $row) {
    if ($i === 0) {
        continue;
    }
    $code = (string) ($row[0] ?? '');
    if (!preg_match('/P-(\d+)/', $code, $m)) {
        continue;
    }
    $sku = strtoupper(trim((string) ($row[2] ?? '')));
    $sk = normSkuKey($sku);
    $reg = (float) str_replace(',', '', (string) ($row[3] ?? '0'));
    $sale = ($row[4] ?? '') === '' ? null : (float) str_replace(',', '', (string) $row[4]);
    $eff = ($sale !== null && $sale > 0 && $sale < $reg) ? $sale : $reg;
    if ($sk !== '' && isset($lockedSales[$sk])) {
        if (abs($eff - $lockedSales[$sk]) > 0.5) {
            $matrixDrift[] = ['sku' => $sku, 'expected' => $lockedSales[$sk], 'actual' => $eff];
        }
    }
}

$verifyPath = $root . '/docs/INDORE_ACTIVE_CATALOGUE_PRICING_REPORT.md';
$md = "# Remaining active catalogue — pricing report\n\n";
$md .= 'Generated: ' . date('Y-m-d H:i:s T') . "\n\n";
$md .= '- Legacy/non-matrix rows priced: **' . count($reportRows) . "**\n";
$md .= '- Blockers logged: **' . count($blockers) . "**\n";
$md .= '- Matrix launch price drift vs approved CSV: **' . count($matrixDrift) . "**\n\n";
if ($matrixDrift !== []) {
    $md .= "## Matrix price drift (must be zero)\n\n";
    foreach ($matrixDrift as $d) {
        $md .= '- `' . $d['sku'] . '` expected ₹' . $d['expected'] . ' got ₹' . $d['actual'] . "\n";
    }
    $md .= "\n";
}
$md .= "## Owner blockers (no recipe invented)\n\n";
foreach ($blockers as $b) {
    $md .= '- PID ' . ($b['product_id'] ?? '') . ' ' . ($b['reason'] ?? '') . ' ' . ($b['sku'] ?? '') . "\n";
}
$md .= "\n## CSV\n\n`docs/INDORE_CATALOGUE_REMAINING_PRICING_REPORT.csv`\n";
file_put_contents($verifyPath, $md);

echo "Report: $csv\nVerify: $verifyPath\nBlockers: " . count($blockers) . "\nLog: $logPath\n";