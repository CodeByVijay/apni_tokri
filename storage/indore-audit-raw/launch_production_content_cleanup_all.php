<?php

declare(strict_types=1);

/**
 * Customer-facing copy cleanup for all 46 finalized catalogue products.
 * Does not change recipes, prices, stock, variants, slugs, or publication status.
 *
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS; optional VT_CONTENT_DRY=1, VT_BASE_URL
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';
require_once $root . '/storage/indore-audit-raw/customer_facing_content_specs.php';
require_once $root . '/includes/pricing/product_ingredient_sync.php';

$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_CONTENT_DRY') === '1';
$attrOnly = getenv('VT_ATTR_ONLY') === '1';
$logPath = $root . '/storage/indore-audit-raw/content-cleanup-all-log-' . date('Y-m-d-His') . '.jsonl';
$jsonPath = $root . '/storage/indore-audit-raw/live-catalogue-export-2026-12-05-post-content.json';

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

/** @param list<array{0:string,1:string}> $pairs */
function attributesFromPairsLocal(array $pairs): array
{
    $labels = [];
    $values = [];
    foreach ($pairs as [$k, $v]) {
        if ($k === 'attr_label[]') {
            $labels[] = $v;
        } elseif ($k === 'attr_value[]') {
            $values[] = $v;
        }
    }
    $out = [];
    foreach ($labels as $i => $label) {
        $out[] = ['label' => (string) $label, 'value' => (string) ($values[$i] ?? '')];
    }

    return $out;
}

/**
 * @param list<array{label:string,value:string}> $existing
 * @return list<array{label:string,value:string}>
 */
/** @param list<array{0:string,1:string}> $pairs */
function pairsWithoutManagedIngredients(array $pairs): array
{
    $out = [];
    foreach ($pairs as [$k, $v]) {
        if ($k === ProductIngredientSync::MANAGED_FLAG || $k === 'ingredients_managed') {
            continue;
        }
        if (str_starts_with($k, 'ing_') || str_starts_with($k, 'simple_')) {
            continue;
        }

        $out[] = [$k, $v];
    }

    return $out;
}

/**
 * @param list<array{label:string,value:string}> $existing
 * @return list<array{label:string,value:string}>
 */
function mergeCustomerAttributes(int $pid, array $existing, array $copy): array
{
    $skip = ['Ingredients', 'Main Ingredients', 'Preparation', 'Cutting Style', 'Storage', 'Shelf Life', 'Net Weight', 'Allergens'];
    $extras = [];
    foreach ($existing as $row) {
        $key = trim($row['label']);
        $val = trim($row['value']);
        if ($key === '' || $val === '' || in_array($key, $skip, true)) {
            continue;
        }
        $extras[$key] = $val;
    }

    $merged = [
        ['label' => 'Ingredients', 'value' => $copy['ingredients']],
        ['label' => 'Net Weight', 'value' => CUSTOMER_NET_WEIGHT],
        ['label' => 'Cutting Style', 'value' => $copy['cutting_style']],
        ['label' => 'Storage', 'value' => CUSTOMER_STORAGE],
        ['label' => 'Preparation', 'value' => $copy['preparation']],
        ['label' => 'Shelf Life', 'value' => $copy['shelf_life']],
    ];
    foreach ($extras as $key => $val) {
        $merged[] = ['label' => $key, 'value' => $val];
    }

    return $merged;
}

