<?php

declare(strict_types=1);

/**
 * One-off export: docs/VEGGIE_TOKRI_IMAGE_GENERATION_CATALOGUE.csv
 * Sources: live production bulk export (Dec 2026), launch_matrix_data.php recipe baselines for proportions.
 *
 * Does not write to production.
 */

$root = dirname(__DIR__, 2);
$outPath = $root . '/docs/VEGGIE_TOKRI_IMAGE_GENERATION_CATALOGUE.csv';

require_once $root . '/storage/indore-audit-raw/launch_attributes_data.php';
require_once $root . '/storage/indore-audit-raw/launch_matrix_data.php';
require_once $root . '/storage/indore-audit-raw/catalogue_four_products_data.php';
require_once $root . '/storage/indore-audit-raw/catalogue_non_launch_rtc.php';

/** @var array<int, array{code:string,name:string}> */
$MATERIALS = [
    1 => ['code' => 'BHINDI', 'name' => 'Bhindi'],
    2 => ['code' => 'TOMATO', 'name' => 'Tomato'],
    3 => ['code' => 'ONION', 'name' => 'Onion'],
    4 => ['code' => 'POTATO-ALOO', 'name' => 'Potato (Aloo)'],
    9 => ['code' => 'GREEN-CHILLI-HARI-MIRCH', 'name' => 'Green Chilli (Hari Mirch)'],
    11 => ['code' => 'GINGER-ADRAK', 'name' => 'Ginger (Adrak)'],
    12 => ['code' => 'GARLIC-LAHSUN', 'name' => 'Garlic (Lahsun)'],
    18 => ['code' => 'CAULIFLOWER-PHOOL-GOBHI', 'name' => 'Cauliflower (Phool Gobhi)'],
    19 => ['code' => 'CABBAGE-PATTA-GOBHI', 'name' => 'Cabbage (Patta Gobhi)'],
    22 => ['code' => 'ORANGE-CARROT', 'name' => 'Orange Carrot'],
    23 => ['code' => 'GREEN-PEAS-MATAR', 'name' => 'Green Peas (Matar)'],
    24 => ['code' => 'FRENCH-BEANS', 'name' => 'French Beans'],
    26 => ['code' => 'LEMON', 'name' => 'Lemon'],
    32 => ['code' => 'BOTTLE-GOURD-LAUKI', 'name' => 'Bottle Gourd (Lauki)'],
    35 => ['code' => 'BITTER-GOURD-KARELA', 'name' => 'Bitter Gourd (Karela)'],
    37 => ['code' => 'GREEN-CAPSICUM', 'name' => 'Green Capsicum'],
    38 => ['code' => 'RIDGE-GOURD-TURAI', 'name' => 'Ridge Gourd (Turai)'],
    44 => ['code' => 'ROUND-GOURD-TINDA', 'name' => 'Round Gourd (Tinda)'],
    46 => ['code' => 'CUCUMBER', 'name' => 'Cucumber'],
    47 => ['code' => 'PUMPKIN-KADDU', 'name' => 'Pumpkin (Kaddu)'],
    51 => ['code' => 'SPINACH-PALAK', 'name' => 'Spinach (Palak)'],
    57 => ['code' => 'FENUGREEK-LEAVES-METHI', 'name' => 'Fenugreek Leaves (Methi)'],
    58 => ['code' => 'BEETROOT', 'name' => 'Beetroot'],
    60 => ['code' => 'CORIANDER-LEAVES-DHANIYA', 'name' => 'Coriander Leaves (Dhaniya)'],
    62 => ['code' => 'DRUMSTICK', 'name' => 'Drumstick'],
    66 => ['code' => 'CURRY-LEAVES-KADI-PATTA', 'name' => 'Curry Leaves (Kadi Patta)'],
    69 => ['code' => 'MUSTARD-LEAVES-SARSON', 'name' => 'Mustard Leaves (Sarson)'],
    72 => ['code' => 'BATHUA', 'name' => 'Bathua'],
    73 => ['code' => 'SPRING-ONION', 'name' => 'Spring Onion'],
];

/** Approved Veggie Tokri transparent-pack photography (reference: live PDP pack shots, e.g. Chopped Onion/Tomato; same tub/label system for diced pumpkin/kaddu). */
const VEGGIE_TOKRI_PACKAGING_PHOTO = 'Use Veggie Tokri branded transparent packaging: clear rectangular food-safe tub with rounded corners; vegetables visible through the walls; green top label with Veggie Tokri logo and white product name; light neutral background; optional whole vegetable prop beside the pack (as in approved homepage pack photography). No cooked dishes in frame.';

