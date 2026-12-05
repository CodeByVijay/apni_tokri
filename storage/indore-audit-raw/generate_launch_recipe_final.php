<?php
declare(strict_types=1);

$docs = dirname(__DIR__, 2) . '/docs';
$out = $docs . '/INDORE_LAUNCH_RECIPE_CONFIGURATION_FINAL.csv';

/** Production material IDs (verified Purchase Rates UI, 5 Dec 2026). */
const M = [
    'BHINDI' => [1, 'BHINDI', 'Bhindi'],
    'TOMATO' => [2, 'TOMATO', 'Tomato'],
    'ONION' => [3, 'ONION', 'Onion'],
    'POTATO' => [4, 'POTATO-ALOO', 'Potato (Aloo)'],
    'GREEN-CHILLI' => [9, 'GREEN-CHILLI-HARI-MIRCH', 'Green Chilli (Hari Mirch)'],
    'GINGER' => [11, 'GINGER-ADRAK', 'Ginger (Adrak)'],
    'GARLIC' => [12, 'GARLIC-LAHSUN', 'Garlic (Lahsun)'],
    'BRINJAL' => [15, 'BRINJAL-BAINGAN', 'Brinjal (Baingan)'],
    'CAULIFLOWER' => [18, 'CAULIFLOWER-PHOOL-GOBHI', 'Cauliflower (Phool Gobhi)'],
    'CABBAGE' => [19, 'CABBAGE-PATTA-GOBHI', 'Cabbage (Patta Gobhi)'],
    'CARROT' => [22, 'ORANGE-CARROT', 'Orange Carrot'],
    'PEAS' => [23, 'GREEN-PEAS-MATAR', 'Green Peas (Matar)'],
    'FRENCH-BEANS' => [24, 'FRENCH-BEANS', 'French Beans'],
    'LEMON' => [26, 'LEMON', 'Lemon'],
    'BOTTLE-GOURD' => [32, 'BOTTLE-GOURD-LAUKI', 'Bottle Gourd (Lauki)'],
    'BITTER' => [35, 'BITTER-GOURD-KARELA', 'Bitter Gourd (Karela)'],
    'CAPSICUM' => [37, 'GREEN-CAPSICUM', 'Green Capsicum'],
    'RIDGE' => [38, 'RIDGE-GOURD-TURAI', 'Ridge Gourd (Turai)'],
    'TINDA' => [44, 'ROUND-GOURD-TINDA', 'Round Gourd (Tinda)'],
    'PUMPKIN' => [47, 'PUMPKIN-KADDU', 'Pumpkin (Kaddu)'],
    'SPINACH' => [51, 'SPINACH-PALAK', 'Spinach (Palak)'],
    'METHI' => [57, 'FENUGREEK-LEAVES-METHI', 'Fenugreek Leaves (Methi)'],
    'CORIANDER-LEAVES' => [60, 'CORIANDER-LEAVES-DHANIYA', 'Coriander Leaves (Dhaniya)'],
    'CURRY' => [66, 'CURRY-LEAVES-KADI-PATTA', 'Curry Leaves (Kadi Patta)'],
    'MUSTARD' => [69, 'MUSTARD-LEAVES-SARSON', 'Mustard Leaves (Sarson)'],
    'BATHUA' => [72, 'BATHUA', 'Bathua'],
    'SPRING' => [73, 'SPRING-ONION', 'Spring Onion'],
];

function mat(string $key): array
{
  if (!isset(M[$key])) {
      throw new InvalidArgumentException("Unknown material key: $key");
  }

  return M[$key];
}

function single(string $pid, string $name, string $key, float $wastage, string $notes = ''): array
{
  [$id, $code, $mname] = mat($key);

  return [
      $pid, $name, 'base', '(all active variants)', 'finished=variant pack weight', 'g',
      (string) $id, $code, $mname, 'usable=finished_qty', 'g', (string) $wastage,
      '0', '1', 'READY_FOR_ADMIN', $notes,
  ];
}

