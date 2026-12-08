<?php

declare(strict_types=1);

final class AiSupportMemory
{
    private const COOKIE = 'at_ai_chat';
    private const EMPTY = ['language' => 0, 'context' => []];

    public static function browserScope(): string
    {
        return hash('sha256', 'ai-support-widget:' . session_id() . ':' . (CustomerAuth::id() ?? 'guest'));
    }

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
        $revision = bin2hex(random_bytes(12));
        if ($retention === 0) {
            $state = self::load($owner, $retention) ?? ['conversation' => bin2hex(random_bytes(12)), 'summary' => self::EMPTY];
            $state['revision'] = $revision;
            $_SESSION['ai_support_memory'] = [$owner => $state];

            return $state;
        }

        return Database::transaction(static function (PDO $db) use ($owner, $revision): array {
            $retention = AiSupportStore::lockRetention($db);
            if ($retention === 0) {
                throw new RuntimeException('Conversation retention changed.');
            }
            $db->prepare('DELETE FROM ai_support_memory WHERE owner_hash = ? AND updated_at < ?')
                ->execute([$owner, AiSupportStore::cutoff($retention)]);
            $db->prepare(
                'INSERT INTO ai_support_memory (owner_hash, conversation, revision, summary)
                 VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE revision = VALUES(revision), updated_at = NOW()'
            )->execute([$owner, bin2hex(random_bytes(12)), $revision, json_encode(self::EMPTY, JSON_THROW_ON_ERROR)]);

            return self::load($owner, $retention);
        });
    }

    public static function save(string $owner, array $state, int $retention, int $history, ?int $language, array $result, array &$customer): bool
    {
        $summary = $state['summary'];
        if ($language !== null) {
            $summary['language'] = $language;
        }
        $summary['context'] = $history > 0 ? ($result['context'] ?? $summary['context'] ?? []) : [];
        if ($retention === 0) {
            unset($summary['context']['ai']['recent']);
            if (($_SESSION['ai_support_memory'][$owner]['revision'] ?? '') !== $state['revision']) {
                return false;
            }
            $state['summary'] = $summary;
            $_SESSION['ai_support_memory'] = [$owner => $state];

            return true;
        }

        return Database::transaction(static function (PDO $db) use ($summary, $owner, $state, $result, $language, &$customer): bool {
            $retention = AiSupportStore::lockRetention($db);
            if ($retention === 0) {
                return false;
            }
            $stmt = $db->prepare('UPDATE ai_support_memory SET summary = ?, updated_at = NOW(), revision = ?
                                  WHERE owner_hash = ? AND revision = ?');
            $stmt->execute([json_encode($summary, JSON_THROW_ON_ERROR), bin2hex(random_bytes(12)), $owner, $state['revision']]);

            if ($stmt->rowCount() !== 1) {
                return false;
            }
            self::saveTurn($db, $owner, $state['conversation'], $retention, $language ?? 0, $result, $customer);

            return true;
        });
    }

    private static function saveTurn(PDO $db, string $owner, string $conversation, int $retention, int $language, array $result, array &$customer): void
    {
        $displayedPacks = [];
        if (str_contains($result['answer'], '₹')) {
            foreach ($result['products'] as $card) {
                $displayedPacks[$card['slug']] = self::displayedPack($card['packs'][0]);
            }
        }
        $turn = [
            'question' => $customer['question'], 'reply' => AiSupportStore::transcriptText($result['answer']),
            'products' => array_column($result['products'], 'slug'),
            'links' => $result['links'], 'suggestions' => $result['suggestions'] ?? [], 'at' => $customer['at'],
            'bundle' => !empty($result['bundle']), 'quantities' => $result['context']['quantities'] ?? [],
            'variants' => $result['variants'] ?? [], 'exclusions' => $result['exclusions'] ?? [],
            'displayed_packs' => $displayedPacks, 'panel' => $result['panel'] ?? null,
            'notice' => $result['notice'] ?? null, 'language' => $language, 'intent' => $result['intent'] ?? null,
            'confirmation_token' => $result['confirmation']['token'] ?? null, 'retry' => !empty($result['retry']),
        ];
        $id = $customer['id'];
        $payload = SecretStore::encrypt($owner . $conversation . $id . json_encode($turn, JSON_THROW_ON_ERROR));
        $retry = $customer['retry_of'];
        if ($retry !== '') {
            $stmt = $db->prepare('SELECT asked_at, payload FROM ai_support_transcript
                                  WHERE conversation = ? AND turn_id = ? AND asked_at >= ?');
            $stmt->execute([$conversation, $retry, time() - $retention * 86400]);
            $previous = $stmt->fetch();
            if ($previous) {
                $previousTurn = self::decodeTurn($previous['payload'], $owner . $conversation . $retry);
                if (!empty($previousTurn['retry']) && $previousTurn['question'] === $turn['question']) {
                    $db->prepare('UPDATE ai_support_transcript SET turn_id = ?, payload = ? WHERE conversation = ? AND turn_id = ?')
                        ->execute([$id, $payload, $conversation, $retry]);
                    $customer['asked_at'] = (int) $previous['asked_at'];

                    return;
                }
            }
        }
        $db->prepare('INSERT INTO ai_support_transcript (conversation, turn_id, asked_at, payload) VALUES (?, ?, ?, ?)')
            ->execute([$conversation, $id, $customer['asked_at'], $payload]);
    }

    public static function reset(string $owner, bool $erase): void
    {
        unset($_SESSION['ai_support_memory'][$owner], $_SESSION['ai_support_busy'][$owner], $_SESSION['ai_support_actions'], $_SESSION['ai_support_last_message']);
        Database::transaction(static function (PDO $db) use ($owner, $erase): void {
            $conversation = false;
            if ($erase) {
                $stmt = $db->prepare('SELECT conversation FROM ai_support_memory WHERE owner_hash = ? FOR UPDATE');
                $stmt->execute([$owner]);
                $conversation = $stmt->fetchColumn();
            }
            $db->prepare('DELETE FROM ai_support_memory WHERE owner_hash = ?')->execute([$owner]);
            if ($conversation !== false) {
                $db->prepare('DELETE FROM ai_support_turns WHERE conversation = ?')->execute([$conversation]);
            }
        });
    }

    private static function decodeTurn(string $payload, string $scope): array
    {
        $plaintext = SecretStore::decrypt($payload);
        if (!str_starts_with($plaintext, $scope)) {
            throw new UnexpectedValueException('Invalid transcript scope.');
        }

        return json_decode(substr($plaintext, strlen($scope)), true, 16, JSON_THROW_ON_ERROR);
    }

    public static function visible(string $owner, array $state, array $settings): array
    {
        $cutoff = time() - (int) $settings['retention'] * 86400;
        $turns = [];
        foreach ($state['summary']['turns'] ?? [] as $turn) {
            // Earlier versions only saved an intent label. Keep the reply without a customer message.
            if ($turn['at'] >= $cutoff) {
                unset($turn['question']);
                $turn['reply'] = AiSupportStore::transcriptText($turn['reply']);
                $turns[] = $turn;
            }
        }
        $stmt = Database::pdo()->prepare('SELECT turn_id, asked_at, payload FROM ai_support_transcript
                                          WHERE conversation = ? AND asked_at >= ? ORDER BY id');
        $stmt->execute([$state['conversation'], $cutoff]);
        while ($row = $stmt->fetch()) {
            $turn = self::decodeTurn($row['payload'], $owner . $state['conversation'] . $row['turn_id']);
            $turns[] = $turn + ['id' => $row['turn_id'], 'asked_at' => (int) $row['asked_at']];
        }
        $slugs = [];
        foreach ($turns as $turn) {
            foreach ($turn['products'] as $slug) {
                $slugs[$slug] = true;
            }
        }
        $products = [];
        if ($settings['shopping'] === '1') {
            foreach (array_chunk(array_keys($slugs), 36) as $batch) {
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
                $card['packs'] = array_values(array_filter($card['packs'], static fn ($pack) => AiSupportTools::eligible($card, $pack, $turn['exclusions'] ?? [])));
                if ($card['packs'] === []) {
                    continue;
                }
                $variant = $turn['variants'][$slug] ?? null;
                if ($variant !== null) {
                    usort($card['packs'], static fn ($a, $b) => ($b['variant'] === $variant) <=> ($a['variant'] === $variant));
                }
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
            if ($settings['cart_actions'] !== '1' && in_array($turn['panel'] ?? null, ['cart', 'offers'], true)) {
                $turn['panel'] = null;
            }
            if ($settings['cart_actions'] === '1' && !empty($turn['confirmation_token'])) {
                $turn['confirmation'] = AiSupportShopping::preview($owner, $turn['confirmation_token']);
            }
            unset($turn['reply'], $turn['quantities'], $turn['language'], $turn['displayed_packs'], $turn['confirmation_token'],
                $turn['variants'], $turn['exclusions']);
        }
        unset($turn);

        return $turns;
    }

    private static function displayedPack(array $pack): array
    {
        return [$pack['label'], (int) round((float) $pack['price'] * 100), (bool) $pack['available'], (int) $pack['maximum']];
    }
}
