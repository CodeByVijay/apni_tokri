<?php

declare(strict_types=1);

/**
 * Final production catalogue consistency audit + optional Smart Pricing corrections.
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS; VT_AUDIT_FIX=1 to apply pricing fixes (no stock/SEO/coupon changes).
 */

$root = dirname(__DIR__, 2);
$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$applyFix = getenv('VT_AUDIT_FIX') === '1';
$auditDir = $root . '/storage/indore-audit-raw';
$ts = date('Y-m-d-His');

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

require_once $root . '/storage/indore-audit-raw/launch_matrix_data.php';
require_once $root . '/storage/indore-audit-raw/catalogue_four_products_data.php';
require_once $root . '/storage/indore-audit-raw/catalogue_non_launch_rtc.php';
require_once $root . '/storage/indore-audit-raw/catalogue_legacy_packs.php';
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';
require_once $root . '/storage/indore-audit-raw/wastage_policy.php';

/** @return array<int, string> */
function scrapeIdToCode(ProdHttp $http): array
{
    $html = $http->get('/admin/products/edit.php?id=3')['body'];
    $map = [];
    if (preg_match_all('/value="(\d+)"[^>]*data-code="([^"]+)"/', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $map[(int) $x[1]] = $x[2];
        }
    }

    return $map;
}

function effectiveSalePrice(string $price, string $sale): float
{
    $s = trim($sale);
    if ($s !== '' && is_numeric($s) && (float) $s > 0) {
        return (float) $s;
    }
    $p = trim($price);

    return is_numeric($p) ? (float) $p : 0.0;
}

/** @return list<array<string,mixed>> */
function parseReviewRowsAudit(string $html): array
{
    $rows = [];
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
    if (!preg_match_all('/data-review-row="(\d+)"/', $html, $ids)) {
        return $rows;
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
        $sku = '';
        if (preg_match('#at-pricing-ident__sku[^>]*>([^<]+)#i', $chunk, $skm)) {
            $sku = strtoupper(trim($skm[1]));
        }
        if ($sku === '' && $variant !== '') {
            $sku = $packToSku[packNorm($variant)] ?? '';
        }
        $status = '';
        if (preg_match('#at-status[^>]*>([^<]+)#', $chunk, $sm)) {
            $status = strtolower(trim(html_entity_decode($sm[1])));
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
            'variant_name' => $variant,
            'sku' => $sku,
            'status' => $status,
            'total_cost_inr' => $parseMoney('Total cost'),
            'suggested_inr' => $parseMoney('Suggested price'),
            'current_price' => $parseMoney('Current price'),
        ];
    }

    return $rows;
}

