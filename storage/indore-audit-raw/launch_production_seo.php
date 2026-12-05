<?php

declare(strict_types=1);

/**
 * Save unique SEO meta for 40 launch products.
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS; optional VT_SEO_DRY=1
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_attributes_data.php';
require_once $root . '/storage/indore-audit-raw/launch_seo_data.php';
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';

$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_SEO_DRY') === '1';
$logPath = $root . '/storage/indore-audit-raw/launch-seo-log-' . date('Y-m-d-His') . '.jsonl';

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

$http = new ProdHttp(rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/'));
echo "Login...\n";
$http->login($email, $pass);

$pids = launchAttributeProductIds();
foreach ($pids as $pid) {
    $seo = launchSeoForProduct($pid);
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    $pairs = serializeForm($page['body']);
    $post = dropPrefix($pairs, ['variant_', 'attr_', 'pricing_', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'pack_']);
    $post = setPair($post, 'action', 'save_seo');
    $post = setPair($post, 'id', (string) $pid);
    $post = setPair($post, '_csrf_token', $http->csrf ?? '');
    $post = setPair($post, 'meta_title', $seo['meta_title']);
    $post = setPair($post, 'meta_description', $seo['meta_description']);
    if (!empty($seo['robots_index'])) {
        $post[] = ['robots_index', '1'];
    }
    logEvent($logPath, ['product_id' => $pid, 'title' => $seo['meta_title'], 'dry' => $dry]);
    if (!$dry) {
        $res = $http->post($editUrl, encodePairs($post));
        $ok = in_array($res['code'], [302, 303], true) || str_contains($res['body'], 'SEO');
        logEvent($logPath, ['product_id' => $pid, 'step' => 'save_seo', 'ok' => $ok, 'http' => $res['code']]);
        echo "PID $pid SEO " . ($ok ? 'ok' : 'fail') . "\n";
    }
    usleep(120000);
}

echo "Done. Log: $logPath\n";