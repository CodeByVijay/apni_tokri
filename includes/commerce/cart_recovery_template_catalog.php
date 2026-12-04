<?php

declare(strict_types=1);

/** Localized copy + layout metadata for six recovery themes (en, hi, hinglish). */
final class CartRecoveryTemplateCatalog
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function allTemplateRows(): array
    {
        $rows = [];
        foreach (self::themeDefinitions() as $theme) {
            $slug = (string) $theme['theme_slug'];
            $sort = (int) $theme['sort_order'];
            foreach (['en', 'hi', 'hinglish'] as $locale) {
                $loc = $theme['locales'][$locale] ?? $theme['locales']['en'];
                $layout = $theme;
                $layout['email_subject'] = $loc['subject'];
                $layout['email_preheader'] = $loc['preheader'];
                $layout['email_headline'] = $loc['headline'];
                $layout['copy'] = $loc['copy'];
                $layout['wa'] = $loc['wa'];
                $html = CartRecoveryTemplateSeeder::buildEmailHtmlPublic($layout);
                $text = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $html));
                $rows[] = [
                    'template_key' => 'recovery.email.' . $slug . '.' . $locale,
                    'channel' => 'email',
                    'theme_slug' => $slug,
                    'locale' => $locale,
                    'subject' => $loc['subject'],
                    'preheader' => $loc['preheader'],
                    'headline' => $loc['headline'],
                    'body_html' => $html,
                    'body_text' => $text,
                    'whatsapp_body' => '',
                    'requires_verified_savings' => !empty($theme['req_savings']),
                    'requires_coupon' => !empty($theme['req_coupon']),
                    'requires_meal_match' => !empty($theme['req_meal']),
                    'sort_order' => $sort,
                ];
                $rows[] = [
                    'template_key' => 'recovery.whatsapp.' . $slug . '.' . $locale,
                    'channel' => 'whatsapp',
                    'theme_slug' => $slug,
                    'locale' => $locale,
                    'subject' => null,
                    'preheader' => null,
                    'headline' => null,
                    'body_html' => null,
                    'body_text' => null,
                    'whatsapp_body' => $loc['wa'],
                    'requires_verified_savings' => !empty($theme['req_savings']),
                    'requires_coupon' => !empty($theme['req_coupon']),
                    'requires_meal_match' => !empty($theme['req_meal']),
                    'sort_order' => $sort,
                ];
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private static function themeDefinitions(): array
    {
        return [
            self::theme('friendly_reminder', 10, 'hero', '#2d6a4f', false, false, false, [
                'en' => [
                    'subject' => 'Your Veggie Tokri basket is waiting',
                    'preheader' => 'Fresh picks are still in your cart with today’s prices.',
                    'headline' => 'Still thinking it over?',
                    'copy' => 'Your basket is saved with the prices shown in your cart right now. We do not reserve stock — availability depends on the shop.',
                    'wa' => 'Hi {{customer_name}}! Your Veggie Tokri cart ({{merchandise_total}}) is still saved: {{product_summary}}. Cart: {{cart_url}}',
                ],
                'hi' => [
                    'subject' => 'आपकी Veggie Tokri थैली अभी भी सुरक्षित है',
                    'preheader' => 'आपके कार्ट में चुनी सब्ज़ियाँ आज की कीमत पर हैं।',
                    'headline' => 'अभी भी सोच रहे हैं?',
                    'copy' => 'आपका कार्ट सुरक्षित है और कीमतें वही हैं जो कार्ट में दिख रही हैं। स्टॉक रिज़र्व नहीं होता — उपलब्धता दुकान पर निर्भर करती है।',
                    'wa' => 'नमस्ते {{customer_name}}! आपका Veggie Tokri कार्ट ({{merchandise_total}}) सुरक्षित है: {{product_summary}}. लिंक: {{cart_url}}',
                ],
                'hinglish' => [
                    'subject' => 'Aapka Veggie Tokri cart abhi bhi saved hai',
                    'preheader' => 'Cart mein jo items hain, unki aaj ki pricing same hai.',
                    'headline' => 'Abhi complete karein?',
                    'copy' => 'Aapka cart saved hai — prices wahi hain jo cart page par dikhti hain. Stock reserve nahi hota; availability store par depend karti hai.',
                    'wa' => 'Hi {{customer_name}}! Aapka cart ({{merchandise_total}}) saved hai: {{product_summary}}. {{cart_url}}',
                ],
            ]),
            self::theme('busy_weeknight', 20, 'split', '#1d3557', false, false, false, [
                'en' => [
                    'subject' => 'Skip the market run tonight',
                    'preheader' => 'Pre-cut vegetables — your cart is ready to checkout.',
                    'headline' => 'Dinner prep, simplified',
                    'copy' => 'Busy evening? Move from cart to doorstep without another market trip. Checkout takes about a minute.',
                    'wa' => 'Hi {{customer_name}}, busy evening? Cart ready ({{merchandise_total}}): {{product_summary}} {{cart_url}}',
                ],
                'hi' => [
                    'subject' => 'आज रात बाज़ार जाने की ज़रूरत नहीं',
                    'preheader' => 'कटी हुई सब्ज़ियाँ — कार्ट चेकआउट के लिए तैयार।',
                    'headline' => 'रात का खाना, आसान',
                    'copy' => ' थके हुए दिन में भी कार्ट से ऑर्डर तक बिना बाज़ार घूमे। चेकआउट में बस एक मिनट।',
                    'wa' => 'नमस्ते {{customer_name}}, aaj raat ke liye cart ready ({{merchandise_total}}): {{product_summary}} {{cart_url}}',
                ],
                'hinglish' => [
                    'subject' => 'Aaj raat market skip karo',
                    'preheader' => 'Pre-cut veggies — cart checkout ke liye ready.',
                    'headline' => 'Jaldi dinner prep',
                    'copy' => 'Busy weeknight? Cart se order — bina extra market trip. Checkout one minute ka kaam hai.',
                    'wa' => 'Hi {{customer_name}}! Weeknight cart ({{merchandise_total}}): {{product_summary}} {{cart_url}}',
                ],
            ]),
            self::theme('family_convenience', 30, 'card', '#bc6c25', false, false, false, [
                'en' => [
                    'subject' => 'Family meals made easier',
                    'preheader' => 'Your household cart is saved at current prices.',
                    'headline' => 'Feed the family without the hassle',
                    'copy' => 'Your cart reflects what you chose for home cooking. Review quantities and checkout when it suits your schedule.',
                    'wa' => 'Namaste {{customer_name}}! Ghar ke liye cart ({{merchandise_total}}) safe hai: {{product_summary}} {{cart_url}}',
                ],
                'hi' => [
                    'subject' => 'परिवार के खाने में आसानी',
                    'preheader' => 'घरेलू कार्ट आज की कीमतों पर सुरक्षित है।',
                    'headline' => 'बिन झंझट के घरेलू खाना',
                    'copy' => 'कार्ट में वही सब्ज़ियाँ हैं जो आपने घर के लिए चुनी थीं। मात्रा देखें और सुविधानुसार चेकआउट करें।',
                    'wa' => 'नमस्ते {{customer_name}}! Parivaar wala cart ({{merchandise_total}}): {{product_summary}} {{cart_url}}',
                ],
                'hinglish' => [
                    'subject' => 'Family meals — easy mode',
                    'preheader' => 'Ghar ke liye cart current prices par saved hai.',
                    'headline' => 'Family ke liye convenient',
                    'copy' => 'Jo aapne ghar ke khane ke liye choose kiya, woh cart mein hai. Qty check karo aur jab time ho tab checkout.',
                    'wa' => 'Hi {{customer_name}}! Family cart {{merchandise_total}}: {{product_summary}} {{cart_url}}',
                ],
            ]),
            self::theme('smart_savings', 40, 'banner', '#40916c', true, false, false, [
                'en' => [
                    'subject' => 'Verified savings on your cart',
                    'preheader' => 'Sale savings on items already in your basket.',
                    'headline' => 'You are already saving',
                    'copy' => 'Cart prices are checked against our catalogue — no fake “was” prices. Savings shown are real.',
                    'wa' => 'Hi {{customer_name}}, verified savings {{savings_total}} on cart {{merchandise_total}}: {{product_summary}} {{cart_url}}',
                ],
                'hi' => [
                    'subject' => 'आपके कार्ट पर सही बचत',
                    'preheader' => 'सेल पर मिली वास्तविक बचत।',
                    'headline' => 'आप पहले से बचत कर रहे हैं',
                    'copy' => 'कार्ट की कीमतें कैटलॉग से मिलाई जाती हैं — कोई फर्जी पुरानी कीमत नहीं।',
                    'wa' => 'नमस्ते {{customer_name}}, verified savings {{savings_total}}, cart {{merchandise_total}}: {{product_summary}} {{cart_url}}',
                ],
                'hinglish' => [
                    'subject' => 'Cart par real savings',
                    'preheader' => 'Sale items par verified saving.',
                    'headline' => 'Aap pehle se save kar rahe ho',
                    'copy' => 'Cart prices catalogue se verify hoti hain — fake “was” price nahi.',
                    'wa' => 'Hi {{customer_name}}! Savings {{savings_total}}, cart {{merchandise_total}}: {{product_summary}} {{cart_url}}',
                ],
            ]),
            self::theme('meal_inspiration', 50, 'recipe', '#e76f51', false, false, true, [
                'en' => [
                    'subject' => 'Cook with what is in your cart',
                    'preheader' => 'Simple meal ideas from your selected vegetables.',
                    'headline' => 'Meal inspiration',
                    'copy' => 'Use your cart ingredients in a quick stir-fry, soup or pulao this week.',
                    'wa' => 'Hi {{customer_name}}, cart veggies se quick meal: {{product_summary}}. {{meal_idea_text}} {{cart_url}}',
                ],
                'hi' => [
                    'subject' => 'कार्ट की सब्ज़ियों से खाना बनाएँ',
                    'preheader' => 'चुनी हुई सब्ज़ियों से आसान रेसिपी आइडिया।',
                    'headline' => 'खाना बनाने के आइडिया',
                    'copy' => 'इस हफ़्ते stir-fry, सूप या पुलाव में अपनी कार्ट सब्ज़ियाँ इस्तेमाल करें।',
                    'wa' => 'नमस्ते {{customer_name}}, cart se jhatpat khana: {{product_summary}}. {{cart_url}}',
                ],
                'hinglish' => [
                    'subject' => 'Cart ke veggies se kya banayein?',
                    'preheader' => 'Simple meal ideas — jo cart mein hai wahi use karo.',
                    'headline' => 'Meal inspiration',
                    'copy' => 'Is week stir-fry, soup ya pulao — cart ke ingredients se.',
                    'wa' => 'Hi {{customer_name}}! Cart items: {{product_summary}}. Idea: {{meal_idea_text}} {{cart_url}}',
                ],
            ]),
            self::theme('exclusive_coupon', 60, 'coupon', '#6a4c93', false, true, false, [
                'en' => [
                    'subject' => 'A personal thank-you for your cart',
                    'preheader' => 'Optional coupon for your account only.',
                    'headline' => 'Welcome back',
                    'copy' => 'If a coupon is included, it applies to your account only and is checked again at checkout.',
                    'wa' => 'Hi {{customer_name}}! Coupon {{coupon_code}} — cart {{merchandise_total}}: {{cart_url}}',
                ],
                'hi' => [
                    'subject' => 'आपके कार्ट के लिए खास धन्यवाद',
                    'preheader' => 'केवल आपके खाते के लिए कूपन।',
                    'headline' => 'फिर से स्वागत है',
                    'copy' => 'कूपन केवल आपके लिए है — चेकआउट पर दोबारा जाँच होगी।',
                    'wa' => 'नमस्ते {{customer_name}}! Coupon {{coupon_code}} — cart {{merchandise_total}} {{cart_url}}',
                ],
                'hinglish' => [
                    'subject' => 'Aapke cart ke liye special coupon',
                    'preheader' => 'Sirf aapke account par valid.',
                    'headline' => 'Welcome back',
                    'copy' => 'Coupon sirf aapke liye hai — checkout par dubara verify hoga.',
                    'wa' => 'Hi {{customer_name}}! Code {{coupon_code}}, cart {{merchandise_total}} {{cart_url}}',
                ],
            ]),
        ];
    }

    /**
     * @param array<string, array<string, string>> $locales
     * @return array<string, mixed>
     */
    private static function theme(
        string $slug,
        int $sort,
        string $layout,
        string $accent,
        bool $reqSavings,
        bool $reqCoupon,
        bool $reqMeal,
        array $locales
    ): array {
        return [
            'theme_slug' => $slug,
            'sort_order' => $sort,
            'layout' => $layout,
            'accent' => $accent,
            'req_savings' => $reqSavings,
            'req_coupon' => $reqCoupon,
            'req_meal' => $reqMeal,
            'locales' => $locales,
        ];
    }
}