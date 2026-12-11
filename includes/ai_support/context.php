<?php

declare(strict_types=1);

final class AiSupportContext
{
    // This memory contains screened text and shopping preferences. It never reads the storefront transcript.
    public static function text(string $text, int $limit): ?string
    {
        $text = trim((string) preg_replace('/[\p{Cf}]/u', '', $text));
        if ($text === '' || !mb_check_encoding($text, 'UTF-8')
            || AiSupportStore::transcriptText($text) !== $text
            || preg_match('~https?://|www\.|\[[^\]]*\]\(|<\s*/?\s*[a-z!]|'
                . '\b(?:my|mera|meri)\s+(?:full\s+)?(?:name|phone|e-?mail|address|dob|date of birth|mobile)\b'
                . '|\b(?:order|ticket|invoice|transaction)\s*(?:#|no\.?|number|id|reference)?\s*[:#-]?\s*[a-z-]*\d'
                . '|\b\d{1,5}\s+[\p{L} ]{2,40}\s+(?:street|road|lane|avenue|apartment|flat)\b'
                . '|\b(?:deliver|send|ship)\b.{0,30}\b(?:flat|apartment|house)\s+(?:no\.?\s*)?\p{Nd}'
                . '|\b(?:I am|I[’\x27]m|this is)\s+(?-i:[A-Z][a-z]{1,30}(?:\s+[A-Z][a-z]{1,30})+)(?=[,.;!?]|$)'
                . '|(?:मेरा नाम|मेरा पता|मेरा मोबाइल|मेरी ईमेल)~iu', $text)) {
            return null;
        }

        return mb_substr($text, 0, $limit);
    }

    public static function input(string $message, array $context): array
    {
        // Use the customer's explicit postal code locally. Existing address and account data stay in PHP.
        $pin = null;
        if (preg_match('~\b(?:pin\s*code|postal\s*code|zip\s*code|deliver\w*|ship\w*|coverage)\b|(?:पिन\s*कोड|पिनकोड|डिलीवरी)~iu', $message)
            || (($context['ai']['intent'] ?? '') === 'delivery' && preg_match('/^[1-9][0-9]{5}$/D', trim($message)))) {
            $message = preg_replace_callback('/(?<!\d)[1-9][0-9]{5}(?!\d)/', static function (array $match) use (&$pin): string {
                $pin ??= $match[0];

                return '[delivery postal code supplied]';
            }, $message);
        }

        if (preg_match('/(?<!\p{Nd})\p{Nd}{6}(?!\p{Nd})/u', $message)) {
            return [null, null];
        }

        return [self::text($message, AiSupportSettings::MAX_MESSAGE), $pin];
    }

    public static function terms(mixed $values, int $limit, int $length = 48): ?array
    {
        if (!is_array($values) || !array_is_list($values) || count($values) > $limit) {
            return null;
        }
        $terms = [];
        foreach ($values as $value) {
            if (!is_string($value) || mb_strlen($value) > $length
                || !preg_match('/^[\p{L}\p{M}\p{N}][\p{L}\p{M}\p{N} -]*$/uD', $value)
                || self::text($value, $length) === null) {
                return null;
            }
            $terms[] = mb_strtolower($value);
        }

        return array_values(array_unique($terms));
    }

    public static function slug(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^[a-z0-9][a-z0-9_-]{0,179}$/iD', $value)
            && self::text($value, 180) !== null;
    }

    public static function state(array $values, array $previous): array
    {
        $state = [];
        foreach (['topic' => 80, 'pending' => 160] as $key => $limit) {
            $value = array_key_exists($key, $values) ? $values[$key] : ($previous[$key] ?? null);
            if (is_string($value) && ($safe = self::text($value, $limit)) !== null) {
                $state[$key] = $safe;
            }
        }
        foreach (['budget' => 20000, 'people' => 99] as $key => $max) {
            $value = array_key_exists($key, $values) ? $values[$key] : ($previous[$key] ?? null);
            if ((is_int($value) || ($key === 'budget' && is_float($value))) && $value > 0 && $value <= $max) {
                $state[$key] = $value;
            } elseif ($value !== null && isset($previous[$key])) {
                $state[$key] = $previous[$key];
            }
        }
        foreach (['preferences', 'exclude'] as $key) {
            $terms = self::terms($values[$key] ?? [], 12);
            if (isset($values[$key]) && $terms !== null) {
                $state[$key] = $terms;
            } elseif (isset($previous[$key])) {
                $state[$key] = $previous[$key];
            }
        }

        return $state;
    }

    public static function forModel(array $context, array $settings): array
    {
        $ai = $context['ai'] ?? [];
        $cutoff = (int) $settings['retention'] > 0 ? time() - (int) $settings['retention'] * 86400 : 0;
        $limit = min(12, max(0, (int) $settings['history']));
        if ($limit === 0) {
            return ['state' => [], 'recent' => [], 'products' => [], 'selected' => null, 'last_intent' => null];
        }
        $recent = array_filter($ai['recent'] ?? [], static fn ($turn) => ($turn['at'] ?? 0) >= $cutoff);
        $recent = array_slice($recent, -$limit);
        $recent = array_map(static fn ($turn) => [
            'question' => self::text($turn['question'] ?? '', 480),
            'answer' => self::text($turn['answer'] ?? '', 600),
        ], $recent);

        return [
            'state' => self::state([], $ai['state'] ?? []),
            'recent' => array_values(array_filter($recent, static fn ($turn) => $turn['question'] !== null)),
            'products' => array_values(array_slice(array_filter($context['slugs'] ?? [], self::slug(...)), 0, 4)),
            'selected' => self::slug($ai['selected'] ?? null) ? $ai['selected'] : null,
            'last_intent' => $ai['intent'] ?? null,
        ];
    }
}
