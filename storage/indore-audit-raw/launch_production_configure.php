<?php

declare(strict_types=1);

/**
 * Indore launch — production admin configuration (variants, recipes, save_pricing_calc).
 *
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS
 * Optional: VT_BASE_URL (default https://veggietokri.com)
 * Optional: VT_CONFIGURE_DRY=1 (variants/recipes only log, no POST)
 *
 * php storage/indore-audit-raw/launch_production_configure.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_matrix_data.php';

$base = rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/');
$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_CONFIGURE_DRY') === '1';
$logPath = $root . '/storage/indore-audit-raw/launch-config-log-' . date('Y-m-d-His') . '.jsonl';
$auditDir = $root . '/storage/indore-audit-raw';

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

final class ProdHttp
{
    private string $cookieFile;
    public ?string $csrf = null;

    public function __construct(private string $base)
    {
        $this->cookieFile = sys_get_temp_dir() . '/vt_launch_' . getmypid() . '.txt';
    }

    public function __destruct()
    {
        @unlink($this->cookieFile);
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    public function post(string $path, string $body): array
    {
        return $this->request('POST', $path, $body);
    }

    private function request(string $method, string $path, ?string $body = null): array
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
            CURLOPT_HTTPHEADER => ['User-Agent: VeggieTokri-LaunchConfigure/1.0'],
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
                $this->post($loginPath, http_build_query([
                    '_csrf_token' => $this->csrf,
                    'email' => $email,
                    'password' => $pass,
                ]));
                break;
            }
        }
        if ($this->csrf === null) {
            throw new RuntimeException('No CSRF on login');
        }
        $dash = $this->get('/admin/dashboard');
        if (!str_contains($dash['body'], 'Dashboard') && !str_contains($dash['body'], 'dashboard')) {
            $dash = $this->get('/admin/dashboard.php');
        }
        if (!str_contains($dash['body'], 'Dashboard') && !str_contains($dash['body'], 'dashboard')) {
            throw new RuntimeException('Login failed');
        }
    }
}

function logEvent(string $path, array $row): void
{
    $row['ts'] = date('c');
    file_put_contents($path, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

function serializeForm(string $html, string $formId = 'at-product-edit-form'): array
{
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);
    $pairs = [];
    foreach ($xp->query('//form[@id="' . $formId . '"]//input|//form[@id="' . $formId . '"]//select|//form[@id="' . $formId . '"]//textarea') as $el) {
        /** @var DOMElement $el */
        $name = $el->getAttribute('name');
        if ($name === '' || $el->hasAttribute('disabled')) {
            continue;
        }
        $tag = strtolower($el->tagName);
        if ($tag === 'input') {
            $type = strtolower($el->getAttribute('type') ?: 'text');
            if (in_array($type, ['submit', 'button', 'file', 'image', 'reset'], true)) {
                continue;
            }
            if (in_array($type, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked')) {
                continue;
            }
            $pairs[] = [$name, $el->hasAttribute('value') ? $el->getAttribute('value') : ($type === 'checkbox' ? 'on' : '')];
        } elseif ($tag === 'select') {
            $val = '';
            foreach ($xp->query('.//option', $el) as $opt) {
                /** @var DOMElement $opt */
                if ($opt->hasAttribute('selected')) {
                    $val = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
                }
            }
            if ($val === '') {
                $first = $xp->query('.//option', $el)->item(0);
                $val = $first instanceof DOMElement ? ($first->getAttribute('value') ?: $first->textContent) : '';
            }
            $pairs[] = [$name, $val];
        } else {
            $pairs[] = [$name, $el->textContent];
        }
    }

    return $pairs;
}

function encodePairs(array $pairs): string
{
    $parts = [];
    foreach ($pairs as [$k, $v]) {
        $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
    }

    return implode('&', $parts);
}

function dropPrefix(array $pairs, array $prefixes): array
{
    return array_values(array_filter($pairs, static function (array $p) use ($prefixes): bool {
        foreach ($prefixes as $pre) {
            if (str_starts_with($p[0], $pre)) {
                return false;
            }
        }

        return true;
    }));
}

