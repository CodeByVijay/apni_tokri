<?php
declare(strict_types=1);

/**
 * Launch costing model — uses verified production purchase rates + approved recipes.
 * Does not connect to DB. Outputs docs CSVs for owner approval.
 *
 * php storage/indore-audit-raw/compute_launch_costing.php
 */

$root = dirname(__DIR__, 2);
$ratesFile = $root . '/storage/indore-audit-raw/purchase-rates-after-batch2-2026-12-05_verified-via-live-export.csv';
$recipeFile = $root . '/docs/INDORE_LAUNCH_RECIPE_CONFIGURATION_FINAL.csv';
$outCost = $root . '/docs/INDORE_LAUNCH_FINAL_COSTING.csv';
$outPrice = $root . '/docs/INDORE_LAUNCH_FINAL_PRICE_APPROVAL.csv';

function loadRates(string $path): array
{
    $map = [];
    $fh = fopen($path, 'r');
    fgetcsv($fh);
    while (($r = fgetcsv($fh)) !== false) {
        $map[$r[0]] = (float) $r[3];
    }
    fclose($fh);

    return $map;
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

function packGrams(string $name): ?float
{
    if (preg_match('/(\d+(?:\.\d+)?)\s*(kg|g)\b/i', $name, $m)) {
        $v = (float) $m[1];

        return strcasecmp($m[2], 'kg') === 0 ? $v * 1000 : $v;
    }
    if (preg_match('/(\d+)\s*-?\s*serving/i', $name, $m)) {
        return null; // RTC serving — use finished_g on variant def
    }

    return null;
}

function packagingCharge(float $finishedG, bool $isRtc): float
{
    // Global pack defaults (₹ per packet). Gaps flagged in report for 25g/50g.
    if ($finishedG <= 25) {
        return 5.0; // gap — nearest small pack
    }
    if ($finishedG <= 50) {
        return 5.0; // gap
    }
    if ($finishedG <= 100) {
        return 5.0;
    }
    if ($finishedG <= 250) {
        return 6.0;
    }
    if ($finishedG <= 500) {
        return 8.0;
    }
    if ($finishedG <= 1000) {
        return 11.0;
    }

    return $isRtc ? 10.0 : 11.0; // RTC combo default when serving-sized
}

function labourCost(float $finishedKg, bool $rtcPacket, float $rtcLabour = 5.0): float
{
    if ($rtcPacket) {
        return $rtcLabour;
    }

    return 8.0 * $finishedKg;
}

function ingCost(float $usableG, float $wastagePct, float $ratePerKg): float
{
    $usableKg = $usableG / 1000.0;
    $purchasedKg = $usableKg / (1.0 - $wastagePct / 100.0);

    return $purchasedKg * $ratePerKg;
}

$rates = loadRates($ratesFile);
$idToCode = [
    1 => 'BHINDI', 2 => 'TOMATO', 3 => 'ONION', 4 => 'POTATO-ALOO', 9 => 'GREEN-CHILLI-HARI-MIRCH',
    11 => 'GINGER-ADRAK', 12 => 'GARLIC-LAHSUN', 15 => 'BRINJAL-BAINGAN', 18 => 'CAULIFLOWER-PHOOL-GOBHI',
    19 => 'CABBAGE-PATTA-GOBHI', 22 => 'ORANGE-CARROT', 23 => 'GREEN-PEAS-MATAR', 24 => 'FRENCH-BEANS',
    26 => 'LEMON', 32 => 'BOTTLE-GOURD-LAUKI', 35 => 'BITTER-GOURD-KARELA', 37 => 'GREEN-CAPSICUM',
    38 => 'RIDGE-GOURD-TURAI', 44 => 'ROUND-GOURD-TINDA', 47 => 'PUMPKIN-KADDU', 51 => 'SPINACH-PALAK',
    57 => 'FENUGREEK-LEAVES-METHI', 60 => 'CORIANDER-LEAVES-DHANIYA', 66 => 'CURRY-LEAVES-KADI-PATTA',
    69 => 'MUSTARD-LEAVES-SARSON', 72 => 'BATHUA', 73 => 'SPRING-ONION',
];

/** @var list<array<string,mixed>> */
$launchVariants = [
    // Affordable daily 500g + 1kg
    ['pid' => 5, 'product' => 'Peeled & Diced Potato', 'variant' => '500g', 'sku' => 'VT-FC-PDP-500', 'g' => 500, 'single' => 4, 'w' => 8],
    ['pid' => 5, 'product' => 'Peeled & Diced Potato', 'variant' => '1kg', 'sku' => 'VT-FC-PDP-1000', 'g' => 1000, 'single' => 4, 'w' => 8],
    ['pid' => 3, 'product' => 'Chopped Onion', 'variant' => '500g', 'sku' => 'VT-FC-CO-500', 'g' => 500, 'single' => 3, 'w' => 10],
    ['pid' => 3, 'product' => 'Chopped Onion', 'variant' => '1kg', 'sku' => 'VT-FC-CO-1000', 'g' => 1000, 'single' => 3, 'w' => 10],
    ['pid' => 'NEW-PEELED-ONION', 'product' => 'Peeled Onion', 'variant' => '500g', 'sku' => 'VT-FC-PON-500', 'g' => 500, 'single' => 3, 'w' => 10],
    ['pid' => 'NEW-PEELED-ONION', 'product' => 'Peeled Onion', 'variant' => '1kg', 'sku' => 'VT-FC-PON-1000', 'g' => 1000, 'single' => 3, 'w' => 10],
    ['pid' => 'NEW-SLICED-ONION', 'product' => 'Sliced Onion', 'variant' => '500g', 'sku' => 'VT-FC-SON-500', 'g' => 500, 'single' => 3, 'w' => 10],
    ['pid' => 'NEW-SLICED-ONION', 'product' => 'Sliced Onion', 'variant' => '1kg', 'sku' => 'VT-FC-SON-1000', 'g' => 1000, 'single' => 3, 'w' => 10],
    ['pid' => 12, 'product' => 'Chopped Tomato', 'variant' => '500g', 'sku' => 'VT-FC-CT-500', 'g' => 500, 'single' => 2, 'w' => 5],
    ['pid' => 12, 'product' => 'Chopped Tomato', 'variant' => '1kg', 'sku' => 'VT-FC-CT-1000', 'g' => 1000, 'single' => 2, 'w' => 5],
    ['pid' => 15, 'product' => 'Shredded Cabbage', 'variant' => '500g', 'sku' => 'VT-FC-SC-500', 'g' => 500, 'single' => 19, 'w' => 8],
    ['pid' => 15, 'product' => 'Shredded Cabbage', 'variant' => '1kg', 'sku' => 'VT-FC-SC-1000', 'g' => 1000, 'single' => 19, 'w' => 8],
    ['pid' => 14, 'product' => 'Grated Carrot', 'variant' => '500g', 'sku' => 'VT-FC-GC-500', 'g' => 500, 'single' => 22, 'w' => 8],
    ['pid' => 14, 'product' => 'Grated Carrot', 'variant' => '1kg', 'sku' => 'VT-FC-GC-1000', 'g' => 1000, 'single' => 22, 'w' => 8],
    ['pid' => 16, 'product' => 'Fresh Shelled Green Peas', 'variant' => '500g', 'sku' => 'VT-FC-SGP-500', 'g' => 500, 'single' => 23, 'w' => 8],
    ['pid' => 16, 'product' => 'Fresh Shelled Green Peas', 'variant' => '1kg', 'sku' => 'VT-FC-SGP-1000', 'g' => 1000, 'single' => 23, 'w' => 8],
    ['pid' => 1, 'product' => 'Cut Lauki (Bottle Gourd)', 'variant' => '500g', 'sku' => 'VT-FC-LK-500', 'g' => 500, 'single' => 32, 'w' => 8],
    ['pid' => 1, 'product' => 'Cut Lauki (Bottle Gourd)', 'variant' => '1kg', 'sku' => 'VT-FC-LK-1000', 'g' => 1000, 'single' => 32, 'w' => 8],
    ['pid' => 33, 'product' => 'Diced Pumpkin (Kaddu)', 'variant' => '500g', 'sku' => 'VT-FC-KD-500', 'g' => 500, 'single' => 47, 'w' => 8],
    ['pid' => 33, 'product' => 'Diced Pumpkin (Kaddu)', 'variant' => '1kg', 'sku' => 'VT-FC-KD-1000', 'g' => 1000, 'single' => 47, 'w' => 8],
    // Expensive 250 + 500
    ['pid' => 13, 'product' => 'Chopped Capsicum', 'variant' => '250g', 'sku' => 'VT-FC-CC-250', 'g' => 250, 'single' => 37, 'w' => 8],
    ['pid' => 13, 'product' => 'Chopped Capsicum', 'variant' => '500g', 'sku' => 'VT-FC-CC-500', 'g' => 500, 'single' => 37, 'w' => 8],
    ['pid' => 29, 'product' => 'Chopped French Beans', 'variant' => '250g', 'sku' => 'VT-FC-FB-250', 'g' => 250, 'single' => 24, 'w' => 8],
    ['pid' => 29, 'product' => 'Chopped French Beans', 'variant' => '500g', 'sku' => 'VT-FC-FB-500', 'g' => 500, 'single' => 24, 'w' => 8],
    ['pid' => 30, 'product' => 'Cauliflower Florets', 'variant' => '250g', 'sku' => 'VT-FC-CF-250', 'g' => 250, 'single' => 18, 'w' => 8],
    ['pid' => 30, 'product' => 'Cauliflower Florets', 'variant' => '500g', 'sku' => 'VT-FC-CF-500', 'g' => 500, 'single' => 18, 'w' => 8],
    ['pid' => 24, 'product' => 'Diced Brinjal (Baingan)', 'variant' => '250g', 'sku' => 'VT-FC-DB-250', 'g' => 250, 'single' => 15, 'w' => 8],
    ['pid' => 24, 'product' => 'Diced Brinjal (Baingan)', 'variant' => '500g', 'sku' => 'VT-FC-DB-500', 'g' => 500, 'single' => 15, 'w' => 8],
    ['pid' => 25, 'product' => 'Chopped Ridge Gourd (Turai)', 'variant' => '250g', 'sku' => 'VT-FC-RG-250', 'g' => 250, 'single' => 38, 'w' => 8],
    ['pid' => 25, 'product' => 'Chopped Ridge Gourd (Turai)', 'variant' => '500g', 'sku' => 'VT-FC-RG-500', 'g' => 500, 'single' => 38, 'w' => 8],
    ['pid' => 27, 'product' => 'Chopped Tinda', 'variant' => '250g', 'sku' => 'VT-FC-TD-250', 'g' => 250, 'single' => 44, 'w' => 8],
    ['pid' => 27, 'product' => 'Chopped Tinda', 'variant' => '500g', 'sku' => 'VT-FC-TD-500', 'g' => 500, 'single' => 44, 'w' => 8],
    ['pid' => 22, 'product' => 'Chopped Bitter Gourd (Karela)', 'variant' => '250g', 'sku' => 'VT-FC-BG-250', 'g' => 250, 'single' => 35, 'w' => 8],
    ['pid' => 22, 'product' => 'Chopped Bitter Gourd (Karela)', 'variant' => '500g', 'sku' => 'VT-FC-BG-500', 'g' => 500, 'single' => 35, 'w' => 8],
    ['pid' => 23, 'product' => 'Chopped Okra (Bhindi)', 'variant' => '250g', 'sku' => 'VT-FC-OK-250', 'g' => 250, 'single' => 1, 'w' => 15],
    ['pid' => 23, 'product' => 'Chopped Okra (Bhindi)', 'variant' => '500g', 'sku' => 'VT-FC-OK-500', 'g' => 500, 'single' => 1, 'w' => 15],
    // Leafy 250 + 500
    ['pid' => 36, 'product' => 'Cleaned Spinach (Palak)', 'variant' => '250g', 'sku' => 'VT-FC-PL-250', 'g' => 250, 'single' => 51, 'w' => 12],
    ['pid' => 36, 'product' => 'Cleaned Spinach (Palak)', 'variant' => '500g', 'sku' => 'VT-FC-PL-500', 'g' => 500, 'single' => 51, 'w' => 12],
    ['pid' => 37, 'product' => 'Cleaned Fenugreek Leaves (Methi)', 'variant' => '250g', 'sku' => 'VT-FC-MT-250', 'g' => 250, 'single' => 57, 'w' => 12],
    ['pid' => 37, 'product' => 'Cleaned Fenugreek Leaves (Methi)', 'variant' => '500g', 'sku' => 'VT-FC-MT-500', 'g' => 500, 'single' => 57, 'w' => 12],
    ['pid' => 'NEW-SARSON', 'product' => 'Cleaned Mustard Greens (Sarson)', 'variant' => '250g', 'sku' => 'VT-FC-SR-250', 'g' => 250, 'single' => 69, 'w' => 12],
    ['pid' => 'NEW-SARSON', 'product' => 'Cleaned Mustard Greens (Sarson)', 'variant' => '500g', 'sku' => 'VT-FC-SR-500', 'g' => 500, 'single' => 69, 'w' => 12],
    ['pid' => 'NEW-BATHUA', 'product' => 'Cleaned Bathua', 'variant' => '250g', 'sku' => 'VT-FC-BT-250', 'g' => 250, 'single' => 72, 'w' => 12],
    ['pid' => 'NEW-BATHUA', 'product' => 'Cleaned Bathua', 'variant' => '500g', 'sku' => 'VT-FC-BT-500', 'g' => 500, 'single' => 72, 'w' => 12],
    ['pid' => 45, 'product' => 'Chopped Spring Onion', 'variant' => '250g', 'sku' => 'VT-FC-SO-250', 'g' => 250, 'single' => 73, 'w' => 8],
    ['pid' => 45, 'product' => 'Chopped Spring Onion', 'variant' => '500g', 'sku' => 'VT-FC-SO-500', 'g' => 500, 'single' => 73, 'w' => 8],
    // Aromatics
    ['pid' => 2, 'product' => 'Peeled Garlic', 'variant' => '100g', 'sku' => 'VT-FC-PG-100', 'g' => 100, 'single' => 12, 'w' => 8],
    ['pid' => 2, 'product' => 'Peeled Garlic', 'variant' => '250g', 'sku' => 'VT-FC-PG-250', 'g' => 250, 'single' => 12, 'w' => 8],
    ['pid' => 4, 'product' => 'Peeled Ginger', 'variant' => '100g', 'sku' => 'VT-FC-PGNG-100', 'g' => 100, 'single' => 11, 'w' => 8],
    ['pid' => 4, 'product' => 'Peeled Ginger', 'variant' => '250g', 'sku' => 'VT-FC-PGNG-250', 'g' => 250, 'single' => 11, 'w' => 8],
    ['pid' => 'NEW-GREEN-CHILLI', 'product' => 'Peeled & Chopped Green Chilli', 'variant' => '100g', 'sku' => 'VT-FC-GC-100', 'g' => 100, 'single' => 9, 'w' => 12],
    ['pid' => 'NEW-GREEN-CHILLI', 'product' => 'Peeled & Chopped Green Chilli', 'variant' => '250g', 'sku' => 'VT-FC-GC-250', 'g' => 250, 'single' => 9, 'w' => 12],
    // Herbs
    ['pid' => 38, 'product' => 'Chopped Coriander Leaves', 'variant' => '50g', 'sku' => 'VT-FC-DH-050', 'g' => 50, 'single' => 60, 'w' => 12],
    ['pid' => 38, 'product' => 'Chopped Coriander Leaves', 'variant' => '100g', 'sku' => 'VT-FC-DH-100', 'g' => 100, 'single' => 60, 'w' => 12],
    ['pid' => 47, 'product' => 'Fresh Curry Leaves', 'variant' => '25g', 'sku' => 'VT-FC-CL-025', 'g' => 25, 'single' => 66, 'w' => 12],
    ['pid' => 47, 'product' => 'Fresh Curry Leaves', 'variant' => '50g', 'sku' => 'VT-FC-CL-050', 'g' => 50, 'single' => 66, 'w' => 12],
    ['pid' => 'NEW-LEMON', 'product' => 'Cleaned Lemon (Wedges)', 'variant' => '100g', 'sku' => 'VT-FC-LM-100', 'g' => 100, 'single' => 26, 'w' => 8],
    ['pid' => 'NEW-LEMON', 'product' => 'Cleaned Lemon (Wedges)', 'variant' => '250g', 'sku' => 'VT-FC-LM-250', 'g' => 250, 'single' => 26, 'w' => 8],
];

// RTC variants — finished veg weight = sum of usable ingredients (scaled)
$rtcRecipes = [
    56 => [
        'product' => 'Bhindi Masala Kit',
        'variants' => [
            ['name' => '2-serving pack', 'sku' => 'VT-RC-BMK-2S', 'bhindi_g' => 300, 'rtc' => true],
            ['name' => '4-serving pack', 'sku' => 'VT-RC-BMK-4S', 'bhindi_g' => 600, 'rtc' => true],
        ],
        'ings' => [['id' => 1, 'w' => 15]],
    ],
    6 => [
        'product' => 'Veg Pulao Mix',
        'baseline_g' => 200,
        'variants' => [
            ['name' => '500g', 'sku' => 'VT-RC-VPM-500', 'finish_g' => 500],
        ],
        'ings' => [[2, 40, 5], [22, 30, 8], [24, 30, 8], [23, 25, 8], [37, 25, 8]],
    ],
    8 => [
        'product' => 'Pav Bhaji Mix',
        'baseline_g' => 280,
        'variants' => [
            ['name' => '500g', 'sku' => 'VT-RC-PBM-500', 'finish_g' => 500],
            ['name' => '1kg', 'sku' => 'VT-RC-PBM-1000', 'finish_g' => 1000],
        ],
        'ings' => [[4, 120, 8], [2, 60, 5], [37, 40, 8], [23, 30, 8], [18, 30, 8]],
    ],
    11 => [
        'product' => 'Daily Sabzi Mix',
        'baseline_g' => 160,
        'variants' => [
            ['name' => '500g', 'sku' => 'VT-RC-DSM-500', 'finish_g' => 500],
            ['name' => '1kg', 'sku' => 'VT-RC-DSM-1000', 'finish_g' => 1000],
        ],
        'ings' => [[4, 50, 8], [22, 40, 8], [24, 35, 8], [18, 35, 8]],
    ],
    55 => [
        'product' => 'Aloo Gobi Masala Kit',
        'baseline_g' => 205,
        'variants' => [
            ['name' => '2-serving pack', 'sku' => 'VT-RC-AGM-2S', 'finish_g' => 205, 'rtc' => true],
            ['name' => '4-serving pack', 'sku' => 'VT-RC-AGM-4S', 'finish_g' => 410, 'rtc' => true],
        ],
        'ings' => [[4, 80, 8], [18, 70, 8], [3, 30, 10], [2, 25, 5]],
    ],
    20 => [
        'product' => 'Dal Tadka Preparation Kit',
        'baseline_g' => 85,
        'variants' => [
            ['name' => '200g', 'sku' => 'VT-RC-DTK-200', 'finish_g' => 200],
            ['name' => '500g', 'sku' => 'VT-RC-DTK-500', 'finish_g' => 500],
        ],
        'ings' => [[2, 40, 5], [3, 35, 10], [12, 5, 8], [11, 5, 8]],
        'scale_note' => 'Proposed grams scaled to pack — owner review',
    ],
    9 => [
        'product' => 'Indori Poha Topping Kit',
        'baseline_g' => 90,
        'variants' => [['name' => '200g', 'sku' => 'VT-RC-IPT-200', 'finish_g' => 200]],
        'ings' => [[3, 40, 10], [2, 20, 5], [23, 15, 8], [4, 15, 8]],
        'approval' => 'PROPOSED_SCALE',
    ],
    10 => [
        'product' => 'Upma Vegetable Mix',
        'baseline_g' => 90,
        'variants' => [
            ['name' => '200g', 'sku' => 'VT-RC-UVM-200', 'finish_g' => 200],
            ['name' => '400g', 'sku' => 'VT-RC-UVM-400', 'finish_g' => 400],
        ],
        'ings' => [[3, 30, 10], [22, 25, 8], [24, 20, 8], [23, 15, 8]],
        'approval' => 'PROPOSED_SCALE',
    ],
    54 => [
        'product' => 'Masala Khichdi Kit',
        'baseline_g' => 130,
        'variants' => [
            ['name' => '2-serving pack', 'sku' => 'VT-RC-MKK-2S', 'finish_g' => 130, 'rtc' => true],
            ['name' => '4-serving pack', 'sku' => 'VT-RC-MKK-4S', 'finish_g' => 260, 'rtc' => true],
        ],
        'ings' => [[4, 40, 8], [23, 35, 8], [22, 30, 8], [3, 25, 10]],
        'approval' => 'OWNER_REVIEW_RECIPE',
    ],
    'NEW-ALOO-MATAR' => [
        'product' => 'Aloo Matar Preparation Kit',
        'baseline_g' => 195,
        'variants' => [
            ['name' => '500g', 'sku' => 'VT-RC-AMK-500', 'finish_g' => 500],
            ['name' => '1kg', 'sku' => 'VT-RC-AMK-1000', 'finish_g' => 1000],
        ],
        'ings' => [[4, 90, 8], [23, 60, 8], [3, 25, 10], [2, 20, 5]],
        'approval' => 'PROPOSED_NEW_PRODUCT',
    ],
    'NEW-GAJAR-MATAR' => [
        'product' => 'Gajar Matar Preparation Kit',
        'baseline_g' => 160,
        'variants' => [
            ['name' => '500g', 'sku' => 'VT-RC-GMK-500', 'finish_g' => 500],
            ['name' => '1kg', 'sku' => 'VT-RC-GMK-1000', 'finish_g' => 1000],
        ],
        'ings' => [[22, 80, 8], [23, 60, 8], [3, 20, 10]],
        'approval' => 'PROPOSED_NEW_PRODUCT',
    ],
];

$costRows = [];
$priceRows = [];

foreach ($launchVariants as $v) {
    $mid = (int) $v['single'];
    $code = $idToCode[$mid] ?? '';
    $rate = $rates[$code] ?? 0.0;
    $mat = ingCost((float) $v['g'], (float) $v['w'], $rate);
    $fg = (float) $v['g'];
    $lab = labourCost($fg / 1000, false);
    $pack = packagingCharge($fg, false);
    $total = $mat + $lab + $pack;
    $costRows[] = [
        $v['pid'], $v['product'], $v['variant'], $v['sku'], $fg, $code, $v['w'], $mat, $lab, $pack, 0, $total,
        'MODELED', 'SINGLE_INGREDIENT',
    ];
    foreach ([25, 30, 35] as $m) {
        $unrounded = $total / (1 - $m / 100);
        $priceRows[] = [$v['pid'], $v['product'], $v['variant'], $v['sku'], $m, round($total, 2), round($unrounded, 2), roundUp59($unrounded)];
    }
}

foreach ($rtcRecipes as $pid => $def) {
    $baseline = (float) ($def['baseline_g'] ?? 0);
    foreach ($def['variants'] as $vr) {
        $scale = isset($vr['bhindi_g']) ? 1.0 : (($baseline > 0 && isset($vr['finish_g'])) ? (float) $vr['finish_g'] / $baseline : 1.0);
        $matTotal = 0.0;
        $wastageNote = '';
        if (isset($vr['bhindi_g'])) {
            $rate = $rates['BHINDI'];
            $matTotal = ingCost((float) $vr['bhindi_g'], 15.0, $rate);
            $fg = (float) $vr['bhindi_g'];
            $wastageNote = 'bhindi15%';
        } else {
            $fg = (float) ($vr['finish_g'] ?? $baseline);
            foreach ($def['ings'] as $ing) {
                [$mid, $grams, $w] = $ing;
                $code = $idToCode[$mid] ?? '';
                $matTotal += ingCost($grams * $scale, (float) $w, $rates[$code] ?? 0.0);
            }
        }
        $isRtc = !empty($vr['rtc']);
        $lab = labourCost($fg / 1000, $isRtc);
        $pack = packagingCharge($fg, true);
        $other = $isRtc ? 3.0 : 0.0; // preserved RTC other charge pattern (Bhindi kit)
        $total = $matTotal + $lab + $pack + $other;
        $status = $def['approval'] ?? 'MODELED';
        $costRows[] = [
            $pid, $def['product'], $vr['name'], $vr['sku'], $fg, 'RTC_MIX', $wastageNote, round($matTotal, 2),
            $lab, $pack, $other, round($total, 2), $status, $isRtc ? 'RTC' : 'RTC_SCALED',
        ];
        foreach ([25, 30, 35] as $m) {
            $unrounded = $total / (1 - $m / 100);
            $priceRows[] = [$pid, $def['product'], $vr['name'], $vr['sku'], $m, round($total, 2), round($unrounded, 2), roundUp59($unrounded)];
        }
    }
}

$fh = fopen($outCost, 'w');
fputcsv($fh, ['product_id', 'product_name', 'variant_name', 'sku', 'finished_g', 'material_or_mix', 'wastage_note',
    'raw_material_cost', 'labour_cost', 'packaging_cost', 'other_processing', 'total_cost_inr', 'recipe_status', 'product_type']);
foreach ($costRows as $r) {
    fputcsv($fh, $r);
}
fclose($fh);

$fh = fopen($outPrice, 'w');
fputcsv($fh, ['product_id', 'product_name', 'variant_name', 'sku', 'target_margin_pct', 'total_cost_inr',
    'unrounded_sell_inr', 'end59_suggested_inr', 'publish_status']);
foreach ($priceRows as $r) {
    $r[] = 'NOT_PUBLISHED';
    fputcsv($fh, $r);
}
fclose($fh);

echo 'Cost rows: ' . count($costRows) . PHP_EOL;
echo 'Price scenario rows: ' . count($priceRows) . PHP_EOL;
echo "Wrote $outCost\nWrote $outPrice\n";