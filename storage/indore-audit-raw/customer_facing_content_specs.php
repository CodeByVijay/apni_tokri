<?php

declare(strict_types=1);

/**
 * Customer-facing copy derived from finalized recipes / catalogue specs (not costing UI).
 * Used by launch_production_content_cleanup_all.php only — does not change recipes or prices.
 */

require_once __DIR__ . '/launch_attributes_data.php';
require_once __DIR__ . '/launch_matrix_data.php';
require_once __DIR__ . '/catalogue_four_products_data.php';
require_once __DIR__ . '/catalogue_non_launch_rtc.php';

const CUSTOMER_STORAGE = 'Keep refrigerated; follow the use-by date on the pack.';
const CUSTOMER_NET_WEIGHT = 'As per selected pack size';

/** Grocery-style ingredient names (material id => label). */
const CUSTOMER_MATERIAL_LABEL = [
    1 => 'Fresh bhindi (okra)',
    2 => 'Fresh tomato',
    3 => 'Fresh onion',
    4 => 'Fresh potato',
    9 => 'Fresh green chilli',
    11 => 'Fresh ginger',
    12 => 'Fresh garlic',
    15 => 'Fresh brinjal (eggplant)',
    16 => 'Fresh small brinjal',
    18 => 'Fresh cauliflower',
    19 => 'Fresh cabbage',
    22 => 'Fresh carrot',
    23 => 'Fresh shelled green peas',
    24 => 'Fresh French beans',
    26 => 'Fresh lemon',
    32 => 'Fresh bottle gourd (lauki)',
    35 => 'Fresh bitter gourd (karela)',
    37 => 'Fresh green capsicum',
    38 => 'Fresh ridge gourd (turai)',
    44 => 'Fresh round gourd (tinda)',
    46 => 'Fresh cucumber',
    47 => 'Fresh pumpkin (kaddu)',
    51 => 'Fresh spinach (palak)',
    57 => 'Fresh fenugreek leaves (methi)',
    58 => 'Fresh beetroot',
    60 => 'Fresh coriander leaves',
    62 => 'Fresh drumstick',
    66 => 'Fresh curry leaves',
    69 => 'Fresh mustard greens (sarson)',
    72 => 'Fresh bathua',
    73 => 'Fresh spring onion',
];

/** @return list<int> */
function recipeMaterialIdsForProduct(int $pid): array
{
    global $LAUNCH_RTC, $LAUNCH_SINGLES;

    if (isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['ings'])) {
        $ings = $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['ings'];
    } elseif (isset($GLOBALS['CATALOGUE_NON_LAUNCH_RTC'][$pid]['ings'])) {
        $ings = $GLOBALS['CATALOGUE_NON_LAUNCH_RTC'][$pid]['ings'];
    } elseif (isset($LAUNCH_RTC[$pid]['ings'])) {
        $ings = $LAUNCH_RTC[$pid]['ings'];
    } elseif (isset($LAUNCH_RTC[$pid]['mode']) && $LAUNCH_RTC[$pid]['mode'] === 'bhindi') {
        return [(int) $LAUNCH_RTC[$pid]['material']];
    } else {
        foreach ($LAUNCH_SINGLES as $row) {
            if ((int) $row['pid'] === $pid) {
                return [(int) $row['material']];
            }
        }

        return [];
    }

    $ids = [];
    foreach ($ings as $trip) {
        $ids[] = (int) $trip[0];
    }

    return $ids;
}

function customerMaterialLabel(int $materialId): string
{
    return CUSTOMER_MATERIAL_LABEL[$materialId] ?? ('Fresh vegetable (material #' . $materialId . ')');
}

function customerIngredientsLine(int $pid): string
{
    if (isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['ingredients_attr'])) {
        return (string) $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['ingredients_attr'];
    }

    $ids = recipeMaterialIdsForProduct($pid);
    if ($ids === []) {
        return '';
    }

    if ($pid === 56) {
        return 'Bhindi (okra) only';
    }

    $singleCut = [
        1 => 'Fresh bottle gourd (lauki), peeled and cut',
        3 => 'Fresh onion, chopped',
        5 => 'Fresh potato, peeled and diced',
        12 => 'Fresh tomato, chopped',
        13 => 'Fresh green capsicum, diced',
        14 => 'Fresh carrot, grated',
        15 => 'Fresh cabbage, shredded',
        22 => 'Fresh bitter gourd (karela), sliced',
        23 => 'Fresh bhindi (okra), sliced',
        24 => 'Fresh brinjal (eggplant), diced',
        25 => 'Fresh ridge gourd (turai), chopped',
        27 => 'Fresh round gourd (tinda), chopped',
        29 => 'Fresh French beans, chopped',
        30 => 'Fresh cauliflower florets',
        33 => 'Fresh pumpkin (kaddu), diced',
        36 => 'Fresh spinach (palak), cleaned',
        37 => 'Fresh fenugreek leaves (methi), cleaned',
        38 => 'Fresh coriander leaves, chopped',
        45 => 'Fresh spring onion, chopped',
        60 => 'Fresh onion, peeled',
        61 => 'Fresh onion, sliced',
        63 => 'Fresh mustard greens (sarson), cleaned',
        64 => 'Fresh bathua, cleaned',
    ];
    if (isset($singleCut[$pid])) {
        return $singleCut[$pid];
    }

    if (count($ids) === 1 && in_array($pid, [2, 4, 16, 47, 62, 67], true)) {
        return match ($pid) {
            2 => 'Fresh garlic, peeled',
            4 => 'Fresh ginger, peeled',
            16 => 'Fresh shelled green peas',
            47 => 'Fresh curry leaves',
            62 => 'Fresh lemon, cleaned and cut into wedges',
            67 => 'Fresh green chilli, peeled and chopped',
            default => customerMaterialLabel($ids[0]),
        };
    }

    $labels = [];
    foreach ($ids as $id) {
        $labels[] = customerMaterialLabel($id);
    }
    $labels = array_values(array_unique($labels));

  if (count($labels) > 1) {
      $last = array_pop($labels);

      return implode(', ', $labels) . ' and ' . $last;
  }

    return $labels[0] ?? '';
}