function setPair(array $pairs, string $name, string $value): array
{
    $found = false;
    foreach ($pairs as &$p) {
        if ($p[0] === $name) {
            $p[1] = $value;
            $found = true;
        }
    }
    unset($p);
    if (!$found) {
        $pairs[] = [$name, $value];
    }

    return $pairs;
}

function removeArrayField(array $pairs, string $fieldName): array
{
    return array_values(array_filter($pairs, static fn (array $p): bool => $p[0] !== $fieldName));
}

/** Published launch parents — new matrix variants must not be storefront-purchasable yet. */
const LAUNCH_PUBLISHED_PARENT_IDS = [1, 2, 3, 4, 5, 6, 8, 11, 12, 13, 14, 15, 16, 20, 56];

function normSkuKey(string $sku): string
{
    $s = strtoupper(trim($sku));
    $s = preg_replace('/-(\d+)KG$/i', '-${1}000', $s) ?? $s;
    $s = preg_replace('/-(\d+)G$/', '-$1', $s) ?? $s;

    return $s;
}

function packNorm(string $s): string
{
    $s = strtolower(trim(preg_replace('/\s+/u', '', $s) ?? ''));
    $s = str_replace(['kilogram', 'kilograms'], 'kg', $s);
    $s = preg_replace('/(\d+)kg/', '$1kg', $s) ?? $s;

    return $s;
}

function variantDisplayName(string $variant): string
{
    if (preg_match('/^\d+\s*g$/i', trim($variant))) {
        return preg_replace('/(\d+)\s*g/i', '$1 g', $variant) ?? $variant;
    }
    if (preg_match('/^\d+\s*kg$/i', trim($variant))) {
        return preg_replace('/(\d+)\s*kg/i', '$1 kg', $variant) ?? $variant;
    }

    return $variant;
}

/** @return list<array{id:string,name:string,sku:string,price:string,sale:string,stock:string}> */
function variantsFromPairs(array $pairs): array
{
    $names = [];
    foreach ($pairs as [$k, $v]) {
        if ($k === 'variant_name[]') {
            $names[] = $v;
        }
    }
    $n = count($names);
    $rows = [];
    for ($i = 0; $i < $n; ++$i) {
        $get = static function (string $key) use ($pairs, $i): string {
            $idx = -1;
            foreach ($pairs as $p) {
                if ($p[0] === $key) {
                    ++$idx;
                    if ($idx === $i) {
                        return (string) $p[1];
                    }
                }
            }

            return '';
        };
        $rows[] = [
            'id' => $get('variant_id[]'),
            'name' => $get('variant_name[]'),
            'sku' => $get('variant_sku[]'),
            'price' => $get('variant_price[]'),
            'sale' => $get('variant_sale[]'),
            'stock' => $get('variant_stock[]'),
        ];
    }

    return $rows;
}

/** @param list<array<string,mixed>> $existing */
function mergeLaunchVariants(array $existing, array $targets, int $productId = 0): array
{
    $bySku = [];
    foreach ($existing as $e) {
        $sku = normSkuKey((string) ($e['sku'] ?? ''));
        if ($sku !== '') {
            $bySku[$sku] = true;
        }
    }
    $refPrice = '99';
    foreach ($existing as $e) {
        if (is_numeric($e['price'] ?? '') && (float) $e['price'] > 0) {
            $refPrice = (string) $e['price'];
            break;
        }
    }
    foreach ($targets as $t) {
        $sku = strtoupper(trim((string) $t['sku']));
        $skuKey = normSkuKey($sku);
        if ($skuKey !== '' && isset($bySku[$skuKey])) {
            continue;
        }
        $matched = false;
        $tNorm = packNorm((string) $t['variant']);
        foreach ($existing as &$e) {
            $eSku = strtoupper(trim((string) ($e['sku'] ?? '')));
            if ($skuKey !== '' && normSkuKey($eSku) === $skuKey) {
                if ($sku !== '' && $eSku !== $sku) {
                    $e['sku'] = $sku;
                }
                $matched = true;
                break;
            }
            if ($tNorm !== '' && packNorm((string) ($e['name'] ?? '')) === $tNorm) {
                if ($sku !== '') {
                    $e['sku'] = $sku;
                }
                $matched = true;
                break;
            }
        }
        unset($e);
        if ($matched) {
            continue;
        }
        $existing[] = [
            'id' => '',
            'name' => variantDisplayName((string) $t['variant']),
            'sku' => $sku,
            'price' => $refPrice,
            'sale' => '',
            // Admin form validates min_per_order (default 1) <= stock_qty; true 0-stock new rows cannot save.
            'stock' => '1',
            'is_new' => true,
            'is_active' => in_array($productId, LAUNCH_PUBLISHED_PARENT_IDS, true) ? 0 : 1,
        ];
        if ($skuKey !== '') {
            $bySku[$skuKey] = true;
        }
    }

    return $existing;
}

