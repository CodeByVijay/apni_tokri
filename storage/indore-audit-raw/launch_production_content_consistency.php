<?php

declare(strict_types=1);

/**
 * Customer-facing copy only — PIDs 54, 56, 57 (owner-confirmed physical packs, 2026-12-05).
 * Does not touch pricing, recipes, variants, stock, or slugs.
 *
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS; optional VT_CONTENT_DRY=1
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_production_configure.php';
require_once $root . '/storage/indore-audit-raw/launch_attributes_data.php';

$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
$dry = getenv('VT_CONTENT_DRY') === '1';
$logPath = $root . '/storage/indore-audit-raw/content-consistency-log-' . date('Y-m-d-His') . '.jsonl';

if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

/** @var array<int, array<string, string>> */
$OWNER_COPY = [
    54 => [
        'short_description' => 'Vegetable prep kit for masala khichdi — potato, green peas, carrot and onion only.',
        'description' => "Masala khichdi vegetable preparation kit from Veggie Tokri.\n\n"
            . "This pack contains only mixed-cut fresh potato, green peas, carrot and onion. "
            . "Rice, moong dal, spices, oil and salt are not included — you add rice, dal and masala while cooking at home.\n\n"
            . "Keep refrigerated and follow the use-by date printed on the pack.",
        'ingredients' => 'Fresh potato, fresh green peas, fresh carrot, fresh onion (vegetable preparation mix only)',
        'preparation' => 'Use vegetables while cooking masala khichdi; add rice, moong dal and spices separately at home.',
        'meta_title' => 'Masala Khichdi Vegetable Kit Online in Indore | Veggie Tokri',
        'meta_description' => 'Masala khichdi vegetable prep kit in Indore. Potato, peas, carrot and onion only — rice, dal and spices not included.',
    ],
    56 => [
        'short_description' => 'Fresh bhindi (okra) only — cleaned, chopped and kept dry after washing.',
        'description' => "Prepare homemade bhindi masala with less kitchen prep. Veggie Tokri Bhindi Masala Kit contains only fresh bhindi, cleaned and chopped. Bhindi is kept dry after washing before packing.\n\n"
            . "Onion, tomato, green chilli, coriander, oil and masala are not included.\n\n"
            . "Keep refrigerated and follow the use-by date printed on the pack.",
        'ingredients' => 'Bhindi (okra) only',
        'preparation' => 'Cook with your own onion, tomato, spices and oil at home.',
        'meta_title' => 'Bhindi Masala Kit in Indore | Veggie Tokri',
        'meta_description' => 'Bhindi masala preparation kit in Indore. Pack contains prepared bhindi only — add aromatics and masala while cooking.',
    ],
    57 => [
        'short_description' => 'Hollowed green capsicum with potato and onion stuffing vegetables. Not pre-stuffed.',
        'description' => "Kit for homemade stuffed capsicum (bharwa shimla mirch). Hollowed whole green capsicum is packed with separate stuffing vegetables: potato and onion. Capsicum is not pre-stuffed.\n\n"
            . "Cook with your preferred spices and oil at home. Green chilli, coriander, ginger, masala mixes and oil are not included.\n\n"
            . "Keep refrigerated and follow the use-by date printed on the pack.",
        'ingredients' => 'Green capsicum, potato and onion',
        'preparation' => 'Stuff hollowed capsicum with the potato-onion mix; cook with your preferred masala at home.',
        'meta_title' => 'Bharwa Shimla Mirch Kit Online in Indore | Veggie Tokri',
        'meta_description' => 'Bharwa shimla mirch prep kit in Indore. Hollowed capsicum with potato and onion stuffing veg — not pre-stuffed.',
    ],
];

function logContent(string $path, array $row): void
{
    $row['ts'] = date('c');
    file_put_contents($path, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

/** @return list<array{label:string,value:string}> */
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
function mergeContentAttributes(int $pid, array $existing, array $copy): array
{
    $skip = ['Ingredients', 'Main Ingredients', 'Preparation'];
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

    $spec = launchAttributeSpec($pid);
    $merged = [
        ['label' => 'Ingredients', 'value' => $copy['ingredients']],
        ['label' => 'Net Weight', 'value' => LAUNCH_ATTR_NET_WEIGHT],
        ['label' => 'Cutting Style', 'value' => $spec['cutting_style']],
        ['label' => 'Storage', 'value' => LAUNCH_ATTR_STORAGE],
        ['label' => 'Preparation', 'value' => $copy['preparation']],
        ['label' => 'Shelf Life', 'value' => $spec['shelf_life']],
        ['label' => 'Allergens', 'value' => LAUNCH_ATTR_ALLERGENS],
    ];
    foreach ($extras as $key => $val) {
        if (in_array($key, ['Net Weight', 'Cutting Style', 'Storage', 'Shelf Life', 'Allergens'], true)) {
            continue;
        }
        $merged[] = ['label' => $key, 'value' => $val];
    }

    return $merged;
}

function saveGeneral(ProdHttp $http, int $pid, array $copy, bool $dry): bool
{
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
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

function saveAttributesContent(ProdHttp $http, int $pid, array $copy, bool $dry): bool
{
    $editUrl = '/admin/products/edit.php?id=' . $pid;
    $page = $http->get($editUrl);
    $pairs = serializeForm($page['body']);
    $merged = mergeContentAttributes($pid, attributesFromPairsLocal($pairs), $copy);
    $post = dropPrefix($pairs, ['attr_label', 'attr_value', 'variant_', 'pricing_', 'vcost', 'ing_', 'simple_', 'cost_', 'pr_', 'pack_']);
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

function saveSeoContent(ProdHttp $http, int $pid, array $copy, bool $dry): bool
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

$http = new ProdHttp(rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/'));
$http->login($email, $pass);

foreach ($OWNER_COPY as $pid => $copy) {
    echo "PID $pid content...\n";
    $g = saveGeneral($http, $pid, $copy, $dry);
    $a = saveAttributesContent($http, $pid, $copy, $dry);
    $s = saveSeoContent($http, $pid, $copy, $dry);
    logContent($logPath, ['product_id' => $pid, 'save_general' => $g, 'save_attributes' => $a, 'save_seo' => $s, 'dry' => $dry]);
    usleep(200000);
}

echo "Done. Log: $logPath\n";