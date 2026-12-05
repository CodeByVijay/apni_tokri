<?php

declare(strict_types=1);

/** Standard attribute values (same keys for every launch product). */
const LAUNCH_ATTR_NET_WEIGHT = 'As per selected variant';
const LAUNCH_ATTR_STORAGE = 'Keep refrigerated; follow product-pack instructions.';
const LAUNCH_ATTR_ALLERGENS = 'Cross-contact information to be confirmed.';

/** @var list<int> */
function launchAttributeProductIds(): array
{
    $ids = [];
    $fh = fopen(dirname(__DIR__, 2) . '/docs/INDORE_FINAL_LAUNCH_PRODUCTS.csv', 'r');
    $map = [
        'NEW-PEELED-ONION' => 60,
        'NEW-SLICED-ONION' => 61,
        'NEW-LEMON' => 62,
        'NEW-SARSON' => 63,
        'NEW-BATHUA' => 64,
        'NEW-ALOO-MATAR' => 65,
        'NEW-GAJAR-MATAR' => 66,
        'NEW-GREEN-CHILLI' => 67,
    ];
    while (($r = fgetcsv($fh)) !== false) {
        if (count($r) < 2 || str_starts_with(trim($r[0]), '---')) {
            break;
        }
        $id = trim($r[0]);
        if (ctype_digit($id)) {
            $ids[] = (int) $id;
        } elseif (isset($map[$id])) {
            $ids[] = $map[$id];
        }
    }
    fclose($fh);
    sort($ids);

    return $ids;
}

/**
 * Per-product cutting style, preparation, shelf life.
 * shelf_life_flag: confirmed | provisional | owner_review
 *
 * @return array{cutting_style:string,preparation:string,shelf_life:string,shelf_life_flag:string}
 */