function applyVariantRowsToPairs(array $pairs, array $rows): array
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
        if (array_key_exists('is_active', $r)) {
            $pairs[] = ['variant_is_active[]', !empty($r['is_active']) ? '1' : '0'];
        }
    }

    return $pairs;
}

/** @return array<int, array{sku:string,g:int,name:string}> */
function singlesForPid(int $pid): array
{
    global $LAUNCH_SINGLES;
  $out = [];
    foreach ($LAUNCH_SINGLES as $s) {
        if ((int) $s['pid'] === $pid) {
            $out[] = $s;
        }
    }

    return $out;
}

/** @return array{variants:list,recipe?:array}|null */
function rtcForPid(int $pid): ?array
{
    global $LAUNCH_RTC;

    return $LAUNCH_RTC[$pid] ?? null;
}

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

/** @return list<array{variant_id:int,sku:string,total_cost:float|null,suggested:float|null,status:string}> */
function parsePricingReview(string $html): array
{
    $out = [];
    if (preg_match_all('/data-review-row="(\d+)"/', $html, $ids)) {
        foreach ($ids[1] as $sid) {
            $out[] = ['suggestion_id' => (int) $sid];
        }
    }
    if (preg_match_all('#<tr class="at-pricing-review-row"[^>]*data-review-row="(\d+)"[^>]*>.*?data-label="Pack size"[^>]*>.*?<strong>([^<]*)</.*?data-label="Total cost"[^>]*>([^<]*)</#is', $html, $m, PREG_SET_ORDER)) {
        $out = [];
        foreach ($m as $row) {
            $cost = trim(str_replace(['₹', ','], '', $row[3]));
            $out[] = [
                'suggestion_id' => (int) $row[1],
                'variant_name' => trim($row[2]),
                'total_cost' => is_numeric($cost) ? (float) $cost : null,
            ];
        }
    }

    return $out;
}

/** @param list<array{variant:string,sku:string}> $targets */
function zeroLaunchStockOnPublishedParent(ProdHttp $http, string $logPath, int $pid, string $editUrl, array $targets): void
{
    $targetKeys = [];
    foreach ($targets as $t) {
        $sku = normSkuKey((string) ($t['sku'] ?? ''));
        if ($sku !== '') {
            $targetKeys[$sku] = true;
        }
    }
    if ($targetKeys === []) {
        return;
    }
    $page = $http->get($editUrl);
    $rows = variantsFromPairs(serializeForm($page['body']));
    foreach ($rows as $r) {
        $key = normSkuKey((string) ($r['sku'] ?? ''));
        if ($key === '' || !isset($targetKeys[$key])) {
            continue;
        }
        $vid = (int) ($r['id'] ?? 0);
        $stock = (int) ($r['stock'] ?? 0);
        // Only clear the artificial stock=1 used to pass admin validation on newly saved rows.
        if ($vid <= 0 || $stock <= 0 || $stock !== 1) {
            continue;
        }
        $http->get('/admin/inventory/index.php');
        if ($http->csrf === null) {
            continue;
        }
        $adj = $http->post('/admin/inventory/index.php', http_build_query([
            '_csrf_token' => $http->csrf,
            'variant_id' => (string) $vid,
            'qty' => (string) (-$stock),
            'reason' => 'Indore launch matrix hold until stock and price approval',
        ]));
        logEvent($logPath, [
            'product_id' => $pid,
            'step' => 'inventory_zero_launch_variant',
            'variant_id' => $vid,
            'sku' => $r['sku'],
            'http' => $adj['code'],
        ]);
    }
}

