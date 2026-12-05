<?php

declare(strict_types=1);

/**
 * Complete four remaining published products + description clarity for CPK/PBV.
 * Preserves 108 locked SKUs (78 matrix + 30 prior legacy catalogue).
 */

$root = dirname(__DIR__, 2);
$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_FOUR_DRY') === '1';
$auditDir = $root . '/storage/indore-audit-raw';
$logPath = $auditDir . '/four-catalogue-log-' . date('Y-m-d-His') . '.jsonl';

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

require_once $root . '/storage/indore-audit-raw/launch_matrix_data.php';
require_once $root . '/storage/indore-audit-raw/catalogue_four_products_data.php';
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';
require_once $root . '/includes/spreadsheet/simple_xlsx.php';

/** @return array<string, true> */
function matrixSkuKeysFour(): array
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

function equalizeVariantPrices(ProdHttp $http, int $pid, array $saleBySkuKey, array $saleByPack, array $matrixKeys): void
{
    if ($saleBySkuKey === [] && $saleByPack === []) {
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
        $target = ($sk !== '' && isset($saleBySkuKey[$sk])) ? $saleBySkuKey[$sk] : ($saleByPack[$pn] ?? null);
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

/** @return list<array<string,mixed>> */
function parseReviewRowsFour(string $html, int $productId): array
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
            $sku = $nameToSku[packNorm($variant)] ?? '';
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
function fourLog(string $path, array $row): void
{
    $row['ts'] = date('c');
    file_put_contents($path, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

function roundUp59Four(float $min): float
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

/** @return array<string, true> */
function lockedSkuSet(string $root): array
{
    $locked = [];
    $matrix = $root . '/docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv';
    if (is_file($matrix)) {
        $fh = fopen($matrix, 'r');
        fgetcsv($fh);
        while (($r = fgetcsv($fh)) !== false) {
            $sk = normSkuKey((string) ($r[3] ?? ''));
            if ($sk !== '') {
                $locked[$sk] = true;
            }
        }
        fclose($fh);
    }
    $legacy = $root . '/docs/INDORE_CATALOGUE_REMAINING_PRICING_REPORT.csv';
    if (is_file($legacy)) {
        $fh = fopen($legacy, 'r');
        fgetcsv($fh);
        while (($r = fgetcsv($fh)) !== false) {
            $sk = normSkuKey((string) ($r[1] ?? ''));
            if ($sk !== '') {
                $locked[$sk] = true;
            }
        }
        fclose($fh);
    }

    return $locked;
}

/** @return array<string, float> */
function lockedSkuPrices(string $root): array
{
    $prices = [];
    foreach ([$root . '/docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv', $root . '/docs/INDORE_CATALOGUE_REMAINING_PRICING_REPORT.csv'] as $path) {
        if (!is_file($path)) {
            continue;
        }
        $fh = fopen($path, 'r');
        fgetcsv($fh);
        while (($r = fgetcsv($fh)) !== false) {
            $isMatrix = str_contains($path, 'LAUNCH_PUBLISHED');
            $sk = normSkuKey((string) ($r[$isMatrix ? 3 : 1] ?? ''));
            if ($sk === '') {
                continue;
            }
            $prices[$sk] = (float) ($r[$isMatrix ? 9 : 6] ?? 0);
        }
        fclose($fh);
    }

    return $prices;
}

function saveGeneralCopy(ProdHttp $http, int $pid, string $tagline, string $description, bool $dry): bool
{
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    $pairs = serializeForm($page['body']);
    $post = dropPrefix($pairs, ['variant_', 'attr_', 'pricing_', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_']);
    $post = setPair($post, 'action', 'save_general');
    $post = setPair($post, 'id', (string) $pid);
    $post = setPair($post, '_csrf_token', $http->csrf ?? '');
    $post = setPair($post, 'short_description', $tagline);
    $post = setPair($post, 'description', $description);
    if ($dry) {
        return true;
    }
    $res = $http->post($editUrl, encodePairs($post));

    return in_array($res['code'], [302, 303], true) || str_contains($res['body'], 'saved');
}

function saveAttributesFour(ProdHttp $http, int $pid, array $def, bool $dry): bool
{
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    $pairs = serializeForm($page['body']);
    $managed = false;
    foreach ($pairs as [$k, $v]) {
        if ($k === 'ingredients_managed' && $v === '1') {
            $managed = true;
            break;
        }
    }
    $rows = [
        ['label' => 'Net Weight', 'value' => LAUNCH_ATTR_NET_WEIGHT],
        ['label' => 'Cutting Style', 'value' => $def['cutting_style']],
        ['label' => 'Storage', 'value' => LAUNCH_ATTR_STORAGE],
        ['label' => 'Preparation', 'value' => $def['preparation']],
        ['label' => 'Shelf Life', 'value' => $def['shelf_life']],
        ['label' => 'Allergens', 'value' => LAUNCH_ATTR_ALLERGENS],
    ];
    if (!$managed && ($def['ingredients_attr'] ?? '') !== '') {
        array_unshift($rows, ['label' => 'Ingredients', 'value' => $def['ingredients_attr']]);
    }
    $post = dropPrefix($pairs, ['attr_label', 'attr_value', 'variant_', 'pricing_', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'pack_']);
    $post = setPair($post, 'action', 'save_attributes');
    $post = setPair($post, 'id', (string) $pid);
    $post = setPair($post, '_csrf_token', $http->csrf ?? '');
    foreach ($rows as $r) {
        $post[] = ['attr_label[]', $r['label']];
        $post[] = ['attr_value[]', $r['value']];
    }
    if ($dry) {
        return true;
    }
    $res = $http->post($editUrl, encodePairs($post));

    return in_array($res['code'], [302, 303], true) || str_contains($res['body'], 'Attributes');
}

function saveSeoFour(ProdHttp $http, int $pid, array $def, bool $dry): bool
{
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    $pairs = serializeForm($page['body']);
    $post = dropPrefix($pairs, ['variant_', 'attr_', 'pricing_', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'pack_']);
    $post = setPair($post, 'action', 'save_seo');
    $post = setPair($post, 'id', (string) $pid);
    $post = setPair($post, '_csrf_token', $http->csrf ?? '');
    $post = setPair($post, 'meta_title', $def['meta_title']);
    $post = setPair($post, 'meta_description', $def['meta_description']);
    $post[] = ['robots_index', '1'];
    if ($dry) {
        return true;
    }
    $res = $http->post($editUrl, encodePairs($post));

    return in_array($res['code'], [302, 303], true) || str_contains($res['body'], 'SEO');
}

function applyRtcRecipe(array $pricePairs, array $def, array $skuToId, array $variants): array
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
        $pricePairs[] = ['ing_lineup[]', (string) $mid];
    }
    $gBySku = [];
    foreach ($def['variants'] as $v) {
        $gBySku[normSkuKey((string) $v['sku'])] = (int) $v['g'];
    }
    foreach ($variants as $v) {
        $sk = normSkuKey((string) ($v['sku'] ?? ''));
        $vid = $skuToId[$sk] ?? 0;
        $g = $gBySku[$sk] ?? 0;
        if ($vid <= 0 || $g <= 0) {
            continue;
        }
        $mult = $baseline > 0 ? round($g / $baseline, 6) : 1.0;
        $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty]', (string) $g);
        $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty_unit]', 'g');
        $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][recipe_multiplier]', (string) $mult);
    }

    return $pricePairs;
}

// launch_attributes constants
if (!defined('LAUNCH_ATTR_NET_WEIGHT')) {
    require_once $root . '/storage/indore-audit-raw/launch_attributes_data.php';
}

$lockedSkus = lockedSkuSet($root);
$lockedPrices = lockedSkuPrices($root);
$reportRows = [];
$http = new ProdHttp(rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/'));
$http->login($email, $pass);

if (!$dry) {
    $backup = $http->post('/admin/products/bulk-export.php', encodePairs([
        ['_csrf_token', $http->csrf ?? ''],
        ['action', 'export'],
        ['scope', 'all'],
        ['export_format', 'xlsx'],
    ]));
    file_put_contents($auditDir . '/pre-four-catalogue-backup-' . date('Y-m-d') . '.xlsx', $backup['body']);
}

$fourPids = array_keys($GLOBALS['CATALOGUE_FOUR_PRODUCTS']);
$onlyFour = getenv('VT_FOUR_PIDS') ?: '';
if ($onlyFour !== '') {
    $allow = array_flip(array_map('intval', preg_split('/\s*,\s*/', $onlyFour)));
    $fourPids = array_values(array_filter($fourPids, static fn (int $p): bool => isset($allow[$p])));
}

foreach ($fourPids as $pid) {
    $def = $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid];
    $margin = (float) $def['margin_pct'];
    saveAttributesFour($http, $pid, $def, $dry);
    if (!$dry) {
        $http->post('/admin/pricing/margins.php', encodePairs([
            ['margin_action', 'save_product'],
            ['product_id', (string) $pid],
            ['margin_pct', (string) rtrim(rtrim(number_format($margin, 2, '.', ''), '0'), '.')],
            ['_csrf_token', $http->csrf ?? ''],
        ]));
    }
    $editUrl = '/admin/products/edit.php?id=' . $pid;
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
    $pricePairs[] = ['ingredients_legacy_confirm', '1'];
    $pricePairs = applyRtcRecipe($pricePairs, $def, $skuToId, $variants);
    if (!$dry) {
        $http->post($editUrl, encodePairs($pricePairs));
        $http->post($editUrl, encodePairs([
            ['action', 'review_calculate'],
            ['id', (string) $pid],
            ['_csrf_token', $http->csrf ?? ''],
        ]));
    }
    $verify = $http->get($editUrl . '#pricing');
    $reviews = parseReviewRowsFour($verify['body'], $pid);
    $toPublish = [];
    $sales = [];
    foreach ($reviews as $row) {
        $skuKey = normSkuKey((string) ($row['sku'] ?? ''));
        if ($skuKey !== '' && isset($lockedSkus[$skuKey])) {
            continue;
        }
        if (str_contains($row['status'], 'needs configuration')) {
            fourLog($logPath, ['product_id' => $pid, 'blocker' => 'needs_configuration', 'sku' => $row['sku']]);
            continue;
        }
        $cost = $row['total_cost_inr'];
        if ($cost === null) {
            continue;
        }
        $targetSale = roundUp59Four($cost / (1.0 - $margin / 100.0));
        $cur = $row['current_price'] ?? $targetSale;
        $finalSale = $targetSale;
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
        $sales[$skuKey] = $finalSale;
        $gm = $finalSale > 0 ? round((($finalSale - $cost) / $finalSale) * 100, 2) : null;
        $reportRows[] = [
            'product_id' => $pid,
            'sku' => $row['sku'],
            'variant' => $row['variant_name'],
            'ingredients' => $def['ingredients_attr'],
            'total_cost' => $cost,
            'prev_effective' => $cur,
            'new_sale' => $finalSale,
            'target_margin' => $margin,
            'actual_margin' => $gm,
            'gross_profit' => round($finalSale - $cost, 2),
            'status' => $dry ? 'dry' : 'published',
        ];
    }
    if ($toPublish !== [] && !$dry) {
        $parts = http_build_query(['_csrf_token' => $http->csrf ?? '', 'action' => 'review_publish', 'id' => (string) $pid]);
        foreach ($toPublish as $sid) {
            $parts .= '&ids[]=' . rawurlencode((string) $sid);
        }
        $http->post($editUrl, $parts);
        $byPack = [];
        foreach ($def['variants'] as $dv) {
            if (isset($dv['name'])) {
                $byPack[packNorm((string) $dv['name'])] = $sales[normSkuKey((string) $dv['sku'])] ?? 0;
            }
        }
        equalizeVariantPrices($http, $pid, $sales, $byPack, matrixSkuKeysFour());
    }
    saveSeoFour($http, $pid, $def, $dry);
    saveGeneralCopy($http, $pid, (string) $def['tagline'], (string) $def['description'], $dry);
    fourLog($logPath, ['product_id' => $pid, 'published_variants' => count($toPublish)]);
    usleep(300000);
}

if ($onlyFour === '') {
    foreach ($GLOBALS['CATALOGUE_DESC_UPDATES'] as $pid => $copy) {
        saveGeneralCopy($http, (int) $pid, (string) $copy['tagline'], (string) $copy['description'], $dry);
        fourLog($logPath, ['product_id' => $pid, 'step' => 'description_update']);
    }
}

// Drift check
$postX = $http->post('/admin/products/bulk-export.php', encodePairs([
    ['_csrf_token', $http->csrf ?? ''],
    ['action', 'export'],
    ['scope', 'all'],
    ['export_format', 'xlsx'],
]));
$postPath = $auditDir . '/post-four-catalogue-export-' . date('Y-m-d') . '.xlsx';
file_put_contents($postPath, $postX['body']);
$sheets = SimpleXlsx::read($postPath);
$drift = [];
foreach ($sheets['Variants'] ?? [] as $i => $row) {
    if ($i === 0) {
        continue;
    }
    $sku = strtoupper(trim((string) ($row[2] ?? '')));
    $sk = normSkuKey($sku);
    if ($sk === '' || !isset($lockedPrices[$sk])) {
        continue;
    }
    $reg = (float) str_replace(',', '', (string) ($row[3] ?? '0'));
    $sale = ($row[4] ?? '') === '' ? null : (float) str_replace(',', '', (string) $row[4]);
    $eff = ($sale !== null && $sale > 0 && $sale < $reg) ? $sale : $reg;
    if (abs($eff - $lockedPrices[$sk]) > 0.5) {
        $drift[] = ['sku' => $sku, 'expected' => $lockedPrices[$sk], 'actual' => $eff];
    }
}

// Merge into final catalogue CSV
$prevPath = $root . '/docs/INDORE_CATALOGUE_REMAINING_PRICING_REPORT.csv';
$merged = [];
if (is_file($prevPath)) {
    $fh = fopen($prevPath, 'r');
    $hdr = fgetcsv($fh);
    while (($r = fgetcsv($fh)) !== false) {
        $merged[normSkuKey((string) ($r[1] ?? '')) ?: 'row:' . count($merged)] = $r;
    }
    fclose($fh);
} else {
    $hdr = ['product_id', 'sku', 'variant', 'ingredients_summary', 'total_cost_inr', 'previous_effective_sale', 'new_sale_inr', 'target_margin_pct', 'actual_gross_margin_pct', 'gross_profit_per_pack', 'status'];
}
foreach ($reportRows as $r) {
    $sk = normSkuKey((string) $r['sku']);
    $merged[$sk] = [
        $r['product_id'], $r['sku'], $r['variant'], $r['ingredients'], $r['total_cost'],
        $r['prev_effective'], $r['new_sale'], $r['target_margin'], $r['actual_margin'],
        $r['gross_profit'], $r['status'],
    ];
}
$finalCsv = $root . '/docs/INDORE_FINAL_CATALOGUE_PRICING_REPORT.csv';
$fh = fopen($finalCsv, 'w');
fputcsv($fh, $hdr);
foreach ($merged as $r) {
    fputcsv($fh, $r);
}
fclose($fh);

$md = $root . '/docs/INDORE_FINAL_CATALOGUE_PRICING_REPORT.md';
$body = "# Final catalogue pricing & profitability\n\n";
$body .= 'Generated: ' . date('Y-m-d H:i:s T') . "\n\n";
$body .= "- Four products completed (PIDs 7, 17, 18, 57): **" . count($reportRows) . "** variant rows\n";
$body .= "- Locked SKU drift (108 prior finalized): **" . count($drift) . "**\n";
$body .= "- Chole (19) & Paneer Bhurji veg (21): descriptions clarified (prices unchanged)\n\n";
$body .= "CSV: `docs/INDORE_FINAL_CATALOGUE_PRICING_REPORT.csv` (includes prior 30 legacy + new rows)\n";
$body .= "Launch matrix reference: `docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv` (**78** SKUs — not modified)\n\n";
if ($drift !== []) {
    $body .= "## Locked price drift\n\n";
    foreach ($drift as $d) {
        $body .= '- `' . $d['sku'] . '` expected ₹' . $d['expected'] . ' got ₹' . $d['actual'] . "\n";
    }
}
file_put_contents($md, $body);

echo "Final CSV: $finalCsv\nReport: $md\nDrift: " . count($drift) . "\nLog: $logPath\n";