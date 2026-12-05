<?php
declare(strict_types=1);

$root = '/var/www/html/veggie_tokri';
$docs = $root . '/docs';
$export = json_decode(file_get_contents($root . '/storage/indore-audit-raw/catalogue-sheets.json'), true);
$breakdowns = json_decode(file_get_contents($root . '/storage/indore-audit-raw/cost-breakdowns-production.json'), true);
$rates = [];
$fh = fopen($root . '/storage/indore-audit-raw/production-rates-active.csv', 'r');
fgetcsv($fh);
while (($row = fgetcsv($fh)) !== false) {
    $rates[$row[0]] = ['name' => $row[1], 'unit' => $row[2], 'production' => (float) $row[3]];
}
fclose($fh);
$nameToCode = [];
foreach ($rates as $code => $r) {
    $nameToCode[strtolower($r['name'])] = $code;
}

const AUDIT_DATE = '2026-12-05';
const SHOP_LABOUR_PER_KG_PREPARED = 8.0; // VERIFIED_PRODUCTION cost settings — owner may override
const SHOP_DEFAULT_WASTAGE_PCT = 8.0;
const PRODUCTION_REGULAR_MARKUP_PCT = 45.0; // VERIFIED observation in review UI — not used in 25/30/35 scenarios

/** @return array<int, array<string,mixed>> */
function launchProductPlan(): array
{
    $pub = static fn (int $id, string $note = '') => ['id' => $id, 'action' => 'retain_published', 'note' => $note];
    $act = static fn (int $id, string $note = '') => ['id' => $id, 'action' => 'activate_draft', 'note' => $note];
    $new = static fn (string $key, string $name, string $cat, string $note) => [
        'id' => $key, 'action' => 'new_product', 'name' => $name, 'category' => $cat, 'note' => $note,
    ];

    return [
        $pub(5, 'Peeled potato priority'),
        $new('NEW-PEELED-ONION', 'Peeled Onion', 'Fresh & Chopped', 'Gap — no existing peeled-onion SKU'),
        $pub(3, 'Chopped onion'),
        $new('NEW-SLICED-ONION', 'Sliced Onion', 'Fresh & Chopped', 'Gap — no existing sliced-onion SKU'),
        $pub(12, 'Chopped tomato'),
        $pub(2, 'Garlic'),
        $pub(4, 'Ginger'),
        $new('NEW-GREEN-CHILLI', 'Peeled & Chopped Green Chilli', 'Fresh & Chopped', 'Gap — no existing chilli SKU'),
        $act(38, 'Coriander'),
        $act(47, 'Curry leaves'),
        $new('NEW-LEMON', 'Cleaned Lemon (Wedges)', 'Fresh & Chopped', 'Gap — no existing lemon SKU'),
        $act(23, 'Bhindi chopped'),
        $pub(1, 'Lauki'),
        $act(30, 'Cauliflower'),
        $pub(15, 'Cabbage'),
        $pub(13, 'Capsicum'),
        $act(29, 'French beans'),
        $pub(14, 'Carrot grated'),
        $act(24, 'Brinjal'),
        $act(27, 'Tinda'),
        $act(25, 'Ridge gourd'),
        $act(33, 'Pumpkin'),
        $act(22, 'Bitter gourd'),
        $pub(16, 'Green peas'),
        $act(36, 'Palak'),
        $act(37, 'Methi'),
        $new('NEW-SARSON', 'Cleaned Mustard Greens (Sarson)', 'Fresh & Chopped', 'Gap — no sarson SKU'),
        $new('NEW-BATHUA', 'Cleaned Bathua', 'Fresh & Chopped', 'Gap — no bathua SKU'),
        $act(45, 'Spring onion'),
        $act(9, 'Indori poha mix'),
        $pub(56, 'Bhindi masala kit'),
        $pub(6, 'Veg pulao — fix Smart Pricing recipe before promote'),
        $pub(8, 'Pav bhaji mix'),
        $pub(11, 'Daily sabzi / mix veg'),
        $act(55, 'Aloo gobi kit'),
        $new('NEW-ALOO-MATAR', 'Aloo Matar Preparation Kit', 'Ready-to-Cook Combos', 'Gap — no existing kit'),
        $new('NEW-GAJAR-MATAR', 'Gajar Matar Preparation Kit', 'Ready-to-Cook Combos', 'Gap — no existing kit'),
        $act(54, 'Khichdi mix'),
        $act(10, 'Upma mix'),
        $pub(20, 'Dal tadka — practical daily combo'),
    ];
}