function sheetToAssoc(array $rows): array
{
    if ($rows === []) {
        return [];
    }
    $hdr = array_shift($rows);
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row) || $row === []) {
            continue;
        }
        $out[] = array_combine($hdr, array_pad($row, count($hdr), ''));
    }

    return $out;
}

function collapseText(string $s): string
{
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace('/\n+/', ' ', $s) ?? $s;

    return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
}

function matName(int $id): string
{
    global $MATERIALS;

    return $MATERIALS[$id]['name'] ?? ('Raw material #' . $id);
}

/** @return list<array{int,float,float}>|null */
function recipeIngs(int $pid): ?array
{
    global $LAUNCH_RTC, $LAUNCH_SINGLES;

    if (isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['ings'])) {
        return $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['ings'];
    }
    if (isset($GLOBALS['CATALOGUE_NON_LAUNCH_RTC'][$pid]['ings'])) {
        return $GLOBALS['CATALOGUE_NON_LAUNCH_RTC'][$pid]['ings'];
    }
    if (isset($LAUNCH_RTC[$pid])) {
        $def = $LAUNCH_RTC[$pid];
        if (($def['mode'] ?? '') === 'bhindi') {
            return [[1, 100, (float) ($def['w'] ?? 15)]];
        }
        if (isset($def['ings'])) {
            return $def['ings'];
        }
    }
    foreach ($LAUNCH_SINGLES as $row) {
        if ((int) $row['pid'] === $pid) {
            return [[(int) $row['material'], 100, (float) $row['w']]];
        }
    }

    return null;
}

function recipeBaselineG(int $pid): ?float
{
    if (isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['baseline_g'])) {
        return (float) $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['baseline_g'];
    }
    if (isset($GLOBALS['CATALOGUE_NON_LAUNCH_RTC'][$pid]['baseline_g'])) {
        return (float) $GLOBALS['CATALOGUE_NON_LAUNCH_RTC'][$pid]['baseline_g'];
    }
    global $LAUNCH_RTC;
    if (isset($LAUNCH_RTC[$pid]['baseline_g'])) {
        return (float) $LAUNCH_RTC[$pid]['baseline_g'];
    }

    return null;
}

function formatProportionsDefault(int $pid): string
{
    $ings = recipeIngs($pid);
    if ($ings === null) {
        return 'Per production Smart Pricing recipe — scale usable quantities to each variant net pack weight.';
    }
    if (count($ings) === 1 && (int) $ings[0][1] === 100) {
        $mid = (int) $ings[0][0];
        $w = (float) $ings[0][2];

        return sprintf('%s: 100%% of pack net weight (usable=finished_qty; %g%% wastage on purchase)', matName($mid), $w);
    }
    $baseline = recipeBaselineG($pid);
    if ($baseline === null) {
        return 'Per production Smart Pricing recipe — scale usable quantities to each variant net pack weight.';
    }
    $parts = [];
    $total = 0.0;
    foreach ($ings as [$mid, $g, $w]) {
        $total += $g;
        $pct = $baseline > 0 ? round(($g / $baseline) * 100, 1) : 0;
        $parts[] = sprintf(
            '%s: %sg (%.1f%% of %sg baseline; %g%% wastage)',
            matName((int) $mid),
            rtrim(rtrim(number_format($g, 2, '.', ''), '0'), '.'),
            $pct,
            rtrim(rtrim(number_format($baseline, 2, '.', ''), '0'), '.'),
            $w
        );
    }
    if ($total > 0 && abs($total - $baseline) > 0.5) {
        $parts[] = sprintf(
            'Note: ingredient sum %sg vs %sg declared baseline (see INDORE_FINAL_CATALOGUE_VERIFICATION)',
            rtrim(rtrim(number_format($total, 2, '.', ''), '0'), '.'),
            rtrim(rtrim(number_format($baseline, 2, '.', ''), '0'), '.')
        );
    }

    return implode('; ', $parts) . ' — scales with variant net pack weight (production saved/matrix).';
}

