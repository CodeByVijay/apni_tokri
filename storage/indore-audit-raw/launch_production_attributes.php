<?php

declare(strict_types=1);

/**
 * Standardize customer-facing attributes on production launch products.
 *
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS
 * Optional: VT_ATTRIBUTES_DRY=1, VT_ATTRIBUTES_PIDS=1,2,3
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_attributes_data.php';

$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_ATTRIBUTES_DRY') === '1';
$base = rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/');
$logPath = $root . '/storage/indore-audit-raw/launch-attributes-log-' . date('Y-m-d-His') . '.jsonl';
$auditPath = $root . '/storage/indore-audit-raw/launch-attributes-verify.json';

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';
// launch_production_configure.php overwrites $logPath when required — restore attributes log.
$logPath = $root . '/storage/indore-audit-raw/launch-attributes-log-' . date('Y-m-d-His') . '.jsonl';

function logAttr(string $path, array $row): void
{
    $row['ts'] = date('c');
    file_put_contents($path, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

/** @return list<array{label:string,value:string}> */
function attributesFromPairs(array $pairs): array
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
function mergeLaunchAttributes(int $pid, array $existing, bool $ingredientsManaged): array
{
    $spec = launchAttributeSpec($pid);
    $skip = array_merge(launchStandardAttributeKeys(), launchDeprecatedAttributeKeys(), $ingredientsManaged ? ['Ingredients'] : []);
    $extras = [];
    foreach ($existing as $row) {
        $key = trim($row['label']);
        $val = trim($row['value']);
        if ($key === '' || $val === '') {
            continue;
        }
        if (in_array($key, $skip, true)) {
            continue;
        }
        $extras[$key] = $val;
    }
    $merged = [];
    if (!$ingredientsManaged) {
        foreach ($existing as $row) {
            if (trim($row['label']) === 'Ingredients' && trim($row['value']) !== '') {
                $merged[] = ['label' => 'Ingredients', 'value' => trim($row['value'])];
                break;
            }
        }
    }
    $merged[] = ['label' => 'Net Weight', 'value' => LAUNCH_ATTR_NET_WEIGHT];
    $merged[] = ['label' => 'Cutting Style', 'value' => $spec['cutting_style']];
    $merged[] = ['label' => 'Storage', 'value' => LAUNCH_ATTR_STORAGE];
    $merged[] = ['label' => 'Preparation', 'value' => $spec['preparation']];
    $merged[] = ['label' => 'Shelf Life', 'value' => $spec['shelf_life']];
    $merged[] = ['label' => 'Allergens', 'value' => LAUNCH_ATTR_ALLERGENS];
    foreach ($extras as $key => $val) {
        $merged[] = ['label' => $key, 'value' => $val];
    }

    return $merged;
}

/** @return list<string> */
function attributeKeysInOrder(array $pairs): array
{
    $keys = [];
    foreach (attributesFromPairs($pairs) as $row) {
        $k = trim($row['label']);
        if ($k !== '') {
            $keys[] = $k;
        }
    }

    return $keys;
}

/** @return array{ok:bool,keys:list<string>,standard_ok:bool,costing_rows:int} */
function verifyProduct(ProdHttp $http, int $pid): array
{
    $html = $http->get('/admin/products/edit.php?id=' . $pid . '#attributes');
    $pairs = serializeForm($html['body']);
    $keys = attributeKeysInOrder($pairs);
    $std = launchStandardAttributeKeys();
    $pos = [];
    foreach ($std as $s) {
        $pos[$s] = array_search($s, $keys, true);
    }
    $standardOk = true;
    $last = -1;
    foreach ($std as $s) {
        if (!isset($pos[$s]) || $pos[$s] === false) {
            $standardOk = false;
            break;
        }
        if ($pos[$s] < $last) {
            $standardOk = false;
            break;
        }
        $last = (int) $pos[$s];
    }
    $pricing = $http->get('/admin/products/edit.php?id=' . $pid . '#pricing');
    $costingRows = preg_match_all('/data-review-row="/', $pricing['body']);

    return ['ok' => $standardOk, 'keys' => $keys, 'standard_ok' => $standardOk, 'costing_rows' => $costingRows];
}

$pids = launchAttributeProductIds();
$only = getenv('VT_ATTRIBUTES_PIDS') ?: '';
if ($only !== '') {
    $pids = array_values(array_intersect($pids, array_map('intval', preg_split('/\s*,\s*/', $only))));
}

$http = new ProdHttp($base);
echo "Login...\n";
$http->login($email, $pass);

$results = [];
foreach ($pids as $pid) {
    echo "Product $pid attributes...\n";
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    if ($page['code'] !== 200 || !str_contains($page['body'], 'at-product-edit-form')) {
        logAttr($logPath, ['product_id' => $pid, 'error' => 'edit_unavailable']);
        continue;
    }
    $pairs = serializeForm($page['body']);
    $managed = false;
    foreach ($pairs as [$k, $v]) {
        if ($k === 'ingredients_managed' && $v === '1') {
            $managed = true;
            break;
        }
    }
    $existing = attributesFromPairs($pairs);
    $merged = mergeLaunchAttributes($pid, $existing, $managed);
    $postPairs = dropPrefix($pairs, ['attr_label', 'attr_value', 'variant_', 'pricing_', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_']);
    $postPairs = dropPrefix($postPairs, ['pack_']);
    $postPairs = setPair($postPairs, 'action', 'save_attributes');
    $postPairs = setPair($postPairs, 'id', (string) $pid);
    $postPairs = setPair($postPairs, '_csrf_token', $http->csrf ?? '');
    foreach ($merged as $row) {
        $postPairs[] = ['attr_label[]', $row['label']];
        $postPairs[] = ['attr_value[]', $row['value']];
    }
  logAttr($logPath, [
        'product_id' => $pid,
        'managed_ingredients' => $managed,
        'attr_count' => count($merged),
        'dry' => $dry,
    ]);
    if (!$dry) {
        $res = $http->post($editUrl, encodePairs($postPairs));
        $ok = in_array($res['code'], [302, 303], true) || str_contains($res['body'], 'Attributes saved');
        $verify = verifyProduct($http, $pid);
        logAttr($logPath, [
            'product_id' => $pid,
            'step' => 'save_attributes',
            'http' => $res['code'],
            'ok' => $ok,
            'verify_standard' => $verify['standard_ok'],
            'costing_rows' => $verify['costing_rows'],
        ]);
        $results[$pid] = array_merge(['save_ok' => $ok], $verify, ['spec' => launchAttributeSpec($pid)]);
    }
    usleep(150000);
}

file_put_contents($auditPath, json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "Done. Log: $logPath\nVerify: $auditPath\n";