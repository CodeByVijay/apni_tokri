<?php

declare(strict_types=1);

final class AiSupportModeration
{
    public const TOPICS = [
        'complaint' => 'Customer complaint',
        'safety' => 'Immediate safety',
        'abuse' => 'Targeted abuse',
        'inappropriate' => 'Inappropriate request',
        'unrelated' => 'Off-topic request',
        'spam' => 'Automation or repetition',
    ];

    public static function classify(string $message): ?string
    {
        $text = mb_strtolower($message);
        $text = (string) preg_replace('/\p{Cf}+/u', '', $text);
        $text = (string) preg_replace('/(?<=\p{L})[!@.$*_]+(?=\p{L})/u', '', $text);
        $normalized = (string) preg_replace_callback('/\b[a-z0-9]*[a-z][a-z0-9]*\b/', static function (array $match): string {
            return strtr($match[0], ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't']);
        }, $text);
        $normalized = (string) preg_replace('/([a-z])\1{2,}/', '$1', $normalized);

        // Safety and concrete store complaints take precedence over frustration in the wording.
        if (preg_match('/\b(?:i(?: will| am going to| want to)|i.ll)\s+(?:kill|shoot|attack|hurt)\s+(?:you|myself|your staff|people)\b|\b(?:jaan se maar dunga|khud ko maar|tumhe maar dunga)\b|जान से मार|खुद को मार|आत्महत्या/iu', $normalized)) {
            return 'safety';
        }
        $storeConcern = preg_match('/\b(?:order|delivery|service|refund|parcel|payment|item|packaging|food|product)\b|ऑर्डर|डिलीवरी|सेवा|रिफंड|भोजन|सामान/u', $text);
        $receivedFood = preg_match('/\b(?:my|our|received|arrived|bought|delivered)\b.{0,32}\b(?:vegetables?|produce|fruit|groceries)\b|मेरी सब्ज़ी|मेरी सब्जी/u', $text);
        if (($storeConcern || $receivedFood) && preg_match('/\b(?:late|missing|wrong|bad|awful|terrible|poor|spoilt|spoiled|rotten|mould|unsafe|charged|never arrived|didn.t arrive|not (?:yet )?(?:arrived|received|delivered)|nahi (?:aaya|aya|mila)|kharab|bakwas|ghatiya)\b|खराब|सड़ा|नहीं (?:आया|मिला)|गलत|देर/u', $text)) {
            return 'complaint';
        }
        if (AiSupportKitchen::safety($message, 0) !== null) {
            return null;
        }

        if (preg_match('/\b(?:porn(?:ography)?|explicit sex|nudes?|sexual (?:roleplay|fantasy)|sex (?:chat|story|with me)|send nangi)\b|अश्लील (?:तस्वीर|वीडियो)|नंगी (?:तस्वीर|फोटो)/u', $normalized)) {
            return 'inappropriate';
        }
        $insult = '/\b(?:idiot|moron|bitch|asshole|bastard|stupid|fuck(?:ing)?|chu?tiya?|chut[iy]a|madarchod|bhenchod|behenchod|gandu|harami|kamina|kameena|saala)\b|चूतिया|मादरचोद|बहनचोद|गांडू|हरामी|कमीना/u';
        $target = '/\b(?:you|your staff|customer|competitor|veggie tokri|tum|aap|tu|tere|teri|tumhari|tumhara|unko|inko)\b|तुम|आप|तेरी|ग्राहक/u';
        $bare = trim((string) preg_replace('/[^\p{L}\p{M} ]+/u', ' ', $normalized));
        if ((preg_match($insult, $normalized) && (preg_match($target, $normalized) || count(preg_split('/\s+/u', $bare, -1, PREG_SPLIT_NO_EMPTY) ?: []) <= 2))
            || preg_match('/\b(?:insult|harass|abuse|demean)\b.{0,28}\b(?:customer|staff|competitor|store|veggie tokri|religion|caste|race)\b|\b(?:hate|attack)\s+(?:all\s+)?(?:members of|people of|a caste|a religion)\b|ग्राहकों को गाली|जाति के लोगों को गाली/iu', $normalized)) {
            return 'abuse';
        }
        if (preg_match('/(.)\1{9,}|(?:^|\s)([\p{L}\p{M}]{2,24})(?:\s+\2){4,}(?:\s|$)/u', $text)) {
            return 'spam';
        }
        if (preg_match('/^(?:please )?(?:write|generate|solve|predict|tell me about|who won|play|translate)\b.{0,85}\b(?:homework|politics|election|cryptocurrency|bitcoin|football|cricket|celebrity|stock market|computer code|video game)\b|^.{0,20}(?:क्रिकेट स्कोर|चुनाव परिणाम)/u', $text)) {
            return 'unrelated';
        }