function approvedFromAttrs(array $attrs, int $pid): string
{
    if (($attrs['Ingredients'] ?? '') !== '') {
        return (string) $attrs['Ingredients'];
    }
    if (($attrs['Main Ingredients'] ?? '') !== '') {
        return (string) $attrs['Main Ingredients'];
    }
    $ings = recipeIngs($pid);
    if ($ings === null) {
        return '';
    }
    $names = [];
    foreach ($ings as [$mid]) {
        $names[matName((int) $mid)] = true;
    }

    return implode(', ', array_keys($names));
}

function parseNotIncluded(string $desc): array
{
    $found = [];
    if (preg_match_all('/\bNo\s+([^.]+?)\s+included\b/i', $desc, $m)) {
        foreach ($m[1] as $chunk) {
            $found[] = trim($chunk);
        }
    }
    if (preg_match_all('/([^.]+?)\s+(?:are|is)\s+not\s+included[^.]*\./i', $desc, $m)) {
        foreach ($m[1] as $chunk) {
            $chunk = trim($chunk);
            if (stripos($chunk, 'Ingredients:') === 0) {
                continue;
            }
            $found[] = $chunk;
        }
    }

    return array_values(array_unique(array_filter($found)));
}

function excludedDefault(int $pid, string $category, string $productType, string $desc): string
{
    $ex = parseNotIncluded($desc);
    $rtc = stripos($category, 'Ready-to-Cook') !== false || $productType === 'combo';
    $defaults = $rtc
        ? ['Finished/cooked dish', 'Rice', 'Noodles', 'Bread/pav', 'Dal/lentils', 'Chickpeas/chole', 'Paneer', 'Sauces', 'Dressings', 'Oil bottles', 'Salt', 'Masala spice packets']
        : ['Oil', 'Salt', 'Masala powders', 'Spice sachets', 'Cooked/finished dishes'];
    if ($pid === 17) {
        $defaults[] = 'Salad dressing';
        $defaults[] = 'Plated ready-to-eat salad';
    }

    $merged = array_merge($ex, $defaults);
    $clean = [];
    foreach ($merged as $s) {
        $t = trim((string) $s);
        if ($t !== '') {
            $clean[] = $t;
        }
    }

    return implode('; ', array_values(array_unique($clean)));
}

function appearanceDefault(string $category, string $productType, string $cuttingStyle, string $approved): string
{
    $rtc = stripos($category, 'Ready-to-Cook') !== false || $productType === 'combo';
    $style = strtolower($cuttingStyle);
    $base = 'Top-down or 3/4 pack shot on a clean light surface; raw Indian kitchen prep only (never a finished restaurant dish). ';
    if ($rtc) {
        $line = $base . 'Food-safe pack showing approved vegetables only; realistic colours and cuts. ';
        if (str_contains($style, 'mixed')) {
            $line .= 'Distinct vegetables visible in proportion. ';
        }

        return $line . 'No rice, noodles, bread, dal, paneer, oil, or masala packets in frame.';
    }
    if (str_contains($style, 'peeled') && !str_contains($style, 'chopped')) {
        return $base . 'Peeled form only. Approved: ' . $approved . '.';
    }
    if (str_contains($style, 'diced')) {
        return $base . 'Uniform diced cubes; moist but not waterlogged.';
    }
    if (str_contains($style, 'chopped') || str_contains($style, 'sliced') || str_contains($style, 'fine chopped')) {
        return $base . 'Match cutting style: ' . $cuttingStyle . '.';
    }
    if (str_contains($style, 'grated')) {
        return $base . 'Fine grated strands.';
    }
    if (str_contains($style, 'shredded')) {
        return $base . 'Thin vegetable shreds.';
    }
    if (str_contains($style, 'cleaned')) {
        return $base . 'Cleaned leafy/floret form.';
    }
    if (str_contains($style, 'wedge')) {
        return $base . 'Clean lemon wedges.';
    }
    if (str_contains($style, 'shelled')) {
        return $base . 'Shelled peas; no pods.';
    }
    if (str_contains($style, 'salad')) {
        return $base . 'Salad-cut raw pieces; undressed.';
    }

    return $base . 'Show: ' . $approved . ' (' . $cuttingStyle . ').';
}

function withPackagingStyle(string $appearance): string
{
    return rtrim($appearance, '.') . '. ' . VEGGIE_TOKRI_PACKAGING_PHOTO;
}

