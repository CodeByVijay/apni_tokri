<?php

declare(strict_types=1);

/**
 * Unique SEO meta for 40 Indore launch products (meta_title + meta_description only; product admin SEO tab).
 *
 * @return array{meta_title:string,meta_description:string,robots_index:int}
 */
function launchSeoForProduct(int $pid): array
{
    /** @var array<int, array{meta_title:string,meta_description:string,robots_index?:int}> */
    static $map = [
        1 => [
            'meta_title' => 'Cut Lauki (Bottle Gourd) in Indore | Veggie Tokri',
            'meta_description' => 'Order cut lauki online in Indore from Veggie Tokri. Peeled, ready-to-cook bottle gourd pieces for everyday sabzi and home cooking.',
        ],
        2 => [
            'meta_title' => 'Peeled Garlic in Indore | Veggie Tokri',
            'meta_description' => 'Buy peeled garlic in Indore from Veggie Tokri. Ready-to-use cloves for tadka, curries and daily cooking without the peeling hassle.',
        ],
        3 => [
            'meta_title' => 'Chopped Onion in Indore | Veggie Tokri',
            'meta_description' => 'Shop chopped onion packs in Indore from Veggie Tokri. Fresh, ready-to-cook onion for curries, pulaos and everyday meals.',
        ],
        4 => [
            'meta_title' => 'Peeled Ginger in Indore | Veggie Tokri',
            'meta_description' => 'Get peeled ginger in Indore from Veggie Tokri. Clean pieces ready for chopping, grinding and home cooking.',
        ],
        5 => [
            'meta_title' => 'Peeled & Diced Potato in Indore | Veggie Tokri',
            'meta_description' => 'Order peeled and diced potato in Indore from Veggie Tokri. Uniform cubes ready for sabzi, frying and quick meals.',
        ],
        6 => [
            'meta_title' => 'Veg Pulao Mix in Indore | Veggie Tokri',
            'meta_description' => 'Buy veg pulao mix in Indore from Veggie Tokri. Chopped vegetables sized for pulao, ready to add to your rice dish.',
        ],
        8 => [
            'meta_title' => 'Pav Bhaji Mix in Indore | Veggie Tokri',
            'meta_description' => 'Shop pav bhaji vegetable mix in Indore from Veggie Tokri. Prepared vegetables for homemade pav bhaji with less prep time.',
        ],
        9 => [
            'meta_title' => 'Indori Poha Topping Kit in Indore | Veggie Tokri',
            'meta_description' => 'Indori poha topping vegetable kit in Indore from Veggie Tokri. Chopped veg for classic homemade poha toppings.',
        ],
        10 => [
            'meta_title' => 'Upma Vegetable Mix in Indore | Veggie Tokri',
            'meta_description' => 'Upma vegetable mix in Indore from Veggie Tokri. Small-cut vegetables ready to stir into your upma at home.',
        ],
        11 => [
            'meta_title' => 'Daily Sabzi Mix in Indore | Veggie Tokri',
            'meta_description' => 'Daily sabzi vegetable mix in Indore from Veggie Tokri. Mixed cut vegetables for quick everyday sabzi cooking.',
        ],
        12 => [
            'meta_title' => 'Fresh Chopped Tomato in Indore | Veggie Tokri',
            'meta_description' => 'Shop fresh chopped tomatoes from Veggie Tokri in Indore. Convenient, ready-to-cook tomato packs for everyday meals.',
        ],
        13 => [
            'meta_title' => 'Chopped Capsicum in Indore | Veggie Tokri',
            'meta_description' => 'Chopped capsicum packs in Indore from Veggie Tokri. Diced bell pepper ready for stir-fry, pizza and Indian dishes.',
        ],
        14 => [
            'meta_title' => 'Grated Carrot in Indore | Veggie Tokri',
            'meta_description' => 'Buy grated carrot in Indore from Veggie Tokri. Ready for salads, halwa, paratha filling and everyday cooking.',
        ],
        15 => [
            'meta_title' => 'Shredded Cabbage in Indore | Veggie Tokri',
            'meta_description' => 'Shredded cabbage in Indore from Veggie Tokri. Thin strips for coleslaw, stir-fry and quick sabzi prep.',
        ],
        16 => [
            'meta_title' => 'Fresh Shelled Green Peas in Indore | Veggie Tokri',
            'meta_description' => 'Shelled green peas in Indore from Veggie Tokri. Ready to cook for matar dishes, pulao and snacks.',
        ],
        20 => [
            'meta_title' => 'Dal Tadka Preparation Kit in Indore | Veggie Tokri',
            'meta_description' => 'Dal tadka vegetable kit in Indore from Veggie Tokri. Chopped onion, tomato, ginger and garlic for tadka prep.',
        ],
        22 => [
            'meta_title' => 'Chopped Bitter Gourd in Indore | Veggie Tokri',
            'meta_description' => 'Chopped bitter gourd (karela) in Indore from Veggie Tokri. Sliced and ready for your karela recipes.',
        ],
        23 => [
            'meta_title' => 'Chopped Okra (Bhindi) in Indore | Veggie Tokri',
            'meta_description' => 'Chopped okra in Indore from Veggie Tokri. Round-cut bhindi ready for frying and sabzi at home.',
        ],
        24 => [
            'meta_title' => 'Diced Brinjal in Indore | Veggie Tokri',
            'meta_description' => 'Diced brinjal (baingan) in Indore from Veggie Tokri. Cubes ready for curry, bharta and stuffed dishes.',
        ],
        25 => [
            'meta_title' => 'Chopped Ridge Gourd in Indore | Veggie Tokri',
            'meta_description' => 'Chopped ridge gourd (turai) in Indore from Veggie Tokri. Peeled pieces ready for everyday turai sabzi.',
        ],
        27 => [
            'meta_title' => 'Chopped Tinda in Indore | Veggie Tokri',
            'meta_description' => 'Chopped tinda in Indore from Veggie Tokri. Peeled, diced round gourd for home-style tinda curry.',
        ],
        29 => [
            'meta_title' => 'Chopped French Beans in Indore | Veggie Tokri',
            'meta_description' => 'Chopped French beans in Indore from Veggie Tokri. Trimmed pieces ready for stir-fry and sabzi.',
        ],
        30 => [
            'meta_title' => 'Cauliflower Florets in Indore | Veggie Tokri',
            'meta_description' => 'Cauliflower florets in Indore from Veggie Tokri. Bite-sized pieces ready for roasting, curry and snacks.',
        ],
        33 => [
            'meta_title' => 'Diced Pumpkin (Kaddu) in Indore | Veggie Tokri',
            'meta_description' => 'Diced pumpkin (kaddu) in Indore from Veggie Tokri. Peeled cubes for sabzi, soups and fasting meals.',
        ],
        36 => [
            'meta_title' => 'Cleaned Spinach (Palak) in Indore | Veggie Tokri',
            'meta_description' => 'Cleaned spinach (palak) in Indore from Veggie Tokri. Sorted leaves ready to rinse and cook at home.',
        ],
        37 => [
            'meta_title' => 'Cleaned Fenugreek Leaves in Indore | Veggie Tokri',
            'meta_description' => 'Cleaned methi leaves in Indore from Veggie Tokri. Sorted fenugreek greens for paratha and sabzi.',
        ],
        38 => [
            'meta_title' => 'Chopped Coriander Leaves in Indore | Veggie Tokri',
            'meta_description' => 'Chopped coriander (dhaniya) in Indore from Veggie Tokri. Small packs for garnish and chutneys.',
        ],
        45 => [
            'meta_title' => 'Chopped Spring Onion in Indore | Veggie Tokri',
            'meta_description' => 'Chopped spring onion in Indore from Veggie Tokri. Greens and bulbs cut for noodles, salads and stir-fry.',
        ],
        47 => [
            'meta_title' => 'Fresh Curry Leaves in Indore | Veggie Tokri',
            'meta_description' => 'Fresh curry leaves (kadi patta) in Indore from Veggie Tokri. Sorted leaves for tempering and South Indian dishes.',
        ],
        54 => [
            'meta_title' => 'Masala Khichdi Kit in Indore | Veggie Tokri',
            'meta_description' => 'Masala khichdi vegetable kit in Indore from Veggie Tokri. Cut vegetables for homemade khichdi alongside rice and dal.',
        ],
        55 => [
            'meta_title' => 'Aloo Gobi Masala Kit in Indore | Veggie Tokri',
            'meta_description' => 'Aloo gobi masala kit in Indore from Veggie Tokri. Prepared vegetables for classic potato and cauliflower curry.',
        ],
        56 => [
            'meta_title' => 'Bhindi Masala Kit in Indore | Veggie Tokri',
            'meta_description' => 'Bhindi masala kit in Indore from Veggie Tokri. Okra with supporting vegetables for homemade bhindi masala.',
        ],
        60 => [
            'meta_title' => 'Peeled Onion in Indore | Veggie Tokri',
            'meta_description' => 'Peeled onion in Indore from Veggie Tokri. Whole peeled bulbs ready for slicing, chopping and cooking.',
        ],
        61 => [
            'meta_title' => 'Sliced Onion in Indore | Veggie Tokri',
            'meta_description' => 'Sliced onion in Indore from Veggie Tokri. Even slices for salads, sandwiches and quick cooking.',
        ],
        62 => [
            'meta_title' => 'Cleaned Lemon Wedges in Indore | Veggie Tokri',
            'meta_description' => 'Cleaned lemon wedges in Indore from Veggie Tokri. Ready portions for drinks, garnish and cooking.',
        ],
        63 => [
            'meta_title' => 'Cleaned Mustard Greens in Indore | Veggie Tokri',
            'meta_description' => 'Cleaned sarson (mustard greens) in Indore from Veggie Tokri. Sorted leaves for saag and seasonal dishes.',
        ],
        64 => [
            'meta_title' => 'Cleaned Bathua in Indore | Veggie Tokri',
            'meta_description' => 'Cleaned bathua leaves in Indore from Veggie Tokri. Sorted greens for traditional bathua saag at home.',
        ],
        65 => [
            'meta_title' => 'Aloo Matar Preparation Kit in Indore | Veggie Tokri',
            'meta_description' => 'Aloo matar vegetable kit in Indore from Veggie Tokri. Cut potato and peas mix for home-style curry prep.',
        ],
        66 => [
            'meta_title' => 'Gajar Matar Preparation Kit in Indore | Veggie Tokri',
            'meta_description' => 'Gajar matar kit in Indore from Veggie Tokri. Carrot and peas vegetables ready for your family recipe.',
        ],
        67 => [
            'meta_title' => 'Peeled & Chopped Green Chilli in Indore | Veggie Tokri',
            'meta_description' => 'Peeled chopped green chilli in Indore from Veggie Tokri. Small packs for chutney, tadka and spice control.',
        ],
    ];

    $row = $map[$pid] ?? [
        'meta_title' => 'Fresh Vegetables in Indore | Veggie Tokri',
        'meta_description' => 'Shop prepared vegetables online in Indore from Veggie Tokri. Ready-to-cook packs for everyday home meals.',
    ];
    $row['robots_index'] = $row['robots_index'] ?? 1;

    return $row;
}