/** Text after ingredient list in long description (RTC / kits). */
function customerNotIncludedLine(int $pid): string
{
    return match ($pid) {
        6 => 'Rice, oil, whole spices and salt are not included.',
        7 => 'Rice, noodles, sauces, salt and seasoning are not included.',
        8 => 'Pav, butter, oil, salt and pav bhaji masala are not included.',
        9 => 'Poha, sev, namkeen, lemon and spices are not included.',
        10 => 'Rava (semolina), oil, salt and seasoning are not included.',
        11 => 'Oil, salt and spices are not included.',
        17 => 'Salad dressings and seasonings are not included.',
        18 => 'Dal, tamarind and sambhar masala are not included.',
        19 => 'Chickpeas, chole masala, oil and salt are not included.',
        20 => 'Dal, ghee, oil and spices are not included.',
        21 => 'Paneer, spices and oil are not included.',
        54 => 'Rice, moong dal, spices, oil and salt are not included.',
        55 => 'Oil, spices and salt are not included.',
        56 => 'Onion, tomato, green chilli, coriander, oil and masala are not included.',
        57 => 'Spices, oil, green chilli, coriander and ginger are not included.',
        65, 66 => 'Oil, spices and salt are not included.',
        default => '',
    };
}

function customerCuttingStyle(int $pid): string
{
    if (isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['cutting_style'])) {
        return (string) $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['cutting_style'];
    }

    return launchAttributeSpec($pid)['cutting_style'];
}

function customerPreparation(int $pid): string
{
    if (isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['preparation'])) {
        return (string) $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['preparation'];
    }

    $owner = [
        54 => 'Use the vegetables while cooking masala khichdi; add rice, moong dal and spices separately at home.',
        56 => 'Cook with your own onion, tomato, spices and oil at home.',
        57 => 'Stuff hollowed capsicum with the potato-onion mix; cook with your preferred masala at home.',
    ];
    if (isset($owner[$pid])) {
        return $owner[$pid];
    }

    $p = launchAttributeSpec($pid)['preparation'];
    $p = str_ireplace('unless a validated washing process is confirmed', 'if needed', $p);
    $p = preg_replace('/\s*[–-]\s*provisional refrigerated handling target/i', '', $p) ?? $p;
    $p = trim(preg_replace('/\s+/', ' ', $p) ?? $p);

    return $p;
}

function customerShelfLife(int $pid): string
{
    if (isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['shelf_life'])) {
        return (string) $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['shelf_life'];
    }

    $spec = launchAttributeSpec($pid);
    if ($spec['shelf_life_flag'] === 'confirmed') {
        return $spec['shelf_life'];
    }
    if ($spec['shelf_life_flag'] === 'provisional') {
        return 'Keep refrigerated; use soon after delivery';
    }

    return 'Keep refrigerated; follow the use-by date on the pack';
}

function cleanCustomerDescriptionBody(string $html): string
{
    $t = str_replace(["\r\n", "\r"], "\n", $html);
    $t = str_ireplace('Apni Tokri', 'Veggie Tokri', $t);
    $t = preg_replace('/Only describe this product as ready to eat after[^.\n]*\./i', '', $t) ?? $t;
    $t = preg_replace('/subject to final approved recipe\.?/i', '', $t) ?? $t;
    $t = preg_replace('/Ingredients:\s*Preserve the existing[^.\n]*\./i', '', $t) ?? $t;
    $t = preg_replace('/\n*Ingredients:[^\n]+/i', '', $t) ?? $t;
    $t = preg_replace('/\n*(Storage|Keep refrigerated)[^\n]*/i', '', $t) ?? $t;
    $t = trim(preg_replace("/\n{3,}/", "\n\n", $t) ?? $t);

    return trim($t);
}