function savePackDefaults(ProdHttp $http, string $logPath, bool $dry): void
{
    $page = $http->get('/admin/pricing/cost-settings.php');
    $pairs = serializeForm($page['body'], 'pack-defaults');
    $packs = [];
    $qtys = [];
    foreach ($pairs as [$k, $v]) {
        if ($k === 'pack_qty[]') {
            $qtys[] = $v;
        }
    }
    $i = 0;
    $unit = [];
    $charge = [];
    foreach ($pairs as [$k, $v]) {
        if ($k === 'pack_unit[]') {
            $unit[] = $v;
        }
        if ($k === 'pack_charge[]') {
            $charge[] = $v;
        }
    }
    foreach ($qtys as $idx => $q) {
        $packs[] = [
            'qty' => (float) $q,
            'unit' => $unit[$idx] ?? 'g',
            'charge' => $charge[$idx] ?? '5',
        ];
    }
    $have = [];
    foreach ($packs as $p) {
        if ($p['unit'] === 'g') {
            $have[(int) round($p['qty'])] = true;
        }
    }
    if (!isset($have[25])) {
        array_unshift($packs, ['qty' => 25, 'unit' => 'g', 'charge' => '5']);
    }
    if (!isset($have[50])) {
        $inserted = false;
        $next = [];
        foreach ($packs as $p) {
            $next[] = $p;
            if (!$inserted && $p['unit'] === 'g' && (int) round($p['qty']) === 25) {
                $next[] = ['qty' => 50, 'unit' => 'g', 'charge' => '5'];
                $inserted = true;
            }
        }
        if (!$inserted) {
            $next[] = ['qty' => 50, 'unit' => 'g', 'charge' => '5'];
        }
        $packs = $next;
    }
    $postPairs = [['action', 'save_pack_defaults'], ['_csrf_token', $http->csrf ?? '']];
    foreach ($packs as $p) {
        $postPairs[] = ['pack_qty[]', (string) $p['qty']];
        $postPairs[] = ['pack_unit[]', $p['unit']];
        $postPairs[] = ['pack_charge[]', $p['charge']];
    }
    logEvent($logPath, ['step' => 'pack_defaults', 'packs' => $packs, 'dry' => $dry]);
    if ($dry) {
        return;
    }
    $res = $http->post('/admin/pricing/cost-settings.php', encodePairs($postPairs));
    logEvent($logPath, ['step' => 'pack_defaults_result', 'http' => $res['code']]);
}

/** Secure all launch-matrix SKUs on published parents (inventory adjust to stock 0). */
function runSecurePublishedLaunchStock(ProdHttp $http, string $logPath): void
{
    foreach (LAUNCH_PUBLISHED_PARENT_IDS as $pid) {
        $editUrl = '/admin/products/edit.php?id=' . $pid;
        $page = $http->get($editUrl);
        if ($page['code'] !== 200) {
            continue;
        }
        $targets = [];
        foreach (singlesForPid($pid) as $s) {
            $targets[] = ['variant' => $s['variant'], 'sku' => $s['sku']];
        }
        $rtc = rtcForPid($pid);
        if ($rtc !== null) {
            foreach ($rtc['variants'] as $v) {
                $targets[] = ['variant' => $v['name'], 'sku' => $v['sku']];
            }
        }
        if ($targets === []) {
            continue;
        }
        zeroLaunchStockOnPublishedParent($http, $logPath, $pid, $editUrl, $targets);
    }
}

$runningAsSelf = realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
if (!$runningAsSelf) {
    return;
}

if (getenv('VT_SECURE_PUBLISHED_STOCK') === '1') {
    $http = new ProdHttp($base);
    echo "Login (secure stock pass)...\n";
    $http->login($email, $pass);
    runSecurePublishedLaunchStock($http, $logPath);
    echo "Done secure stock pass.\n";
    exit(0);
}