function launchAttributeSpec(int $pid): array
{
    /** @var array<int, array{cutting_style:string,preparation:string,shelf_life:string,shelf_life_flag:string}> */
    static $spec = [
        1 => ['cutting_style' => 'Cut', 'preparation' => 'Ready to cook', 'shelf_life' => 'Consume as soon as possible', 'shelf_life_flag' => 'confirmed'],
        2 => ['cutting_style' => 'Peeled', 'preparation' => 'Ready for further cooking or chopping', 'shelf_life' => 'After Delivery 3–5 Days', 'shelf_life_flag' => 'confirmed'],
        3 => ['cutting_style' => 'Chopped', 'preparation' => 'Ready to cook', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'confirmed'],
        4 => ['cutting_style' => 'Peeled', 'preparation' => 'Ready for further chopping, grinding or cooking', 'shelf_life' => 'After Delivery 3–5 Days', 'shelf_life_flag' => 'confirmed'],
        5 => ['cutting_style' => 'Diced', 'preparation' => 'Ready to cook', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'confirmed'],
        6 => ['cutting_style' => 'Mixed Cut', 'preparation' => 'Add to your pulao preparation', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'confirmed'],
        8 => ['cutting_style' => 'Mixed Cut', 'preparation' => 'Cook and mash with your preferred pav bhaji masala', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'confirmed'],
        9 => ['cutting_style' => 'Mixed Cut', 'preparation' => 'Use in homemade poha preparation', 'shelf_life' => '1–2 Days', 'shelf_life_flag' => 'confirmed'],
        10 => ['cutting_style' => 'Mixed Cut', 'preparation' => 'Use in homemade upma preparation', 'shelf_life' => '1–2 Days', 'shelf_life_flag' => 'confirmed'],
        11 => ['cutting_style' => 'Mixed Cut', 'preparation' => 'Ready to cook', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'confirmed'],
        12 => ['cutting_style' => 'Chopped', 'preparation' => 'Ready to cook', 'shelf_life' => '1–2 Days', 'shelf_life_flag' => 'confirmed'],
        13 => ['cutting_style' => 'Diced', 'preparation' => 'Ready to cook', 'shelf_life' => '2–3 Days', 'shelf_life_flag' => 'confirmed'],
        14 => ['cutting_style' => 'Grated', 'preparation' => 'Ready for salads, paratha and cooking', 'shelf_life' => '1–2 Days', 'shelf_life_flag' => 'confirmed'],
        15 => ['cutting_style' => 'Shredded', 'preparation' => 'Ready for stir-fry and cooking', 'shelf_life' => '2–3 Days', 'shelf_life_flag' => 'confirmed'],
        16 => ['cutting_style' => 'Shelled', 'preparation' => 'Ready for cooking', 'shelf_life' => '2–3 Days', 'shelf_life_flag' => 'confirmed'],
        20 => ['cutting_style' => 'Chopped', 'preparation' => 'Use for preparing dal tadka', 'shelf_life' => '2–3 Days', 'shelf_life_flag' => 'confirmed'],
        22 => ['cutting_style' => 'Sliced', 'preparation' => 'Rinse if required and cook thoroughly according to your recipe.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        23 => ['cutting_style' => 'Sliced', 'preparation' => 'Use in your preferred recipe. Avoid excess moisture before frying.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        24 => ['cutting_style' => 'Diced', 'preparation' => 'Rinse if required and cook immediately. Natural browning may occur after cutting.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        25 => ['cutting_style' => 'Chopped', 'preparation' => 'Rinse if required and cook according to your recipe.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        27 => ['cutting_style' => 'Diced', 'preparation' => 'Rinse if required and cook according to your recipe.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        29 => ['cutting_style' => 'Chopped', 'preparation' => 'Rinse if required and cook according to your recipe.', 'shelf_life' => '1–2 days – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        30 => ['cutting_style' => 'Cleaned', 'preparation' => 'Rinse thoroughly before cooking and remove any visible impurities.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        33 => ['cutting_style' => 'Diced', 'preparation' => 'Rinse before cooking and use according to your recipe.', 'shelf_life' => '1–2 days – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        36 => ['cutting_style' => 'Cleaned', 'preparation' => 'Rinse thoroughly before cooking unless a validated washing process is confirmed.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        37 => ['cutting_style' => 'Cleaned', 'preparation' => 'Rinse thoroughly before cooking unless a validated washing process is confirmed.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        38 => ['cutting_style' => 'Chopped', 'preparation' => 'Rinse before use unless a validated washing process is confirmed.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        45 => ['cutting_style' => 'Chopped', 'preparation' => 'Rinse before use unless a validated washing process is confirmed.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        47 => ['cutting_style' => 'Cleaned', 'preparation' => 'Rinse before use unless a validated washing process is confirmed.', 'shelf_life' => '2–3 days – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        54 => ['cutting_style' => 'Mixed Cut', 'preparation' => 'Ready to cook', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'owner_review'],
        55 => ['cutting_style' => 'Mixed Cut', 'preparation' => 'Ready to cook', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'owner_review'],
        56 => ['cutting_style' => 'Mixed Cut', 'preparation' => 'Ready to cook', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'owner_review'],
        60 => ['cutting_style' => 'Peeled', 'preparation' => 'Ready to cook', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'owner_review'],
        61 => ['cutting_style' => 'Sliced', 'preparation' => 'Ready to cook', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'owner_review'],
        62 => ['cutting_style' => 'Wedges', 'preparation' => 'Ready for garnish or cooking', 'shelf_life' => '1–2 Days', 'shelf_life_flag' => 'owner_review'],
        63 => ['cutting_style' => 'Cleaned', 'preparation' => 'Rinse thoroughly before cooking unless a validated washing process is confirmed.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        64 => ['cutting_style' => 'Cleaned', 'preparation' => 'Rinse thoroughly before cooking unless a validated washing process is confirmed.', 'shelf_life' => '1 day – provisional refrigerated handling target', 'shelf_life_flag' => 'provisional'],
        65 => ['cutting_style' => 'Mixed Cut', 'preparation' => 'Ready to cook', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'owner_review'],
        66 => ['cutting_style' => 'Mixed Cut', 'preparation' => 'Ready to cook', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'owner_review'],
        67 => ['cutting_style' => 'Chopped', 'preparation' => 'Ready for further cooking', 'shelf_life' => 'After Delivery 1–2 Days', 'shelf_life_flag' => 'owner_review'],
    ];

    return $spec[$pid] ?? [
        'cutting_style' => 'Mixed Cut',
        'preparation' => 'Ready to cook',
        'shelf_life' => 'After Delivery 1–2 Days',
        'shelf_life_flag' => 'owner_review',
    ];
}

/** @return list<string> */
function launchStandardAttributeKeys(): array
{
    return ['Net Weight', 'Cutting Style', 'Storage', 'Preparation', 'Shelf Life', 'Allergens'];
}

/** Keys replaced by the launch standard set (removed on save). */
/** @return list<string> */
function launchDeprecatedAttributeKeys(): array
{
    return ['Cut type'];
}