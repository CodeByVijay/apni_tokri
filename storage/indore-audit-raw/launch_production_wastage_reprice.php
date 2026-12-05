<?php

declare(strict_types=1);

/**
 * Wastage override + full catalogue repricing (120 finalized variants).
 */

$root = dirname(__DIR__, 2);
$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_WASTAGE_DRY') === '1';
$auditDir = $root . '/storage/indore-audit-raw';
$logPath = $auditDir . '/wastage-reprice-log-' . date('Y-m-d-His') . '.jsonl';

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
require_once $root . '/includes/spreadsheet/simple_xlsx.php';

function wLog(string $path, array $row): void
{
    $row['ts'] = date('c');
    file_put_contents($path, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

/** @return array<string, int> code => id */
function scrapeMaterialIdByCode(ProdHttp $http): array
{
    $html = $http->get('/admin/products/edit.php?id=3')['body'];
    $map = [];
    if (preg_match_all('/value="(\d+)"[^>]*data-code="([^"]+)"/', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $map[$x[2]] = (int) $x[1];
        }
    }

    return $map;
}

/** @return array<int, string> */
function invertMaterialMap(array $codeToId): array
{
    $out = [];
    foreach ($codeToId as $code => $id) {
        $out[(int) $id] = (string) $code;
    }

    return $out;
}

/** @return array<string, float> */
function loadRatesByCode(): array
{
    global $auditDir;
    $path = $auditDir . '/live-rates-pre-wastage.csv';
    if (!is_file($path)) {
        return [];
    }
    $out = [];
    $fh = fopen($path, 'r');
    fgetcsv($fh);
    while (($r = fgetcsv($fh)) !== false) {
        $code = trim((string) ($r[0] ?? ''));
        if ($code !== '') {
            $out[$code] = (float) ($r[3] ?? 0);
        }
    }
    fclose($fh);

    return $out;
}

function ensurePeasPodsMaterial(ProdHttp $http, array $codeToId, bool $dry): int
{
    foreach ($codeToId as $code => $id) {
        if ($code === 'GREEN-PEAS-PODS-WHOLE' || str_contains($code, 'PEAS-PODS') || str_contains($code, 'PEAS-WITH-PODS')) {
            return (int) $id;
        }
    }
    if ($dry) {
        return 0;
    }
    $http->get('/admin/pricing/raw-materials.php');
    $body = encodePairs([
        ['action', 'bulk_add'],
        ['_csrf_token', $http->csrf ?? ''],
        ['bulk_name[]', PEAS_PODS_MATERIAL_NAME],
        ['bulk_unit[]', 'kg'],
        ['bulk_rate[]', (string) PEAS_PODS_PROTECTED_RATE],
    ]);
    $res = $http->post('/admin/pricing/raw-materials.php', $body);
    wLog($GLOBALS['logPath'], ['step' => 'bulk_add_peas_pods', 'http' => $res['code']]);
    $codeToId = scrapeMaterialIdByCode($http);
    foreach ($codeToId as $code => $id) {
        if (str_contains(strtoupper($code), 'PEAS') && (str_contains(strtoupper($code), 'POD') || str_contains(strtoupper($code), 'WITH-PODS'))) {
            return (int) $id;
        }
    }
    // Match auto-generated code from ingredient name
    foreach ($codeToId as $code => $id) {
        if ($code === 'GREEN-PEAS-WITH-PODS-WHOLE' || $code === 'GREEN-PEAS-PODS') {
            return (int) $id;
        }
    }

    return 0;
}

/** @return list<array<string,mixed>> */
function parseReviewRowsW(string $html, int $productId): array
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

function extractIngredientSnapshot(array $pairs, array $idToCode): string
{
    foreach ($pairs as [$k, $v]) {
        if ($k === 'simple_mode' && ($v === '1' || $v === 'on')) {
            $mat = '';
            $w = '';
            foreach ($pairs as [$k2, $v2]) {
                if ($k2 === 'simple_material') {
                    $mat = $v2;
                }
                if ($k2 === 'simple_wastage') {
                    $w = $v2;
                }
            }
            $code = $idToCode[(int) $mat] ?? ('id' . $mat);

            return $code . '@' . $w . '%';
        }
    }
    $parts = [];
    $mats = [];
    $qtys = [];
    $wsts = [];
    foreach ($pairs as [$k, $v]) {
        if ($k === 'ing_material[]') {
            $mats[] = $v;
        } elseif ($k === 'ing_qty[]') {
            $qtys[] = $v;
        } elseif ($k === 'ing_wastage[]') {
            $wsts[] = $v;
        }
    }
    if ($mats !== []) {
        foreach ($mats as $i => $mid) {
            $code = $idToCode[(int) $mid] ?? ('id' . $mid);
            $parts[] = $code . ':' . ($qtys[$i] ?? '') . 'g@' . ($wsts[$i] ?? '') . '%';
        }

        return implode('; ', $parts);
    }
    foreach ($pairs as [$k, $v]) {
        if ($k === 'simple_material') {
            $code = $idToCode[(int) $v] ?? ('id' . $v);
            $w = '';
            foreach ($pairs as [$k2, $v2]) {
                if ($k2 === 'simple_wastage') {
                    $w = $v2;
                }
            }

            return $code . '@' . $w . '%';
        }
    }

    return '';
}

function materialIdValid(string $v): bool
{
    return $v !== '' && preg_match('/^\d+$/', $v) === 1 && (int) $v > 0;
}

function remapPeasMaterialId(int $mid, int $peasPodsId): int
{
    if ($mid === PEAS_SHELLED_MATERIAL_ID && $peasPodsId > 0) {
        return $peasPodsId;
    }

    return $mid;
}

function wastagePctForMaterial(int $mid, array $idToCode, int $peasPodsId, ?string $fallback = '8'): string
{
    $mid = remapPeasMaterialId($mid, $peasPodsId);
    $code = $idToCode[$mid] ?? '';
    if ($peasPodsId > 0 && $mid === $peasPodsId) {
        $code = $code !== '' ? $code : 'GREEN-PEAS-PODS-WHOLE';
    }
    if ($code !== '' && isset(WASTAGE_BY_MATERIAL_CODE[$code])) {
        return (string) WASTAGE_BY_MATERIAL_CODE[$code];
    }

    return $fallback ?? '8';
}

/** @return ?int */
function resolvePackGrams(int $pid, string $sku, string $variantName): ?int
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

function applyRtcRecipePolicyWastage(
    array $pricePairs,
    array $def,
    int $pid,
    array $variants,
    array $skuToId,
    array $idToCode,
    int $peasPodsId,
): array {
    $baseline = (float) ($def['baseline_g'] ?? 1);
    $pricePairs = dropPrefix($pricePairs, ['ing_material', 'ing_qty', 'ing_unit', 'ing_wastage', 'ing_scope', 'ing_lineup', 'simple_']);
    foreach ($def['ings'] as $ing) {
        [$midRaw, $grams] = [$ing[0], $ing[1]];
        $mid = remapPeasMaterialId((int) $midRaw, $peasPodsId);
        $w = wastagePctForMaterial($mid, $idToCode, $peasPodsId, isset($ing[2]) ? (string) $ing[2] : '8');
        $pricePairs[] = ['ing_material[]', (string) $mid];
        $pricePairs[] = ['ing_qty[]', (string) $grams];
        $pricePairs[] = ['ing_unit[]', 'g'];
        $pricePairs[] = ['ing_wastage[]', $w];
        $pricePairs[] = ['ing_scope[]', '0'];
        $pricePairs[] = ['ing_lineup[]', (string) $mid];
    }
    foreach ($variants as $v) {
        $sk = normSkuKey((string) ($v['sku'] ?? ''));
        $vid = $skuToId[$sk] ?? 0;
        if ($vid <= 0) {
            continue;
        }
        $g = resolvePackGrams($pid, (string) $v['sku'], (string) $v['name']);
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

function buildWastagePricingPairs(
    array $pairs,
    int $pid,
    array $variants,
    array $skuToId,
    array $idToCode,
    int $peasPodsId,
): array {
    global $LAUNCH_RTC, $CATALOGUE_FOUR_PRODUCTS, $CATALOGUE_NON_LAUNCH_RTC;

    $pricePairs = dropPrefix($pairs, ['ing_', 'simple_']);
    $pricePairs = setPair($pricePairs, 'pricing_present', '1');

    $four = $CATALOGUE_FOUR_PRODUCTS[$pid] ?? null;
    if ($four !== null) {
        return applyRtcRecipePolicyWastage($pricePairs, $four, $pid, $variants, $skuToId, $idToCode, $peasPodsId);
    }
    $nonLaunch = $CATALOGUE_NON_LAUNCH_RTC[$pid] ?? null;
    if ($nonLaunch !== null) {
        $nonLaunch['pid'] = $pid;

        return applyRtcRecipePolicyWastage($pricePairs, $nonLaunch, $pid, $variants, $skuToId, $idToCode, $peasPodsId);
    }
    $rtc = $LAUNCH_RTC[$pid] ?? null;
    if ($rtc !== null) {
        if (($rtc['mode'] ?? '') === 'bhindi') {
            $mid = remapPeasMaterialId((int) $rtc['material'], $peasPodsId);
            $pricePairs = setPair($pricePairs, 'simple_mode', '1');
            $pricePairs = setPair($pricePairs, 'simple_material', (string) $mid);
            $pricePairs = setPair($pricePairs, 'simple_wastage', wastagePctForMaterial($mid, $idToCode, $peasPodsId, (string) ($rtc['w'] ?? '8')));
            foreach ($variants as $v) {
                $vid = (int) ($v['id'] ?? 0);
                if ($vid <= 0) {
                    continue;
                }
                $g = resolvePackGrams($pid, (string) $v['sku'], (string) $v['name']);
                if ($g === null) {
                    continue;
                }
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty]', (string) $g);
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty_unit]', 'g');
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][recipe_multiplier]', '1');
            }

            return $pricePairs;
        }

        return applyRtcRecipePolicyWastage($pricePairs, $rtc, $pid, $variants, $skuToId, $idToCode, $peasPodsId);
    }
    $singles = singlesForPid($pid);
    if ($singles !== []) {
        $mat = remapPeasMaterialId((int) ($singles[0]['material'] ?? 0), $peasPodsId);
        $pricePairs = setPair($pricePairs, 'simple_mode', '1');
        $pricePairs = setPair($pricePairs, 'simple_material', (string) $mat);
        $pricePairs = setPair($pricePairs, 'simple_wastage', wastagePctForMaterial($mat, $idToCode, $peasPodsId, (string) ($singles[0]['w'] ?? '8')));
        foreach ($variants as $v) {
            $vid = (int) ($v['id'] ?? 0);
            if ($vid <= 0) {
                continue;
            }
            $g = resolvePackGrams($pid, (string) $v['sku'], (string) $v['name']);
            if ($g === null) {
                continue;
            }
            $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty]', (string) $g);
            $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty_unit]', 'g');
            $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][recipe_multiplier]', '1');
        }

        return $pricePairs;
    }

    $pricePairs = $pairs;
    $pricePairs = dropPrefix($pricePairs, ['action', 'pricing_save_mode']);

    return applyWastageToPairs($pairs, $pricePairs, $idToCode, $peasPodsId);
}

