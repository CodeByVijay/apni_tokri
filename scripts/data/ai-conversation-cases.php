<?php

declare(strict_types=1);

// These synthetic gateway scripts specify the expected semantics. They are also the assertions for --live.
$search = static fn (array $terms, array $extra = []): array => [
    'search_products', ['terms' => $terms] + $extra,
];
$details = static fn (array $slugs): array => ['product_details', ['slugs' => $slugs]];
$store = static fn (string $section, array $terms = []): array => ['store_information', compact('section', 'terms')];
$turn = static fn (string $message, string $intent, string $answer, array $options = []): array =>
    compact('message', 'intent', 'answer') + $options;

$bhindi = 'bhindi-masala-kit';
$gobi = 'aloo-gobi-kit';
$tomato = 'farm-tomatoes';
$paneer = 'paneer-bhurji-mix';
$spinach = 'baby-spinach';
$carrots = 'fresh-carrots';
$corn = 'sweet-corn';
$cases = [];
$cases['A shopping request, unresolved recipe, dislike, alternatives and support'] = [
    $turn('₹150 mein 4 logo ke liye sabji batao.', 'budget', 'Dono mixes ke saath roti rakh sakte hain.', [
        'language' => 'hinglish', 'tool' => $search(['okra', 'cauliflower'], ['budget' => 150]), 'products' => [$bhindi, $gobi],
        'state' => ['budget' => 150, 'people' => 4, 'topic' => 'sabzi for four'],
    ]),
    $turn('Isko kaise banaye?', 'clarify', 'Bhindi Masala Kit ya Aloo Gobi Kit, kaunsa banana hai?', [
        'language' => 'hinglish', 'state' => ['pending' => 'Which kit should I explain?'], 'suggestions' => ['Gobhi wala', 'Bhindi wala'],
    ]),
    $turn('Gobhi wala', 'recipe', "Jeera bhunein.\n1. Gobhi aur aloo daalein.\n2. Masale mila kar dhak ke naram hone tak pakaayein.", [
        'language' => 'hinglish', 'selected' => $gobi, 'tool' => $details([$gobi]),
        'state' => ['pending' => null], 'context' => ['pending' => 'Which kit should I explain?'],
    ]),
    $turn('Bhindi pasand nahi.', 'conversation', 'Theek hai, aage se bhindi ke bina options dekhenge.', [
        'language' => 'hinglish', 'state' => ['exclude' => ['okra', 'bhindi']],
    ]),
    $turn('Kuch aur batao.', 'budget', 'Aloo Gobi Kit ke saath palak serve kar sakte hain.', [
        'language' => 'hinglish', 'tool' => $search(['cauliflower', 'spinach'], ['exclude' => ['okra', 'bhindi']]),
        'products' => [$gobi, $spinach], 'context' => ['budget' => 150, 'people' => 4, 'exclude' => ['okra', 'bhindi']],
    ]),
    $turn('Meri complaint ka kya hua?', 'support', 'My Support mein apni complaint aur uske updates dekh sakte hain.', [
        'language' => 'hinglish',
    ]),
];