function rtc(string $pid, string $name, array $ingredients, string $baseline, string $notes = ''): array
{
  $rows = [];
  foreach ($ingredients as $ing) {
      [$key, $grams, $wastage] = $ing;
      [$id, $code, $mname] = mat($key);
      $rows[] = [
          $pid, $name, 'base', $baseline, 'finished=variant pack weight', 'g',
          (string) $id, $code, $mname, (string) $grams, 'g', (string) $wastage,
          '0', '1', 'READY_FOR_ADMIN', $notes,
      ];
  }

  return $rows;
}

$header = [
    'export_product_id', 'product_name', 'recipe_scope', 'variant_reference', 'finished_weight_rule', 'finished_unit',
    'raw_material_id', 'material_code', 'material_name', 'usable_qty', 'qty_unit', 'wastage_pct',
    'variant_scope_id', 'recipe_multiplier', 'status', 'admin_notes',
];

$rows = [];

// —— Fresh & Chopped (single-ingredient) ——
$rows[] = single('5', 'Peeled & Diced Potato', 'POTATO', 8);
$rows[] = single('NEW-PEELED-ONION', 'Peeled Onion', 'ONION', 10, 'Create product first');
$rows[] = single('3', 'Chopped Onion', 'ONION', 10);
$rows[] = single('NEW-SLICED-ONION', 'Sliced Onion', 'ONION', 10, 'Create product first');
$rows[] = single('12', 'Chopped Tomato', 'TOMATO', 5);
$rows[] = single('2', 'Peeled Garlic', 'GARLIC', 8);
$rows[] = single('4', 'Peeled Ginger', 'GINGER', 8);
$rows[] = single('NEW-GREEN-CHILLI', 'Peeled & Chopped Green Chilli', 'GREEN-CHILLI', 12, 'Create product first');
$rows[] = single('38', 'Chopped Coriander Leaves (Dhaniya)', 'CORIANDER-LEAVES', 12);
$rows[] = single('47', 'Fresh Curry Leaves (Kadi Patta)', 'CURRY', 12);
$rows[] = single('NEW-LEMON', 'Cleaned Lemon (Wedges)', 'LEMON', 8, 'Create product first');
$rows[] = single('23', 'Chopped Okra (Bhindi)', 'BHINDI', 15);
$rows[] = single('1', 'Cut Lauki (Bottle Gourd)', 'BOTTLE-GOURD', 8, 'FIX: replace Ash Gourd (ID 50) with Bottle Gourd (ID 32)');
$rows[] = single('30', 'Cauliflower Florets', 'CAULIFLOWER', 8);
$rows[] = single('15', 'Shredded Cabbage', 'CABBAGE', 8);
$rows[] = single('13', 'Chopped Capsicum', 'CAPSICUM', 8);
$rows[] = single('29', 'Chopped French Beans', 'FRENCH-BEANS', 8);
$rows[] = single('14', 'Grated Carrot', 'CARROT', 8);
$rows[] = single('24', 'Diced Brinjal (Baingan)', 'BRINJAL', 8);
$rows[] = single('27', 'Chopped Tinda', 'TINDA', 8);
$rows[] = single('25', 'Chopped Ridge Gourd (Turai)', 'RIDGE', 8);
$rows[] = single('33', 'Diced Pumpkin (Kaddu)', 'PUMPKIN', 8);
$rows[] = single('22', 'Chopped Bitter Gourd (Karela)', 'BITTER', 8);
$rows[] = single('16', 'Fresh Shelled Green Peas', 'PEAS', 8, 'Shelled peas ID 23 only');
$rows[] = single('36', 'Cleaned Spinach (Palak)', 'SPINACH', 12);
$rows[] = single('37', 'Cleaned Fenugreek Leaves (Methi)', 'METHI', 12);
$rows[] = single('NEW-SARSON', 'Cleaned Mustard Greens (Sarson)', 'MUSTARD', 12, 'Create product first');
$rows[] = single('NEW-BATHUA', 'Cleaned Bathua', 'BATHUA', 12, 'Create product first');
$rows[] = single('45', 'Chopped Spring Onion', 'SPRING', 8);