function saveGeneralCopy(ProdHttp $http, int $pid, array $copy, bool $dry): bool
{
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    if ($page['code'] === 404) {
        return false;
    }
    $pairs = serializeForm($page['body']);
    $post = dropPrefix($pairs, ['variant_', 'attr_', 'pricing_', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_']);
    $post = setPair($post, 'action', 'save_general');
    $post = setPair($post, 'id', (string) $pid);
    $post = setPair($post, '_csrf_token', $http->csrf ?? '');
    $post = setPair($post, 'short_description', $copy['short_description']);
    $post = setPair($post, 'description', $copy['description']);
    if ($dry) {
        return true;
    }
    $res = $http->post($editUrl, encodePairs($post));

    return in_array($res['code'], [302, 303], true) || str_contains($res['body'], 'saved');
}

function saveAttributesCopy(ProdHttp $http, int $pid, array $copy, bool $dry): bool
{
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    $pairs = serializeForm($page['body']);
    $merged = mergeCustomerAttributes($pid, attributesFromPairsLocal($pairs), $copy);
    $post = dropPrefix($pairs, ['attr_label', 'attr_value', 'variant_', 'pricing_', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'pack_']);
    $post = pairsWithoutManagedIngredients($post);
    $post = setPair($post, 'action', 'save_attributes');
    $post = setPair($post, 'id', (string) $pid);
    $post = setPair($post, '_csrf_token', $http->csrf ?? '');
    foreach ($merged as $row) {
        $post[] = ['attr_label[]', $row['label']];
        $post[] = ['attr_value[]', $row['value']];
    }
    if ($dry) {
        return true;
    }
    $res = $http->post($editUrl, encodePairs($post));

    return in_array($res['code'], [302, 303], true) || str_contains($res['body'], 'Attributes');
}

function saveSeoCopy(ProdHttp $http, int $pid, array $copy, bool $dry): bool
{
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    $pairs = serializeForm($page['body']);
    $post = dropPrefix($pairs, ['variant_', 'attr_', 'pricing_', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'pack_']);
    $post = setPair($post, 'action', 'save_seo');
    $post = setPair($post, 'id', (string) $pid);
    $post = setPair($post, '_csrf_token', $http->csrf ?? '');
    $post = setPair($post, 'meta_title', $copy['meta_title']);
    $post = setPair($post, 'meta_description', $copy['meta_description']);
    $post[] = ['robots_index', '1'];
    if ($dry) {
        return true;
    }
    $res = $http->post($editUrl, encodePairs($post));

    return in_array($res['code'], [302, 303], true) || str_contains($res['body'], 'SEO');
}

function logRow(string $path, array $row): void
{
    $row['ts'] = date('c');
    file_put_contents($path, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

/** @return array<int, array{product_name:string,full_description:string,short_description:string}> */
function loadBaselineProducts(string $jsonPath): array
{
    if (!is_file($jsonPath)) {
        return [];
    }
    $json = json_decode((string) file_get_contents($jsonPath), true);
    $rows = $json['Products'] ?? [];
    if ($rows === []) {
        return [];
    }
    $hdr = array_shift($rows);
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $a = array_combine($hdr, array_pad($row, count($hdr), ''));
        $pid = (int) ($a['export_product_id'] ?? 0);
        if ($pid > 0) {
            $out[$pid] = [
                'product_name' => (string) ($a['product_name'] ?? ''),
                'full_description' => (string) ($a['full_description'] ?? ''),
                'short_description' => (string) ($a['short_description'] ?? ''),
            ];
        }
    }

    return $out;
}

$baseline = loadBaselineProducts($jsonPath);
$pids = finalizedFortySixProductIds();
$http = new ProdHttp(rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/'));
$http->login($email, $pass);

$failed = [];
foreach ($pids as $pid) {
    $base = $baseline[$pid] ?? null;
  if ($base === null) {
      $failed[] = ['pid' => $pid, 'error' => 'missing_from_baseline_export'];
      echo "SKIP $pid — not in baseline export\n";
      continue;
  }

    try {
        $copy = buildCustomerCopy(
            $pid,
            $base['product_name'],
            $base['full_description'],
            $base['short_description']
        );
    } catch (Throwable $e) {
        $failed[] = ['pid' => $pid, 'error' => $e->getMessage()];
        echo "SKIP $pid — {$e->getMessage()}\n";
        continue;
    }

    echo "PID $pid — {$base['product_name']}\n";
    $g = $attrOnly ? true : saveGeneralCopy($http, $pid, $copy, $dry);
    $a = saveAttributesCopy($http, $pid, $copy, $dry);
    $s = $attrOnly ? true : saveSeoCopy($http, $pid, $copy, $dry);
    logRow($logPath, [
        'product_id' => $pid,
        'product_name' => $base['product_name'],
        'ingredients' => $copy['ingredients'],
        'save_general' => $g,
        'save_attributes' => $a,
        'save_seo' => $s,
        'dry' => $dry,
        'attr_only' => $attrOnly,
    ]);
    usleep(180000);
}

if ($failed !== []) {
    file_put_contents(
        $root . '/storage/indore-audit-raw/content-cleanup-unresolved.json',
        json_encode($failed, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    );
}

echo "Done. Log: $logPath\n";
if ($failed !== []) {
    echo count($failed) . " unresolved — see content-cleanup-unresolved.json\n";
    exit(2);
}

if (!$dry) {
    require_once $root . '/includes/spreadsheet/simple_xlsx.php';
    $exportXlsx = $root . '/storage/indore-audit-raw/live-catalogue-export-final-content-' . date('Y-m-d') . '.xlsx';
    $exportJson = $root . '/storage/indore-audit-raw/live-catalogue-export-final-content.json';
    $postX = $http->post('/admin/products/bulk-export.php', encodePairs([
        ['_csrf_token', $http->csrf ?? ''],
        ['action', 'export'],
        ['scope', 'all'],
        ['export_format', 'xlsx'],
    ]));
    if ($postX['code'] === 200 && str_starts_with($postX['body'], 'PK')) {
        file_put_contents($exportXlsx, $postX['body']);
        $sheets = SimpleXlsx::read($exportXlsx);
        file_put_contents($exportJson, json_encode($sheets, JSON_UNESCAPED_UNICODE));
        echo "Saved $exportXlsx and $exportJson\n";
    } else {
        fwrite(STDERR, "Bulk export failed (HTTP {$postX['code']})\n");
    }
}