function applyWastageToPairs(array $sourcePairs, array $pricePairs, array $idToCode, int $peasPodsId): array
{
    $idToCodeLocal = $idToCode;
    if ($peasPodsId > 0) {
        $idToCodeLocal[PEAS_SHELLED_MATERIAL_ID] = 'GREEN-PEAS-PODS-WHOLE';
        $idToCodeLocal[$peasPodsId] = $idToCodeLocal[$peasPodsId] ?? 'GREEN-PEAS-PODS-WHOLE';
    }
    $simpleMat = '';
    $simpleMode = false;
    foreach ($sourcePairs as [$k, $v]) {
        if ($k === 'simple_mode' && ($v === '1' || $v === 'on')) {
            $simpleMode = true;
        }
        if ($k === 'simple_material') {
            $simpleMat = $v;
        }
    }
    if ($simpleMode && materialIdValid($simpleMat)) {
        $mid = (int) $simpleMat;
        if ($mid === PEAS_SHELLED_MATERIAL_ID && $peasPodsId > 0) {
            $mid = $peasPodsId;
        }
        $code = $idToCodeLocal[$mid] ?? ($idToCode[$mid] ?? '');
        $pricePairs = dropPrefix($pricePairs, ['ing_material', 'ing_qty', 'ing_unit', 'ing_wastage', 'ing_scope', 'ing_lineup']);
        $pricePairs = setPair($pricePairs, 'simple_mode', '1');
        $pricePairs = setPair($pricePairs, 'simple_material', (string) $mid);
        if ($code !== '' && isset(WASTAGE_BY_MATERIAL_CODE[$code])) {
            $pricePairs = setPair($pricePairs, 'simple_wastage', (string) WASTAGE_BY_MATERIAL_CODE[$code]);
        }

        return $pricePairs;
    }
    $rows = [];
    $rowIdx = -1;
    foreach ($sourcePairs as [$k, $v]) {
        if ($k === 'ing_material[]') {
            if (!materialIdValid($v)) {
                $rowIdx = -1;
                continue;
            }
            $rows[] = ['mat' => $v, 'qty' => '', 'unit' => 'g', 'wst' => '8', 'scope' => '0'];
            $rowIdx = count($rows) - 1;
        } elseif ($rowIdx >= 0) {
            if ($k === 'ing_qty[]') {
                $rows[$rowIdx]['qty'] = $v;
            } elseif ($k === 'ing_unit[]') {
                $rows[$rowIdx]['unit'] = $v;
            } elseif ($k === 'ing_wastage[]') {
                $rows[$rowIdx]['wst'] = $v;
            } elseif ($k === 'ing_scope[]') {
                $rows[$rowIdx]['scope'] = $v;
            }
        }
    }
    if ($rows === []) {
        return $pricePairs;
    }
    $mats = array_column($rows, 'mat');
    $qtys = array_column($rows, 'qty');
    $units = array_column($rows, 'unit');
    $wsts = array_column($rows, 'wst');
    $scopes = array_column($rows, 'scope');
    $pricePairs = dropPrefix($pricePairs, ['ing_material', 'ing_qty', 'ing_unit', 'ing_wastage', 'ing_scope', 'ing_lineup', 'simple_mode', 'simple_material', 'simple_wastage']);
    $newLineup = [];
    foreach ($mats as $i => $midRaw) {
        $mid = (int) $midRaw;
        if ($mid === PEAS_SHELLED_MATERIAL_ID && $peasPodsId > 0) {
            $mid = $peasPodsId;
        }
        $code = $idToCodeLocal[$mid] ?? ($idToCode[$mid] ?? '');
        $w = $wsts[$i] ?? '8';
        if ($code !== '' && isset(WASTAGE_BY_MATERIAL_CODE[$code])) {
            $w = (string) WASTAGE_BY_MATERIAL_CODE[$code];
        }
        $pricePairs[] = ['ing_material[]', (string) $mid];
        $pricePairs[] = ['ing_qty[]', (string) ($qtys[$i] ?? '')];
        $pricePairs[] = ['ing_unit[]', (string) ($units[$i] ?? 'g')];
        $pricePairs[] = ['ing_wastage[]', $w];
        $pricePairs[] = ['ing_scope[]', (string) ($scopes[$i] ?? '0')];
        $newLineup[] = (string) $mid;
    }
    foreach ($newLineup as $lid) {
        $pricePairs[] = ['ing_lineup[]', $lid];
    }

    return $pricePairs;
}

