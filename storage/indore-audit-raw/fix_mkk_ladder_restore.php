<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
if ($email === '' || $pass === '') {
    exit(1);
}
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';

$http = new ProdHttp('https://veggietokri.com');
$http->login($email, $pass);
$pid = 54;
$editUrl = '/admin/products/edit.php?id=' . $pid;
$want = ['VT-RC-MKK-2S' => 59, 'VT-RC-MKK-4S' => 65];
$page = $http->get($editUrl . '#pricing');
$html = $page['body'];
$sids = [];
if (preg_match_all('/data-review-row="(\d+)"/', $html, $ids)) {
    foreach ($ids[1] as $sid) {
        $chunk = '';
        if (preg_match('#<tr class="at-pricing-review-row"[^>]*data-review-row="' . preg_quote($sid, '#') . '"[^>]*>.*?</tr>#is', $html, $m)) {
            $chunk = $m[0];
        }
        $sku = '';
        if (preg_match('#at-pricing-ident__sku[^>]*>([^<]+)#i', $chunk, $skm)) {
            $sku = strtoupper(trim($skm[1]));
        }
        $key = normSkuKey($sku);
        if ($key !== '' && isset($want[$key])) {
            $price = (int) $want[$key];
            $http->post($editUrl, encodePairs([
                ['id', (string) $pid],
                ['suggestion_id', (string) $sid],
                ['action', 'review_custom'],
                ['custom_price', (string) $price],
                ['_csrf_token', $http->csrf ?? ''],
            ]));
            $sids[] = (int) $sid;
            echo "custom $sku $price\n";
        }
    }
}
$publishIds = [];
if (preg_match_all('/data-review-row="(\d+)"/', $html, $allIds)) {
    $publishIds = array_map('intval', $allIds[1]);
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
    if (isset($want[$k])) {
        $v['price'] = (string) $want[$k];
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
echo "MKK ladder restored 59/65\n";