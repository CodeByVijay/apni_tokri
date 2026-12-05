<?php

declare(strict_types=1);

/**
 * Published legacy packs on launch parents (not in 78-SKU matrix).
 * Grams scale from approved matrix recipe on same product.
 *
 * @var list<array{pid:int, sku?:string, pack?:string, g:int}>
 */
$LEGACY_PUBLISHED_PACKS = [
    ['pid' => 1, 'pack' => '250 g', 'g' => 250],
    ['pid' => 2, 'sku' => 'VT-FC-PG-500', 'g' => 500],
    ['pid' => 3, 'sku' => 'VT-FC-CO-100', 'g' => 100],
    ['pid' => 3, 'sku' => 'VT-FC-CO-250', 'g' => 250],
    ['pid' => 4, 'sku' => 'VT-FC-PGNG-500', 'g' => 500],
    ['pid' => 5, 'sku' => 'VT-FC-PDP-200', 'g' => 200],
    ['pid' => 6, 'sku' => 'VT-RC-VPM-200', 'g' => 200],
    ['pid' => 6, 'sku' => 'VT-RC-VPM-400', 'g' => 400],
    ['pid' => 8, 'sku' => 'VT-RC-PBM-250', 'g' => 250],
    ['pid' => 11, 'sku' => 'VT-RC-DSM-250', 'g' => 250],
    ['pid' => 12, 'sku' => 'VT-FC-CT-250', 'g' => 250],
    ['pid' => 12, 'pack' => '2kg', 'g' => 2000],
    ['pid' => 12, 'pack' => '5kg', 'g' => 5000],
    ['pid' => 13, 'sku' => 'VT-FC-CC-100', 'g' => 100],
    ['pid' => 13, 'sku' => 'VT-FC-CC-1000', 'g' => 1000],
    ['pid' => 14, 'sku' => 'VT-FC-GC-100', 'g' => 100],
    ['pid' => 14, 'sku' => 'VT-FC-GC-250', 'g' => 250],
    ['pid' => 15, 'sku' => 'VT-FC-SC-250', 'g' => 250],
    ['pid' => 15, 'sku' => 'VT-FC-SC-2000', 'g' => 2000],
    ['pid' => 16, 'sku' => 'VT-FC-SGP-250', 'g' => 250],
    ['pid' => 16, 'sku' => 'VT-FC-SGP-2000', 'g' => 2000],
    ['pid' => 20, 'sku' => 'VT-RC-DTK-100', 'g' => 100],
    ['pid' => 20, 'sku' => 'VT-RC-DTK-400', 'g' => 400],
    ['pid' => 56, 'sku' => 'VT-RC-BMK-6S', 'g' => 900],
    ['pid' => 54, 'sku' => 'VT-RC-MKK-6S', 'g' => 390],
    ['pid' => 55, 'sku' => 'VT-RC-AGM-6S', 'g' => 615],
];