function equalizePrices(ProdHttp $http, int $pid, array $saleBySku): void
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

$GLOBALS['logPath'] = $logPath;
$http = new ProdHttp(rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/'));
$http->login($email, $pass);

if (!$dry) {
    $backup = $http->post('/admin/products/bulk-export.php', encodePairs([
        ['_csrf_token', $http->csrf ?? ''],
        ['action', 'export'],
        ['scope', 'all'],
        ['export_format', 'xlsx'],
    ]));
    file_put_contents($auditDir . '/pre-wastage-reprice-backup-' . date('Y-m-d') . '.xlsx', $backup['body']);
    $rates = $http->post('/admin/pricing/rates.php', encodePairs([
        ['action', 'export'],
        ['_csrf_token', $http->csrf ?? ''],
    ]));
    file_put_contents($auditDir . '/pre-wastage-rates-backup-' . date('Y-m-d') . '.csv', $rates['body']);
}

$codeToId = scrapeMaterialIdByCode($http);
$idToCode = invertMaterialMap($codeToId);
$ratesByCode = loadRatesByCode();
$peasPodsId = ensurePeasPodsMaterial($http, $codeToId, $dry);
if ($peasPodsId <= 0 && !$dry) {
    $codeToId = scrapeMaterialIdByCode($http);
    $idToCode = invertMaterialMap($codeToId);
    $peasPodsId = ensurePeasPodsMaterial($http, $codeToId, true);
}
wLog($logPath, ['peas_pods_material_id' => $peasPodsId]);

$targetPids = pidsFromFinalizedSkus($root);
$only = getenv('VT_WASTAGE_PIDS') ?: '';
if ($only !== '') {
    $allow = array_flip(array_map('intval', preg_split('/\s*,\s*/', $only)));
    $targetPids = array_values(array_filter($targetPids, static fn (int $p): bool => isset($allow[$p])));
}

$reportRows = [];
$blocked = [];
$productNames = [];

foreach ($targetPids as $pid) {
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl . '#pricing');
    if (!str_contains($page['body'], 'pricing_present')) {
        $blocked[] = ['pid' => $pid, 'reason' => 'no_pricing_configured'];
        continue;
    }
    $pairs = serializeForm($page['body']);
    $productNames[$pid] = 'PID ' . $pid;
    foreach ($pairs as [$k, $v]) {
        if ($k === 'name' && trim($v) !== '') {
            $productNames[$pid] = trim(html_entity_decode($v));
            break;
        }
    }
    $prevIng = extractIngredientSnapshot($pairs, $idToCode);
    $prevWastage = $prevIng;
    $beforeReviews = parseReviewRowsW($page['body'], $pid);
    $beforeCostBySku = [];
    $beforePriceBySku = [];
    foreach ($beforeReviews as $br) {
        $sk = normSkuKey((string) ($br['sku'] ?? ''));
        if ($sk !== '') {
            if ($br['total_cost_inr'] !== null) {
                $beforeCostBySku[$sk] = $br['total_cost_inr'];
            }
            if ($br['current_price'] !== null) {
                $beforePriceBySku[$sk] = $br['current_price'];
            }
        }
    }

    $margin = marginForPidW($pid);
    if (!$dry) {
        $http->post('/admin/pricing/margins.php', encodePairs([
            ['margin_action', 'save_product'],
            ['product_id', (string) $pid],
            ['margin_pct', (string) rtrim(rtrim(number_format($margin, 2, '.', ''), '0'), '.')],
            ['_csrf_token', $http->csrf ?? ''],
        ]));
    }

    $variants = variantsFromPairs($pairs);
    $skuToId = [];
    foreach ($variants as $v) {
        $sk = normSkuKey((string) ($v['sku'] ?? ''));
        if ($sk !== '' && $v['id'] !== '') {
            $skuToId[$sk] = (int) $v['id'];
        }
    }
    $pricePairs = buildWastagePricingPairs($pairs, $pid, $variants, $skuToId, $idToCode, $peasPodsId);
    $pricePairs = setPair($pricePairs, 'action', 'save_pricing_calc');
    $pricePairs = setPair($pricePairs, 'pricing_save_mode', 'save_pricing_calc');
    $pricePairs = setPair($pricePairs, 'pricing_present', '1');
    $pricePairs = setPair($pricePairs, 'id', (string) $pid);
    $pricePairs = setPair($pricePairs, '_csrf_token', $http->csrf ?? '');
    $pricePairs[] = ['ingredients_legacy_confirm', '1'];

    if (!$dry) {
        $http->post($editUrl, encodePairs($pricePairs));
        $http->post($editUrl, encodePairs([
            ['action', 'review_calculate'],
            ['id', (string) $pid],
            ['_csrf_token', $http->csrf ?? ''],
        ]));
    }

    $verify = $http->get($editUrl . '#pricing');
    $newIng = extractIngredientSnapshot(serializeForm($verify['body']), $idToCode);
    $reviews = parseReviewRowsW($verify['body'], $pid);
    $publishedSales = [];
    $toPublishIds = [];
    foreach ($reviews as $row) {
        if (str_contains($row['status'], 'needs configuration')) {
            $blocked[] = ['pid' => $pid, 'sku' => $row['sku'], 'reason' => 'needs_configuration'];
            continue;
        }
        $cost = $row['total_cost_inr'];
        if ($cost === null) {
            continue;
        }
        $sk = normSkuKey((string) ($row['sku'] ?? ''));
        $targetSale = roundUp59W($cost / (1.0 - $margin / 100.0));
        $prevSale = $beforePriceBySku[$sk] ?? ($row['current_price'] ?? $targetSale);
        $prevCost = $beforeCostBySku[$sk] ?? null;
        $finalSale = $targetSale;
        if ($prevSale >= $cost && $prevSale >= $targetSale && $prevSale > 0 && (($prevSale - $cost) / $prevSale * 100) >= $margin - 0.5) {
            $finalSale = (float) (int) round($prevSale);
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
            $toPublishIds[] = $sid;
        }
        $publishedSales[$sk] = $finalSale;
        $gm = $finalSale > 0 ? round((($finalSale - $cost) / $finalSale) * 100, 2) : null;
        $packG = resolvePackGrams($pid, (string) ($row['sku'] ?? ''), (string) $row['variant_name']);
        $reportRows[] = [
            'product_name' => $productNames[$pid],
            'product_id' => $pid,
            'sku' => $row['sku'],
            'variant' => $row['variant_name'],
            'pack_weight_g' => $packG,
            'ingredients' => $newIng,
            'prev_wastage' => $prevWastage,
            'new_wastage' => $newIng,
            'prev_cost' => $prevCost,
            'new_cost' => $cost,
            'prev_sale' => $prevSale,
            'new_sale' => $finalSale,
            'target_margin' => $margin,
            'actual_margin' => $gm,
            'gross_profit' => round($finalSale - $cost, 2),
            'status' => $dry ? 'dry' : 'published',
        ];
    }
    if ($toPublishIds !== [] && !$dry) {
        $parts = http_build_query(['_csrf_token' => $http->csrf ?? '', 'action' => 'review_publish', 'id' => (string) $pid]);
        foreach ($toPublishIds as $sid) {
            $parts .= '&ids[]=' . rawurlencode((string) $sid);
        }
        $http->post($editUrl, $parts);
        equalizePrices($http, $pid, $publishedSales);
    }
    wLog($logPath, ['pid' => $pid, 'variants' => count($publishedSales)]);
    usleep(250000);
}

