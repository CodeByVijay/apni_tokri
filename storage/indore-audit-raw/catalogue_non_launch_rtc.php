<?php

declare(strict_types=1);

/**
 * Non-launch published RTC recipes — mirror launch kits where product copy aligns.
 * Owner must confirm compositions flagged in report.
 *
 * @var array<int, array<string, mixed>>
 */
$CATALOGUE_NON_LAUNCH_RTC = [
    // Chole — same base veg as Dal Tadka (onion, tomato, ginger, garlic)
    19 => [
        'baseline_g' => 85,
        'variants' => [
            ['name' => '150g', 'sku' => 'VT-RC-CPK-150', 'g' => 150],
            ['name' => '300g', 'sku' => 'VT-RC-CPK-300', 'g' => 300],
            ['name' => '500g', 'sku' => 'VT-RC-CPK-500', 'g' => 500],
        ],
        'ings' => [[2, 37.8, 5], [3, 33.1, 10], [12, 4.7, 8], [11, 4.7, 8], [9, 4.7, 12]],
        'note' => 'PDP-linked veg base incl. green chilli; chickpeas/spices excluded — owner confirm',
    ],
    // Paneer bhurji veg — onion, tomato, capsicum, chilli (per PDP)
    21 => [
        'baseline_g' => 120,
        'variants' => [
            ['name' => '150g', 'sku' => 'VT-RC-PBV-150', 'g' => 150],
            ['name' => '300g', 'sku' => 'VT-RC-PBV-300', 'g' => 300],
            ['name' => '500g', 'sku' => 'VT-RC-PBV-500', 'g' => 500],
        ],
        'ings' => [[3, 43.6, 10], [2, 38.2, 5], [37, 32.7, 8], [9, 5.5, 12]],
        'note' => 'PDP-listed veg only; paneer/spices excluded — owner confirm',
    ],
];