/** product_id => primary material code */
function productMaterialMap(): array
{
    return [
        1 => 'ASH-GOURD-PETHA', 2 => 'GARLIC-LAHSUN', 3 => 'ONION', 4 => 'GINGER-ADRAK', 5 => 'POTATO-ALOO',
        12 => 'TOMATO', 13 => 'CAPSICUM', 14 => 'CARROT', 15 => 'CABBAGE-PATTA-GOBHI', 16 => 'GREEN-PEAS-MATAR',
        22 => 'BITTER-GOURD-KARELA', 23 => 'BHINDI', 24 => 'BRINJAL-BAINGAN', 25 => 'RIDGE-GOURD-TURAI',
        27 => 'ROUND-GOURD-TINDA', 29 => 'FRENCH-BEANS', 30 => 'CAULIFLOWER-PHOOL-GOBHI', 33 => 'PUMPKIN-KADDU',
        36 => 'SPINACH-PALAK', 37 => 'FENUGREEK-LEAVES-METHI', 38 => 'CORIANDER-LEAVES-DHANIYA', 45 => 'SPRING-ONION',
        47 => 'CURRY-LEAVES-KADI-PATTA',
        'NEW-PEELED-ONION' => 'ONION', 'NEW-SLICED-ONION' => 'ONION', 'NEW-GREEN-CHILLI' => 'GREEN-CHILLI-HARI-MIRCH',
        'NEW-LEMON' => 'LEMON', 'NEW-SARSON' => 'MUSTARD-LEAVES-SARSON', 'NEW-BATHUA' => 'BATHUA',
    ];
}

function wastageForMaterial(string $code): float
{
    $high = ['ONION', 'TOMATO', 'BHINDI', 'SPINACH-PALAK', 'FENUGREEK-LEAVES-METHI', 'CORIANDER-LEAVES-DHANIYA', 'MUSTARD-LEAVES-SARSON', 'BATHUA', 'CURRY-LEAVES-KADI-PATTA', 'GREEN-CHILLI-HARI-MIRCH'];
    if (in_array($code, $high, true)) {
        return match ($code) {
            'TOMATO' => 5.0,
            'BHINDI' => 15.0,
            'ONION' => 10.0,
            default => 12.0,
        };
    }
    return SHOP_DEFAULT_WASTAGE_PCT;
}