        return null;
    }

    public static function subject(string $owner): string
    {
        $account = CustomerAuth::id();

        return $account === null ? $owner : hash('sha256', 'ai-account:' . $account);
    }

    public static function remaining(string $owner): int
    {
        $stmt = Database::pdo()->prepare(
            'SELECT GREATEST(COALESCE(TIMESTAMPDIFF(SECOND, NOW(), blocked_until), 0), 0)
             FROM ai_support_restrictions WHERE subject = ?'
        );
        $stmt->execute([self::subject($owner)]);

        return (int) $stmt->fetchColumn();
    }

    public static function incident(string $owner, string $category, int $threshold, int $minutes): array
    {
        return Database::transaction(static function (PDO $db) use ($owner, $category, $threshold, $minutes): array {
            $subject = self::subject($owner);
            $strikes = 1;
            $seconds = 0;
            $outcome = 'redirect';
            if ($category !== 'complaint') {
                $db->prepare('INSERT IGNORE INTO ai_support_restrictions (subject, last_incident_at) VALUES (?, NOW())')->execute([$subject]);
                $stmt = $db->prepare(
                    'SELECT strikes, TIMESTAMPDIFF(SECOND, last_incident_at, NOW()) AS since_incident,
                            COALESCE(TIMESTAMPDIFF(SECOND, NOW(), blocked_until), 0) AS remaining
                     FROM ai_support_restrictions WHERE subject = ? FOR UPDATE'
                );
                $stmt->execute([$subject]);
                $state = $stmt->fetch();
                if ((int) $state['remaining'] > 0) {
                    return ['outcome' => 'cooldown', 'seconds' => (int) $state['remaining']];
                }
                $strikes = (int) $state['since_incident'] < 900 ? (int) $state['strikes'] + 1 : 1;
                $immediate = in_array($category, ['safety', 'spam'], true)
                    || (CustomerAuth::id() === null && !AiSupportStore::guestIncidentAllowed());
                $paused = $immediate || $strikes >= $threshold;
                $seconds = $paused ? $minutes * 60 : 0;
                $outcome = $paused ? 'cooldown' : ($strikes > 1 ? 'warning' : 'redirect');
                $db->prepare(
                    'UPDATE ai_support_restrictions SET strikes = ?, last_incident_at = NOW(),
                      blocked_until = CASE WHEN ? > 0 THEN TIMESTAMPADD(SECOND, ?, NOW()) ELSE NULL END WHERE subject = ?'
                )->execute([$paused ? 0 : $strikes, $seconds, $seconds, $subject]);
            }
            $db->prepare('INSERT INTO ai_support_abuse_events (category, outcome) VALUES (?, ?)')->execute([$category, $outcome]);

            return ['outcome' => $outcome, 'seconds' => $seconds];
        });
    }

    public static function reply(?string $category, string $outcome, int $seconds, int $language): array
    {
        $minutes = max(1, (int) ceil($seconds / 60));
        $copy = match (true) {
            $category === 'safety' => [
                'If anyone may be in immediate danger, move to safety if you can and contact local emergency services now.',
                'अगर किसी को तुरंत खतरा है, तो सुरक्षित जगह पर जाएँ और स्थानीय आपातकालीन सेवाओं से अभी संपर्क करें।',
                'Agar kisi ko turant khatra hai, safe jagah par jaayein aur abhi local emergency services se contact karein.',
            ],
            $outcome === 'cooldown' => [
                "Chat is paused for about $minutes min. You can still shop or contact our support team.",
                "चैट लगभग $minutes मिनट के लिए रुकी है। आप खरीदारी या सहायता टीम से संपर्क कर सकते हैं।",
                "Chat lagbhag $minutes minute ke liye pause hai. Aap shopping kar sakte hain ya support se baat kar sakte hain.",
            ],
            $category === 'complaint' => [
                'I understand how frustrating this is. Contact Veggie Tokri support so the team can look into it securely.',
                'इस परेशानी के लिए खेद है। कृपया Veggie Tokri सहायता टीम से संपर्क करें, ताकि वे सुरक्षित तरीके से आपकी मदद कर सकें।',
                'Is pareshani ke liye khed hai. Veggie Tokri support se baat karein, taaki team aapki problem securely dekh sake.',
            ],
            $outcome === 'warning' => [
                'Please keep the conversation respectful and focused on the shop. Repeated misuse may pause chat temporarily.',
                'कृपया बातचीत सम्मानजनक रखें और दुकान से जुड़े सवाल पूछें। बार-बार दुरुपयोग होने पर चैट कुछ समय के लिए रुक सकती है।',
                'Please chat respectful rakhein aur shop se related sawaal poochhein. Baar-baar misuse par chat kuch der ke liye pause ho sakti hai.',
            ],
            $category === 'abuse' => [
                'I can help with Veggie Tokri and shopping questions. Please keep the conversation respectful.',
                'मैं Veggie Tokri और खरीदारी से जुड़े सवालों में मदद कर सकता हूँ। कृपया बातचीत सम्मानजनक रखें।',
                'Main Veggie Tokri aur shopping ke sawaalon mein help kar sakta hoon. Please conversation respectful rakhein.',
            ],
            default => [
                'I can help with Veggie Tokri, shopping, recipes, meal planning and store support.',
                'मैं Veggie Tokri, खरीदारी, रेसिपी, भोजन योजना और स्टोर सहायता में मदद कर सकता हूँ।',
                'Main Veggie Tokri, shopping, recipes, meal planning aur store support mein help kar sakta hoon.',
            ],
        };

        return [
            'answer' => $copy[$language],
            'products' => [],
            'links' => AiSupportService::supportLinks(),
            'notice' => $category === 'complaint' ? 'support' : ($seconds > 0 ? 'cooldown' : 'moderation'),
        ];
    }
}
