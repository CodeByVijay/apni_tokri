<?php

declare(strict_types=1);

/** Owner provisional wastage % by raw_material_code (ingredient-level override). */
const WASTAGE_BY_MATERIAL_CODE = [
    'GREEN-PEAS-PODS-WHOLE' => 55.0,
    'GREEN-PEAS-WITH-PODS-WHOLE' => 55.0,
    'GREEN-PEAS-MATAR' => 55.0, // remap to pods material before apply
    'POTATO-ALOO' => 15.0,
    'ONION' => 12.0,
    'TOMATO' => 8.0,
    'GARLIC-LAHSUN' => 25.0,
    'GINGER-ADRAK' => 15.0,
    'CAULIFLOWER-PHOOL-GOBHI' => 40.0,
    'CABBAGE-PATTA-GOBHI' => 15.0,
    'GREEN-CAPSICUM' => 20.0,
    'RED-CAPSICUM' => 20.0,
    'YELLOW-CAPSICUM' => 20.0,
    'ORANGE-CARROT' => 15.0,
    'RED-CARROT' => 15.0,
    'BEETROOT-CHUKANDAR' => 15.0,
    'BOTTLE-GOURD-LAUKI' => 20.0,
    'PUMPKIN-KADDU' => 30.0,
    'BRINJAL-BAINGAN' => 10.0,
    'SMALL-BRINJAL' => 10.0,
    'LONG-BRINJAL' => 10.0,
    'BHINDI' => 12.0,
    'FRENCH-BEANS' => 12.0,
    'BITTER-GOURD-KARELA' => 20.0,
    'RIDGE-GOURD-TURAI' => 25.0,
    'ROUND-GOURD-TINDA' => 15.0,
    'SPINACH-PALAK' => 30.0,
    'FENUGREEK-LEAVES-METHI' => 40.0,
    'CORIANDER-LEAVES-DHANIYA' => 30.0,
    'SPRING-ONION' => 20.0,
    'GREEN-CHILLI-HARI-MIRCH' => 8.0,
    'CURRY-LEAVES-KADI-PATTA' => 25.0,
    'MUSTARD-LEAVES-SARSON' => 30.0,
    'BATHUA' => 30.0,
    'CUCUMBER-KHEERA' => 10.0,
    'INDIAN-CUCUMBER-KAKDI' => 10.0,
    'LEMON' => 8.0,
    'DRUMSTICK-SAHJAN' => 10.0,
];

const PEAS_SHELLED_MATERIAL_ID = 23;
const PEAS_PODS_MATERIAL_NAME = 'Green Peas with Pods (Whole)';
const PEAS_PODS_PROTECTED_RATE = 50.0; // owner-approved Dec 2025 — pods purchase ₹/kg

function roundUp59W(float $min): float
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

function marginForPidW(int $pid): float
{
    static $daily = [3, 5, 12, 60, 61];
    static $leafy = [36, 37, 63, 64];
    static $herbs = [2, 4, 38, 47, 62, 67];
    static $rtc = [6, 7, 8, 9, 10, 11, 17, 18, 19, 20, 21, 54, 55, 56, 57, 65, 66];
    if ($pid === 17) {
        return 30.0;
    }
    if (in_array($pid, $daily, true)) {
        return 25.0;
    }
    if (in_array($pid, $leafy, true) || in_array($pid, $herbs, true) || in_array($pid, $rtc, true)) {
        return 35.0;
    }

    return 30.0;
}

/** @return list<array{pid:int,sku:string,variant:string,key:string}> */
function finalizedCatalogueSkus(string $root): array
{
    $out = [];
    $seen = [];
    foreach ([$root . '/docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv', $root . '/docs/INDORE_FINAL_CATALOGUE_PRICING_REPORT.csv'] as $path) {
        if (!is_file($path)) {
            continue;
        }
        $fh = fopen($path, 'r');
        fgetcsv($fh);
        $isLaunch = str_contains($path, 'LAUNCH_PUBLISHED');
        while (($r = fgetcsv($fh)) !== false) {
            $pid = (int) ($r[0] ?? 0);
            $sku = strtoupper(trim((string) ($r[$isLaunch ? 3 : 1] ?? '')));
            $variant = trim((string) ($r[$isLaunch ? 4 : 2] ?? ''));
            if ($pid <= 0) {
                continue;
            }
            $key = $sku !== '' ? normSkuKey($sku) : 'PID' . $pid . ':' . packNorm($variant);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['pid' => $pid, 'sku' => $sku, 'variant' => $variant, 'key' => $key];
        }
        fclose($fh);
    }

    return $out;
}

/** @return array<string, array{pid:int,sku:string,variant:string}> */
function finalizedCatalogueSkuLookup(string $root): array
{
    $map = [];
    foreach (finalizedCatalogueSkus($root) as $row) {
        $map[$row['key']] = $row;
        $packKey = 'PID' . $row['pid'] . ':' . packNorm($row['variant']);
        $map[$packKey] = $row;
    }

    return $map;
}

/** @return list<int> */
function pidsFromFinalizedSkus(string $root): array
{
    $ids = [];
    foreach (finalizedCatalogueSkus($root) as $row) {
        $ids[$row['pid']] = true;
    }
    ksort($ids);

    return array_keys($ids);
}