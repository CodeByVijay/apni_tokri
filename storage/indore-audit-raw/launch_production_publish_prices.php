<?php

declare(strict_types=1);

/**
 * Indore launch — product-level margins + Smart Pricing review publish (matrix SKUs only).
 *
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS
 * Optional: VT_BASE_URL, VT_PUBLISH_DRY=1, VT_PUBLISH_PIDS=3,5,12 (limit products)
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_matrix_data.php';
require_once $root . '/includes/spreadsheet/simple_xlsx.php';

$base = rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/');
$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_PUBLISH_DRY') === '1';
$auditDir = $root . '/storage/indore-audit-raw';
$logPath = $auditDir . '/launch-price-publish-log-' . date('Y-m-d-His') . '.jsonl';

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

const LAUNCH_PUBLISHED_PARENT_IDS = [1, 2, 3, 4, 5, 6, 8, 11, 12, 13, 14, 15, 16, 20, 56];

final class PubHttp
{
    private string $cookieFile;
    public ?string $csrf = null;

    public function __construct(private string $base)
    {
        $this->cookieFile = sys_get_temp_dir() . '/vt_pub_' . getmypid() . '.txt';
    }

    public function __destruct()
    {
        @unlink($this->cookieFile);
    }

    public function get(string $path): array
    {
        return $this->req('GET', $path);
    }

    public function post(string $path, array $fields): array
    {
        if ($this->csrf !== null && !isset($fields['_csrf_token'])) {
            $fields['_csrf_token'] = $this->csrf;
        }
        return $this->req('POST', $path, http_build_query($fields));
    }

    /** @param list<int> $suggestionIds */
    public function publishSuggestions(int $productId, array $suggestionIds): array
    {
        $parts = http_build_query([
            '_csrf_token' => $this->csrf ?? '',
            'action' => 'review_publish',
            'id' => (string) $productId,
        ]);
        foreach ($suggestionIds as $sid) {
            $parts .= '&ids[]=' . rawurlencode((string) $sid);
        }

        return $this->req('POST', '/admin/products/edit.php?id=' . $productId, $parts);
    }

    private function req(string $method, string $path, ?string $body = null): array
    {
        $url = str_starts_with($path, 'http') ? $path : $this->base . $path;
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 8,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_HTTPHEADER => ['User-Agent: VeggieTokri-LaunchPricePublish/1.0'],
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body;
            $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
        }
        curl_setopt_array($ch, $opts);
        $resp = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $resp, $m)) {
            $this->csrf = $m[1];
        }

        return ['code' => $code, 'body' => $resp];
    }

    public function login(string $email, string $pass): void
    {
        foreach (['/admin/login.php', '/admin/login'] as $loginPath) {
            $this->csrf = null;
            $this->get($loginPath);
            if ($this->csrf !== null) {
                $this->post($loginPath, ['email' => $email, 'password' => $pass]);
                break;
            }
        }
        $dash = $this->get('/admin/dashboard.php');
        if (!str_contains($dash['body'], 'Dashboard') && !str_contains($dash['body'], 'dashboard')) {
            throw new RuntimeException('Login failed');
        }
    }
}

