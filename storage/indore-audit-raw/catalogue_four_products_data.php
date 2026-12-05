<?php

declare(strict_types=1);

/**
 * Owner-approved recipes for remaining published catalogue (Dec 2025).
 * Grams are usable finished weights at baseline_g (sum = baseline_g); scaled per variant via recipe_multiplier.
 *
 * @var array<int, array<string, mixed>>
 */
$CATALOGUE_FOUR_PRODUCTS = [
    7 => [
        'margin_pct' => 35.0,
        'baseline_g' => 100,
        'ings' => [[22, 25, 8], [19, 25, 8], [24, 20, 8], [37, 20, 8], [73, 10, 8]],
        'variants' => [
            ['sku' => 'VT-RC-FRN-100', 'g' => 100],
            ['sku' => 'VT-RC-FRN-200', 'g' => 200],
            ['sku' => 'VT-RC-FRN-400', 'g' => 400],
        ],
        'ingredients_attr' => 'Fresh carrot, fresh cabbage, fresh French beans, fresh capsicum and fresh spring onion',
        'cutting_style' => 'Mixed Cut',
        'preparation' => 'Add to your rice or noodles with sauces and seasonings while cooking',
        'shelf_life' => 'After Delivery 1–2 Days',
        'meta_title' => 'Fried Rice & Noodles Veg Mix Online in Indore | Veggie Tokri',
        'meta_description' => 'Prepare fried rice and noodles with less chopping. Order ready-to-cook Fried Rice & Noodles Veg Mix online in Indore.',
        'tagline' => 'Making fried rice or noodles after a long day? Get the vegetables ready before the pan heats up.',
        'description' => "Fried rice and noodles are popular quick meals, but cutting several vegetables for one dish takes extra time.\n\nVeggie Tokri Fried Rice & Noodles Veg Mix brings together prepared vegetables for your favourite homemade Chinese-style recipes.\n\nJust add your rice or noodles, sauces and seasonings while cooking. Ideal for hostel meals, quick evening dinners and weekend snacks.\n\nIngredients: Carrot, cabbage, French beans, capsicum and spring onion (vegetable mix only). Rice, noodles, sauces, salt and masala are not included.\n\nKeep refrigerated and follow the use-by date printed on the pack.",
    ],
    17 => [
        'margin_pct' => 30.0,
        'baseline_g' => 200,
        'ings' => [[46, 80, 8], [22, 50, 8], [58, 30, 8], [2, 40, 5]],
        'variants' => [
            ['sku' => 'VT-RC-FSM-200', 'g' => 200],
            ['sku' => 'VT-RC-FSM-400', 'g' => 400],
            ['sku' => 'VT-RC-FSM-500', 'g' => 500],
        ],
        'ingredients_attr' => 'Fresh cucumber, fresh carrot, fresh beetroot and fresh tomato',
        'cutting_style' => 'Salad-size chopped pieces',
        'preparation' => 'Ready for further preparation; not validated as ready-to-eat',
        'shelf_life' => '1 Day',
        'meta_title' => 'Fresh Salad Mix Online in Indore | Veggie Tokri',
        'meta_description' => 'Looking for a convenient salad option? Order prepared Fresh Salad Mix online in Indore for an easy lunch or dinner side.',
        'tagline' => 'Some days you just want a simple salad without getting out the chopping board.',
        'description' => "Some days you just want a simple salad without getting out the chopping board. Veggie Tokri Fresh Salad Mix brings together prepared vegetables for an easy side with lunch or dinner.\n\nServe with your regular homemade meals or use it to make a quick salad bowl.\n\nIngredients: Cucumber, carrot, beetroot and tomato (vegetable mix only). Dressings and seasonings are not included.\n\nOnly describe this product as ready to eat after the washing, handling and food-safety process has been validated.",
    ],
    18 => [
        'margin_pct' => 35.0,
        'baseline_g' => 250,
        'ings' => [[32, 50, 8], [47, 50, 8], [62, 37.5, 8], [16, 37.5, 8], [22, 37.5, 8], [2, 37.5, 5]],
        'variants' => [
            ['sku' => 'VT-RC-SVM-250', 'g' => 250],
            ['sku' => 'VT-RC-SVM-500', 'g' => 500],
            ['sku' => 'VT-RC-SVM-1000', 'g' => 1000],
        ],
        'ingredients_attr' => 'Fresh bottle gourd, fresh pumpkin, fresh drumstick, fresh brinjal, fresh carrot and fresh tomato',
        'cutting_style' => 'Sambhar-size chopped vegetables',
        'preparation' => 'Add to boiling dal and cook with preferred sambhar masala',
        'shelf_life' => '1–2 Days',
        'meta_title' => 'Sambhar Vegetable Mix Online in Indore | Veggie Tokri',
        'meta_description' => 'Make homemade sambhar easier with prepared vegetables. Buy Sambhar Vegetable Mix online in Indore from Veggie Tokri.',
        'tagline' => 'Good sambhar takes a little preparation, but chopping several vegetables need not be another job.',
        'description' => "Good sambhar takes a little preparation, but chopping several vegetables need not be another job. Veggie Tokri Sambhar Vegetable Mix brings together prepared vegetables for homemade sambhar.\n\nUseful for weekend meals, family lunches and anyone who enjoys South Indian-style cooking at home.\n\nIngredients: Bottle gourd, pumpkin, drumstick, brinjal, carrot and tomato (vegetable mix only). Dal, tamarind and sambhar masala are not included.",
    ],
    57 => [
        'margin_pct' => 35.0,
        'baseline_g' => 300,
        // Usable grams at 300g pack (60% / 30% / 10% of net pack weight).
        'ings' => [[37, 180, 8], [4, 90, 8], [3, 30, 10]],
        'variants' => [
            ['sku' => 'VT-RC-BSK-2S', 'g' => 300, 'name' => '2-serving pack'],
            ['sku' => 'VT-RC-BSK-4S', 'g' => 600, 'name' => '4-serving pack'],
            ['sku' => 'VT-RC-BSK-6S', 'g' => 900, 'name' => '6-serving family pack'],
        ],
        'ingredients_attr' => 'Fresh capsicum, fresh potato and fresh onion (stuffing vegetable mix)',
        'cutting_style' => 'Mixed Cut',
        'preparation' => 'Stuff capsicum with prepared vegetables and cook with your preferred masala',
        'shelf_life' => 'After Delivery 1–2 Days',
        'meta_title' => 'Bharwa Shimla Mirch Kit Online in Indore – Veggie Tokri',
        'meta_description' => 'Prepare stuffed capsicum at home with less chopping. Order Bharwa Shimla Mirch Kit online in Indore from Veggie Tokri.',
        'tagline' => 'Homemade stuffed capsicum with prepared stuffing vegetables.',
        'description' => "Kit for homemade stuffed capsicum (bharwa shimla mirch). Prepared capsicum, potato and onion for the stuffing mix.\n\nCook with your preferred spices and oil at home. This vegetable preparation kit does not include pre-mixed masala or pre-stuffed capsicum.\n\nIngredients: Capsicum, potato and onion (vegetable mix only). Spices and oil are not included.",
    ],
];

$CATALOGUE_DESC_UPDATES = [
    19 => [
        'tagline' => 'Planning chole for dinner? Get the vegetable base prepared before you start.',
        'description' => "Chole tastes even better when you have time to get the cooking right. Veggie Tokri Chole Preparation Kit is a vegetable-only preparation kit with chopped onion, tomato, ginger, garlic and green chilli for your usual base.\n\nYou add soaked chickpeas, chole masala, oil and salt while cooking at home. Chickpeas, spices and oil are not included in this pack.\n\nUseful for hostel cooking, weekend meals and quick homemade chole.",
    ],
    21 => [
        'tagline' => 'Paneer bhurji for breakfast or dinner? Get the vegetable preparation done before the pan heats up.',
        'description' => "Paneer bhurji makes a quick and satisfying meal, but chopping the onion, tomato and other vegetables can slow things down. Veggie Tokri Paneer Bhurji Vegetable Mix is a vegetable-only preparation kit with chopped onion, tomato, capsicum and green chilli.\n\nAdd your paneer, preferred spices and oil while cooking. Paneer, spices and oil are not included in this pack.\n\nAlso suitable for quick paneer-based rolls and wraps.",
    ],
];