$finalLookup = finalizedCatalogueSkuLookup($root);
$finalSkuKeys = array_fill_keys(array_keys($finalLookup), true);
$reportRowsAll = $reportRows;
foreach ($reportRowsAll as &$rr) {
    if (normSkuKey((string) ($rr['sku'] ?? '')) === '') {
        $pk = 'PID' . $rr['product_id'] . ':' . packNorm((string) $rr['variant']);
        if (isset($finalLookup[$pk]['sku']) && $finalLookup[$pk]['sku'] !== '') {
            $rr['sku'] = $finalLookup[$pk]['sku'];
        }
    }
}
unset($rr);
$reportRows = [];
foreach ($reportRowsAll as $r) {
    $sk = normSkuKey((string) ($r['sku'] ?? ''));
    $key = $sk !== '' ? $sk : 'PID' . $r['product_id'] . ':' . packNorm((string) $r['variant']);
    if (isset($finalSkuKeys[$key])) {
        $reportRows[] = $r;
    }
}
wLog($logPath, ['step' => 'filter', 'all_variants' => count($reportRowsAll), 'finalized_rows' => count($reportRows), 'target_skus' => count(array_unique(array_column(finalizedCatalogueSkus($root), 'key')))]);

$postX = $http->post('/admin/products/bulk-export.php', encodePairs([
    ['_csrf_token', $http->csrf ?? ''],
    ['action', 'export'],
    ['scope', 'all'],
    ['export_format', 'xlsx'],
]));
file_put_contents($auditDir . '/post-wastage-reprice-export-' . date('Y-m-d') . '.xlsx', $postX['body']);