// —— RTC kits (baseline = 2-serving / smallest launch pack; scale via recipe_multiplier or variant rows) ——
$rows = array_merge($rows, rtc('9', 'Indori Poha Topping Kit', [
    ['ONION', 40, 10],
    ['TOMATO', 20, 5],
    ['PEAS', 15, 8],
    ['POTATO', 15, 8],
], '2-serving / 200g class', 'No seed spices'));

$rows = array_merge($rows, rtc('56', 'Bhindi Masala Kit', [
    ['BHINDI', 300, 15],
], '2-serving pack (scale: 4s=600g, 6s=1000g usable bhindi)', 'Verified production Dec 2025 — update bhindi rate to 55/kg'));

$rows = array_merge($rows, rtc('6', 'Veg Pulao Mix', [
    ['TOMATO', 40, 5],
    ['CARROT', 30, 8],
    ['FRENCH-BEANS', 30, 8],
    ['PEAS', 25, 8],
    ['CAPSICUM', 25, 8],
], '200g pack baseline (scale for 400/500g)', 'No seed spices'));

$rows = array_merge($rows, rtc('8', 'Pav Bhaji Mix', [
    ['POTATO', 120, 8],
    ['TOMATO', 60, 5],
    ['CAPSICUM', 40, 8],
    ['PEAS', 30, 8],
    ['CAULIFLOWER', 30, 8],
], '250g pack baseline (scale for 500g/1kg)', 'No seed spices'));

$rows = array_merge($rows, rtc('11', 'Daily Sabzi Mix', [
    ['POTATO', 50, 8],
    ['CARROT', 40, 8],
    ['FRENCH-BEANS', 35, 8],
    ['CAULIFLOWER', 35, 8],
], '250g pack baseline', 'No seed spices'));

$rows = array_merge($rows, rtc('55', 'Aloo Gobi Masala Kit', [
    ['POTATO', 80, 8],
    ['CAULIFLOWER', 70, 8],
    ['ONION', 30, 10],
    ['TOMATO', 25, 5],
], '2-serving pack', 'No seed spices'));

$rows = array_merge($rows, rtc('NEW-ALOO-MATAR', 'Aloo Matar Preparation Kit', [
    ['POTATO', 90, 8],
    ['PEAS', 60, 8],
    ['ONION', 25, 10],
    ['TOMATO', 20, 5],
], '250g baseline', 'Create product; no seed spices'));

$rows = array_merge($rows, rtc('NEW-GAJAR-MATAR', 'Gajar Matar Preparation Kit', [
    ['CARROT', 80, 8],
    ['PEAS', 60, 8],
    ['ONION', 20, 10],
], '250g baseline', 'Create product; no seed spices'));

$rows = array_merge($rows, rtc('54', 'Masala Khichdi Kit', [
    ['POTATO', 40, 8],
    ['PEAS', 35, 8],
    ['CARROT', 30, 8],
    ['ONION', 25, 10],
], '2-serving pack', 'No cumin/coriander seeds unless owner adds dry spices to SKU'));

$rows = array_merge($rows, rtc('10', 'Upma Vegetable Mix', [
    ['ONION', 30, 10],
    ['CARROT', 25, 8],
    ['FRENCH-BEANS', 20, 8],
    ['PEAS', 15, 8],
], '200g pack baseline', 'No seed spices'));

$rows = array_merge($rows, rtc('20', 'Dal Tadka Preparation Kit', [
    ['TOMATO', 40, 5],
    ['ONION', 35, 10],
    ['GARLIC', 5, 8],
    ['GINGER', 5, 8],
], '200g pack baseline', 'Tadka veg only — no cumin/coriander seeds in kit'));

$fh = fopen($out, 'w');
fputcsv($fh, $header);
foreach ($rows as $row) {
    fputcsv($fh, $row);
}
fclose($fh);

echo "Wrote " . count($rows) . " ingredient rows to $out\n";