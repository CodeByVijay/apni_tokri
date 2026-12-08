<?php

declare(strict_types=1);

final class AiSupportMemory
{
    private const COOKIE = 'at_ai_chat';
    private const EMPTY = ['language' => 0, 'context' => [], 'turns' => []];

    public static function owner(bool $create): ?string
    {
        $token = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            if (!$create) {
                return null;
            }
            $token = bin2hex(random_bytes(32));
        }
        if ($create) {
            $retention = max(0, min(365, (int) AppSettings::get('ai_support_retention', AiSupportSettings::DEFAULT_RETENTION)));
            setcookie(self::COOKIE, $token, [
                'expires' => $retention > 0 ? time() + $retention * 86400 : 0, 'path' => url_base() . '/',
                'secure' => Security::isHttps(), 'httponly' => true, 'samesite' => 'Lax',
            ]);
            $_COOKIE[self::COOKIE] = $token;
        }

        $account = CustomerAuth::check() ? (string) CustomerAuth::id() : 'guest';

        return hash('sha256', $token . ':' . $account);
    }

    public static function load(string $owner, int $retention): ?array
    {
        if ($retention === 0) {
            return $_SESSION['ai_support_memory'][$owner] ?? null;
        }
        $stmt = Database::pdo()->prepare(
            'SELECT conversation, revision, summary FROM ai_support_memory WHERE owner_hash = ? AND updated_at >= ?'
        );
        $stmt->execute([$owner, AiSupportStore::cutoff($retention)]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['summary'] = json_decode($row['summary'], true, 16) ?: self::EMPTY;

        return $row;
    }

    public static function begin(string $owner, int $retention): array
    {
        $state = self::load($owner, $retention);
        $state = [
            'conversation' => $state['conversation'] ?? bin2hex(random_bytes(12)),
            'revision' => bin2hex(random_bytes(12)),
            'summary' => $state['summary'] ?? self::EMPTY,
        ];
        if ($retention === 0) {
            $_SESSION['ai_support_memory'] = [$owner => $state];
        } else {
            Database::pdo()->prepare(
                'INSERT INTO ai_support_memory (owner_hash, conversation, revision, summary)
                 VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE conversation = VALUES(conversation),
                 revision = VALUES(revision), summary = VALUES(summary), updated_at = NOW()'
            )->execute([$owner, $state['conversation'], $state['revision'], json_encode($state['summary'], JSON_THROW_ON_ERROR)]);
        }

        return $state;
    }

    public static function save(string $owner, array $state, int $retention, int $history, ?int $language, array $result): bool
    {
        $summary = $state['summary'];
        if ($language !== null) {
            $summary['language'] = $language;
        }
        $summary['context'] = $result['context'] ?? [];
        if (empty($result['sensitive']) && !$result['error']) {
            $displayedPacks = [];
            if (str_contains($result['answer'], '₹')) {
                foreach ($result['products'] as $card) {
                    $displayedPacks[$card['slug']] = self::displayedPack($card['packs'][0]);
                }
            }
            $summary['turns'][] = [
                'question' => $result['question'], 'reply' => $result['answer'],
                'products' => array_column($result['products'], 'slug'),
                'links' => $result['links'], 'suggestions' => $result['suggestions'] ?? [], 'at' => time(),
                'bundle' => !empty($result['bundle']), 'quantities' => $result['context']['quantities'] ?? [],
                'displayed_packs' => $displayedPacks,
                'panel' => ($result['panel'] ?? null) === 'delivery' ? 'delivery' : null,
                'notice' => ($result['notice'] ?? null) === 'support' ? 'support' : null,
                'language' => $language ?? 0,
            ];
        }
        $summary['turns'] = $history > 0 ? array_slice($summary['turns'], -$history) : [];
        if ($history === 0) {
            $summary['context'] = [];
        }
        if ($retention === 0) {
            if (($_SESSION['ai_support_memory'][$owner]['revision'] ?? '') !== $state['revision']) {
                return false;
            }
            $state['summary'] = $summary;
            $_SESSION['ai_support_memory'] = [$owner => $state];

            return true;
        }

        return Database::transaction(static function (PDO $db) use ($summary, $owner, $state): bool {
            if (AiSupportStore::lockRetention($db) === 0) {
                return false;
            }
            $stmt = $db->prepare('UPDATE ai_support_memory SET summary = ?, updated_at = NOW(), revision = ?
                                  WHERE owner_hash = ? AND revision = ?');
            $stmt->execute([json_encode($summary, JSON_THROW_ON_ERROR), bin2hex(random_bytes(12)), $owner, $state['revision']]);

            return $stmt->rowCount() === 1;
        });
    }

    public static function reset(string $owner, int $retention, bool $erase): void
    {
        $state = self::load($owner, $retention);
        unset($_SESSION['ai_support_memory'][$owner], $_SESSION['ai_support_busy'][$owner], $_SESSION['ai_support_actions'], $_SESSION['ai_support_last_message']);
        Database::transaction(static function (PDO $db) use ($owner, $state, $erase): void {
            $db->prepare('DELETE FROM ai_support_memory WHERE owner_hash = ?')->execute([$owner]);
            if ($erase && $state !== null) {
                $db->prepare('DELETE FROM ai_support_turns WHERE conversation = ?')->execute([$state['conversation']]);
            }
        });
    }

    public static function visible(array $summary, array $settings): array
    {
        $limit = (int) $settings['history'];
        $cutoff = time() - (int) $settings['retention'] * 86400;
        $turns = $limit > 0 ? array_slice(array_values(array_filter($summary['turns'] ?? [],
            static fn ($turn) => ($turn['at'] ?? $cutoff) >= $cutoff)), -$limit) : [];
        $slugs = [];
        foreach ($turns as $turn) {
            $slugs = array_merge($slugs, $turn['products']);
        }
        $products = [];
        if ($settings['shopping'] === '1') {
            foreach (array_chunk(array_unique($slugs), 36) as $batch) {
                $products += AiSupportPublicData::bySlugs($batch);
            }
        }
        foreach ($turns as &$turn) {
            $selected = [];
            $displayedPacks = [];
            foreach ($turn['products'] as $slug) {
                if (!isset($products[$slug])) {
                    continue;
                }
                $card = $products[$slug];
                $pack = $card['packs'][0];
                $card['suggested'] = max($pack['minimum'], min($pack['maximum'], (int) ($turn['quantities'][$slug] ?? 1)));
                $displayedPacks[$slug] = self::displayedPack($pack);
                $selected[$slug] = $card;
            }
            $hadProducts = $turn['products'] !== [];
            $turn['products'] = AiSupportPublicData::cards($selected);
            $turn['answer'] = $turn['reply'];
            if ($hadProducts && $selected === []) {
                $turn['answer'] = ['Your earlier product choices are unavailable in chat.', 'आपके पिछले उत्पाद विकल्प अब चैट में उपलब्ध नहीं हैं।',
                    'Aapke pehle ke product options ab chat mein available nahi hain.'][$turn['language'] ?? 0];
                $turn['suggestions'] = [];
                $turn['bundle'] = false;
            } elseif ($hadProducts && str_contains($turn['answer'], '₹')
                && $displayedPacks !== ($turn['displayed_packs'] ?? [])) {
                $turn['answer'] = ['Your earlier product results with today’s pack prices and availability.',
                    'आपके पिछले उत्पाद परिणाम, मौजूदा पैक कीमतों और उपलब्धता के साथ।',
                    'Aapke pehle ke product results, current pack prices aur availability ke saath.'][$turn['language'] ?? 0];
            }
            unset($turn['reply'], $turn['at'], $turn['quantities'], $turn['language'], $turn['displayed_packs']);
        }
        unset($turn);

        return $turns;
    }

    private static function displayedPack(array $pack): array
    {
        return [$pack['label'], (int) round((float) $pack['price'] * 100), (bool) $pack['available'], (int) $pack['maximum']];
    }
}