$csvPath = $root . '/docs/INDORE_FINAL_WASTAGE_ADJUSTED_PRICING.csv';
$fh = fopen($csvPath, 'w');
fputcsv($fh, [
    'product_name', 'product_id', 'sku', 'variant', 'finished_pack_weight_g', 'ingredients_summary',
    'previous_wastage_snapshot', 'new_wastage_snapshot',
    'previous_product_cost_inr', 'revised_product_cost_inr',
    'previous_selling_price', 'revised_selling_price',
    'target_margin_pct', 'actual_gross_margin_pct', 'gross_profit_per_pack',
    'production_verification_status',
]);
foreach ($reportRows as $r) {
    $chg = ($r['prev_sale'] == $r['new_sale']) ? 'unchanged_price' : 'price_increased';
    if ((float) $r['new_sale'] < (float) $r['prev_sale'] - 0.5) {
        $chg = 'price_decreased';
    }
    fputcsv($fh, [
        $r['product_name'], $r['product_id'], $r['sku'], $r['variant'], $r['pack_weight_g'] ?? '',
        $r['ingredients'], $r['prev_wastage'], $r['new_wastage'], $r['prev_cost'], $r['new_cost'],
        $r['prev_sale'], $r['new_sale'], $r['target_margin'], $r['actual_margin'],
        $r['gross_profit'], $r['status'] . ';' . $chg,
    ]);
}
fclose($fh);