function finalizeLongDescription(int $pid, string $existingHtml): string
{
    if (isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['description'])) {
        $body = (string) $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['description'];
    } elseif (isset($GLOBALS['CATALOGUE_DESC_UPDATES'][$pid]['description'])) {
        $body = (string) $GLOBALS['CATALOGUE_DESC_UPDATES'][$pid]['description'];
    } else {
        $body = cleanCustomerDescriptionBody($existingHtml);
    }

    $ing = customerIngredientsLine($pid);
    if ($ing === '') {
        return $body;
    }

    $suffix = "\n\nIngredients: {$ing}";
    $not = customerNotIncludedLine($pid);
    if ($not !== '') {
        $suffix .= '. ' . $not;
    } elseif (count(recipeMaterialIdsForProduct($pid)) === 1 && !str_contains(strtolower($ing), 'mix')) {
        $suffix .= '. No oil, salt or masala added';
    } else {
        $suffix .= ' (vegetable preparation only)';
    }
    $suffix .= ".\n\n" . CUSTOMER_STORAGE;

    if (str_contains($body, 'Ingredients:')) {
        $body = cleanCustomerDescriptionBody($body);
    }

    return trim($body) . $suffix;
}

function customerShortDescription(int $pid, string $existing): string
{
    if (isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['tagline'])) {
        return (string) $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['tagline'];
    }
    if (isset($GLOBALS['CATALOGUE_DESC_UPDATES'][$pid]['tagline'])) {
        return (string) $GLOBALS['CATALOGUE_DESC_UPDATES'][$pid]['tagline'];
    }

    $e = trim($existing);
    $e = str_ireplace('Apni Tokri', 'Veggie Tokri', $e);
    if ($e !== '' && !preg_match('/preserve the existing/i', $e)) {
        return $e;
    }

    return match ($pid) {
        8 => 'Homemade pav bhaji with less chopping — prepared vegetables only.',
        9 => 'Prepared vegetable toppings for Indori poha; poha and sev not included.',
        10 => 'Prepared vegetables for upma; rava and seasoning not included.',
        11 => 'Everyday mixed vegetables for homemade sabzi; spices not included.',
        20 => 'Chopped onion, tomato, garlic and ginger for dal tadka; dal, spices and green chilli not included.',
        default => $e,
    };
}

function customerMetaTitle(int $pid, string $productName): string
{
    if (isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['meta_title'])) {
        return (string) $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['meta_title'];
    }

    return $productName . ' in Indore | Veggie Tokri';
}

function customerMetaDescription(int $pid, string $productName, string $ingredients): string
{
    if (isset($GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['meta_description'])) {
        return (string) $GLOBALS['CATALOGUE_FOUR_PRODUCTS'][$pid]['meta_description'];
    }

    $ingShort = mb_substr($ingredients, 0, 120);

    return match ($pid) {
        54 => 'Masala khichdi vegetable prep kit in Indore. Potato, peas, carrot and onion only — rice, dal and spices not included.',
        56 => 'Bhindi masala preparation kit in Indore. Pack contains prepared bhindi only.',
        57 => 'Bharwa shimla mirch prep kit in Indore. Hollowed capsicum with potato and onion — not pre-stuffed.',
        8 => 'Pav bhaji vegetable mix in Indore. Prepared vegetables only — add pav, butter and masala while cooking.',
        9 => 'Indori poha topping kit in Indore. Vegetable toppings only — add poha and finish at home.',
        10 => 'Upma vegetable mix in Indore. Prepared vegetables for homemade upma.',
        11 => 'Daily sabzi vegetable mix in Indore. Prepared mixed vegetables for everyday cooking.',
        20 => 'Dal tadka preparation kit in Indore. Chopped aromatics for homemade dal tadka.',
        default => 'Order ' . $productName . ' from Veggie Tokri in Indore.' . ($ingShort !== '' ? ' ' . $ingShort . '.' : ''),
    };
}

/**
 * @return array{
 *   short_description:string,
 *   description:string,
 *   ingredients:string,
 *   preparation:string,
 *   cutting_style:string,
 *   shelf_life:string,
 *   meta_title:string,
 *   meta_description:string
 * }
 */
function buildCustomerCopy(int $pid, string $productName, string $existingHtml, string $existingShort): array
{
    $ingredients = customerIngredientsLine($pid);
    if ($ingredients === '') {
        throw new RuntimeException("No recipe-based ingredients for PID $pid — manual review required");
    }

    return [
        'short_description' => customerShortDescription($pid, $existingShort),
        'description' => finalizeLongDescription($pid, $existingHtml),
        'ingredients' => $ingredients,
        'preparation' => customerPreparation($pid),
        'cutting_style' => customerCuttingStyle($pid),
        'shelf_life' => customerShelfLife($pid),
        'meta_title' => customerMetaTitle($pid, $productName),
        'meta_description' => customerMetaDescription($pid, $productName, $ingredients),
    ];
}

/** @return list<int> */
function finalizedFortySixProductIds(): array
{
    $ids = launchAttributeProductIds();
    foreach ([7, 17, 18, 19, 21, 57] as $extra) {
        if (!in_array($extra, $ids, true)) {
            $ids[] = $extra;
        }
    }
    sort($ids);

    return $ids;
}