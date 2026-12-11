<?php

declare(strict_types=1);

final class AiSupportKitchen
{
    public const READY_MARKER = '(^|[^[:alnum:]])(ready[ _-]+to[ _-]+cook|rtc)([^[:alnum:]]|$)|रेडी[ -]*टू[ -]*कुक';
    public const KIT_MARKER = '(^|[^[:alnum:]])(mix(es)?|premix|combo|kit)([^[:alnum:]]|$)';

    private const WORDS = [
        'paneer' => 'paneer', 'panir' => 'paneer', 'पनीर' => 'paneer',
        'tamatar' => 'tomato', 'टमाटर' => 'tomato', 'tomatoes' => 'tomato', 'tamater' => 'tomato',
        'aloo' => 'potato', 'आलू' => 'potato', 'potatoes' => 'potato',
        'pyaaz' => 'onion', 'pyaz' => 'onion', 'प्याज' => 'onion', 'प्याज़' => 'onion',
        'garlic' => 'garlic', 'lehsun' => 'garlic', 'लहसुन' => 'garlic',
        'palak' => 'spinach', 'पालक' => 'spinach', 'gajar' => 'carrot', 'गाजर' => 'carrot',
        'dal' => 'lentil', 'दाल' => 'lentil', 'moong' => 'moong', 'मूंग' => 'moong',
        'chana' => 'chickpea', 'चना' => 'chickpea', 'matar' => 'peas', 'मटर' => 'peas',
        'bhindi' => 'okra', 'भिंडी' => 'okra', 'gobi' => 'cauliflower', 'गोभी' => 'cauliflower',
        'vegetables' => 'vegetable', 'सब्जियां' => 'vegetable', 'fruits' => 'fruit',
    ];

