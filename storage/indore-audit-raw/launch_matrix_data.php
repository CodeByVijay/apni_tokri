<?php

declare(strict_types=1);

/** @var array<string, int> */
$LAUNCH_PID_MAP = [
    'NEW-PEELED-ONION' => 60,
    'NEW-SLICED-ONION' => 61,
    'NEW-LEMON' => 62,
    'NEW-SARSON' => 63,
    'NEW-BATHUA' => 64,
    'NEW-ALOO-MATAR' => 65,
    'NEW-GAJAR-MATAR' => 66,
    'NEW-GREEN-CHILLI' => 67,
];

/** @var list<int> RTC products held from recipe save (empty after owner approval Dec 2025). */
$OWNER_REVIEW_RECIPE_PIDS = [];

/** @var list<array<string, mixed>> */
$LAUNCH_SINGLES = [
    ['pid' => 5, 'variant' => '500g', 'sku' => 'VT-FC-PDP-500', 'g' => 500, 'material' => 4, 'w' => 8],
    ['pid' => 5, 'variant' => '1kg', 'sku' => 'VT-FC-PDP-1000', 'g' => 1000, 'material' => 4, 'w' => 8],
    ['pid' => 3, 'variant' => '500g', 'sku' => 'VT-FC-CO-500', 'g' => 500, 'material' => 3, 'w' => 10],
    ['pid' => 3, 'variant' => '1kg', 'sku' => 'VT-FC-CO-1000', 'g' => 1000, 'material' => 3, 'w' => 10],
    ['pid' => 60, 'variant' => '500g', 'sku' => 'VT-FC-PON-500', 'g' => 500, 'material' => 3, 'w' => 10],
    ['pid' => 60, 'variant' => '1kg', 'sku' => 'VT-FC-PON-1000', 'g' => 1000, 'material' => 3, 'w' => 10],
    ['pid' => 61, 'variant' => '500g', 'sku' => 'VT-FC-SON-500', 'g' => 500, 'material' => 3, 'w' => 10],
    ['pid' => 61, 'variant' => '1kg', 'sku' => 'VT-FC-SON-1000', 'g' => 1000, 'material' => 3, 'w' => 10],
    ['pid' => 12, 'variant' => '500g', 'sku' => 'VT-FC-CT-500', 'g' => 500, 'material' => 2, 'w' => 5],
    ['pid' => 12, 'variant' => '1kg', 'sku' => 'VT-FC-CT-1000', 'g' => 1000, 'material' => 2, 'w' => 5],
    ['pid' => 15, 'variant' => '500g', 'sku' => 'VT-FC-SC-500', 'g' => 500, 'material' => 19, 'w' => 8],
    ['pid' => 15, 'variant' => '1kg', 'sku' => 'VT-FC-SC-1000', 'g' => 1000, 'material' => 19, 'w' => 8],
    ['pid' => 14, 'variant' => '500g', 'sku' => 'VT-FC-GC-500', 'g' => 500, 'material' => 22, 'w' => 8],
    ['pid' => 14, 'variant' => '1kg', 'sku' => 'VT-FC-GC-1000', 'g' => 1000, 'material' => 22, 'w' => 8],
    ['pid' => 16, 'variant' => '500g', 'sku' => 'VT-FC-SGP-500', 'g' => 500, 'material' => 23, 'w' => 8],
    ['pid' => 16, 'variant' => '1kg', 'sku' => 'VT-FC-SGP-1000', 'g' => 1000, 'material' => 23, 'w' => 8],
    ['pid' => 1, 'variant' => '500g', 'sku' => 'VT-FC-LK-500', 'g' => 500, 'material' => 32, 'w' => 8],
    ['pid' => 1, 'variant' => '1kg', 'sku' => 'VT-FC-LK-1000', 'g' => 1000, 'material' => 32, 'w' => 8],
    ['pid' => 33, 'variant' => '500g', 'sku' => 'VT-FC-KD-500', 'g' => 500, 'material' => 47, 'w' => 8],
    ['pid' => 33, 'variant' => '1kg', 'sku' => 'VT-FC-KD-1000', 'g' => 1000, 'material' => 47, 'w' => 8],
    ['pid' => 13, 'variant' => '250g', 'sku' => 'VT-FC-CC-250', 'g' => 250, 'material' => 37, 'w' => 8],
    ['pid' => 13, 'variant' => '500g', 'sku' => 'VT-FC-CC-500', 'g' => 500, 'material' => 37, 'w' => 8],
    ['pid' => 29, 'variant' => '250g', 'sku' => 'VT-FC-FB-250', 'g' => 250, 'material' => 24, 'w' => 8],
    ['pid' => 29, 'variant' => '500g', 'sku' => 'VT-FC-FB-500', 'g' => 500, 'material' => 24, 'w' => 8],
    ['pid' => 30, 'variant' => '250g', 'sku' => 'VT-FC-CF-250', 'g' => 250, 'material' => 18, 'w' => 8],
    ['pid' => 30, 'variant' => '500g', 'sku' => 'VT-FC-CF-500', 'g' => 500, 'material' => 18, 'w' => 8],
    ['pid' => 24, 'variant' => '250g', 'sku' => 'VT-FC-DB-250', 'g' => 250, 'material' => 15, 'w' => 8],
    ['pid' => 24, 'variant' => '500g', 'sku' => 'VT-FC-DB-500', 'g' => 500, 'material' => 15, 'w' => 8],
    ['pid' => 25, 'variant' => '250g', 'sku' => 'VT-FC-RG-250', 'g' => 250, 'material' => 38, 'w' => 8],
    ['pid' => 25, 'variant' => '500g', 'sku' => 'VT-FC-RG-500', 'g' => 500, 'material' => 38, 'w' => 8],
    ['pid' => 27, 'variant' => '250g', 'sku' => 'VT-FC-TD-250', 'g' => 250, 'material' => 44, 'w' => 8],
    ['pid' => 27, 'variant' => '500g', 'sku' => 'VT-FC-TD-500', 'g' => 500, 'material' => 44, 'w' => 8],
    ['pid' => 22, 'variant' => '250g', 'sku' => 'VT-FC-BG-250', 'g' => 250, 'material' => 35, 'w' => 8],
    ['pid' => 22, 'variant' => '500g', 'sku' => 'VT-FC-BG-500', 'g' => 500, 'material' => 35, 'w' => 8],
    ['pid' => 23, 'variant' => '250g', 'sku' => 'VT-FC-OK-250', 'g' => 250, 'material' => 1, 'w' => 15],
    ['pid' => 23, 'variant' => '500g', 'sku' => 'VT-FC-OK-500', 'g' => 500, 'material' => 1, 'w' => 15],
    ['pid' => 36, 'variant' => '250g', 'sku' => 'VT-FC-PL-250', 'g' => 250, 'material' => 51, 'w' => 12],
    ['pid' => 36, 'variant' => '500g', 'sku' => 'VT-FC-PL-500', 'g' => 500, 'material' => 51, 'w' => 12],
    ['pid' => 37, 'variant' => '250g', 'sku' => 'VT-FC-MT-250', 'g' => 250, 'material' => 57, 'w' => 12],
    ['pid' => 37, 'variant' => '500g', 'sku' => 'VT-FC-MT-500', 'g' => 500, 'material' => 57, 'w' => 12],
    ['pid' => 63, 'variant' => '250g', 'sku' => 'VT-FC-SR-250', 'g' => 250, 'material' => 69, 'w' => 12],
    ['pid' => 63, 'variant' => '500g', 'sku' => 'VT-FC-SR-500', 'g' => 500, 'material' => 69, 'w' => 12],
    ['pid' => 64, 'variant' => '250g', 'sku' => 'VT-FC-BT-250', 'g' => 250, 'material' => 72, 'w' => 12],
    ['pid' => 64, 'variant' => '500g', 'sku' => 'VT-FC-BT-500', 'g' => 500, 'material' => 72, 'w' => 12],
    ['pid' => 45, 'variant' => '250g', 'sku' => 'VT-FC-SO-250', 'g' => 250, 'material' => 73, 'w' => 8],
    ['pid' => 45, 'variant' => '500g', 'sku' => 'VT-FC-SO-500', 'g' => 500, 'material' => 73, 'w' => 8],
    ['pid' => 2, 'variant' => '100g', 'sku' => 'VT-FC-PG-100', 'g' => 100, 'material' => 12, 'w' => 8],
    ['pid' => 2, 'variant' => '250g', 'sku' => 'VT-FC-PG-250', 'g' => 250, 'material' => 12, 'w' => 8],
    ['pid' => 4, 'variant' => '100g', 'sku' => 'VT-FC-PGNG-100', 'g' => 100, 'material' => 11, 'w' => 8],
    ['pid' => 4, 'variant' => '250g', 'sku' => 'VT-FC-PGNG-250', 'g' => 250, 'material' => 11, 'w' => 8],
    // VT-FC-GC-100/250 blocked on production — Grated Carrot (14) legacy packs own those SKUs.
    ['pid' => 67, 'variant' => '100g', 'sku' => 'VT-FC-HM-100', 'g' => 100, 'material' => 9, 'w' => 12],
    ['pid' => 67, 'variant' => '250g', 'sku' => 'VT-FC-HM-250', 'g' => 250, 'material' => 9, 'w' => 12],
    ['pid' => 38, 'variant' => '50g', 'sku' => 'VT-FC-DH-050', 'g' => 50, 'material' => 60, 'w' => 12],
    ['pid' => 38, 'variant' => '100g', 'sku' => 'VT-FC-DH-100', 'g' => 100, 'material' => 60, 'w' => 12],
    ['pid' => 47, 'variant' => '25g', 'sku' => 'VT-FC-CL-025', 'g' => 25, 'material' => 66, 'w' => 12],
    ['pid' => 47, 'variant' => '50g', 'sku' => 'VT-FC-CL-050', 'g' => 50, 'material' => 66, 'w' => 12],
    ['pid' => 62, 'variant' => '100g', 'sku' => 'VT-FC-LM-100', 'g' => 100, 'material' => 26, 'w' => 8],
    ['pid' => 62, 'variant' => '250g', 'sku' => 'VT-FC-LM-250', 'g' => 250, 'material' => 26, 'w' => 8],
];