// --- main ---
$http = new ProdHttp($base);
echo "Login...\n";
$http->login($email, $pass);
if (getenv('VT_SKIP_PACK') !== '1') {
    echo "Pack defaults...\n";
    savePackDefaults($http, $logPath, $dry);
}

$only = getenv('VT_CONFIGURE_PIDS') ?: '';
$productIds = allLaunchProductIds();
if ($only !== '') {
    $productIds = array_values(array_filter(
        array_map('intval', preg_split('/\s*,\s*/', $only)),
        static fn (int $p): bool => $p > 0
    ));
}
$results = [];

foreach ($productIds as $pid) {
    echo "Product $pid...\n";
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    if ($page['code'] !== 200 || !str_contains($page['body'], 'at-product-edit-form')) {
        logEvent($logPath, ['product_id' => $pid, 'error' => 'edit_page_unavailable', 'http' => $page['code']]);
        continue;
    }
    $pairs = serializeForm($page['body']);
    $existing = variantsFromPairs($pairs);
    $targets = [];
    $singles = singlesForPid($pid);
    if ($singles !== []) {
        foreach ($singles as $s) {
            $targets[] = ['variant' => $s['variant'], 'sku' => $s['sku']];
        }
    }
    $rtc = rtcForPid($pid);
    if ($rtc !== null) {
        foreach ($rtc['variants'] as $v) {
            $targets[] = ['variant' => $v['name'], 'sku' => $v['sku']];
        }
    }
    $pricingOnly = getenv('VT_PRICING_ONLY') === '1';
    $merged = mergeLaunchVariants($existing, $targets, $pid);
    $newCount = 0;
    foreach ($merged as $m) {
        if (!empty($m['is_new'])) {
            ++$newCount;
        }
    }
    $varPairs = applyVariantRowsToPairs(dropPrefix($pairs, ['pricing_present', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'variant_']), $merged);
    $varPairs = setPair($varPairs, 'action', 'save_variants');
    $varPairs = setPair($varPairs, 'id', (string) $pid);
    $varPairs = setPair($varPairs, '_csrf_token', $http->csrf ?? '');

    if (!$pricingOnly) {
        if (!$dry) {
            $vRes = $http->post($editUrl, encodePairs($varPairs));
            $okVar = in_array($vRes['code'], [302, 303], true)
                || (str_contains($vRes['body'], 'Variants and stock saved'));
            logEvent($logPath, [
                'product_id' => $pid,
                'step' => 'save_variants',
                'http' => $vRes['code'],
                'ok' => $okVar,
                'new_variants' => $newCount,
            ]);
            if ($newCount > 0 && in_array($pid, LAUNCH_PUBLISHED_PARENT_IDS, true)) {
                zeroLaunchStockOnPublishedParent($http, $logPath, $pid, $editUrl, $targets);
            }
        } else {
            logEvent($logPath, ['product_id' => $pid, 'step' => 'save_variants_dry', 'new_variants' => $newCount]);
        }
    }

    global $OWNER_REVIEW_RECIPE_PIDS;
    if (in_array($pid, $OWNER_REVIEW_RECIPE_PIDS, true)) {
        logEvent($logPath, ['product_id' => $pid, 'step' => 'recipe_skipped_owner_review']);
        $results[$pid] = ['variants' => 'ok', 'recipe' => 'skipped_owner_review'];
        continue;
    }

    $page = $http->get($editUrl . '#pricing');
    $pairs = serializeForm($page['body']);
    $variants = variantsFromPairs($pairs);
    $skuToId = [];
    foreach ($variants as $v) {
        $sku = normSkuKey((string) ($v['sku'] ?? ''));
        if ($sku !== '' && $v['id'] !== '') {
            $skuToId[$sku] = (int) $v['id'];
        }
    }

    $pricePairs = dropPrefix($pairs, ['ing_']);
    $pricePairs = setPair($pricePairs, 'action', 'save_pricing_calc');
    $pricePairs = setPair($pricePairs, 'pricing_save_mode', 'save_pricing_calc');
    $pricePairs = setPair($pricePairs, 'pricing_present', '1');
    $pricePairs = setPair($pricePairs, 'id', (string) $pid);
    $pricePairs = setPair($pricePairs, '_csrf_token', $http->csrf ?? '');

    if ($singles !== []) {
        $mat = (int) ($singles[0]['material'] ?? 0);
        $w = (string) ($singles[0]['w'] ?? '8');
        $pricePairs = setPair($pricePairs, 'simple_mode', '1');
        $pricePairs = setPair($pricePairs, 'simple_material', (string) $mat);
        $pricePairs = setPair($pricePairs, 'simple_wastage', $w);
        $pricePairs = dropPrefix($pricePairs, ['vcost[']);
        foreach ($singles as $s) {
            $vid = $skuToId[normSkuKey($s['sku'])] ?? 0;
            if ($vid <= 0) {
                foreach ($variants as $v) {
                    if (packNorm($v['name']) === packNorm($s['variant']) && $v['id'] !== '') {
                        $vid = (int) $v['id'];
                        break;
                    }
                }
            }
            if ($vid <= 0) {
                continue;
            }
            $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty]', (string) $s['g']);
            $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty_unit]', 'g');
            $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][recipe_multiplier]', '1');
        }
    } elseif ($rtc !== null) {
        $pricePairs = removeArrayField($pricePairs, 'simple_mode');
        if (($rtc['mode'] ?? '') === 'bhindi') {
            $pricePairs = setPair($pricePairs, 'simple_mode', '1');
            $pricePairs = setPair($pricePairs, 'simple_material', (string) (int) $rtc['material']);
            $pricePairs = setPair($pricePairs, 'simple_wastage', (string) $rtc['w']);
            foreach ($rtc['variants'] as $rv) {
                $vid = $skuToId[normSkuKey($rv['sku'])] ?? 0;
                if ($vid <= 0) {
                    continue;
                }
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty]', (string) $rv['g']);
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
            foreach ($rtc['variants'] as $rv) {
                $vid = $skuToId[normSkuKey($rv['sku'])] ?? 0;
                if ($vid <= 0) {
                    continue;
                }
                $mult = $baseline > 0 ? round((float) $rv['g'] / $baseline, 6) : 1.0;
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty]', (string) $rv['g']);
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][qty_unit]', 'g');
                $pricePairs = setPair($pricePairs, 'vcost[' . $vid . '][recipe_multiplier]', (string) $mult);
            }
        }
    }

    if (!$dry) {
        $pRes = $http->post($editUrl, encodePairs($pricePairs));
        $okPricing = in_array($pRes['code'], [302, 303], true)
            || (str_contains($pRes['body'], 'Costing saved') || str_contains($pRes['body'], 'suggested price'));
        $verify = $http->get($editUrl . '#pricing');
        $review = parsePricingReview($verify['body']);
        logEvent($logPath, [
            'product_id' => $pid,
            'step' => 'save_pricing_calc',
            'http' => $pRes['code'],
            'ok' => $okPricing,
            'review_rows' => count($review),
        ]);
        $results[$pid] = [
            'variants' => 'ok',
            'recipe' => 'configured',
            'pricing_calc' => $okPricing ? 'ok' : 'fail',
            'suggestions' => count($review),
        ];
        file_put_contents(
            $auditDir . '/launch-pricing-snapshot-pid' . $pid . '.json',
            json_encode(['product_id' => $pid, 'review' => $review], JSON_PRETTY_PRINT)
        );
        if (getenv('VT_DUMP_PRICING_HTML') === '1') {
            file_put_contents($auditDir . '/launch-pricing-html-pid' . $pid . '.html', $verify['body']);
        }
    } else {
        $results[$pid] = ['dry' => true];
    }
    usleep(200000);
}

file_put_contents($auditDir . '/launch-config-summary.json', json_encode($results, JSON_PRETTY_PRINT));
echo "Done. Log: $logPath\n";