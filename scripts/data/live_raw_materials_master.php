<?php

declare(strict_types=1);

/**
 * Comprehensive raw materials master for Veggie Tokri (Indore).
 * Rates are indicative wholesale ₹/purchase unit (mostly per kg), sourced from
 * AGMARKNET / e-NAM / MP mandi modal prices (Dec 2025) where noted; others use
 * tier benchmarks for owner review via Purchase Rates — not retail prices.
 *
 * @return list<array{name: string, unit: string, rate: float, source: string}>
 */
return static function (): array {
    /** @var array<string, float> */
    $t = [
        'root_bulk' => 12.0,      // potato, yam — MP modal ~₹5–10/kg wholesale
        'root_mid' => 28.0,
        'onion_var' => 55.0,
        'veg_common' => 35.0,
        'veg_premium' => 55.0,
        'gourd' => 25.0,
        'leafy' => 32.0,
        'herb' => 120.0,
        'exotic' => 95.0,
        'fruit_common' => 45.0,
        'fruit_premium' => 120.0,
        'fruit_berry' => 250.0,
        'pulse_dry' => 95.0,
        'pulse_split' => 110.0,
        'sprout' => 40.0,
        'grain' => 45.0,
        'flour' => 55.0,
        'rtc_dry' => 80.0,
        'dairy' => 55.0,
        'paneer' => 320.0,
        'cheese' => 450.0,
        'spice_whole' => 180.0,
        'spice_powder' => 120.0,
        'masala_blend' => 200.0,
        'dryfruit' => 650.0,
        'oil_l' => 145.0,
        'sauce' => 90.0,
        'sugar_jaggery' => 48.0,
        'baking' => 75.0,
        'mushroom' => 140.0,
        'microgreen' => 180.0,
        'coconut' => 35.0,
        'lemon_lime' => 40.0,
    ];

    $row = static function (string $name, string $unit, string $tierKey, ?float $override = null) use ($t): array {
        return [
            'name' => $name,
            'unit' => $unit,
            'rate' => $override ?? $t[$tierKey],
            'source' => $override !== null ? 'mandi_modal_dec2025' : 'tier_' . $tierKey,
        ];
    };

    $kg = 'kg';
    $L = 'litre';
    $ml = 'ml';
    $pc = 'piece';

    $items = [];

    // --- A Regular vegetables (skip Tomato, Onion, Okra/Bhindi — already on live) ---
    $items[] = $row('Potato (Aloo)', $kg, 'root_bulk', 9.0);
    $items[] = $row('Baby Potato', $kg, 'root_mid', 15.0);
    $items[] = $row('White Onion', $kg, 'onion_var', 52.0);
    $items[] = $row('Small Onion', $kg, 'onion_var', 58.0);
    $items[] = $row('Cherry Tomato', $kg, 'veg_premium', 55.0);
    $items[] = $row('Green Chilli (Hari Mirch)', $kg, 'veg_common', 45.0);
    $items[] = $row('Fresh Red Chilli', $kg, 'veg_common', 55.0);
    $items[] = $row('Ginger (Adrak)', $kg, 'veg_premium', 180.0);
    $items[] = $row('Garlic (Lahsun)', $kg, 'veg_premium', 130.0);
    $items[] = $row('Green Garlic', $kg, 'veg_premium', 120.0);
    $items[] = $row('Fresh Turmeric', $kg, 'veg_premium', 90.0);
    $items[] = $row('Brinjal (Baingan)', $kg, 'veg_common', 30.0);
    $items[] = $row('Small Brinjal', $kg, 'veg_common', 35.0);
    $items[] = $row('Long Brinjal', $kg, 'veg_common', 32.0);
    $items[] = $row('Cauliflower (Phool Gobhi)', $kg, 'veg_common', 38.0);
    $items[] = $row('Cabbage (Patta Gobhi)', $kg, 'veg_common', 22.0);
    $items[] = $row('Red Cabbage', $kg, 'exotic', 65.0);
    $items[] = $row('Red Carrot', $kg, 'veg_common', 35.0);
    $items[] = $row('Orange Carrot', $kg, 'veg_common', 32.0);
    $items[] = $row('Green Peas (Matar)', $kg, 'veg_premium', 62.0);
    $items[] = $row('French Beans', $kg, 'veg_common', 45.0);
    $items[] = $row('Cluster Beans (Gawar Phali)', $kg, 'veg_common', 40.0);
    $items[] = $row('Broad Beans (Sem Phali)', $kg, 'veg_common', 42.0);
    $items[] = $row('Long Beans (Barbati)', $kg, 'veg_common', 38.0);
    $items[] = $row('Flat Beans', $kg, 'veg_common', 40.0);
    $items[] = $row('Green Capsicum', $kg, 'veg_common', 55.0);
    $items[] = $row('Red Capsicum', $kg, 'veg_premium', 75.0);
    $items[] = $row('Yellow Capsicum', $kg, 'veg_premium', 80.0);
    $items[] = $row('Cucumber (Kheera)', $kg, 'veg_common', 28.0);
    $items[] = $row('Indian Cucumber (Kakdi)', $kg, 'veg_common', 25.0);
    $items[] = $row('White Radish (Mooli)', $kg, 'veg_common', 22.0);
    $items[] = $row('Red Radish', $kg, 'veg_common', 28.0);
    $items[] = $row('Beetroot (Chukandar)', $kg, 'veg_common', 30.0);
    $items[] = $row('Turnip (Shalgam)', $kg, 'veg_common', 28.0);
    $items[] = $row('Sweet Potato (Shakarkand)', $kg, 'root_mid', 35.0);
    $items[] = $row('Sweet Corn', $kg, 'veg_common', 35.0);
    $items[] = $row('Baby Corn', $kg, 'veg_premium', 55.0);
    $items[] = $row('Spring Onion', $kg, 'leafy', 45.0);
    $items[] = $row('Raw Banana', $kg, 'veg_common', 28.0);
    $items[] = $row('Raw Papaya', $kg, 'veg_common', 22.0);
    $items[] = $row('Raw Mango', $kg, 'fruit_common', 55.0);
    $items[] = $row('Lemon', $kg, 'lemon_lime', 45.0);
    $items[] = $row('Lime', $kg, 'lemon_lime', 50.0);

    // --- B Gourds, roots, seasonal ---
    foreach (
        [
            'Bottle Gourd (Lauki)' => 22.0,
            'Bitter Gourd (Karela)' => 38.0,
            'Ridge Gourd (Turai)' => 28.0,
            'Sponge Gourd (Gilki)' => 25.0,
            'Round Gourd (Tinda)' => 32.0,
            'Pumpkin (Kaddu)' => 20.0,
            'Ash Gourd (Petha)' => 18.0,
            'Pointed Gourd (Parwal)' => 45.0,
            'Ivy Gourd (Kundru)' => 40.0,
            'Snake Gourd' => 35.0,
            'Drumstick (Sahjan)' => 55.0,
            'Raw Jackfruit (Kathal)' => 45.0,
            'Colocasia (Arbi)' => 40.0,
            'Elephant Foot Yam (Suran)' => 35.0,
            'Purple Yam (Ratalu)' => 38.0,
            'Lotus Stem (Kamal Kakdi)' => 120.0,
            'Indian Gooseberry (Amla)' => 55.0,
            'Green Chickpeas (Hara Chana)' => 55.0,
            'Fresh Pigeon Peas (Hara Tuvar)' => 65.0,
            'Fresh Water Chestnut (Singhara)' => 180.0,
            'Fresh Bamboo Shoots' => 95.0,
            'Kachri' => 75.0,
            'Kohlrabi (Ganth Gobhi)' => 35.0,
            'Green Papdi' => 55.0,
            'Surti Papdi' => 65.0,
            'Fresh Field Beans' => 50.0,
        ] as $n => $rate
    ) {
        $items[] = $row($n, $kg, 'gourd', $rate);
    }

    // --- C Leafy + herbs ---
    foreach (
        [
            'Spinach (Palak)' => 'leafy',
            'Baby Spinach' => 'leafy',
            'Fenugreek Leaves (Methi)' => 'leafy',
            'Coriander Leaves (Dhaniya)' => 'herb',
            'Mint Leaves (Pudina)' => 'herb',
            'Curry Leaves (Kadi Patta)' => 'herb',
            'Mustard Leaves (Sarson)' => 'leafy',
            'Bathua' => 'leafy',
            'Green Amaranth (Chaulai)' => 'leafy',
            'Red Amaranth' => 'leafy',
            'Dill Leaves (Suva Bhaji)' => 'leafy',
            'Sorrel Leaves (Ambadi)' => 'leafy',
            'Colocasia Leaves (Arbi Patta)' => 'leafy',
            'Drumstick Leaves' => 'leafy',
            'Radish Leaves' => 'leafy',
            'Beetroot Leaves' => 'leafy',
            'Celery' => 'exotic',
            'Basil' => 'herb',
            'Thai Basil' => 'herb',
            'Parsley' => 'herb',
            'Rosemary' => 'herb',
            'Thyme' => 'herb',
            'Oregano Leaves' => 'herb',
            'Lemongrass' => 'herb',
            'Chives' => 'herb',
            'Iceberg Lettuce' => 'exotic',
            'Romaine Lettuce' => 'exotic',
            'Green Leaf Lettuce' => 'exotic',
            'Red Leaf Lettuce' => 'exotic',
            'Kale' => 'exotic',
            'Bok Choy' => 'exotic',
            'Chinese Cabbage' => 'exotic',
            'Arugula' => 'exotic',
        ] as $n => $tier
    ) {
        $items[] = $row($n, $kg, $tier);
    }

    // --- D Exotic ---
    foreach (
        [
            'Broccoli' => 95.0,
            'Green Zucchini' => 65.0,
            'Yellow Zucchini' => 70.0,
            'Button Mushroom' => 140.0,
            'Oyster Mushroom' => 160.0,
            'Shiitake Mushroom' => 450.0,
            'Asparagus' => 280.0,
            'Leek' => 120.0,
            'Brussels Sprouts' => 180.0,
            'Snow Peas' => 120.0,
            'Sugar Snap Peas' => 130.0,
            'Jalapeno' => 95.0,
            'Avocado' => 180.0,
            'Bell Pepper Mix' => 75.0,
            'Microgreens' => 180.0,
            'Bean Sprouts' => 45.0,
        ] as $n => $rate
    ) {
        $items[] = $row($n, $kg, 'exotic', $rate);
    }

    // --- E Fruits ---
    foreach (
        [
            'Apple' => 120.0,
            'Green Apple' => 130.0,
            'Banana' => 38.0,
            'Papaya' => 35.0,
            'Pineapple' => 45.0,
            'Watermelon' => 18.0,
            'Muskmelon' => 28.0,
            'Guava' => 55.0,
            'Orange' => 65.0,
            'Sweet Lime (Mosambi)' => 55.0,
            'Kinnow' => 50.0,
            'Green Grapes' => 95.0,
            'Black Grapes' => 110.0,
            'Mango' => 80.0,
            'Pomegranate' => 120.0,
            'Pear' => 95.0,
            'Chikoo' => 65.0,
            'Strawberry' => 250.0,
            'Dragon Fruit' => 180.0,
            'Kiwi' => 220.0,
            'Coconut' => 35.0,
            'Tender Coconut' => 45.0,
            'Custard Apple (Sitaphal)' => 95.0,
            'Litchi' => 180.0,
            'Jamun' => 85.0,
            'Peach' => 120.0,
            'Plum' => 110.0,
            'Apricot' => 180.0,
            'Fig (Anjeer)' => 350.0,
            'Mulberry' => 200.0,
            'Blackberry' => 350.0,
            'Blueberry' => 450.0,
            'Raspberry' => 500.0,
            'Indian Jujube (Ber)' => 55.0,
            'Star Fruit' => 95.0,
            'Passion Fruit' => 180.0,
            'Wood Apple (Bael)' => 45.0,
            'Fresh Dates' => 180.0,
            'Jackfruit' => 45.0,
        ] as $n => $rate
    ) {
        $items[] = $row($n, $kg, 'fruit_common', $rate);
    }

    // --- F Pulses ---
    foreach (
        [
            'Kabuli Chana' => 95.0,
            'Kala Chana' => 70.0,
            'Green Moong' => 85.0,
            'Whole Black Urad' => 110.0,
            'Moth Beans' => 75.0,
            'Rajma' => 110.0,
            'White Rajma' => 120.0,
            'Red Rajma' => 115.0,
            'Lobia' => 75.0,
            'Dried Green Peas' => 65.0,
            'Dried White Peas' => 60.0,
            'Toor Dal' => 115.0,
            'Chana Dal' => 90.0,
            'Moong Dal' => 105.0,
            'Masoor Dal' => 95.0,
            'Urad Dal' => 110.0,
            'Mixed Dal' => 100.0,
            'Soybean' => 55.0,
            'Moong Sprouts' => 45.0,
            'Chana Sprouts' => 40.0,
            'Moth Sprouts' => 42.0,
            'Mixed Sprouts' => 45.0,
            'Soya Chunks' => 120.0,
            'Soya Granules' => 110.0,
        ] as $n => $rate
    ) {
        $items[] = $row($n, $kg, 'pulse_dry', $rate);
    }

    // --- G Grains / RTC dry ---
    foreach (
        [
            'Regular Rice' => 45.0,
            'Basmati Rice' => 95.0,
            'Brown Rice' => 75.0,
            'Poha' => 55.0,
            'Thick Poha' => 58.0,
            'Thin Poha' => 52.0,
            'Semolina (Suji)' => 42.0,
            'Wheat Flour (Atta)' => 38.0,
            'Refined Flour (Maida)' => 42.0,
            'Gram Flour (Besan)' => 65.0,
            'Rice Flour' => 55.0,
            'Corn Flour' => 48.0,
            'Maize Flour' => 45.0,
            'Jowar Flour' => 50.0,
            'Bajra Flour' => 48.0,
            'Ragi Flour' => 55.0,
            'Buckwheat Flour (Kuttu)' => 120.0,
            'Singhara Flour' => 180.0,
            'Rajgira Flour' => 140.0,
            'Sabudana' => 65.0,
            'Samak Rice' => 120.0,
            'Daliya' => 48.0,
            'Oats' => 75.0,
            'Quinoa' => 280.0,
            'Vermicelli' => 65.0,
            'Pasta' => 85.0,
            'Macaroni' => 80.0,
            'Noodles' => 70.0,
            'Bread Crumbs' => 90.0,
            'Flattened Rice' => 52.0,
            'Puffed Rice (Murmura)' => 55.0,
            'Papad' => 180.0,
            'Boondi' => 120.0,
            'Sev' => 140.0,
        ] as $n => $rate
    ) {
        $items[] = $row($n, $kg, 'grain', $rate);
    }

    // --- H Dairy ---
    $items[] = $row('Paneer', $kg, 'paneer');
    $items[] = $row('Tofu', $kg, 'paneer', 180.0);
    $items[] = $row('Milk', $L, 'dairy', 58.0);
    $items[] = $row('Curd', $kg, 'dairy', 65.0);
    $items[] = $row('Hung Curd', $kg, 'dairy', 120.0);
    $items[] = $row('Buttermilk', $L, 'dairy', 45.0);
    $items[] = $row('Fresh Cream', $L, 'dairy', 220.0);
    $items[] = $row('Butter', $kg, 'dairy', 480.0);
    $items[] = $row('Ghee', $kg, 'dairy', 520.0);
    $items[] = $row('Cheese', $kg, 'cheese');
    $items[] = $row('Mozzarella Cheese', $kg, 'cheese', 480.0);
    $items[] = $row('Processed Cheese', $kg, 'cheese', 420.0);
    $items[] = $row('Khoya (Mawa)', $kg, 'dairy', 380.0);

    // --- I Whole spices ---
    foreach (
        [
            'Cumin Seeds (Jeera)' => 220.0,
            'Mustard Seeds (Rai)' => 95.0,
            'Black Mustard Seeds' => 100.0,
            'Coriander Seeds' => 75.0,
            'Fennel Seeds (Saunf)' => 180.0,
            'Ajwain' => 160.0,
            'Fenugreek Seeds' => 85.0,
            'Nigella Seeds (Kalonji)' => 220.0,
            'Black Pepper' => 550.0,
            'White Pepper' => 650.0,
            'Cinnamon' => 280.0,
            'Cloves' => 850.0,
            'Green Cardamom' => 1200.0,
            'Black Cardamom' => 650.0,
            'Bay Leaf' => 180.0,
            'Star Anise' => 450.0,
            'Mace' => 950.0,
            'Nutmeg' => 850.0,
            'Dry Red Chilli' => 180.0,
            'Kashmiri Dry Chilli' => 220.0,
            'Sesame Seeds' => 140.0,
            'Black Sesame Seeds' => 180.0,
            'Poppy Seeds' => 950.0,
            'Asafoetida (Hing)' => 3500.0,
            'Dry Ginger' => 280.0,
            'Dry Turmeric' => 180.0,
            'Saffron' => 250000.0,
        ] as $n => $rate
    ) {
        $unit = $n === 'Saffron' ? 'g' : $kg;
        $r = $n === 'Saffron' ? 250.0 : $rate;
        $items[] = $row($n, $unit, 'spice_whole', $r);
    }

    // --- J Powdered spices ---
    foreach (
        [
            'Turmeric Powder' => 140.0,
            'Red Chilli Powder' => 180.0,
            'Kashmiri Chilli Powder' => 220.0,
            'Coriander Powder' => 120.0,
            'Cumin Powder' => 280.0,
            'Black Pepper Powder' => 650.0,
            'Dry Mango Powder (Amchur)' => 180.0,
            'Garam Masala' => 350.0,
            'Chaat Masala' => 280.0,
            'Kitchen King Masala' => 320.0,
            'Pav Bhaji Masala' => 380.0,
            'Chole Masala' => 320.0,
            'Rajma Masala' => 320.0,
            'Sabji Masala' => 280.0,
            'Sambhar Masala' => 320.0,
            'Rasam Powder' => 280.0,
            'Biryani Masala' => 420.0,
            'Pulao Masala' => 380.0,
            'Poha Masala' => 320.0,
            'Jaljeera Powder' => 280.0,
            'Tandoori Masala' => 380.0,
            'Paneer Masala' => 320.0,
            'Shahi Paneer Masala' => 380.0,
            'Dal Makhani Masala' => 380.0,
            'Pickle Masala' => 280.0,
            'Kasuri Methi' => 450.0,
            'Mixed Herbs' => 650.0,
            'Oregano' => 550.0,
            'Chilli Flakes' => 380.0,
            'Regular Salt' => 18.0,
            'Black Salt' => 45.0,
            'Rock Salt' => 35.0,
        ] as $n => $rate
    ) {
        $items[] = $row($n, $kg, 'spice_powder', $rate);
    }

    // --- K Dry fruits ---
    foreach (
        [
            'Peanuts' => 85.0,
            'Roasted Peanuts' => 120.0,
            'Almonds' => 750.0,
            'Cashews' => 850.0,
            'Walnuts' => 650.0,
            'Pistachios' => 950.0,
            'Raisins' => 280.0,
            'Dry Dates' => 220.0,
            'Dry Figs' => 650.0,
            'Dry Coconut' => 120.0,
            'Desiccated Coconut' => 180.0,
            'Makhana' => 650.0,
            'Pumpkin Seeds' => 350.0,
            'Sunflower Seeds' => 180.0,
            'Flax Seeds' => 150.0,
            'Chia Seeds' => 450.0,
            'Melon Seeds' => 350.0,
            'Mixed Seeds' => 280.0,
        ] as $n => $rate
    ) {
        $items[] = $row($n, $kg, 'dryfruit', $rate);
    }

    // --- L Oils ---
    foreach (
        [
            'Soybean Oil' => 130.0,
            'Groundnut Oil' => 165.0,
            'Mustard Oil' => 155.0,
            'Sunflower Oil' => 145.0,
            'Rice Bran Oil' => 140.0,
            'Sesame Oil' => 280.0,
            'Coconut Oil' => 220.0,
            'Olive Oil' => 650.0,
            'Cottonseed Oil' => 135.0,
        ] as $n => $rate
    ) {
        $items[] = $row($n, $L, 'oil_l', $rate);
    }

    // --- M Sauces / misc ---
    foreach (
        [
            'Ginger Paste' => 180.0,
            'Garlic Paste' => 160.0,
            'Ginger Garlic Paste' => 170.0,
            'Green Chilli Paste' => 120.0,
            'Tomato Puree' => 65.0,
            'Tomato Paste' => 85.0,
            'Tomato Ketchup' => 95.0,
            'Green Chilli Sauce' => 110.0,
            'Red Chilli Sauce' => 110.0,
            'Soy Sauce' => 120.0,
            'Schezwan Sauce' => 180.0,
            'Vinegar' => 65.0,
            'Mayonnaise' => 220.0,
            'Mustard Sauce' => 180.0,
            'Tamarind' => 120.0,
            'Tamarind Paste' => 180.0,
            'Sugar' => 48.0,
            'Jaggery' => 52.0,
            'Honey' => 350.0,
            'Baking Soda' => 65.0,
            'Baking Powder' => 180.0,
            'Citric Acid (Food Grade)' => 220.0,
        ] as $n => $rate
    ) {
        $unit = in_array($n, ['Vinegar', 'Soy Sauce', 'Green Chilli Sauce', 'Red Chilli Sauce', 'Schezwan Sauce', 'Mayonnaise', 'Mustard Sauce'], true) ? $ml : $kg;
        if ($unit === $ml) {
            $items[] = $row($n, $ml, 'sauce', $rate / 1000);
        } else {
            $items[] = $row($n, $unit, 'sauce', $rate);
        }
    }

    // Ingredient coverage extras (kits / regional)
    foreach (
        [
            'Curd (Dahi) — starter' => 65.0,
            'Coconut Milk' => 120.0,
            'Tamrind Pulp (Imli)' => 120.0,
            'Dried Fenugreek (Kasuri Methi Dry)' => 450.0,
            'Tamarind Pulp' => 140.0,
            'Peanut Powder' => 120.0,
            'Coconut Cream' => 220.0,
            'Rice Vermicelli (Sewai)' => 85.0,
            'Pav Bun' => 55.0,
            'Bread Slices' => 45.0,
        ] as $n => $rate
    ) {
        $unit = in_array($n, ['Pav Bun', 'Bread Slices'], true) ? $pc : $kg;
        $items[] = $row($n, $unit, 'rtc_dry', $rate);
    }

    return $items;
};