    public static function understand(string $message, array $previous): array
    {
        $text = mb_strtolower(strtr($message, ['०'=>'0','१'=>'1','२'=>'2','३'=>'3','४'=>'4','५'=>'5','६'=>'6','७'=>'7','८'=>'8','९'=>'9']));
        $follow = self::matches($text, '~\b(?:this|that|these|those|it|its|both|same|iski|iska|iske|isme|ismein|isi|inme|inmein|dono|unhe|ye|yeh|mere paas|instead|cheaper)\b|इसकी|इसमें|इसके|इसे|इनमें|दोनों|मेरे पास~u');
        $meal = match (true) {
            self::matches($text, '~\b(?:breakfast|nashta|naashta)\b|नाश्त~u') => 'breakfast',
            self::matches($text, '~\b(?:dinner|diner|raat)\b|रात~u') => 'dinner',
            self::matches($text, '~\b(?:lunch|dopehar)\b|दोपहर~u') => 'lunch',
            default => '',
        };
        $diet = match (true) {
            self::matches($text, '~\b(?:jain)\b|जैन~u') => 'jain',
            self::matches($text, '~(?:without|no|bina|avoid|बिना).{0,36}(?:onion|garlic|pya?az|lehsun|प्याज|प्याज़|लहसुन)~u') => 'no_alliums',
            self::matches($text, '~\b(?:veg|vegetarian|shakahari)\b|शाकाहारी~u') => 'vegetarian',
            default => '',
        };
        $nutrition = match (true) {
            self::matches($text, '~\b(?:protein|protien)\b|प्रोटीन~u') => 'protein',
            self::matches($text, '~\b(?:fibre|fiber)\b|फाइबर~u') => 'fibre',
            self::matches($text, '~\b(?:calories|calorie|weight|slim)\b|वजन|वज़न|कैलोरी~u') => 'light',
            self::matches($text, '~\b(?:healthy|nutrition|healthier)\b|पौष्टिक|स्वस्थ~u') => 'balanced',
            default => '',
        };
        $detail = match (true) {
            self::matches($text, '~\b(?:how many (?:people|servings|portions)|serving size|kitne log(?:on)?|kitni servings)\b|कितने लोग|कितनी सर्विंग~u') => 'servings',
            self::matches($text, '~\b(?:ingredients?|ingridients|contents|contains|composition)\b|सामग्री|क्या.क्या~u') => 'ingredients',
            self::matches($text, '~\b(?:storage|store|fridge|freshness|shelf life|kitne din)\b|ताज़ा|ताजा|रखें|रखे~u') => 'storage',
            self::matches($text, '~\b(?:recipe|recip[ei]|cook it|how (?:to|do i) (?:cook|make|prepare)|banane ka tarika|kaise bana)\b|रेसिपी|विधि|कैसे बना~u') => 'recipe',
            self::matches($text, '~\b(?:price|prize|cost|available|availability|in stock|variants?|rate|daam|kitne ka)\b|कीमत|दाम|उपलब्ध~u') => 'lookup',
            default => '',
        };
        $weekly = self::matches($text, '~\b(?:week|weekly|7\s*days|hafte|hafta)\b|सप्ताह|हफ्त~u');
        $dayPlan = self::matches($text, '~\b(?:day plan|daily menu|daily meal plan|plan (?:my )?meals (?:for )?today|aaj ka (?:meal plan|menu))\b|आज का (?:मेनू|भोजन प्लान)~u');
        $ready = self::matches($text, '~' . self::READY_MARKER . '|\b(?:premix|mixes)\b|रेडी~u');
        $budget = self::number($text, '/(?:₹|\b(?:under|below|within|budget(?: of)?|rs\.?|rupees?)\s*)\s*₹?\s*([0-9,]+(?:\.\d{1,2})?)/u', 20000)
            ?: self::number($text, '/\b(\d{2,5})\s*(?:rupees|rs|rupaye|रुपये|रुपए)\b/u', 20000);
        $people = self::number($text, '/\b(\d{1,2})\s*(?:people|persons|servings|log(?:on)?|members|जन|लोगों|लोग)/u', 20);
        $minutes = self::number($text, '/\b(\d{1,3})\s*(?:min(?:ute)?s?|मिनट)/u', 180);
        $searchText = $ready ? (string) preg_replace('~' . self::READY_MARKER . '~u', ' ', $text) : $text;
        $words = preg_split('/[^\p{L}\p{M}]+/u', $searchText, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = explode(' ', 'aaj aj what when which how where can you your please want need some show find price selling cost prices fresh suggest recommend products product ingredients for with are from have there available any good under below budget within about this these those give tell buy shop hai hain kya kaise kitna kitni chahiye mujhe dikhao batao mein wala wali hoga ki ka ke liye karu karun order banau banayein banaye banane mere paas sirf minute minutes ek karo karna bana banaye banayen dinner diner lunch breakfast healthy protein protien vegetarian jain without bina sabzi recipe iski iska isme product nahi dono week weekly meal plan logon log people light fibre fiber ready cook today quick kya bana do क्या मुझे चाहिए बताओ कितने कितना कीमत दाम लोग लिए आपके मेरे पास सुझाव बना दो रेसिपी सब्जी मिनट और बिना');
        if ($ready) {
            $stop = [...$stop, 'rtc', 'premix', 'mix', 'mixes', 'kit', 'kits', 'items', 'options', 'list', 'pack', 'packs', 'rupees', 'rupaye', 'रेडी', 'उपलब्ध', 'विकल्प', 'प्रोडक्ट'];
        }
        $stop = [...$stop, 'the', 'its', 'you', 'our', 'now', 'same', 'both', 'instead', 'cheaper', 'more', 'thanks', 'okay',
            'prepare', 'preparation', 'make', 'making', 'banani', 'tarika', 'tarike', 'cooking', 'store', 'storage', 'keep', 'many',
            'serve', 'serves', 'serving', 'servings', 'portion', 'portions', 'size', 'persons', 'pack', 'packs', 'gram', 'grams',
            'kilo', 'kilos', 'kilogram', 'kilograms', 'ismein', 'iske', 'isi', 'inme', 'inmein', 'yeh', 'hain', 'sakte', 'sakti', 'saaman', 'saman', 'samagri', 'kitne', 'kha', 'खाने', 'ग्राम', 'किलो', 'किलोग्राम',
            'इसे', 'इसमें', 'इसकी', 'इसके', 'इनमें', 'सामग्री', 'कितने', 'कितनी', 'लोग', 'लोगों', 'सर्विंग', 'खा', 'सकते', 'सकती', 'हैं', 'सामान',
            'बनाना', 'बनानी', 'बनाएं', 'सब्ज़ी', 'दिखाओ', 'दिखाएं', 'भोजन', 'प्रोडक्ट', 'उत्पाद', 'उपलब्ध', 'availability', 'stock', 'rate', 'variant', 'variants'];
        $terms = [];
        foreach (array_diff($words, $stop) as $word) {
            if (mb_strlen($word) >= 3 && !(in_array($diet, ['jain', 'no_alliums'], true)
                && in_array(self::WORDS[$word] ?? $word, ['onion', 'garlic'], true))) {
                $terms[] = self::WORDS[$word] ?? $word;
                $terms[] = $word;
            }
        }
        $terms = array_slice(array_values(array_unique($terms)), 0, 8);
        $follow = $follow && $terms === [];
        if ($follow) {
            $meal = $meal ?: ($previous['meal'] ?? '');
            $diet = $diet ?: ($previous['diet'] ?? '');
            $budget = $budget ?: ($previous['budget'] ?? 0);
            $people = $people ?: ($previous['people'] ?? 0);
            $minutes = $minutes ?: ($previous['minutes'] ?? 0);
        }
        $diet = $diet ?: 'vegetarian';
        $cooking = $detail === 'recipe' || $weekly || $dayPlan || $meal !== '' || $minutes > 0 || $ready || $nutrition !== ''
            || self::matches($text, '~\b(?:cook|sabzi|tarkari|banau|banayein|meal|recipe)\b|सब्ज|बनाए~u');

        return compact('detail', 'meal', 'diet', 'nutrition', 'weekly', 'dayPlan', 'ready', 'budget', 'people', 'minutes', 'terms', 'follow', 'cooking');
    }

    private static function number(string $text, string $pattern, int $max): float
    {
        return preg_match($pattern, $text, $match) ? min($max, (float) str_replace(',', '', $match[1])) : 0;
    }

    private static function matches(string $text, string $pattern): bool
    {
        return (bool) preg_match($pattern, $text);
    }

    public static function safety(string $message, int $lang): ?string
    {
        if (preg_match('/\b(allerg\w*|intoleran\w*|anaphylax\w*|celiac|coeliac|diabet\w*|kidney\s+(?:disease|condition|problems?)|renal|medical|therapeutic|pregnan\w*|hypertension|pcos|blood\s+(?:sugar|glucose)|insulin)\b|एलर्जी|मधुमेह|गर्भावस्था|किडनी/iu', $message)) {
            return [
                'For an allergy or a medical diet, check the current ingredient label and ask support about cross-contact. A qualified clinician or dietitian can advise on a meal plan for your condition.',
                'एलर्जी या चिकित्सकीय आहार के लिए पैक की सामग्री पढ़ें और साझा उपकरणों के बारे में सहायता टीम से पूछें। अपने लिए उपयुक्त आहार पर चिकित्सक या आहार विशेषज्ञ से सलाह लें।',
                'Allergy ya medical diet ke liye current pack label dekhein aur cross-contact ke baare mein support se poochhein. Apne liye diet plan doctor ya dietitian se check karein.',
            ][$lang];
        }

        return null;
    }

    public static function excludes(string $text, array $exclusions): bool
    {
        $normalize = static function (string $value): string {
            $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $aliases = self::WORDS + [
                'brinjal' => 'eggplant', 'baingan' => 'eggplant', 'बैंगन' => 'eggplant', 'gobhi' => 'cauliflower',
                'onions' => 'onion', 'peas' => 'pea', 'matar' => 'pea', 'भिण्डी' => 'okra',
                'dahi' => 'curd', 'दही' => 'curd', 'दूध' => 'milk', 'घी' => 'ghee',
            ];

            return ' ' . implode(' ', array_map(static fn ($word) => $aliases[$word] ?? $word, $words)) . ' ';
        };
        $groups = [
            'alliums' => ['onion', 'garlic', 'leek', 'chives', 'shallot'],
            'dairy' => ['milk', 'paneer', 'curd', 'yogurt', 'yoghurt', 'butter', 'ghee', 'cream', 'cheese', 'whey'],
            'root vegetables' => ['potato', 'carrot', 'beetroot', 'radish', 'turnip', 'yam', 'onion', 'garlic'],
        ];
        $text = $normalize($text);
        foreach ($exclusions as $word) {
            foreach ($groups[$word] ?? [$word] as $term) {
                if (str_contains($text, $normalize($term))) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function rank(array $cards, array $intent, bool $lookup): array
    {
        $terms = self::focusedTerms($intent['terms']);
        $scores = [];
        $nameMatches = [];
        foreach ($cards as $slug => $card) {
            $name = mb_strtolower($card['name']);
            if (!$lookup && $terms === [] && in_array($intent['meal'], ['lunch', 'dinner'], true)
                && preg_match('/\b(?:poha|chilla|oats)\b|पोहा|चीला/u', $name)) {
                continue;
            }
            $description = mb_strtolower($card['description'] . ' ' . $card['details'] . ' ' . $card['category']
                . ' ' . ($card['category_slug'] ?? '') . ' ' . $card['tags']);
            $packs = $lookup ? $card['packs'] : array_values(array_filter($card['packs'], static fn ($pack) => $pack['available']));
            if ($packs === []) {
                continue;
            }
            $label = mb_strtolower($card['ingredients'] . ' ' . implode(' ', array_column($packs, 'ingredients')));
            $foodName = (string) preg_replace('/\b(?:no|without) (?:onion|garlic)(?: (?:and|or) (?:onion|garlic))?\b|\b(?:onion|garlic)(?: and (?:onion|garlic))?[ -]free\b/iu', '', $name);
            $food = $foodName . ' ' . $label;
            $prepared = $card['type'] !== 'fresh' && !($card['type'] === 'cut' && !preg_match('/\b(?:mix|combo|kit|masala|rtc|ready)\b/', $name));
            if ($intent['diet'] === 'jain' && ($prepared && !preg_match('/\bjain\b|जैन/u', $name)
                || preg_match('/\b(?:potato|carrot|beetroot|radish|ginger|mushroom|turnip|aloo|gajar|onion|garlic)\b|आलू|गाजर|प्याज|लहसुन/u', $food))) {
                continue;
            }
            if ($intent['diet'] === 'no_alliums' && (preg_match('/\b(onions?|garlic|pya?az|lehsun)\b|प्याज|लहसुन/u', $food)
                || ($prepared && $label === ' ' && !preg_match('/\b(?:jain|no onion)\b/u', $name)))) {
                continue;
            }
            if (preg_match('/\b(?:chicken|fish|mutton|eggs?|beef|pork|prawn)\b/u', $food)) {
                continue;
            }
            $score = 0;
            foreach ($terms as $word) {
                if (str_contains($name . ' ' . $slug, $word)) {
                    $score += 16;
                    $nameMatches[$slug] = true;
                } elseif (str_contains($description . ' ' . $label, $word)) {
                    $score += 6;
                } elseif (preg_match('/^[a-z]{5,}$/D', $word)) {
                    foreach (preg_split('/[^a-z]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                        $singular = self::WORDS[$part] ?? (strlen($part) > 4 && str_ends_with($part, 's') ? substr($part, 0, -1) : $part);
                        if (abs(strlen($singular) - strlen($word)) <= 1 && levenshtein($singular, $word) <= 1) {
                            $score += 10;
                            $nameMatches[$slug] = true;
                            break;
                        }
                    }
                }
            }
            if ($score === 0 && $terms !== []) {
                continue;
            }
            $priority = 0;
            if (!$lookup && ($intent['cooking'] || $intent['ready'])) {
                $priority = match (true) {
                    self::matches($name . ' ' . $slug . ' ' . $description . ' ' . $card['type'], '~' . self::READY_MARKER . '~u') => 4,
                    $card['type'] !== 'fresh' && self::matches($name, '~' . self::KIT_MARKER . '~u') => 3,
                    $card['type'] === 'cut' => 2,
                    default => 1,
                };
                if ($intent['ready'] && $priority < 3) {
                    continue;
                }
            }
            $scores[$slug] = [$priority, $score, $packs];
        }
        if ($lookup && array_intersect_key($scores, $nameMatches) !== []) {
            $scores = array_intersect_key($scores, $nameMatches);
        }
        uasort($scores, static fn ($a, $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        $ordered = [];
        foreach (array_slice($scores, 0, 6, true) as $slug => [$priority, $score, $packs]) {
            $ordered[$slug] = array_replace($cards[$slug], ['packs' => $packs, 'priority' => $priority]);
        }

        return $ordered;
    }

    public static function focusedTerms(array $terms): array
    {
        // Generic pack words alone cannot qualify a match when the customer named something more specific.
        $namedTerms = array_values(array_diff($terms, ['masala', 'mix', 'mixes', 'premix', 'combo', 'combos', 'kit', 'kits']));

        return $namedTerms ?: $terms;
    }

    public static function set(array $cards, array $intent): array
    {
        $chosen = [];
        $seen = [];
        $remaining = $intent['budget'] ?: INF;
        foreach ($cards as $slug => $card) {
            $label = preg_replace('/\b(?:fresh|cut|chopped|diced|sliced|organic|farm|vegetables?)\b/i', '', mb_strtolower($card['name']));
            $label = trim((string) preg_replace('/[^\p{L}\p{M}]+/u', ' ', $label));
            if (isset($seen[$label])) {
                continue;
            }
            $pack = $card['packs'][0];
            if ($pack['price'] * $pack['minimum'] > $remaining) {
                continue;
            }
            $card['suggested'] = $pack['minimum'];
            if ($intent['people'] > 0 && $pack['weight_kg'] > 0 && $card['type'] !== 'packaged') {
                $estimate = (int) ceil($intent['people'] * 0.12 / $pack['weight_kg']);
                $budgetCap = is_finite($remaining) ? (int) floor($remaining / $pack['price']) : 99;
                $card['suggested'] = max($pack['minimum'], min($estimate, $pack['maximum'], $budgetCap));
            }
            $remaining -= $pack['price'] * $card['suggested'];
            $seen[$label] = true;
            $chosen[$slug] = $card;
            if (count($chosen) === 3 || ($card['priority'] ?? 0) >= 3) {
                break; // A kit is a main choice. Other kits are alternatives, not a shopping list.
            }
        }

        return $chosen;
    }
}