/** @return ?int */
function resolvePackGramsAudit(int $pid, string $sku, string $variantName): ?int
{
    global $LAUNCH_SINGLES, $LAUNCH_RTC, $LEGACY_PUBLISHED_PACKS, $CATALOGUE_NON_LAUNCH_RTC, $CATALOGUE_FOUR_PRODUCTS;
    $sk = normSkuKey($sku);
    foreach ($LAUNCH_SINGLES as $s) {
        if ((int) $s['pid'] === $pid && normSkuKey((string) $s['sku']) === $sk) {
            return (int) $s['g'];
        }
    }
    foreach ([$LAUNCH_RTC, $CATALOGUE_FOUR_PRODUCTS] as $bucket) {
        if (!isset($bucket[$pid])) {
            continue;
        }
        foreach ($bucket[$pid]['variants'] as $v) {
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
    $nl = $CATALOGUE_NON_LAUNCH_RTC[$pid] ?? null;
    if ($nl !== null) {
        foreach ($nl['variants'] ?? [] as $v) {
            if (normSkuKey((string) ($v['sku'] ?? '')) === $sk) {
                return (int) $v['g'];
            }
        }
    }

    return null;
}

/**
 * @return array{
 *   mode:string,
 *   baseline_ing_sum_g:float,
 *   ingredients:list<array{material_id:int,code:string,qty_g:float,wastage_pct:float,expected_wastage_pct:float}>,
 *   variants:array<int,array{vid:int,sku:string,name:string,saved_pack_g:?float,multiplier:?float,computed_usable_g:?float}>
 * }
 */
function parseSavedPricingConfig(array $pairs, array $idToCode, array $variants): array
{
    $simple = false;
    $simpleMat = 0;
    $simpleW = null;
    foreach ($pairs as [$k, $v]) {
        if ($k === 'simple_mode' && ($v === '1' || $v === 'on')) {
            $simple = true;
        }
        if ($k === 'simple_material' && preg_match('/^\d+$/', $v) && (int) $v > 0) {
            $simpleMat = (int) $v;
        }
        if ($k === 'simple_wastage') {
            $simpleW = (float) $v;
        }
    }
    if ($simple && $simpleMat <= 0) {
        $simple = false;
    }
    $ings = [];
    if (!$simple) {
        $row = -1;
        foreach ($pairs as [$k, $v]) {
            if ($k === 'ing_material[]' && preg_match('/^\d+$/', $v)) {
                $ings[] = ['material_id' => (int) $v, 'qty_g' => 0.0, 'wastage_pct' => 0.0];
                $row = count($ings) - 1;
            } elseif ($row >= 0) {
                if ($k === 'ing_qty[]') {
                    $ings[$row]['qty_g'] = (float) $v;
                } elseif ($k === 'ing_wastage[]') {
                    $ings[$row]['wastage_pct'] = (float) $v;
                }
            }
        }
    }
    foreach ($ings as &$ing) {
        $ing['code'] = $idToCode[$ing['material_id']] ?? ('id' . $ing['material_id']);
        $exp = WASTAGE_BY_MATERIAL_CODE[$ing['code']] ?? null;
        $ing['expected_wastage_pct'] = $exp ?? $ing['wastage_pct'];
    }
    unset($ing);
    $baselineSum = array_sum(array_column($ings, 'qty_g'));
    if ($simple && $simpleMat > 0) {
        $code = $idToCode[$simpleMat] ?? '';
        $exp = WASTAGE_BY_MATERIAL_CODE[$code] ?? $simpleW;
        $ings = [[
            'material_id' => $simpleMat,
            'code' => $code,
            'qty_g' => 0.0,
            'wastage_pct' => (float) ($simpleW ?? 0),
            'expected_wastage_pct' => (float) $exp,
        ]];
        $baselineSum = 0.0;
    }
    $vc = [];
    foreach ($variants as $v) {
        $vid = (int) ($v['id'] ?? 0);
        if ($vid <= 0) {
            continue;
        }
        $packG = null;
        $mult = null;
        foreach ($pairs as [$k, $val]) {
            if ($k === 'vcost[' . $vid . '][qty]') {
                $packG = (float) $val;
            }
            if ($k === 'vcost[' . $vid . '][recipe_multiplier]') {
                $mult = (float) $val;
            }
        }
        if ($packG !== null && $packG > 0) {
            $computed = $packG;
        } elseif ($simple) {
            $computed = $packG;
        } elseif ($baselineSum > 0 && $mult !== null) {
            $computed = round($baselineSum * $mult, 3);
        } else {
            $computed = $packG;
        }
        $vc[$vid] = [
            'vid' => $vid,
            'sku' => (string) ($v['sku'] ?? ''),
            'name' => (string) ($v['name'] ?? ''),
            'saved_pack_g' => $packG,
            'multiplier' => $mult,
            'computed_usable_g' => $computed,
        ];
    }

    return [
        'mode' => $simple ? 'simple' : ($ings !== [] ? 'recipe' : 'unknown'),
        'baseline_ing_sum_g' => $baselineSum,
        'ingredients' => $ings,
        'variants' => $vc,
    ];
}

function equalizeVariantPricesAudit(ProdHttp $http, int $pid, array $saleBySku): void
{
    if ($saleBySku === []) {
        return;
    }
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    $variants = variantsFromPairs(serializeForm($page['body']));
    foreach ($variants as &$v) {
        $sk = normSkuKey((string) ($v['sku'] ?? ''));
        if ($sk !== '' && isset($saleBySku[$sk])) {
            $v['price'] = (string) (int) round($saleBySku[$sk]);
            $v['sale'] = '';
        }
    }
    unset($v);
    $pairs = serializeForm($page['body']);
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

$http = new ProdHttp(rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/'));
$http->login($email, $pass);
$idToCode = scrapeIdToCode($http);

$finalized = finalizedCatalogueSkus($root);
$finalKeys = [];
foreach ($finalized as $f) {
    $finalKeys[$f['key']] = $f;
}

$pids = pidsFromFinalizedSkus($root);
$auditRows = [];
$issues = [];
$stockRows = [];
$byPidVariants = [];

foreach ($pids as $pid) {
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl . '#pricing');
    $pairs = serializeForm($page['body']);
    $productName = 'PID ' . $pid;
    foreach ($pairs as [$k, $v]) {
        if ($k === 'name' && trim($v) !== '') {
            $productName = trim(html_entity_decode($v));
            break;
        }
    }
    $variants = variantsFromPairs($pairs);
    $config = parseSavedPricingConfig($pairs, $idToCode, $variants);
    $reviews = parseReviewRowsAudit($page['body']);
    $reviewBySku = [];
    foreach ($reviews as $rr) {
        $sk = normSkuKey((string) ($rr['sku'] ?? ''));
        if ($sk !== '') {
            $reviewBySku[$sk] = $rr;
        }
    }
    $targetMargin = marginForPidW($pid);
    $pidLadder = [];

    foreach ($finalized as $fv) {
        if ((int) $fv['pid'] !== $pid) {
            continue;
        }
        $sku = $fv['sku'];
        $sk = normSkuKey($sku);
        $variantLabel = $fv['variant'];
        $vid = 0;
        $varRow = null;
        foreach ($variants as $v) {
            $vsku = normSkuKey((string) ($v['sku'] ?? ''));
            if ($sk !== '' && $vsku === $sk) {
                $vid = (int) $v['id'];
                $varRow = $v;
                break;
            }
            if ($sk === '' && packNorm((string) $v['name']) === packNorm($variantLabel)) {
                $vid = (int) $v['id'];
                $varRow = $v;
                $sku = strtoupper(trim((string) $v['sku']));
                $sk = normSkuKey($sku);
                break;
            }
        }
        $expectedG = resolvePackGramsAudit($pid, $sku, $variantLabel);
        $savedCfg = $config['variants'][$vid] ?? null;
        $savedG = $savedCfg['saved_pack_g'] ?? null;
        $computedG = $savedCfg['computed_usable_g'] ?? null;
        $mult = $savedCfg['multiplier'] ?? null;
        $review = $sk !== '' ? ($reviewBySku[$sk] ?? null) : null;
        $cost = $review['total_cost_inr'] ?? null;
        $status = $review['status'] ?? 'missing_review';
        $sale = $varRow !== null ? effectiveSalePrice((string) $varRow['price'], (string) $varRow['sale']) : 0.0;
        $stock = $varRow !== null ? (int) ($varRow['stock'] ?? 0) : -1;
        if ($stock !== 100) {
            $stockRows[] = ['pid' => $pid, 'sku' => $sku, 'variant' => $variantLabel, 'stock' => $stock];
        }
        $packOk = true;
        $packNote = 'ok';
        if ($expectedG !== null && $savedG !== null && abs($savedG - $expectedG) > 1.0) {
            $packOk = false;
            $packNote = "saved_pack_{$savedG}g_expected_{$expectedG}g";
            $issues[] = ['type' => 'pack_weight_mismatch', 'pid' => $pid, 'sku' => $sku, 'detail' => $packNote];
        }
        if ($expectedG !== null && $savedG !== null && abs($savedG - $expectedG) > 1.0) {
            $packOk = false;
            $issues[] = [
                'type' => 'recipe_weight_mismatch',
                'pid' => $pid,
                'sku' => $sku,
                'detail' => "saved_pack_{$savedG}g_expected_{$expectedG}g",
            ];
        }
        $marginActual = ($sale > 0 && $cost !== null) ? round((($sale - $cost) / $sale) * 100, 2) : null;
        $marginOk = $marginActual === null ? false : $marginActual >= $targetMargin - 0.6;
        if ($cost !== null && $sale > 0 && !$marginOk) {
            $issues[] = ['type' => 'margin_below_target', 'pid' => $pid, 'sku' => $sku, 'detail' => "margin_{$marginActual}_target_{$targetMargin}"];
        }
        if (str_contains($status, 'needs configuration')) {
            $issues[] = ['type' => 'needs_configuration', 'pid' => $pid, 'sku' => $sku, 'detail' => $status];
        }
        $wastageIssues = [];
        foreach ($config['ingredients'] as $ing) {
            if (abs($ing['wastage_pct'] - $ing['expected_wastage_pct']) > 0.25) {
                $wastageIssues[] = $ing['code'] . ':' . $ing['wastage_pct'] . '%_exp_' . $ing['expected_wastage_pct'] . '%';
            }
        }
        if ($wastageIssues !== []) {
            $issues[] = ['type' => 'wastage_mismatch', 'pid' => $pid, 'sku' => $sku, 'detail' => implode(';', $wastageIssues)];
        }
        $couponNotes = [];
        foreach ([['WELCOME10', 10.0], ['APNIYPRNT5', 5.0]] as [$code, $pct]) {
            if ($sale <= 0 || $cost === null) {
                continue;
            }
            $after = $sale * (1.0 - $pct / 100.0);
            $mAfter = $after > 0 ? (($after - $cost) / $after) * 100.0 : null;
            if ($after < $cost) {
                $couponNotes[] = "{$code}:below_cost";
                $issues[] = ['type' => 'coupon_below_cost', 'pid' => $pid, 'sku' => $sku, 'detail' => $code];
            } elseif ($mAfter !== null && $mAfter < 5.0) {
                $couponNotes[] = "{$code}:margin_" . round($mAfter, 1) . '%';
            }
        }
        $pidLadder[] = [
            'sku' => $sku,
            'pack_g' => $expectedG ?? ($savedG !== null ? (int) round($savedG) : 0),
            'sale' => $sale,
            'cost' => $cost,
            'suggestion_id' => $review['suggestion_id'] ?? 0,
        ];
        $per100 = ($sale > 0 && $expectedG > 0) ? round($sale / ($expectedG / 100.0), 2) : null;
        $w10 = ($sale > 0 && $cost !== null) ? round($sale * 0.9, 2) : null;
        $m10 = ($w10 > 0 && $cost !== null) ? round((($w10 - $cost) / $w10) * 100, 2) : null;
        $auditRows[] = [
            'product_id' => $pid,
            'product_name' => $productName,
            'sku' => $sku,
            'variant' => $variantLabel,
            'expected_pack_g' => $expectedG,
            'saved_pack_g' => $savedG,
            'recipe_multiplier' => $mult,
            'computed_usable_g' => $computedG,
            'ingredients_snapshot' => json_encode($config['ingredients'], JSON_UNESCAPED_UNICODE),
            'calculator_status' => $status,
            'total_cost_inr' => $cost,
            'effective_sale_inr' => $sale,
            'price_per_100g' => $per100,
            'target_margin_pct' => $targetMargin,
            'actual_margin_pct' => $marginActual,
            'margin_after_welcome10_pct' => $m10,
            'pack_verification' => $packOk ? 'ok' : $packNote,
            'coupon_notes' => implode(';', $couponNotes),
            'stock_qty' => $stock,
        ];
    }
    usort($pidLadder, static fn (array $a, array $b): int => ($a['pack_g'] <=> $b['pack_g']));
    for ($i = 1; $i < count($pidLadder); ++$i) {
        $prev = $pidLadder[$i - 1];
        $cur = $pidLadder[$i];
        if ($cur['pack_g'] <= 0 || $prev['pack_g'] <= 0) {
            continue;
        }
        if ($cur['sale'] > 0 && $prev['sale'] > 0 && $cur['sale'] + 0.01 < $prev['sale']) {
            $issues[] = [
                'type' => 'price_ladder_inversion',
                'pid' => $pid,
                'sku' => $cur['sku'],
                'detail' => "sale_{$cur['sale']}_lt_smaller_pack_{$prev['sku']}_{$prev['sale']}",
            ];
        }
        if ($cur['pack_g'] > 0 && $prev['pack_g'] > 0 && $cur['sale'] > 0 && $prev['sale'] > 0) {
            $p100Cur = $cur['sale'] / ($cur['pack_g'] / 100.0);
            $p100Prev = $prev['sale'] / ($prev['pack_g'] / 100.0);
            $servingRtc = in_array($pid, [54, 55, 56, 57, 65, 66], true);
            $per100Bad = $p100Cur < $p100Prev * ($servingRtc ? 0.85 : 0.72);
            if ($per100Bad && ($cur['sale'] + 0.01 < $prev['sale'] || $servingRtc)) {
                $issues[] = [
                    'type' => 'price_per_100g_ladder',
                    'pid' => $pid,
                    'sku' => $cur['sku'],
                    'detail' => sprintf('per100_%.2f_vs_prev_%.2f', $p100Cur, $p100Prev),
                ];
            }
        }
    }
    $byPidVariants[$pid] = ['name' => $productName, 'ladder' => $pidLadder, 'margin' => $targetMargin];
    usleep(180000);
}

$corrections = [];
if ($applyFix) {
    foreach ($byPidVariants as $pid => $meta) {
        $ladder = $meta['ladder'];
        if ($ladder === []) {
            continue;
        }
        $margin = (float) $meta['margin'];
        $needFix = false;
        foreach ($issues as $iss) {
            if ((int) ($iss['pid'] ?? 0) === $pid
                && in_array($iss['type'], ['price_ladder_inversion', 'margin_below_target'], true)) {
                $needFix = true;
                break;
            }
        }
        if ($pid === 54 || $pid === 57) {
            $needFix = true;
        }
        if (!$needFix) {
            continue;
        }
        $editUrl = '/admin/products/edit.php?id=' . $pid;
        $page = $http->get($editUrl . '#pricing');
        $reviews = parseReviewRowsAudit($page['body']);
        $reviewBySku = [];
        foreach ($reviews as $rr) {
            $sk = normSkuKey((string) ($rr['sku'] ?? ''));
            if ($sk !== '') {
                $reviewBySku[$sk] = $rr;
            }
        }
        $runningMax = 0.0;
        $sales = [];
        $toPublish = [];
        usort($ladder, static fn (array $a, array $b): int => ($a['pack_g'] <=> $b['pack_g']));
        foreach ($ladder as $step) {
            $sk = normSkuKey((string) $step['sku']);
            if ($sk === '') {
                continue;
            }
            $rv = $reviewBySku[$sk] ?? null;
            $cost = $rv['total_cost_inr'] ?? $step['cost'];
            if ($cost === null) {
                continue;
            }
            $target = roundUp59W($cost / (1.0 - $margin / 100.0));
            $cur = (float) $step['sale'];
            $final = max($target, $cur);
            if ($runningMax > 0 && $final < $runningMax) {
                $final = roundUp59W($runningMax + 1.0);
            }
            if ($final < $runningMax) {
                $final = $runningMax;
            }
            if ($runningMax > 0 && abs($final - $cur) < 0.01 && $final >= $runningMax) {
                $runningMax = max($runningMax, $final);
                continue;
            }
            if (abs($final - $cur) < 0.01 && $final >= $runningMax) {
                $runningMax = max($runningMax, $final);
                continue;
            }
            $sid = (int) ($rv['suggestion_id'] ?? $step['suggestion_id'] ?? 0);
            if ($sid <= 0) {
                continue;
            }
            $http->post($editUrl, encodePairs([
                ['id', (string) $pid],
                ['suggestion_id', (string) $sid],
                ['action', 'review_custom'],
                ['custom_price', (string) (int) round($final)],
                ['_csrf_token', $http->csrf ?? ''],
            ]));
            $toPublish[] = $sid;
            $sales[$sk] = $final;
            $runningMax = max($runningMax, $final);
            $corrections[] = ['pid' => $pid, 'sku' => $step['sku'], 'old_sale' => $cur, 'new_sale' => $final, 'cost' => $cost];
        }
        if ($toPublish !== []) {
            $parts = http_build_query(['_csrf_token' => $http->csrf ?? '', 'action' => 'review_publish', 'id' => (string) $pid]);
            foreach ($toPublish as $sid) {
                $parts .= '&ids[]=' . rawurlencode((string) $sid);
            }
            $http->post($editUrl, $parts);
            equalizeVariantPricesAudit($http, $pid, $sales);
        }
        usleep(250000);
    }
}

if ($applyFix) {
    foreach ($pids as $pid) {
        if ($pid !== 54) {
            continue;
        }
        $editUrl = '/admin/products/edit.php?id=' . $pid;
        $http->post($editUrl, encodePairs([
            ['action', 'review_calculate'],
            ['id', (string) $pid],
            ['_csrf_token', $http->csrf ?? ''],
        ]));
        break;
    }
    usleep(400000);
    $meta = $byPidVariants[54] ?? null;
    if ($meta !== null) {
        $editUrl = '/admin/products/edit.php?id=54';
        $page = $http->get($editUrl . '#pricing');
        $reviews = parseReviewRowsAudit($page['body']);
        $margin = (float) $meta['margin'];
        $sales = [];
        $toPublish = [];
        $ladder = $meta['ladder'];
        usort($ladder, static fn (array $a, array $b): int => ($a['pack_g'] <=> $b['pack_g']));
        $runningMax = 0.0;
        foreach ($ladder as $step) {
            $sk = normSkuKey((string) $step['sku']);
            foreach ($reviews as $rv) {
                if (normSkuKey((string) ($rv['sku'] ?? '')) !== $sk) {
                    continue;
                }
                $cost = $rv['total_cost_inr'];
                if ($cost === null) {
                    break;
                }
                $target = roundUp59W($cost / (1.0 - $margin / 100.0));
                $final = max($target, $runningMax > 0 ? roundUp59W($runningMax) : 0.0);
                if ($runningMax > 0 && $final <= $runningMax) {
                    $final = roundUp59W($runningMax + 2.0);
                }
                $cur = (float) ($step['sale'] ?? 0);
                if (abs($final - $cur) > 0.5 || $final < $runningMax) {
                    $sid = (int) $rv['suggestion_id'];
                    $http->post($editUrl, encodePairs([
                        ['id', '54'],
                        ['suggestion_id', (string) $sid],
                        ['action', 'review_custom'],
                        ['custom_price', (string) (int) round($final)],
                        ['_csrf_token', $http->csrf ?? ''],
                    ]));
                    $toPublish[] = $sid;
                    $sales[$sk] = $final;
                    $corrections[] = ['pid' => 54, 'sku' => $step['sku'], 'old_sale' => $cur, 'new_sale' => $final, 'cost' => $cost, 'pass' => 'mkk_recalc'];
                }
                $runningMax = max($runningMax, $final);
                break;
            }
        }
        if ($toPublish !== []) {
            $parts = http_build_query(['_csrf_token' => $http->csrf ?? '', 'action' => 'review_publish', 'id' => '54']);
            foreach ($toPublish as $sid) {
                $parts .= '&ids[]=' . rawurlencode((string) $sid);
            }
            $http->post($editUrl, $parts);
            equalizeVariantPricesAudit($http, 54, $sales);
        }
    }
}

if ($applyFix) {
    $auditRows = [];
    $issues = [];
    $stockRows = [];
    foreach ($pids as $pid) {
        $editUrl = '/admin/products/edit.php?id=' . $pid;
        $page = $http->get($editUrl . '#pricing');
        $pairs = serializeForm($page['body']);
        $productName = 'PID ' . $pid;
        foreach ($pairs as [$k, $v]) {
            if ($k === 'name' && trim($v) !== '') {
                $productName = trim(html_entity_decode($v));
                break;
            }
        }
        $variants = variantsFromPairs($pairs);
        $config = parseSavedPricingConfig($pairs, $idToCode, $variants);
        $reviews = parseReviewRowsAudit($page['body']);
        $reviewBySku = [];
        foreach ($reviews as $rr) {
            $sk = normSkuKey((string) ($rr['sku'] ?? ''));
            if ($sk !== '') {
                $reviewBySku[$sk] = $rr;
            }
        }
        $targetMargin = marginForPidW($pid);
        $pidLadder = [];
        foreach ($finalized as $fv) {
            if ((int) $fv['pid'] !== $pid) {
                continue;
            }
            $sku = $fv['sku'];
            $sk = normSkuKey($sku);
            $variantLabel = $fv['variant'];
            $vid = 0;
            $varRow = null;
            foreach ($variants as $v) {
                $vsku = normSkuKey((string) ($v['sku'] ?? ''));
                if ($sk !== '' && $vsku === $sk) {
                    $vid = (int) $v['id'];
                    $varRow = $v;
                    break;
                }
                if ($sk === '' && packNorm((string) $v['name']) === packNorm($variantLabel)) {
                    $vid = (int) $v['id'];
                    $varRow = $v;
                    $sku = strtoupper(trim((string) $v['sku']));
                    $sk = normSkuKey($sku);
                    break;
                }
            }
            $expectedG = resolvePackGramsAudit($pid, $sku, $variantLabel);
            $savedCfg = $config['variants'][$vid] ?? null;
            $review = $sk !== '' ? ($reviewBySku[$sk] ?? null) : null;
            $cost = $review['total_cost_inr'] ?? null;
            $sale = $varRow !== null ? effectiveSalePrice((string) $varRow['price'], (string) $varRow['sale']) : 0.0;
            $stock = $varRow !== null ? (int) ($varRow['stock'] ?? 0) : -1;
            if ($stock !== 100) {
                $stockRows[] = ['pid' => $pid, 'sku' => $sku, 'variant' => $variantLabel, 'stock' => $stock];
            }
            $marginActual = ($sale > 0 && $cost !== null) ? round((($sale - $cost) / $sale) * 100, 2) : null;
            $pidLadder[] = ['sku' => $sku, 'pack_g' => $expectedG ?? 0, 'sale' => $sale];
            $auditRows[] = [
                'product_id' => $pid,
                'product_name' => $productName,
                'sku' => $sku,
                'variant' => $variantLabel,
                'expected_pack_g' => $expectedG,
                'saved_pack_g' => $savedCfg['saved_pack_g'] ?? null,
                'recipe_multiplier' => $savedCfg['multiplier'] ?? null,
                'computed_usable_g' => $savedCfg['computed_usable_g'] ?? null,
                'calculator_status' => $review['status'] ?? 'missing',
                'total_cost_inr' => $cost,
                'effective_sale_inr' => $sale,
                'target_margin_pct' => $targetMargin,
                'actual_margin_pct' => $marginActual,
                'stock_qty' => $stock,
            ];
        }
        usort($pidLadder, static fn ($a, $b) => $a['pack_g'] <=> $b['pack_g']);
        for ($i = 1; $i < count($pidLadder); ++$i) {
            if ($pidLadder[$i]['sale'] > 0 && $pidLadder[$i - 1]['sale'] > 0
                && $pidLadder[$i]['sale'] + 0.01 < $pidLadder[$i - 1]['sale']) {
                $issues[] = ['type' => 'price_ladder_inversion', 'pid' => $pid, 'sku' => $pidLadder[$i]['sku'], 'detail' => 'post_fix'];
            }
        }
        usleep(150000);
    }
}

$csvPath = $root . '/docs/INDORE_FINAL_CATALOGUE_VERIFICATION.csv';
$fh = fopen($csvPath, 'w');
fputcsv($fh, [
    'product_id', 'product_name', 'sku', 'variant', 'expected_pack_g', 'saved_pack_g',
    'recipe_multiplier', 'computed_usable_g', 'calculator_status', 'total_cost_inr',
    'effective_sale_inr', 'price_per_100g_inr', 'target_margin_pct', 'actual_margin_pct',
    'margin_after_welcome10_pct', 'pack_verification', 'coupon_notes', 'stock_qty',
]);
foreach ($auditRows as $r) {
    fputcsv($fh, [
        $r['product_id'], $r['product_name'], $r['sku'], $r['variant'],
        $r['expected_pack_g'] ?? $r['expected_pack_g'] ?? '',
        $r['saved_pack_g'] ?? '', $r['recipe_multiplier'] ?? '', $r['computed_usable_g'] ?? '',
        $r['calculator_status'] ?? '', $r['total_cost_inr'] ?? '', $r['effective_sale_inr'] ?? '',
        $r['price_per_100g'] ?? '', $r['target_margin_pct'] ?? '', $r['actual_margin_pct'] ?? '',
        $r['margin_after_welcome10_pct'] ?? '', $r['pack_verification'] ?? '', $r['coupon_notes'] ?? '',
        $r['stock_qty'] ?? '',
    ]);
}
fclose($fh);

$mdPath = $root . '/docs/INDORE_FINAL_CATALOGUE_VERIFICATION_REPORT.md';
$issueTypes = [];
foreach ($issues as $iss) {
    $issueTypes[$iss['type']] = ($issueTypes[$iss['type']] ?? 0) + 1;
}
$md = "# Final production catalogue verification\n\n";
$md .= 'Generated: ' . date('Y-m-d H:i:s T') . "\n\n";
$md .= "## Scope\n\n";
$md .= '- **' . count($auditRows) . '** finalized variant rows audited (saved Smart Pricing config + calculator review + variant prices/stock).' . "\n";
$md .= '- Coupons: **WELCOME10** / **APNIYPRNT5** effective margin spot-check only; **VTAFG73X** unchanged.' . "\n\n";
$md .= "## Issue summary\n\n";
if ($issues === []) {
    $md .= "No open discrepancies after audit" . ($applyFix ? ' and corrections' : '') . ".\n\n";
} else {
    foreach ($issueTypes as $t => $c) {
        $md .= "- **{$t}**: {$c}\n";
    }
    $md .= "\n";
}
if ($corrections !== []) {
    $md .= "## Corrections applied (Smart Pricing)\n\n";
    foreach ($corrections as $c) {
        $md .= '- **' . ($c['sku'] ?? '') . '** (PID ' . $c['pid'] . '): ₹' . $c['old_sale'] . ' → **₹' . $c['new_sale'] . '** (cost ₹' . round((float) $c['cost'], 2) . ")\n";
    }
    $md .= "\n";
}
if ($stockRows !== []) {
    $md .= "## Stock ≠ 100 (report only)\n\n";
    $uniq = [];
    foreach ($stockRows as $s) {
        $k = ($s['sku'] ?: 'PID' . $s['pid']) . ':' . $s['stock'];
        $uniq[$k] = $s;
    }
    foreach ($uniq as $s) {
        $md .= '- ' . ($s['sku'] !== '' ? $s['sku'] : 'PID ' . $s['pid'] . ' ' . $s['variant']) . ': **' . $s['stock'] . "** units\n";
    }
    $md .= "\n";
}
$md .= "## Artifacts\n\n";
$md .= "- `docs/INDORE_FINAL_CATALOGUE_VERIFICATION.csv`\n";
$md .= "- `storage/indore-audit-raw/final-catalogue-audit-issues-{$ts}.json`\n";
if ($applyFix) {
    $md .= "- `storage/indore-audit-raw/final-catalogue-audit-corrections-{$ts}.json`\n";
}
file_put_contents($mdPath, $md);
file_put_contents($auditDir . "/final-catalogue-audit-issues-{$ts}.json", json_encode($issues, JSON_PRETTY_PRINT));
if ($corrections !== []) {
    file_put_contents($auditDir . "/final-catalogue-audit-corrections-{$ts}.json", json_encode($corrections, JSON_PRETTY_PRINT));
}

echo "Audit rows: " . count($auditRows) . " issues: " . count($issues) . " corrections: " . count($corrections) . "\n";
echo "CSV: {$csvPath}\nMD: {$mdPath}\n";