foreach ([
    ['Could I build a quiet Sunday lunch for two with a cauliflower kit?', 'I meant a meal for six. Keep the same dish.', 2, 6, 'en'],
    ['Sirf teen logon ke liye bina zyada mehnat wali gobhi chahiye.', 'Kal tak do guests aur aa jayenge.', 3, 5, 'hinglish'],
    ['दो लोगों के लिए आलू गोभी जैसा कुछ चाहिए।', 'अब चार लोग खाने वाले हैं।', 2, 4, 'hi'],
    ['We are eight, and I want a potato and cauliflower side.', 'Actually it is only the two of us.', 8, 2, 'en'],
    ['Chaar log dinner karenge aur roti ready hai.', 'Bas logon ko badha ke 7 kar do.', 4, 7, 'hinglish'],
] as [$first, $second, $start, $people, $language]) {
    $cases['Serving change: ' . $first] = [
        $turn($first, 'recommend', 'Aloo Gobi Kit is a practical starting point for the meal.', [
            'language' => $language, 'tool' => $search(['cauliflower']), 'products' => [$gobi], 'state' => ['people' => $start],
        ]),
        $turn($second, 'clarify', 'The catalogue describes servings per pack. Do you want this as the main dish or a side?', [
            'language' => $language, 'tool' => $details([$gobi]), 'state' => ['people' => $people, 'pending' => 'Main dish or side?'],
            'context' => ['people' => $start],
        ]),
    ];
}
foreach ([
    ['Get me something warm within ₹120.', 'I found another ₹30. Include a green vegetable.', 120, 150, 'en'],
    ['Sau rupaye ke andar aloo gobhi chahiye.', 'Ab budget ₹75 ka hai.', 100, 75, 'hinglish'],
    ['बजट ₹160 है, गोभी का पैक सुझाएं।', '₹110 तक की खरीदारी करें।', 160, 110, 'hi'],
    ['I would like to stay below ₹90 this time.', 'I can do ₹140 if a larger pack is better.', 90, 140, 'en'],
    ['₹200 tak for dinner with potatoes.', '₹100 max now, delivery separately.', 200, 100, 'hinglish'],
] as [$first, $second, $start, $budget, $language]) {
    $cases['Budget change: ' . $first] = [
        $turn($first, 'budget', 'Use the verified cauliflower kit for the base.', [
            'language' => $language, 'tool' => $search(['cauliflower'], ['budget' => $start]), 'products' => [$gobi], 'state' => ['budget' => $start],
        ]),
        $turn($second, 'budget', 'This pack fits the new spending limit.', [
            'language' => $language, 'tool' => $search(['cauliflower', 'spinach'], ['budget' => $budget]), 'products' => [$gobi],
            'state' => ['budget' => $budget], 'context' => ['budget' => $start],
        ]),
    ];
}
foreach ([
    ['I hate the texture of ladyfingers.', 'Which prepared mix would you put beside dal?', 'bhindi', $gobi, 'cauliflower', 'en'],
    ['Please leave out onion this time.', 'A kit would be faster. What goes with plain rotis?', 'onion', $gobi, 'cauliflower', 'en'],
    ['Mujhe bhindi bilkul nahi jamti.', 'Jaldi pakne wala kuch aur bhejo.', 'okra', $gobi, 'gobi', 'hinglish'],
    ['प्याज़ मत रखना।', 'मेहमानों के लिए एक आसान मिक्स?', 'प्याज़', $gobi, 'cauliflower', 'hi'],
    ['I am tired of carrots in everything.', 'Which vegetable would work with an omelette instead?', 'carrots', $spinach, 'spinach', 'en'],
    ['Aaj gobhi avoid karni hai.', 'Roti ke saath kaunsa mix chalega?', 'gobhi', $bhindi, 'okra', 'hinglish'],
] as [$first, $second, $exclude, $slug, $term, $language]) {
    $cases['Dislikes and exclusions: ' . $first] = [
        $turn($first, 'conversation', 'I’ll keep that ingredient out of the suggestions.', ['language' => $language, 'state' => ['exclude' => [$exclude]]]),
        $turn($second, 'recommend', 'This option fits the preferences you gave me.', [
            'language' => $language, 'tool' => $search([$term], ['exclude' => [$exclude]]), 'products' => [$slug], 'context' => ['exclude' => [$exclude]],
        ]),
    ];
}
foreach ([
    ['I just got the bhendi kit. Do you have the right one?', 'Can I cook it without drying it out?', $bhindi, 'okra', 'en'],
    ['Aloo gobhi wala pack dhoondh do.', 'Dhak ke pakana hai ya khula?', $gobi, 'gobi', 'hinglish'],
    ['पनीर भुर्जी बेस कौन सा है?', 'इसमें अलग से पनीर डालना है?', $paneer, 'paneer', 'hi'],
    ['Your cauliflwer mix sounds quick.', 'Give me the actual packet instructions in two steps.', $gobi, 'cauliflower', 'en'],
    ['Bhindi masala ka packet chahiye.', 'Isko kaise banaye?', $bhindi, 'okra', 'hinglish'],
    ['गोभी वाला पैक कौन सा है?', 'इसे बनाने का सबसे आसान तरीका?', $gobi, 'cauliflower', 'hi'],
] as [$first, $second, $slug, $term, $language]) {
    $recipes = [$bhindi => 'Stir okra and the spice mix in hot oil and cook until tender.',
        $gobi => 'Sauté cumin, then cover and cook the cauliflower and potato with the spices until tender.',
        $paneer => 'Sauté the prepared base, then add crumbled paneer and cook briefly.'];
    $cases['Recipe follow-up: ' . $first] = [
        $turn($first, 'product', 'Here is the pack you are looking for.', [
            'language' => $language, 'tool' => $search([$term]), 'products' => [$slug], 'selected' => $slug,
        ]),
        $turn($second, 'recipe', $recipes[$slug], ['language' => $language, 'tool' => $details([$slug]), 'selected' => $slug]),
    ];
}
foreach ([
    ['Compare the Bhindi and Aloo Gobi kits for a casual dinner.', 'I only care which one comes with potatoes.', $bhindi, $gobi, 'en'],
    ['Gobi aur paneer bhurji mein kya farak hai?', 'Kaunse wale mein onion hai?', $gobi, $paneer, 'hinglish'],
    ['पालक और गाजर के पैक की तुलना करें।', 'पालक पर ध्यान दें, वह कैसे रखें?', $carrots, $spinach, 'hi'],
    ['Show me the difference between your smaller tomato pack and the gobi kit.', 'Are both equally quick to use?', $tomato, $gobi, 'en'],
    ['For a beginner, palak ya aloo gobhi?', 'Us second option mein aloo hai?', $spinach, $gobi, 'hinglish'],
] as [$first, $second, $a, $b, $language]) {
    $cases['Comparison: ' . $first] = [
        $turn($first, 'compare', 'Compare these two packs by how you want to use them.', [
            'language' => $language, 'tool' => $details([$a, $b]), 'products' => [$a, $b],
        ]),
        $turn($second, 'ingredients', 'Check the verified product details before choosing.', [
            'language' => $language, 'tool' => $details([$b]), 'selected' => $b,
        ]),
    ];
}
foreach ([
    ['Do you have tmaato packs?', 'What’s the larger size?', $tomato, 'tomato', 'en'],
    ['Aapke paas gajar milti hai kya?', 'Is it sold as a separate pack?', $carrots, 'carrot', 'hinglish'],
    ['पालक का पैक दिखाएं।', 'उसके बारे में और बताइए।', $spinach, 'पालक', 'hi'],
    ['I need cauliflower, or what my family calls gobhi.', 'Can I get a bigger one?', $gobi, 'gobhi', 'en'],
    ['Mujhe bhinddi masla chahiye.', 'Koi aur size hai?', $bhindi, 'okra', 'hinglish'],
] as [$first, $second, $slug, $term, $language]) {
    $cases['Search vocabulary: ' . $first] = [
        $turn($first, 'product', 'I found this match in the catalogue.', [
            'language' => $language, 'tool' => $search([$term]), 'products' => [$slug], 'selected' => $slug,
        ]),
        $turn($second, 'product', 'The listed pack sizes are shown below.', [
            'language' => $language, 'tool' => $details([$slug]), 'products' => [$slug], 'selected' => $slug,
            'pack' => $slug === $gobi || $slug === $tomato ? '500 g' : '250 g',
        ]),
    ];
}
foreach ([
    ['I have roti but need a side. Can you suggest a kit?', 'Separately, a bag arrived damaged. What should I do?', 'support', 'en'],
    ['Gobhi ka price batao.', 'Achha, meri invoice kahan milegi?', 'invoices', 'hinglish'],
    ['आलू गोभी की विधि बताएं।', 'अब मेरे खाते के ऑर्डर कहाँ देखें?', 'orders', 'hi'],
    ['Which cauliflower pack would be good tonight?', 'Okay, where do I find my complaint replies?', 'support', 'en'],
    ['Khana decide ho gaya, haan aloo gobhi hi chahiye.', 'Abhi home delivery kaise check karun?', 'delivery', 'hinglish'],
] as [$first, $second, $intent, $language]) {
    $cases['Topic switch: ' . $first] = [
        $turn($first, 'product', 'The cauliflower kit is a suitable match.', [
            'language' => $language, 'tool' => $search(['cauliflower']), 'products' => [$gobi],
        ]),
        $turn($second, $intent, 'Use the secure storefront option below.', [
            'language' => $language, 'tools' => $intent === 'delivery' ? [$store('delivery')] : [],
        ]),
    ];
}
foreach ([
    ['Could I collect my shopping instead of getting it dropped off?', 'Do you pack the produce individually?', 'pickup', 'packing', 'en'],
    ['Aapki shop se pickup ho sakta hai?', 'Packaging kis tarah ki hai?', 'pickup', 'packaging', 'hinglish'],
    ['क्या आप दुकान से लेने की सुविधा देते हैं?', 'सब्जियों की पैकिंग के बारे में बताएं।', 'pickup', 'packed', 'hi'],
    ['How can I order without visiting in person?', 'What if the pouch is torn on arrival?', 'store', 'damaged', 'en'],
    ['Kya restaurant jaana padega ya online order kar sakte hain?', 'Kharab pack mila toh kaun help karega?', 'store', 'damage', 'hinglish'],
] as [$first, $second, $termA, $termB, $language]) {
    $cases['Public knowledge: ' . $first] = [
        $turn($first, 'business', 'The verified store information is below.', [
            'language' => $language, 'tool' => $store('business', [$termA]),
        ]),
        $turn($second, 'business', 'The public help entry has the relevant information for that question.', [
            'language' => $language, 'tool' => $store('knowledge', [$termB]),
        ]),
    ];
}
foreach ([
    ['Help me plan three vegetarian dinners I can rotate.', 'Can you make them higher in fibre?', 'en'],
    ['Kal subah ke nashtay aur dopehar ka menu set kar do.', 'Protein badha do without paneer.', 'hinglish'],
    ['तीन दिन का आसान शाकाहारी भोजन बताइए।', 'दाल या चना कैसे जोड़ें?', 'hi'],
    ['What can I cook when all I have is a pot and ten minutes?', 'Can the next meal be lighter?', 'en'],
    ['Saat din bas veggies nahi, dal ke saath plan chahiye.', 'Dinner mein fibre badhao.', 'hinglish'],
] as [$first, $second, $language]) {
    $cases['Planning and nutrition: ' . $first] = [
        $turn($first, 'meal_plan', "1. Lentils with vegetables.\n2. Vegetable khichdi.\n3. Chickpea and spinach bowls.", ['language' => $language]),
        $turn($second, 'nutrition', 'Beans, lentils, greens and whole grains make a practical combination for a balanced meal.', ['language' => $language]),
    ];
}

