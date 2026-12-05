<?php

declare(strict_types=1);

/**
 * Rename raw materials (by stable code) to grocery-style customer labels on production.
 * Display name only — codes, rates, and recipe quantities unchanged.
 *
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS; optional VT_CONTENT_DRY=1
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';

$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_CONTENT_DRY') === '1';
$logPath = $root . '/storage/indore-audit-raw/customer-material-names-log-' . date('Y-m-d-His') . '.jsonl';

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

/** @var array<string, string> */
const CODE_CUSTOMER_NAMES = [
    'BHINDI' => 'Fresh bhindi (okra)',
    'TOMATO' => 'Fresh tomato',
    'ONION' => 'Fresh onion',
    'POTATO-ALOO' => 'Fresh potato',
    'GREEN-CHILLI-HARI-MIRCH' => 'Fresh green chilli',
    'GINGER-ADRAK' => 'Fresh ginger',
    'GARLIC-LAHSUN' => 'Fresh garlic',
    'BRINJAL-BAINGAN' => 'Fresh brinjal (eggplant)',
    'SMALL-BRINJAL' => 'Fresh small brinjal',
    'CAULIFLOWER-PHOOL-GOBHI' => 'Fresh cauliflower',
    'CABBAGE-PATTA-GOBHI' => 'Fresh cabbage',
    'ORANGE-CARROT' => 'Fresh carrot',
    'GREEN-PEAS-MATAR' => 'Green peas (shelled, costing)',
    'GREEN-PEAS-PODS-WHOLE' => 'Fresh shelled green peas',
    'GREEN-PEAS-WITH-PODS-WHOLE' => 'Fresh shelled green peas',
    'FRENCH-BEANS' => 'Fresh French beans',
    'LEMON' => 'Fresh lemon',
    'BOTTLE-GOURD-LAUKI' => 'Fresh bottle gourd (lauki)',
    'BITTER-GOURD-KARELA' => 'Fresh bitter gourd (karela)',
    'GREEN-CAPSICUM' => 'Fresh green capsicum',
    'RIDGE-GOURD-TURAI' => 'Fresh ridge gourd (turai)',
    'ROUND-GOURD-TINDA' => 'Fresh round gourd (tinda)',
    'CUCUMBER' => 'Fresh cucumber',
    'CUCUMBER-KHEERA' => 'Fresh cucumber',
    'PUMPKIN-KADDU' => 'Fresh pumpkin (kaddu)',
    'SPINACH-PALAK' => 'Fresh spinach (palak)',
    'FENUGREEK-LEAVES-METHI' => 'Fresh fenugreek leaves (methi)',
    'BEETROOT' => 'Fresh beetroot',
    'BEETROOT-CHUKANDAR' => 'Fresh beetroot',
    'CORIANDER-LEAVES-DHANIYA' => 'Fresh coriander leaves',
    'DRUMSTICK' => 'Fresh drumstick',
    'DRUMSTICK-SAHJAN' => 'Fresh drumstick',
    'CURRY-LEAVES-KADI-PATTA' => 'Fresh curry leaves',
    'MUSTARD-LEAVES-SARSON' => 'Fresh mustard greens (sarson)',
    'BATHUA' => 'Fresh bathua',
    'SPRING-ONION' => 'Fresh spring onion',
];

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

function scrapeMaterialEditFields(string $html): array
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

function saveMaterialCustomerName(ProdHttp $http, int $id, string $customerName, bool $dry): array
{
    $url = '/admin/pricing/edit.php?id=' . $id;
    $page = $http->get($url);
    if ($page['code'] !== 200) {
        return ['ok' => false, 'reason' => 'http_' . $page['code']];
    }
    $f = scrapeMaterialEditFields($page['body']);
    $before = $f['name'];
    if ($before === $customerName) {
        return ['ok' => true, 'skipped' => true, 'before' => $before];
    }
    if (!preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $csrf)) {
        return ['ok' => false, 'reason' => 'no_csrf'];
    }
    $post = [
        ['_csrf_token', $csrf[1]],
        ['id', (string) $id],
        ['name', $customerName],
        ['code', $f['code']],
        ['purchase_unit', $f['purchase_unit']],
        ['purchase_rate', $f['purchase_rate']],
        ['is_active', $f['is_active']],
    ];
    if ($dry) {
        return ['ok' => true, 'dry' => true, 'before' => $before, 'after' => $customerName];
    }
    $res = $http->post($url, encodePairs($post));
    $ok = str_contains($res['body'], 'Raw material saved') || in_array($res['code'], [302, 303], true);

    return ['ok' => $ok, 'before' => $before, 'after' => $customerName, 'http' => $res['code']];
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    runCustomerMaterialRenames();
}

function runCustomerMaterialRenames(): void
{
    global $email, $pass, $dry, $logPath;
    $http = new ProdHttp(rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/'));
    $http->login($email, $pass);
    $codeToId = scrapeMaterialIdByCode($http);

    $done = 0;
    foreach (CODE_CUSTOMER_NAMES as $code => $label) {
    $id = $codeToId[$code] ?? 0;
    if ($id <= 0) {
        file_put_contents($logPath, json_encode(['code' => $code, 'ok' => false, 'reason' => 'not_on_production']) . "\n", FILE_APPEND);
        continue;
    }
    $res = saveMaterialCustomerName($http, $id, $label, $dry);
    $res['code'] = $code;
    $res['material_id'] = $id;
    file_put_contents($logPath, json_encode($res, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
    echo " {$code} (#$id): " . ($res['ok'] ? 'ok' : 'fail') . "\n";
    if ($res['ok']) {
        ++$done;
    }
    usleep(120000);
    }

    echo "Renamed or skipped $done materials. Log: $logPath\n";
}