/**
 * RTC: bhindi uses simple_mode per variant qty; others use multi-ingredient + recipe_multiplier.
 *
 * @var array<int, array<string, mixed>>
 */
$LAUNCH_RTC = [
    56 => [
        'mode' => 'bhindi',
        'variants' => [
            ['name' => '2-serving pack', 'sku' => 'VT-RC-BMK-2S', 'g' => 300],
            ['name' => '4-serving pack', 'sku' => 'VT-RC-BMK-4S', 'g' => 600],
        ],
        'material' => 1,
        'w' => 15,
    ],
    6 => [
        'baseline_g' => 150,
        'variants' => [['name' => '500g', 'sku' => 'VT-RC-VPM-500', 'g' => 500]],
        'ings' => [[2, 40, 5], [22, 30, 8], [24, 30, 8], [23, 25, 8], [37, 25, 8]],
    ],
    8 => [
        'baseline_g' => 280,
        'variants' => [
            ['name' => '500g', 'sku' => 'VT-RC-PBM-500', 'g' => 500],
            ['name' => '1kg', 'sku' => 'VT-RC-PBM-1000', 'g' => 1000],
        ],
        'ings' => [[4, 120, 8], [2, 60, 5], [37, 40, 8], [23, 30, 8], [18, 30, 8]],
    ],
    11 => [
        'baseline_g' => 160,
        'variants' => [
            ['name' => '500g', 'sku' => 'VT-RC-DSM-500', 'g' => 500],
            ['name' => '1kg', 'sku' => 'VT-RC-DSM-1000', 'g' => 1000],
        ],
        'ings' => [[4, 50, 8], [22, 40, 8], [24, 35, 8], [18, 35, 8]],
    ],
    55 => [
        'baseline_g' => 205,
        'variants' => [
            ['name' => '2-serving pack', 'sku' => 'VT-RC-AGM-2S', 'g' => 205],
            ['name' => '4-serving pack', 'sku' => 'VT-RC-AGM-4S', 'g' => 410],
        ],
        'ings' => [[4, 80, 8], [18, 70, 8], [3, 30, 10], [2, 25, 5]],
    ],
    65 => [
        'baseline_g' => 195,
        'variants' => [
            ['name' => '500g', 'sku' => 'VT-RC-AMK-500', 'g' => 500],
            ['name' => '1kg', 'sku' => 'VT-RC-AMK-1000', 'g' => 1000],
        ],
        'ings' => [[4, 90, 8], [23, 60, 8], [3, 25, 10], [2, 20, 5]],
    ],
    66 => [
        'baseline_g' => 160,
        'variants' => [
            ['name' => '500g', 'sku' => 'VT-RC-GMK-500', 'g' => 500],
            ['name' => '1kg', 'sku' => 'VT-RC-GMK-1000', 'g' => 1000],
        ],
        'ings' => [[22, 80, 8], [23, 60, 8], [3, 20, 10]],
    ],
    9 => [
        'baseline_g' => 90,
        'variants' => [['name' => '200g', 'sku' => 'VT-RC-IPT-200', 'g' => 200]],
        'ings' => [[3, 40, 10], [2, 20, 5], [23, 15, 8], [4, 15, 8]],
    ],
    10 => [
        'baseline_g' => 90,
        'variants' => [
            ['name' => '200g', 'sku' => 'VT-RC-UVM-200', 'g' => 200],
            ['name' => '400g', 'sku' => 'VT-RC-UVM-400', 'g' => 400],
        ],
        'ings' => [[3, 30, 10], [22, 25, 8], [24, 20, 8], [23, 15, 8]],
    ],
    20 => [
        'baseline_g' => 85,
        'variants' => [
            ['name' => '200g', 'sku' => 'VT-RC-DTK-200', 'g' => 200],
            ['name' => '500g', 'sku' => 'VT-RC-DTK-500', 'g' => 500],
        ],
        'ings' => [[2, 40, 5], [3, 35, 10], [12, 5, 8], [11, 5, 8]],
    ],
    54 => [
        'baseline_g' => 130,
        'variants' => [
            ['name' => '2-serving pack', 'sku' => 'VT-RC-MKK-2S', 'g' => 130],
            ['name' => '4-serving pack', 'sku' => 'VT-RC-MKK-4S', 'g' => 260],
        ],
        'ings' => [[4, 40, 8], [23, 35, 8], [22, 30, 8], [3, 25, 10]],
    ],
];