$increased = count(array_filter($reportRows, static fn (array $r): bool => (float) $r['new_sale'] > (float) $r['prev_sale'] + 0.5));
$unchanged = count(array_filter($reportRows, static fn (array $r): bool => abs((float) $r['new_sale'] - (float) $r['prev_sale']) < 0.51));
$couponFlags = [];
$couponScenarios = [
    ['code' => 'WELCOME10', 'pct' => 10.0],
    ['code' => 'APNIYPRNT5', 'pct' => 5.0],
];
foreach ($reportRows as $r) {
    $sale = (float) $r['new_sale'];
    $cost = (float) ($r['new_cost'] ?? 0);
    if ($sale <= 0 || $cost <= 0) {
        continue;
    }
    foreach ($couponScenarios as $c) {
        $after = $sale * (1.0 - $c['pct'] / 100.0);
        $mAfter = $after > 0 ? (($after - $cost) / $after) * 100.0 : null;
        if ($after < $cost || ($mAfter !== null && $mAfter < 5.0)) {
            $couponFlags[] = [
                'sku' => $r['sku'],
                'product' => $r['product_name'],
                'coupon' => $c['code'],
                'sale' => $sale,
                'cost' => $cost,
                'sale_after_coupon' => round($after, 2),
                'margin_after_pct' => $mAfter !== null ? round($mAfter, 2) : null,
                'below_cost' => $after < $cost,
            ];
        }
    }
}
$md = $root . '/docs/INDORE_WASTAGE_ADJUSTED_PRICING_REPORT.md';
$body = "# Wastage-adjusted catalogue pricing\n\n";
$body .= 'Generated: ' . date('Y-m-d H:i:s T') . "\n\n";
$body .= "## Summary\n\n";
$body .= "- Finalized catalogue variants in CSV: **" . count($reportRows) . "** (of **" . count($finalSkuKeys) . "** target SKUs)\n";
$body .= "- Price increases: **$increased** | Unchanged effective price: **$unchanged**\n";
$body .= "- Blocked / skipped variants: **" . count($blocked) . "**\n";
$body .= "- Peas purchase basis: material ID **$peasPodsId** (`GREEN-PEAS-WITH-PODS-WHOLE`) @ **₹" . PEAS_PODS_PROTECTED_RATE . "/kg** with **55%** pod wastage (shelled-pea rate no longer used for costing)\n\n";
$body .= "## Wastage policy\n\n";
$body .= "Owner provisional ingredient wastage applied via Smart Pricing overrides; recipes rebuilt from approved matrices with whole-unpeeled purchase materials.\n\n";
$body .= "## Coupon / offer check\n\n";
$body .= "- **VTAFG73X** (30%): left **disabled** (unchanged).\n";
$body .= "- **WELCOME10** (10%) and **APNIYPRNT5** (5%): combinations below cost or under **5%** effective margin after discount: **" . count($couponFlags) . "** (see `storage/indore-audit-raw/wastage-coupon-flags.json`).\n\n";
if ($blocked !== []) {
    $body .= "## Blocked variants\n\n";
    foreach ($blocked as $b) {
        $body .= '- PID **' . ($b['pid'] ?? '') . '** ' . ($b['sku'] ?? '') . ': ' . ($b['reason'] ?? '') . "\n";
    }
    $body .= "\n";
}
$body .= "## Artifacts\n\n";
$body .= "- `docs/INDORE_FINAL_WASTAGE_ADJUSTED_PRICING.csv`\n";
$body .= "- Backups: `storage/indore-audit-raw/pre-wastage-reprice-backup-" . date('Y-m-d') . ".xlsx`, `pre-wastage-rates-backup-*`, `post-wastage-reprice-export-" . date('Y-m-d') . ".xlsx`\n";
file_put_contents($md, $body);
file_put_contents($auditDir . '/wastage-coupon-flags.json', json_encode($couponFlags, JSON_PRETTY_PRINT));
file_put_contents($auditDir . '/wastage-reprice-blockers.json', json_encode($blocked, JSON_PRETTY_PRINT));

echo "CSV: $csvPath\nVariants (finalized): " . count($reportRows) . " / " . count($reportRowsAll) . " processed blocked: " . count($blocked) . "\n";