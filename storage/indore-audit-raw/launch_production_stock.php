<?php

declare(strict_types=1);

/**
 * Set stock=100 on launch-matrix SKUs only (78 variants). Preserves other variant rows.
 *
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS; optional VT_STOCK_DRY=1
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_matrix_data.php';
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';

$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_STOCK_DRY') === '1';
$logPath = $root . '/storage/indore-audit-raw/launch-stock-log-' . date('Y-m-d-His') . '.jsonl';

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

/** @return array<string, true> */
function launchMatrixSkuSet(): array
{
    global $LAUNCH_SINGLES, $LAUNCH_RTC;
    $set = [];
    foreach ($LAUNCH_SINGLES as $s) {
        $set[normSkuKey($s['sku'])] = true;
    }
    foreach ($LAUNCH_RTC as $def) {
        foreach ($def['variants'] as $v) {
            $set[normSkuKey($v['sku'])] = true;
        }
    }

    return $set;
}

/** Published parents where placeholder-priced matrix SKUs should not be forced active. */
const STOCK_PLACEHOLDER_PRICE_MIN = 98.0;

$matrixSkus = launchMatrixSkuSet();
$pids = allLaunchProductIds();
$http = new ProdHttp(rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/'));
echo "Login...\n";
$http->login($email, $pass);

$updated = 0;
foreach ($pids as $pid) {
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    if ($page['code'] !== 200) {
        continue;
    }
    $pairs = serializeForm($page['body']);
    $rows = variantsFromPairs($pairs);
    $changed = false;
    foreach ($rows as &$r) {
        $key = normSkuKey((string) ($r['sku'] ?? ''));
        if ($key === '' || !isset($matrixSkus[$key])) {
            continue;
        }
        if ((int) ($r['stock'] ?? 0) !== 100) {
            $r['stock'] = '100';
            $changed = true;
        }
    }
    unset($r);
    if (!$changed) {
        continue;
    }
    ++$updated;
    $varPairs = applyVariantRowsToPairs(dropPrefix($pairs, ['pricing_present', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'variant_']), $rows);
    $varPairs = setPair($varPairs, 'action', 'save_variants');
    $varPairs = setPair($varPairs, 'id', (string) $pid);
    $varPairs = setPair($varPairs, '_csrf_token', $http->csrf ?? '');
    logEvent($logPath, ['product_id' => $pid, 'step' => 'stock_save', 'dry' => $dry]);
    if (!$dry) {
        $res = $http->post($editUrl, encodePairs($varPairs));
        $ok = in_array($res['code'], [302, 303], true) || str_contains($res['body'], 'Variants and stock saved');
        logEvent($logPath, ['product_id' => $pid, 'step' => 'stock_result', 'ok' => $ok, 'http' => $res['code']]);
        echo "PID $pid matrix stock -> 100 (" . ($ok ? 'ok' : 'check') . ")\n";
    }
    usleep(150000);
}

echo "Products with matrix stock updates: $updated\nLog: $logPath\n";