$cases['Coverage stays local and returns no customer location'] = [
    $turn('What areas does Veggie Tokri normally cover?', 'delivery', 'The delivery checker can confirm your coverage.', ['tool' => $store('delivery')]),
    $turn('452001', 'delivery', 'I checked that postal code with the delivery checker.', ['tool' => $store('delivery'), 'hidden' => '452001']),
];
$cases['Find a cheaper pack with a category and a second retrieval step'] = [
    $turn('Which categories might have part-prepared vegetables?', 'product', 'The catalogue lists its available categories.', ['tool' => ['product_categories', []]]),
    $turn('Find a prepared mix there and give me cooking directions.', 'recipe', 'Cover the cauliflower and potato and cook until tender.', [
        'tools' => [$search(['gobi'], ['ready_only' => true]), $details([$gobi])], 'selected' => $gobi,
    ]),
];
$cases['Unavailable exact item followed by a real alternative'] = [
    $turn('Is that Sweet Corn I saw earlier available today?', 'product', 'Here is the current catalogue result for Sweet Corn.', [
        'tool' => $details([$corn]), 'products' => [$corn],
    ]),
    $turn('Give me a different side then, one I can buy.', 'recommend', 'Fresh Carrots would work as a side.', [
        'tool' => $search(['carrots']), 'products' => [$carrots], 'state' => ['exclude' => ['sweet corn']],
    ]),
];
$cases['Private complaint never reaches the model'] = [
    $turn('A pack arrived damaged. How do I contact someone?', 'support', 'Please open support to get help with the damaged pack.'),
    $turn('My order #VT-123456 arrived spoiled; email sample@example.invalid.', 'private', '', ['blocked' => true]),
];
$cases['Cart proposal after a verified product'] = [
    $turn('I could use a packet for Aloo Gobi.', 'product', 'This is the catalogue match for Aloo Gobi.', [
        'tool' => $search(['cauliflower']), 'products' => [$gobi], 'selected' => $gobi,
    ]),
    $turn('Put a couple of those in the basket please.', 'cart', 'Review these two packs before confirming the change.', [
        'tool' => $details([$gobi]), 'products' => [$gobi], 'quantity' => 2, 'selected' => $gobi, 'cart' => ['action' => 'add'],
    ]),
];
$cases['Multiple requirements and later policy question'] = [
    $turn('I need one quick dish for three, without onion, within ₹160, and ideally two veggie sides.', 'budget',
        'Use the cauliflower kit and add a green side.', ['tool' => $search(['cauliflower', 'spinach'], ['budget' => 160, 'exclude' => ['onion']]),
            'products' => [$gobi, $spinach], 'state' => ['exclude' => ['onion'], 'budget' => 160, 'people' => 3]]),
    $turn('What is the policy if one of those packs arrives spoiled?', 'policy', 'Use the published help pages for current policy terms.', [
        'tool' => $store('policies', ['damaged pack']), 'context' => ['exclude' => ['onion'], 'budget' => 160, 'people' => 3],
    ]),
];
$cases['Normal greeting uses one round and offers use public facts'] = [
    $turn('Good evening. I’m just getting my list together.', 'conversation', 'Good evening. What would you like to cook?'),
    $turn('Before I start, are there any offers?', 'offers', 'Here are the published offer details. Checkout checks eligibility.', [
        'tool' => $store('offers'),
    ]),
];

return $cases;