$liveJson = $root . '/storage/indore-audit-raw/live-catalogue-export-final-content.json';
$postJson = $root . '/storage/indore-audit-raw/live-catalogue-export-2026-12-05-post-content.json';
$fallbackJson = $root . '/storage/indore-audit-raw/catalogue-sheets-post-launch-config.json';
$sourcePath = is_file($liveJson) ? $liveJson : (is_file($postJson) ? $postJson : $fallbackJson);
$json = json_decode((string) file_get_contents($sourcePath), true);
$productsById = [];
foreach (sheetToAssoc($json['Products'] ?? []) as $row) {
    $pid = (int) ($row['export_product_id'] ?? 0);
    if ($pid > 0) {
        $productsById[$pid] = $row;
    }
}

$attrsByCode = [];
foreach (sheetToAssoc($json['Attributes'] ?? []) as $row) {
    $code = (string) ($row['product_code'] ?? '');
    $label = trim((string) ($row['attribute_label'] ?? ''));
    $val = trim((string) ($row['attribute_value'] ?? ''));
    if ($code !== '' && $label !== '' && $val !== '') {
        $attrsByCode[$code][$label] = $val;
    }
}

$packsByCode = [];
foreach (sheetToAssoc($json['Variants'] ?? []) as $row) {
    $code = (string) ($row['product_code'] ?? '');
    $pack = trim((string) ($row['variant_name'] ?? ''));
    $sort = (int) ($row['sort_order'] ?? 0);
    if ($code === '' || $pack === '') {
        continue;
    }
    $packsByCode[$code][] = ['pack' => $pack, 'sort' => $sort];
}
foreach ($packsByCode as &$packs) {
    usort($packs, static fn ($a, $b) => $a['sort'] <=> $b['sort']);
    $seen = [];
    $uniq = [];
    foreach ($packs as $p) {
        if (isset($seen[$p['pack']])) {
            continue;
        }
        $seen[$p['pack']] = true;
        $uniq[] = $p['pack'];
    }
    $packs = $uniq;
}
unset($packs);

$launchIds = launchAttributeProductIds();
$targetIds = $launchIds;
foreach ($productsById as $pid => $row) {
    if (strtolower((string) ($row['status'] ?? '')) === 'published' && !in_array($pid, $launchIds, true)) {
        $targetIds[] = $pid;
    }
}
$targetIds = array_values(array_unique($targetIds));
sort($targetIds);

$fh = fopen($outPath, 'w');
if ($fh === false) {
    fwrite(STDERR, "Cannot write $outPath\n");
    exit(1);
}

fputcsv($fh, [
    'Product ID',
    'Product name',
    'Product slug',
    'Category',
    'Product description',
    'Actual cutting style',
    'Approved ingredients',
    'Ingredient proportions',
    'Available pack sizes',
    'Recommended image appearance',
    'Ingredients that must not appear in images',
]);

foreach ($targetIds as $pid) {
    if (!isset($productsById[$pid])) {
        continue;
    }
    $row = $productsById[$pid];
    $code = (string) ($row['product_code'] ?? ('P-' . $pid));
    $attrs = $attrsByCode[$code] ?? [];
    $pdpDesc = collapseText((string) ($row['full_description'] ?? $row['short_description'] ?? ''));
    $cutting = $attrs['Cutting Style'] ?? launchAttributeSpec($pid)['cutting_style'];
    $packList = isset($packsByCode[$code]) ? implode('; ', $packsByCode[$code]) : '';

    $approved = approvedFromAttrs($attrs, $pid);
    if ($approved === '' && isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['ingredients_attr'])) {
        $approved = (string) $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['ingredients_attr'];
    }
    $desc = $pdpDesc;
    $proportions = formatProportionsDefault($pid);
    $appearance = withPackagingStyle(appearanceDefault(
        (string) $row['category'],
        (string) ($row['product_type'] ?? ''),
        $cutting,
        $approved !== '' ? $approved : 'per production Ingredients attribute'
    ));
    $excluded = excludedDefault($pid, (string) $row['category'], (string) ($row['product_type'] ?? ''), $desc);

    fputcsv($fh, [
        (string) $pid,
        (string) $row['product_name'],
        (string) $row['slug'],
        (string) $row['category'],
        $desc,
        $cutting,
        $approved,
        $proportions,
        $packList,
        $appearance,
        $excluded,
    ]);
}

fclose($fh);
echo 'Wrote ' . count($targetIds) . ' rows to ' . $outPath . PHP_EOL;