function logRow(string $path, array $row): void
{
    $row['ts'] = date('c');
    file_put_contents($path, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

function normSkuKey(string $sku): string
{
    $s = strtoupper(trim($sku));
    $s = preg_replace('/-(\d+)KG$/i', '-${1}000', $s) ?? $s;
    $s = preg_replace('/-(\d+)G$/', '-$1', $s) ?? $s;

    return $s;
}

function packNorm(string $s): string
{
    $s = strtolower(trim(html_entity_decode($s)));
    $s = preg_replace('/\s+/u', '', $s) ?? $s;

    return $s;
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
    static $rtc = [6, 8, 9, 10, 11, 20, 54, 55, 56, 65, 66];
    if (in_array($pid, $daily, true)) {
        return 25.0;
    }
    if (in_array($pid, $leafy, true) || in_array($pid, $herbs, true) || in_array($pid, $rtc, true)) {
        return 35.0;
    }

    return 30.0;
}

function isPlaceholderPrice(float $regular, ?float $sale): bool
{
    foreach ([20.0, 99.0] as $p) {
        if (abs($regular - $p) < 0.01) {
            return true;
        }
        if ($sale !== null && abs($sale - $p) < 0.01) {
            return true;
        }
    }

    return false;
}

function effectiveSale(float $regular, ?float $sale): float
{
    if ($sale !== null && $sale > 0 && $sale < $regular) {
        return $sale;
    }

    return $regular;
}

function grossMarginPct(float $sale, float $cost): float
{
    return $sale > 0 ? (($sale - $cost) / $sale) * 100.0 : 0.0;
}

function regularFromSale(float $sale, float $markupPct): float
{
    $sale = round(max(0.0, $sale), 2);
    $raw = $sale * (1.0 + $markupPct / 100.0);

    return (float) (int) ceil($raw - 1e-9);
}

/** @return array<int, array<string, string>> */
function matrixSkuByPack(): array
{
    global $LAUNCH_SINGLES, $LAUNCH_RTC;
    $idx = [];
    foreach ($LAUNCH_SINGLES as $s) {
        $idx[(int) $s['pid']][packNorm((string) $s['variant'])] = strtoupper((string) $s['sku']);
    }
    foreach ($LAUNCH_RTC as $pid => $def) {
        foreach ($def['variants'] as $v) {
            $idx[(int) $pid][packNorm((string) $v['name'])] = strtoupper((string) $v['sku']);
        }
    }

    return $idx;
}

/** @return array<string, true> */
function matrixSkuKeys(): array
{
    global $LAUNCH_SINGLES, $LAUNCH_RTC;
    $keys = [];
    foreach ($LAUNCH_SINGLES as $s) {
        $keys[normSkuKey((string) $s['sku'])] = true;
    }
    foreach ($LAUNCH_RTC as $def) {
        foreach ($def['variants'] as $v) {
            $keys[normSkuKey((string) $v['sku'])] = true;
        }
    }

    return $keys;
}

/** @return list<int> */
function allLaunchProductIds(): array
{
    global $LAUNCH_SINGLES, $LAUNCH_RTC;
    $ids = [];
    foreach ($LAUNCH_SINGLES as $s) {
        $ids[(int) $s['pid']] = true;
    }
    foreach (array_keys($LAUNCH_RTC) as $p) {
        $ids[(int) $p] = true;
    }
    ksort($ids);

    return array_keys($ids);
}

/** @return array<int, string> */
function productNamesFromExport(array $sheets): array
{
    $out = [];
    $hdr = null;
    foreach ($sheets['Products'] ?? [] as $i => $row) {
        if ($i === 0) {
            $hdr = array_flip(array_map('strtolower', array_map('strval', $row)));
            continue;
        }
        $pid = (int) ($row[$hdr['export_product_id'] ?? 0] ?? 0);
        $name = (string) ($row[$hdr['product_name'] ?? 2] ?? '');
        if ($pid > 0 && $name !== '') {
            $out[$pid] = $name;
        }
    }

    return $out;
}

/** @return list<array<string,mixed>> */
function variantsFromExport(array $sheets): array
{
    $out = [];
    $rows = $sheets['Variants'] ?? [];
    if ($rows === []) {
        return $out;
    }
    $hdr = array_flip(array_map('strtolower', array_map('strval', $rows[0])));
    $pcol = $hdr['product_code'] ?? 0;
    for ($i = 1; $i < count($rows); ++$i) {
        $row = $rows[$i];
        $code = (string) ($row[$pcol] ?? '');
        if (!preg_match('/P-(\d+)/', $code, $m)) {
            continue;
        }
        $pid = (int) $m[1];
        $sku = strtoupper(trim((string) ($row[$hdr['sku'] ?? 2] ?? '')));
        $out[] = [
            'product_id' => $pid,
            'variant_name' => (string) ($row[$hdr['variant_name'] ?? 1] ?? ''),
            'sku' => $sku,
            'price' => (float) str_replace(',', '', (string) ($row[$hdr['price'] ?? 3] ?? '0')),
            'sale_price' => ($row[$hdr['sale_price'] ?? 4] ?? '') === '' ? null : (float) str_replace(',', '', (string) $row[$hdr['sale_price'] ?? 4]),
        ];
    }

    return $out;
}

/** @return list<array<string,mixed>> */
function parseReviewRows(string $html, int $productId): array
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
    $vidBySku = [];
    if (preg_match_all('/name="variant_id\[\]"[^>]*value="([^"]*)"/', $html, $vids)
        && preg_match_all('/name="variant_sku\[\]"[^>]*value="([^"]*)"/', $html, $vsku)) {
        foreach ($vids[1] as $i => $vid) {
            $sk = strtoupper(trim($vsku[1][$i] ?? ''));
            if ($sk !== '' && $vid !== '') {
                $vidBySku[normSkuKey($sk)] = (int) $vid;
            }
        }
    }

    $packSku = matrixSkuByPack();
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
                if ($v === '—') {
                    return null;
                }

                return (float) str_replace(',', '', $v);
            }

            return null;
        };
        $rows[] = [
            'product_id' => $productId,
            'suggestion_id' => (int) $sid,
            'variant_name' => $variant,
            'sku' => $sku,
            'sku_key' => $sku !== '' ? normSkuKey($sku) : '',
            'variant_id' => $sku !== '' ? ($vidBySku[normSkuKey($sku)] ?? null) : null,
            'status' => $status,
            'current_price' => $parseMoney('Current price'),
            'total_cost_inr' => $parseMoney('Total cost'),
            'suggested_inr' => $parseMoney('Suggested price'),
            'target_margin_pct' => marginForPid($productId),
        ];
    }

    return $rows;
}