function bufferForCode(string $code): float
{
    $volatile = ['ONION', 'TOMATO', 'POTATO-ALOO', 'GINGER-ADRAK', 'GARLIC-LAHSUN', 'BHINDI', 'GREEN-PEAS-MATAR', 'GREEN-CHILLI-HARI-MIRCH'];
    return in_array($code, $volatile, true) ? 10.0 : 7.0;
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

function saleAtMargin(float $cost, float $marginPct): float
{
    return roundUp59($cost / (1.0 - $marginPct / 100.0));
}

function parsePackGrams(string $label): ?float
{
    $label = strtolower(trim($label));
    if (preg_match('/(\d+(?:\.\d+)?)\s*kg/', $label, $m)) {
        return (float) $m[1] * 1000;
    }
    if (preg_match('/(\d+(?:\.\d+)?)\s*g/', $label, $m)) {
        return (float) $m[1];
    }
    if (str_contains($label, '2-serving')) {
        return null;
    }
    if (str_contains($label, '4-serving')) {
        return null;
    }
    if (str_contains($label, '6-serving')) {
        return null;
    }
    return null;
}

function packagingCharge(?float $grams): float
{
    if ($grams === null) {
        return 10.0;
    }
    if ($grams <= 100) {
        return 5.0;
    }
    if ($grams <= 250) {
        return 6.0;
    }
    if ($grams <= 500) {
        return 8.0;
    }
    if ($grams <= 1000) {
        return 11.0;
    }
    if ($grams <= 2000) {
        return 16.0;
    }
    return 25.0;
}

function labourCharge(?float $grams): float
{
    if ($grams === null) {
        return 5.0;
    }
    return round(SHOP_LABOUR_PER_KG_PREPARED * ($grams / 1000.0), 2);
}

// Load catalogue
$prodRows = $export['Products'];
array_shift($prodRows);
$byId = [];
foreach ($prodRows as $p) {
    $byId[(int) $p[0]] = [
        'code' => $p[1],
        'name' => $p[2],
        'slug' => $p[3],
        'category' => $p[5],
        'status' => $p[6],
    ];
}
$varRows = $export['Variants'];
array_shift($varRows);
$varsByCode = [];
foreach ($varRows as $v) {
    $varsByCode[$v[0]][] = [
        'name' => $v[1],
        'sku' => $v[2],
        'price' => (float) $v[3],
        'sale' => (float) $v[4],
    ];
}

$plan = launchProductPlan();
$launchIds = [];
$launchProducts = [];
foreach ($plan as $entry) {
    if (is_int($entry['id'])) {
        $id = $entry['id'];
        $launchIds[$id] = true;
        $launchProducts[] = array_merge($byId[$id], [
            'export_product_id' => $id,
            'launch_action' => $entry['action'],
            'launch_note' => $entry['note'],
        ]);
    } else {
        $launchIds[$entry['id']] = true;
        $launchProducts[] = [
            'export_product_id' => $entry['id'],
            'name' => $entry['name'],
            'category' => $entry['category'],
            'status' => 'new',
            'launch_action' => $entry['action'],
            'launch_note' => $entry['note'],
            'code' => $entry['id'],
        ];
    }
}

$matMap = productMaterialMap();

/** pack decisions */
function launchVariantAction(int|string $pid, string $variantName, string $productName): array
{
  $g = parsePackGrams($variantName);
    $vn = strtolower($variantName);
    $isKit = str_contains($vn, 'serving');
    $leafy = preg_match('/(palak|methi|sarson|bathua|coriander|curry|spring onion|mint)/i', $productName);
    $aromatic = preg_match('/(garlic|ginger|chilli|lemon)/i', $productName);

    if (is_string($pid) && str_starts_with($pid, 'NEW-')) {
        if (str_contains($pid, 'KIT')) {
            return ['add_new', 'RTC kit standard 2-serving + 4-serving'];
        }
        if ($aromatic) {
            return ['add_new', 'Proposed 50g/100g/250g packs (add in admin)'];
        }
        if (str_contains($pid, 'SLICED') || str_contains($pid, 'PEELED-ONION')) {
            return ['add_new', 'Proposed 250g + 500g + 1kg'];
        }
        return ['add_new', 'Proposed packs per launch strategy'];
    }

    if ($isKit) {
        if (str_contains($vn, '6-serving')) {
            return ['keep_inactive', 'Optional family pack — defer to reduce SKU count'];
        }
        return ['retain_active', 'Standard RTC serving pack'];
    }

    if ($pid === 12) { // tomato
        if (in_array($vn, ['500g', '1kg', '250g'], true)) {
            return ['retain_active', 'Core tomato packs'];
        }
        return ['keep_inactive', 'Trim long-tail bulk tomato SKUs for launch'];
    }
    if ($pid === 3) { // chopped onion
        if (in_array($vn, ['250g', '500g'], true)) {
            return ['retain_active', 'Daily + small household'];
        }
        if ($vn === '100g') {
            return ['keep_inactive', 'Use 250g as small pack'];
        }
        return ['add_new', 'Recommend adding 1kg variant'];
    }
    if ($pid === 5) {
        if (in_array($vn, ['500g', '1kg'], true)) {
            return ['retain_active', 'Standard potato packs'];
        }
        return ['keep_inactive', 'Drop 200g for simpler launch matrix'];
    }
    if ($pid === 2 || $pid === 4) {
        if (in_array($vn, ['100g', '250g'], true)) {
            return ['retain_active', 'Small aromatic packs'];
        }
        return ['keep_inactive', '500g optional post-launch'];
    }
    if ($leafy || $pid === 47) {
        if ($g !== null && $g <= 500) {
            return ['retain_active', 'Leafy / herb small packs'];
        }
        return ['keep_inactive', 'Defer 1kg+ leafy packs'];
    }
    if ($g !== null) {
        if ($g === 500 || $g === 1000) {
            return ['retain_active', 'Standard daily veg pack'];
        }
        if ($g === 250) {
            return ['retain_active', 'Small / premium veg pack'];
        }
        return ['keep_inactive', 'Avoid extra pack ladder at launch'];
    }
    return ['retain_active', ''];
}

// CSV 1 — products
$productCsv = [];
foreach ($launchProducts as $p) {
    $productCsv[] = [
        $p['export_product_id'],
        $p['name'],
        $p['category'],
        $p['status'] ?? $byId[(int) $p['export_product_id']]['status'] ?? 'published',
        $p['launch_action'],
        $p['launch_action'] === 'retain_published' ? 'in_launch_assortment' : ($p['launch_action'] === 'activate_draft' ? 'publish_when_costing_ready' : 'create_then_publish'),
        $p['launch_note'],
    ];
}

$inactiveProducts = [];
foreach ($byId as $id => $p) {
    if (!isset($launchIds[$id])) {
        $inactiveProducts[] = [$id, $p['name'], $p['status'], 'exclude_from_launch_assortment', 'Keep in catalogue — do not delete'];
    }
}

// CSV 2 — variants
$variantCsv = [];
$launchVariantActive = 0;
$launchVariantInactive = 0;
$launchVariantAdd = 0;

foreach ($launchProducts as $p) {
    $pid = $p['export_product_id'];
    if (is_int($pid)) {
        $pcode = $byId[$pid]['code'];
        foreach ($varsByCode[$pcode] ?? [] as $v) {
            [$action, $note] = array_values(launchVariantAction($pid, $v['name'], $p['name']));
            if ($action === 'retain_active' || $action === 'activate_draft') {
                ++$launchVariantActive;
            } elseif ($action === 'keep_inactive') {
                ++$launchVariantInactive;
            } else {
                ++$launchVariantAdd;
            }
            $variantCsv[] = [
                $pid, $p['name'], $v['name'], $v['sku'], $byId[$pid]['status'],
                $action === 'activate_draft' ? 'retain_active' : $action,
                $v['sale'], $v['price'], $note,
            ];
        }
        [$a3, $n3] = launchVariantAction($pid, 'add 1kg', $p['name']);
        if ($pid === 3) {
            ++$launchVariantAdd;
            $variantCsv[] = [$pid, $p['name'], '1kg', '(proposed)', $byId[$pid]['status'], 'add_new', '', '', 'Add 1kg chopped onion for daily buyers'];
        }
    } else {
        // proposed variants for new products
        $packs = match (true) {
            str_contains($pid, 'CHILLI') => ['50g', '100g', '250g'],
            str_contains($pid, 'LEMON') => ['100g', '250g'],
            str_contains($pid, 'CURRY') => false,
            str_contains($pid, 'KIT') => ['2-serving pack', '4-serving pack'],
            str_contains($pid, 'ONION') => ['250g', '500g', '1kg'],
            str_contains($pid, 'SARSON') || str_contains($pid, 'BATHUA') => ['250g', '500g'],
            default => ['250g', '500g', '1kg'],
        };
        if ($packs === false) {
            $packs = ['250g', '500g'];
        }
        foreach ($packs as $pack) {
            ++$launchVariantAdd;
            $variantCsv[] = [$pid, $p['name'], $pack, '(proposed)', 'new', 'add_new', '', '', 'Create with product'];
        }
    }
}

// Verified breakdown lookup
$verified = [];
foreach ($breakdowns['variants'] as $bv) {
    $key = strtolower($bv['product'] . '|' . $bv['variant']);
    $verified[$key] = $bv;
}

// CSV 3 — raw materials (launch only)
$neededCodes = [];
foreach ($matMap as $pid => $code) {
    if (!isset($rates[$code])) {
        $code = strtoupper(str_replace('-', '-', $code));
    }
    $neededCodes[$code] = true;
}
// RTC multi-ingredient estimates
$kitMaterials = [
    'ONION', 'TOMATO', 'POTATO-ALOO', 'CARROT', 'GREEN-PEAS-MATAR', 'CAULIFLOWER', 'CAPSICUM', 'CABBAGE-PATTA-GOBHI',
    'GARLIC-LAHSUN', 'GINGER-ADRAK', 'BHINDI', 'GHEE', 'CUMIN-JEERA', 'CORIANDER-DHANIA',
];
foreach ($kitMaterials as $c) {
    $neededCodes[$c] = true;
}

$materialProducts = [];
foreach ($launchProducts as $p) {
    $pid = $p['export_product_id'];
    $code = $matMap[$pid] ?? null;
    if ($code) {
        $materialProducts[$code][] = $p['name'];
    }
}
foreach ([6, 8, 9, 10, 11, 20, 54, 55, 56, 'NEW-ALOO-MATAR', 'NEW-GAJAR-MATAR'] as $kitId) {
    foreach (['ONION', 'TOMATO', 'POTATO-ALOO', 'CARROT', 'GREEN-PEAS-MATAR', 'CAULIFLOWER', 'BHINDI', 'CAPSICUM'] as $c) {
        $name = is_int($kitId) ? ($byId[$kitId]['name'] ?? '') : 'Kit';
        if ($name) {
            $materialProducts[$c][] = $name;
        }
    }
}
foreach ($materialProducts as $c => $list) {
    $materialProducts[$c] = array_values(array_unique($list));
}

$rmCsv = [];
foreach (array_keys($neededCodes) as $code) {
    if (!isset($rates[$code])) {
        $rmCsv[] = [$code, $code, 'kg', '', 'NOT_IN_PRODUCTION_EXPORT', 'REQUIRES_SUPPLIER_QUOTATION', '7', '', implode('; ', $materialProducts[$code] ?? []), 'Create raw material master row if missing'];
        continue;
    }
    $r = $rates[$code];
    $buf = bufferForCode($code);
    $protected = $r['production'] + $buf;
    $needsQuote = in_array($code, ['ONION', 'TOMATO', 'POTATO-ALOO', 'GINGER-ADRAK', 'GARLIC-LAHSUN', 'BHINDI', 'GREEN-PEAS-MATAR', 'GREEN-CHILLI-HARI-MIRCH', 'LEMON', 'MUSTARD-LEAVES-SARSON', 'BATHUA'], true);
    $rmCsv[] = [
        $r['name'],
        $code,
        $r['unit'],
        number_format($r['production'], 2, '.', ''),
        'NOT_VERIFIED_DEC_2026 — do not use stale mandi data',
        $needsQuote ? 'YES — current supplier quotation required before changing production rate' : 'YES — confirm at launch',
        number_format($buf, 2, '.', ''),
        number_format($protected, 2, '.', ''),
        implode('; ', array_slice($materialProducts[$code] ?? [], 0, 12)),
        'Protected rate = production reference + buffer until supplier rate approved (not mandi-downgrade)',
    ];
}

// CSV 4 — recipes
$recipeCsv = [];
$recipesNeedingConfig = 0;

$kitRecipeTemplates = [
    6 => [['Tomato', 40], ['Carrot', 30], ['Beans', 30], ['Peas', 25], ['Capsicum', 25]], // per 200g pack ESTIMATE
    8 => [['Potato', 120], ['Tomato', 60], ['Capsicum', 40], ['Peas', 30], ['Cauliflower', 30]],
    9 => [['Onion', 40], ['Tomato', 20], ['Peas', 15], ['Potato', 15]],
    10 => [['Onion', 30], ['Carrot', 25], ['Beans', 20], ['Peas', 15]],
    11 => [['Potato', 50], ['Carrot', 40], ['Beans', 35], ['Cauliflower', 35]],
    20 => [['Tomato', 40], ['Onion', 35], ['Garlic', 5], ['Ginger', 5]],
    54 => [['Rice', 0], ['Moong Dal', 0]], // placeholder — veg only kits
    55 => [['Potato', 80], ['Cauliflower', 70], ['Onion', 30], ['Tomato', 25]],
    56 => [['Bhindi', 300]], // verified 2-serving
    'NEW-ALOO-MATAR' => [['Potato', 90], ['Peas', 60], ['Onion', 25], ['Tomato', 20]],
    'NEW-GAJAR-MATAR' => [['Carrot', 80], ['Peas', 60], ['Onion', 20]],
];

foreach ($launchProducts as $p) {
    $pid = $p['export_product_id'];
    $pname = $p['name'];
    if (is_int($pid) && isset($matMap[$pid])) {
        $code = $matMap[$pid];
        $w = wastageForMaterial($code);
        $recipeCsv[] = [
            $pid, $pname, '(base recipe)', $rates[$code]['name'] ?? $code,
            'usable=net pack weight', $w . '%', 'ESTIMATE_SINGLE_INGREDIENT', 'Owner approve yield/wastage per SKU',
        ];
        ++$recipesNeedingConfig;
        continue;
    }
    if (isset($kitRecipeTemplates[$pid])) {
        foreach ($kitRecipeTemplates[$pid] as $ing) {
            if ($ing[1] <= 0) {
                continue;
            }
            $recipeCsv[] = [$pid, $pname, '2-serving / 200g class', $ing[0], $ing[1] . 'g usable', '8-15%', 'ESTIMATE_RTC', 'Define exact grams per variant in admin'];
        }
        ++$recipesNeedingConfig;
        continue;
    }
    if (is_string($pid)) {
        if (isset($kitRecipeTemplates[$pid])) {
            foreach ($kitRecipeTemplates[$pid] as $ing) {
                $recipeCsv[] = [$pid, $pname, '2-serving pack', $ing[0], $ing[1] . 'g usable', '8-15%', 'ESTIMATE_RTC', 'New product recipe'];
            }
        } elseif (isset($matMap[$pid])) {
            $code = $matMap[$pid];
            $recipeCsv[] = [$pid, $pname, '(base)', $code, 'per pack size', (string) wastageForMaterial($code) . '%', 'ESTIMATE_NEW_PRODUCT', ''];
        }
        ++$recipesNeedingConfig;
    }
}

// Mark verified
foreach ($breakdowns['variants'] as $bv) {
    $recipeCsv[] = [
        56, $bv['product'], $bv['variant'], json_encode($bv['materials']),
        'VERIFIED_PRODUCTION', '', 'VERIFIED_PRODUCTION', 'From Review Prices ' . $breakdowns['collection_date'],
    ];
}
$recipeCsv[] = [12, 'Chopped Tomato', 'all packs', 'Tomato', 'VERIFIED_PRODUCTION per variant', '5%', 'VERIFIED_PRODUCTION', 'Review Prices Dec 2025 scrape — recalculate after rate approval'];

// CSV 5 — pricing approval
$pricingCsv = [];
foreach ($variantCsv as $row) {
    if (!in_array($row[5], ['retain_active', 'add_new'], true)) {
        continue;
    }
    $pid = $row[0];
    $pname = $row[1];
    $vname = $row[2];
    $grams = parsePackGrams($vname);
    $key = strtolower($pname . '|' . $vname);
    if (isset($verified[$key])) {
        $bv = $verified[$key];
        $cost = (float) $bv['total_cost_inr'];
        $source = 'VERIFIED_PRODUCTION';
        $notes = 'Uses current production material rates in admin';
    } elseif (isset($matMap[$pid]) && $grams) {
        $code = $matMap[$pid];
        $prodRate = $rates[$code]['production'] ?? 0;
        $w = wastageForMaterial($code);
        $purchased = $grams / (1 - $w / 100);
        $protected = $prodRate + bufferForCode($code);
        $rm = ($purchased / 1000) * $protected;
        $lab = labourCharge($grams);
        $pack = packagingCharge($grams);
        $cost = round($rm + $lab + $pack, 2);
        $source = 'ESTIMATE — production rate + buffer; labour ₹8/kg prepared; packaging from shop defaults';
        $notes = 'OWNER_APPROVAL_REQUIRED';
    } elseif (str_contains(strtolower($pname), 'kit') || str_contains(strtolower($pname), 'mix')) {
        $cost = 35.0;
        $source = 'ESTIMATE_RTC_PLACEHOLDER';
        $notes = 'Complete recipe before trusting cost';
    } else {
        $cost = 0;
        $source = 'NOT_COMPUTED';
        $notes = '';
    }
    $pricingCsv[] = [
        $pid, $pname, $vname, $row[5], number_format($cost, 2, '.', ''), $source,
        saleAtMargin($cost, 25), saleAtMargin($cost, 30), saleAtMargin($cost, 35),
        'Regular list price uses production ' . PRODUCTION_REGULAR_MARKUP_PCT . '% markup policy when publishing — separate from these margin scenarios',
        $notes,
    ];
}

writeCsv("$docs/INDORE_FINAL_LAUNCH_PRODUCTS.csv",
    ['export_product_id', 'product_name', 'category', 'current_status', 'launch_action', 'launch_status_recommendation', 'notes'],
    $productCsv);

// Append non-launch section marker
$fh = fopen("$docs/INDORE_FINAL_LAUNCH_PRODUCTS.csv", 'a');
fputcsv($fh, []);
fputcsv($fh, ['--- CATALOGUE PRODUCTS NOT IN LAUNCH ASSORTMENT (59 total products) ---']);
fputcsv($fh, ['export_product_id', 'product_name', 'current_status', 'recommendation', 'notes']);
foreach ($inactiveProducts as $r) {
    fputcsv($fh, $r);
}
fclose($fh);

writeCsv("$docs/INDORE_FINAL_LAUNCH_VARIANTS.csv",
    ['export_product_id', 'product_name', 'variant_name', 'sku', 'product_status', 'launch_variant_action', 'current_sale_inr', 'current_regular_inr', 'pack_strategy_notes'],
    $variantCsv);

writeCsv("$docs/INDORE_LAUNCH_REQUIRED_RAW_MATERIALS.csv",
    ['raw_material_name', 'raw_material_code', 'unit', 'current_production_rate_inr', 'verified_market_reference_dec_2026', 'supplier_purchase_confirmation_required', 'recommended_15day_buffer_inr', 'proposed_protected_costing_rate_inr', 'launch_products_using', 'notes'],
    $rmCsv);

writeCsv("$docs/INDORE_LAUNCH_RECIPE_CONFIGURATION.csv",
    ['export_product_id', 'product_name', 'variant_or_scope', 'ingredient', 'quantity_spec', 'wastage_guidance', 'configuration_status', 'owner_action'],
    $recipeCsv);

writeCsv("$docs/INDORE_LAUNCH_PRICING_APPROVAL.csv",
    ['export_product_id', 'product_name', 'variant_name', 'launch_variant_action', 'estimated_total_cost_inr', 'cost_basis', 'sale_at_25pct_margin', 'sale_at_30pct_margin', 'sale_at_35pct_margin', 'regular_price_policy_note', 'owner_approval_notes'],
    $pricingCsv);

$summary = [
    'audit_date_ist' => AUDIT_DATE,
    'launch_products' => count($launchProducts),
    'existing_retain_published' => count(array_filter($plan, fn ($e) => $e['action'] === 'retain_published')),
    'existing_activate_draft' => count(array_filter($plan, fn ($e) => $e['action'] === 'activate_draft')),
    'new_products_required' => count(array_filter($plan, fn ($e) => $e['action'] === 'new_product')),
    'catalogue_products_not_in_launch' => count($inactiveProducts),
    'launch_variants_retain_active' => $launchVariantActive,
    'launch_variants_keep_inactive_within_launch_products' => $launchVariantInactive,
    'launch_variants_to_add' => $launchVariantAdd,
    'final_sellable_launch_variants_estimate' => $launchVariantActive + $launchVariantAdd,
    'launch_raw_materials' => count($rmCsv),
    'launch_products_needing_full_recipe_configuration' => max(0, count($launchProducts) - 2),
    'verified_cost_variant_rows' => count($breakdowns['variants']),
];

file_put_contents("$docs/INDORE_FINAL_LAUNCH_SUMMARY.json", json_encode($summary, JSON_PRETTY_PRINT));
echo json_encode($summary, JSON_PRETTY_PRINT) . "\n";

function writeCsv(string $path, array $header, array $rows): void
{
    $fh = fopen($path, 'w');
    fputcsv($fh, $header);
    foreach ($rows as $row) {
        fputcsv($fh, $row);
    }
    fclose($fh);
}