<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';

function scrapeMaterialEditFieldsFix(string $html): array
{
    $fields = ['name' => '', 'code' => '', 'purchase_unit' => 'kg', 'purchase_rate' => '', 'is_active' => '1'];
    if (preg_match('/name="name"[^>]*value="([^"]*)"/', $html, $m)) {
        $fields['name'] = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    if (preg_match('/name="code"[^>]*value="([^"]*)"/', $html, $m)) {
        $fields['code'] = $m[1];
    }
    if (preg_match('/name="purchase_rate"[^>]*value="([^"]*)"/', $html, $m)) {
        $fields['purchase_rate'] = $m[1];
    }
    if (preg_match('/name="purchase_unit"[^>]*>\s*.*?<option[^>]*selected[^>]*value="([^"]*)"/s', $html, $m)) {
        $fields['purchase_unit'] = $m[1];
    }
    if (preg_match('/name="is_active"[^>]*checked/', $html)) {
        $fields['is_active'] = '1';
    }

    return $fields;
}

function postMaterialName(ProdHttp $http, int $id, string $newName): bool
{
    $url = '/admin/pricing/edit.php?id=' . $id;
    $page = $http->get($url);
    $f = scrapeMaterialEditFieldsFix($page['body']);
    if (!preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $csrf)) {
        return false;
    }
    $post = encodePairs([
        ['_csrf_token', $csrf[1]],
        ['id', (string) $id],
        ['name', $newName],
        ['code', $f['code']],
        ['purchase_unit', $f['purchase_unit']],
        ['purchase_rate', $f['purchase_rate']],
        ['is_active', $f['is_active']],
    ]);
    $res = $http->post($url, $post);

    return str_contains($res['body'], 'Raw material saved') || in_array($res['code'], [302, 303], true);
}

$http = new ProdHttp(rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/'));
$http->login(getenv('VT_ADMIN_EMAIL') ?: '', getenv('VT_ADMIN_PASS') ?: '');
echo postMaterialName($http, 23, 'Green peas (shelled, costing)') ? "23 ok\n" : "23 fail\n";
echo postMaterialName($http, 351, 'Fresh shelled green peas') ? "351 ok\n" : "351 fail\n";