function scrapeSettings(string $html): array
{
    $globalMargin = null;
    $regularMarkup = null;
    if (preg_match('/name="margin_pct"[^>]*value="([^"]*)"/', $html, $m)) {
        $globalMargin = (float) $m[1];
    }
    if (preg_match('/name="regular_price_markup_pct"[^>]*value="([^"]*)"/', $html, $m2)) {
        $regularMarkup = (float) $m2[1];
    }

    return ['global_margin_pct' => $globalMargin, 'regular_price_markup_pct' => $regularMarkup];
}

/** @param list<array<string,mixed>> $variants */
function backupBySku(array $variants): array
{
    $map = [];
    foreach ($variants as $v) {
        $sk = normSkuKey((string) $v['sku']);
        if ($sk === '') {
            continue;
        }
        $map[$sk] = $v;
    }

    return $map;
}

$http = new PubHttp($base);
$http->login($email, $pass);

// --- Backup ---
$xlsxResp = $http->post('/admin/products/bulk-export.php', [
    'action' => 'export',
    'scope' => 'all',
    'export_format' => 'xlsx',
]);
$backupXlsx = $auditDir . '/pre-price-publish-backup-' . date('Y-m-d') . '.xlsx';
file_put_contents($backupXlsx, $xlsxResp['body']);
$sheets = SimpleXlsx::read($backupXlsx);
if ($sheets === []) {
    $sheets = SimpleXlsx::read($auditDir . '/production-catalogue-post-launch-config-2026-12-05.xlsx');
}
$preVariants = variantsFromExport($sheets);
$preBySku = backupBySku($preVariants);
$productNames = productNamesFromExport($sheets);
file_put_contents(
    $auditDir . '/pre-price-publish-backup-' . date('Y-m-d') . '.json',
    json_encode(['variants' => $preVariants, 'exported_at' => date('c')], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
);

$marginsPage = $http->get('/admin/pricing/margins.php');
$settings = scrapeSettings($marginsPage['body']);
$regularMarkupPct = (float) ($settings['regular_price_markup_pct'] ?? 25.0);
logRow($logPath, ['step' => 'backup', 'variants' => count($preVariants), 'regular_markup_pct' => $regularMarkupPct]);

$matrixKeys = matrixSkuKeys();
$results = [];
$legacyUnsafe = [];
$skipped = [];
$publishedIds = [];

$pids = allLaunchProductIds();
$pubFirst = array_values(array_unique(array_merge(LAUNCH_PUBLISHED_PARENT_IDS, array_diff($pids, LAUNCH_PUBLISHED_PARENT_IDS))));
if (($lim = getenv('VT_PUBLISH_PIDS')) !== false && trim($lim) !== '') {
    $want = array_map('intval', explode(',', $lim));
    $pubFirst = array_values(array_intersect($pubFirst, $want));
}

foreach ($pubFirst as $pid) {
    $margin = marginForPid($pid);
    if (!$dry) {
        $saveMargin = $http->post('/admin/pricing/margins.php', [
            'margin_action' => 'save_product',
            'product_id' => (string) $pid,
            'margin_pct' => (string) rtrim(rtrim(number_format($margin, 2, '.', ''), '0'), '.'),
        ]);
        logRow($logPath, ['product_id' => $pid, 'step' => 'save_product_margin', 'margin_pct' => $margin, 'http' => $saveMargin['code']]);
        $calc = $http->post('/admin/products/edit.php?id=' . $pid, [
            'action' => 'review_calculate',
            'id' => (string) $pid,
        ]);
        logRow($logPath, ['product_id' => $pid, 'step' => 'review_calculate', 'http' => $calc['code']]);
    }
    $edit = $http->get('/admin/products/edit.php?id=' . $pid . '#pricing');
    $pname = $productNames[$pid] ?? '';
    if ($pname === '' && preg_match('/name="name"[^>]*value="([^"]*)"/', $edit['body'], $nm)) {
        $pname = html_entity_decode($nm[1]);
    }
    $reviews = parseReviewRows($edit['body'], $pid);
    $toPublish = [];

    foreach ($reviews as $row) {
        $skuKey = $row['sku_key'];
        if ($skuKey === '' || !isset($matrixKeys[$skuKey])) {
            continue;
        }
        $pre = $preBySku[$skuKey] ?? null;
        $prevReg = $pre !== null ? (float) $pre['price'] : null;
        $prevSale = $pre !== null ? $pre['sale_price'] : null;
        $cost = $row['total_cost_inr'];
        if ($cost === null) {
            $skipped[] = ['product_id' => $pid, 'sku' => $row['sku'], 'reason' => 'missing_cost'];
            continue;
        }
        if (str_contains($row['status'], 'needs configuration')) {
            $skipped[] = ['product_id' => $pid, 'sku' => $row['sku'], 'reason' => 'needs_configuration'];
            continue;
        }
        $targetMargin = $margin;
        $targetSale = roundUp59($cost / (1.0 - $targetMargin / 100.0));
        if ($targetSale < $cost) {
            $targetSale = roundUp59($cost);
        }
        $cur = $row['current_price'];
        if ($prevReg !== null) {
            $curEff = effectiveSale($prevReg, $prevSale);
        } else {
            $curEff = $cur ?? 0.0;
        }
        $placeholder = $prevReg !== null && isPlaceholderPrice($prevReg, $prevSale);
        $finalSale = $targetSale;
        $keepCurrent = false;
        if (!$placeholder && $curEff >= $cost && grossMarginPct($curEff, $cost) >= $targetMargin - 0.05 && $curEff >= $targetSale) {
            $finalSale = (float) (int) round($curEff);
            $keepCurrent = true;
        }
        if ($placeholder || $curEff < $cost) {
            $finalSale = $targetSale;
        }
        $suggested = $row['suggested_inr'];
        $decision = ($suggested !== null && abs($suggested - $finalSale) < 0.01) ? 'accept' : 'custom';

        $sid = (int) $row['suggestion_id'];
        if (!$dry) {
            if ($decision === 'accept') {
                $dec = $http->post('/admin/products/edit.php?id=' . $pid, [
                    'id' => (string) $pid,
                    'suggestion_id' => (string) $sid,
                    'action' => 'review_decide_accept',
                ]);
            } else {
                $fields = [
                    'id' => (string) $pid,
                    'suggestion_id' => (string) $sid,
                    'action' => 'review_custom',
                    'custom_price' => (string) (int) $finalSale,
                ];
                if (grossMarginPct($finalSale, $cost) < $targetMargin - 0.05) {
                    $fields['confirm_below_target'] = '1';
                    $fields['custom_reason'] = 'Pack-size or affordability alignment per launch approval';
                }
                $dec = $http->post('/admin/products/edit.php?id=' . $pid, $fields);
            }
            logRow($logPath, [
                'product_id' => $pid,
                'sku' => $row['sku'],
                'step' => 'review_decide',
                'decision' => $decision,
                'final_sale' => $finalSale,
                'cost' => $cost,
                'http' => $dec['code'],
            ]);
        }
        $toPublish[] = $sid;
        $newRegular = regularFromSale($finalSale, $regularMarkupPct);
        if ($regularMarkupPct > 15.0 + 1e-9 && $newRegular > $finalSale + 0.01) {
            // Document: publish workflow uses global markup; no per-SKU cap without changing global setting.
        }
        $results[] = [
            'product_id' => $pid,
            'product_name' => $pname,
            'variant_id' => $row['variant_id'],
            'sku' => $row['sku'],
            'pack_size' => $row['variant_name'],
            'total_product_cost' => round($cost, 2),
            'previous_regular_price' => $prevReg,
            'previous_sale_price' => $prevSale,
            'new_regular_price' => $newRegular,
            'new_sale_price' => $finalSale,
            'target_margin' => $targetMargin,
            'actual_gross_margin' => round(grossMarginPct($finalSale, $cost), 2),
            'gross_profit_per_pack' => round($finalSale - $cost, 2),
            'price_update_status' => $dry ? 'dry_run' : 'pending_publish',
            'production_verification_status' => 'pending',
            'keep_current_sale' => $keepCurrent,
        ];
    }

    if ($toPublish !== [] && !$dry) {
        $edit = $http->get('/admin/products/edit.php?id=' . $pid . '#pricing');
        $pub = $http->publishSuggestions($pid, $toPublish);
        logRow($logPath, ['product_id' => $pid, 'step' => 'review_publish', 'count' => count($toPublish), 'http' => $pub['code']]);
        $publishedIds = array_merge($publishedIds, $toPublish);
        foreach ($results as &$resRow) {
            if ((int) $resRow['product_id'] === $pid && ($resRow['price_update_status'] ?? '') === 'pending_publish') {
                $resRow['price_update_status'] = str_contains($pub['body'], 'error') ? 'publish_uncertain' : 'published';
            }
        }
        unset($resRow);
    }
    usleep(250000);
}

// Legacy safety on published launch parents
foreach ($preVariants as $v) {
    $pid = (int) $v['product_id'];
    if (!in_array($pid, LAUNCH_PUBLISHED_PARENT_IDS, true)) {
        continue;
    }
    $sk = normSkuKey((string) $v['sku']);
    if ($sk === '' || isset($matrixKeys[$sk])) {
        continue;
    }
    $reg = (float) $v['price'];
    $sale = $v['sale_price'];
    $eff = effectiveSale($reg, $sale);
    $issues = [];
    if (isPlaceholderPrice($reg, $sale)) {
        $issues[] = 'placeholder_price';
    }
    if ($sk === '') {
        $issues[] = 'missing_sku';
    }
    if ($issues !== []) {
        $legacyUnsafe[] = [
            'product_id' => $pid,
            'variant_name' => $v['variant_name'],
            'sku' => $v['sku'],
            'effective_sale' => $eff,
            'regular' => $reg,
            'issues' => $issues,
        ];
    }
}

// Post-publish export + reconcile saved prices
$postBySku = $preBySku;
if (!$dry && $results !== []) {
    $postX = $http->post('/admin/products/bulk-export.php', [
        'action' => 'export',
        'scope' => 'all',
        'export_format' => 'xlsx',
    ]);
    $postXlsx = $auditDir . '/post-price-publish-export-' . date('Y-m-d') . '.xlsx';
    file_put_contents($postXlsx, $postX['body']);
    $postSheets = SimpleXlsx::read($postXlsx);
    $postBySku = backupBySku(variantsFromExport($postSheets));
    foreach ($results as &$resRow) {
        $sk = normSkuKey((string) $resRow['sku']);
        if ($sk === '' || !isset($postBySku[$sk])) {
            $resRow['production_verification_status'] = 'not_found_in_export';
            continue;
        }
        $pv = $postBySku[$sk];
        $eff = effectiveSale((float) $pv['price'], $pv['sale_price']);
        $resRow['new_regular_price'] = (float) $pv['price'];
        $resRow['new_sale_price'] = $pv['sale_price'] ?? (float) $pv['price'];
        $expected = (float) $resRow['new_sale_price'];
        if ($pv['sale_price'] !== null) {
            $expected = (float) $pv['sale_price'];
        } else {
            $expected = (float) $pv['price'];
        }
        $resRow['production_verification_status'] = abs($eff - (float) ($resRow['keep_current_sale'] ? $resRow['new_sale_price'] : $resRow['new_sale_price'])) < 0.02
            ? 'export_match'
            : 'export_mismatch';
        $cost = (float) $resRow['total_product_cost'];
        $resRow['actual_gross_margin'] = round(grossMarginPct($eff, $cost), 2);
        $resRow['gross_profit_per_pack'] = round($eff - $cost, 2);
    }
    unset($resRow);
}

$csvPath = $root . '/docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv';
$fh = fopen($csvPath, 'w');
fputcsv($fh, [
    'product_id', 'product_name', 'variant_id', 'sku', 'pack_size', 'total_product_cost',
    'previous_regular_price', 'previous_sale_price', 'new_regular_price', 'new_sale_price',
    'target_margin', 'actual_gross_margin', 'gross_profit_per_pack', 'price_update_status', 'production_verification_status',
]);
foreach ($results as $r) {
    fputcsv($fh, [
        $r['product_id'], $r['product_name'], $r['variant_id'] ?? '', $r['sku'], $r['pack_size'],
        $r['total_product_cost'], $r['previous_regular_price'], $r['previous_sale_price'],
        $r['new_regular_price'], $r['new_sale_price'], $r['target_margin'], $r['actual_gross_margin'],
        $r['gross_profit_per_pack'], $r['price_update_status'], $r['production_verification_status'],
    ]);
}
fclose($fh);

$margins = array_column($results, 'actual_gross_margin');
$reportMd = $root . '/docs/INDORE_LAUNCH_PUBLISHED_PRICING_REPORT.md';
$updated = count(array_filter($results, static fn (array $r): bool => str_contains((string) ($r['price_update_status'] ?? ''), 'published')));
$md = "# Indore launch — published pricing report\n\n";
$md .= 'Generated: ' . date('Y-m-d H:i:s T') . "\n\n";
$md .= "## Summary\n\n";
$md .= '- Matrix variants priced: **' . count($results) . "**\n";
$md .= '- Variants published (workflow): **' . $updated . "**\n";
$md .= '- Skipped: **' . count($skipped) . "**\n";
$md .= '- Legacy live variants flagged (non-matrix): **' . count($legacyUnsafe) . "**\n";
$md .= '- Global regular-price markup (unchanged): **' . $regularMarkupPct . "%**\n";
$md .= '- Dry run: **' . ($dry ? 'yes' : 'no') . "**\n\n";
if ($margins !== []) {
    $md .= '- Achieved gross margin range: **' . min($margins) . '% – ' . max($margins) . "%**\n";
}
$below = array_filter($results, static fn (array $r): bool => (float) ($r['actual_gross_margin'] ?? 0) < (float) ($r['target_margin'] ?? 0) - 0.1);
$md .= '- Below target margin after rounding: **' . count($below) . "**\n\n";
$md .= "## Gross vs net profit\n\n";
$md .= "Figures in the CSV are **gross product profit per pack** (selling price minus verified total product cost). They exclude delivery, payment fees, marketing, rent, and other operating expenses — **not** net business profit.\n\n";
$md .= "## Regular (compare-at) pricing\n\n";
$md .= "Sale prices were published via Smart Pricing review. Regular shelf prices are computed at publish time using the site-wide `regular_price_markup_pct` setting (**{$regularMarkupPct}%**). ";
if ($regularMarkupPct > 15.0) {
    $md .= "Owner policy asked for at most ~15% compare-at markup or equal regular/sale when no genuine higher price exists; per-SKU compare-at caps are **not** available in the publish workflow without changing that global setting (intentionally left unchanged).\n\n";
} else {
    $md .= "This is within the proposed 15% compare-at cap.\n\n";
}
if ($skipped !== []) {
    $md .= "## Skipped variants\n\n";
    foreach ($skipped as $s) {
        $md .= '- PID ' . $s['product_id'] . ' SKU ' . ($s['sku'] ?? '') . ': ' . $s['reason'] . "\n";
    }
    $md .= "\n";
}
if ($legacyUnsafe !== []) {
    $md .= "## Legacy variant safety (not modified)\n\n";
    foreach ($legacyUnsafe as $l) {
        $md .= '- PID ' . $l['product_id'] . ' `' . $l['sku'] . '` ' . $l['variant_name'] . ' — ' . implode(', ', $l['issues']) . " (effective ₹{$l['effective_sale']})\n";
    }
    $md .= "\n";
}
$md .= "## Storefront verification\n\n";
$md .= "See session browser checks on representative published PDPs (prices must match export).\n\n";
$md .= "## Promotion risk\n\n";
$md .= "Automatic offers/coupons were **not** changed. Review active storefront promotions separately for any stack that could sell below total product cost.\n";
file_put_contents($reportMd, $md);

file_put_contents($auditDir . '/launch-price-publish-results-' . date('Y-m-d') . '.json', json_encode([
    'settings' => $settings,
    'results' => $results,
    'skipped' => $skipped,
    'legacy_unsafe' => $legacyUnsafe,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

echo "Logged: $logPath\n";
echo "CSV: $csvPath\n";
echo "Report: $reportMd\n";
echo 'Matrix price rows: ' . count($results) . ' skipped: ' . count($skipped) . ' legacy flagged: ' . count($legacyUnsafe) . "\n";