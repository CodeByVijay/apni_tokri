<?php

declare(strict_types=1);

final class AiSupportSettings
{
    public const MAX_MESSAGE = 600;
    public const DEFAULT_RETENTION = '30';
    public const PREFIX = 'ai_support_';
    public const KEY = self::PREFIX . 'api_key';
    public const FLAGS = ['enabled', 'floating', 'contact', 'shopping', 'cart_actions', 'kitchen', 'nutrition', 'moderation'];
    public const INSTRUCTIONS = [
        'concise' => 'Keep replies short and practical.',
        'friendly' => 'Use a warm, conversational tone.',
        'value' => 'Prefer good-value available products when they match the request.',
    ];
    public const NUMBERS = [
        'max_tokens' => [128, 4096],
        'history' => [0, 12],
        'timeout' => [3, 30],
        'daily_limit' => [1, 10000],
        'daily_tokens' => [1000, 100000000],
        'retention' => [0, 365],
        'message_length' => [80, self::MAX_MESSAGE],
        'session_rate' => [2, 20],
        'account_rate' => [2, 30],
        'network_rate' => [8, 120],
        'global_chat_rate' => [30, 1000],
        'abuse_threshold' => [2, 8],
        'cooldown_minutes' => [1, 60],
    ];

    private const DEFAULTS = [
        'enabled' => '0',
        'provider' => 'anthropic',
        'base_url' => 'https://auvryn.online',
        'model' => 'claude-haiku-4-5',
        'max_tokens' => '900',
        'history' => '4',
        'timeout' => '15',
        'daily_limit' => '150',
        'daily_tokens' => '250000',
        'retention' => self::DEFAULT_RETENTION,
        'message_length' => '600',
        'session_rate' => '8',
        'account_rate' => '12',
        'network_rate' => '30',
        'global_chat_rate' => '240',
        'moderation' => '1',
        'abuse_threshold' => '3',
        'cooldown_minutes' => '10',
        'name' => 'Veggie Tokri Assistant',
        'welcome' => 'Hi! Tell me what you’d like to cook and I can help you find ingredients, choose packs or check delivery.',
        'instructions' => 'concise',
        'floating' => '1',
        'contact' => '1',
        'shopping' => '1',
        'cart_actions' => '1',
        'kitchen' => '1',
        'nutrition' => '1',
        'questions' => "Aaj kya banayein?\nQuick dinner suggestions\nShop within my budget\nReady-to-cook products\nDelivery information\nFind vegetables",
        'fallback' => 'I couldn’t answer that right now. Our support team can help.',
    ];

    public static function get(): array
    {
        $settings = self::DEFAULTS;
        foreach ($settings as $key => $default) {
            $settings[$key] = AppSettings::get(self::PREFIX . $key, $default);
        }

        return $settings;
    }

    public static function ready(): bool
    {
        static $ready;
        if ($ready !== null) {
            return $ready;
        }
        try {
            $source = AiSupportPublicData::source();
            $tableCount = Database::pdo()->query(
                "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'
                 AND table_name IN ('ai_support_knowledge', 'ai_support_turns', 'ai_support_memory', 'ai_support_transcript', 'ai_support_limits', 'ai_support_usage',
                     'ai_support_restrictions', 'ai_support_abuse_events', 'ai_support_provider_slots')"
            )->fetchColumn();
            if ((int) $tableCount !== 9) {
                return $ready = false;
            }
            if ($source === 'views') {
                $viewCount = Database::pdo()->query(
                    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'VIEW'
                     AND table_name IN ('ai_support_public_products', 'ai_support_public_variants', 'ai_support_public_knowledge',
                         'ai_support_public_delivery', 'ai_support_public_policies', 'ai_support_public_offers')"
                )->fetchColumn();

                return $ready = (int) $viewCount === 6;
            }

            return $ready = true;
        } catch (Throwable $e) {
            return $ready = false;
        }
    }

    public static function available(string $surface): bool
    {
        return AppSettings::get(self::PREFIX . 'enabled') === '1'
            && AppSettings::get(self::PREFIX . $surface, '1') === '1'
            && self::ready();
    }

    public static function text(array $input, string $field): string
    {
        return is_string($input[$field] ?? null) ? trim($input[$field]) : '';
    }

    public static function questions(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $value)), 'strlen'));
    }

    public static function save(array $post): void
    {
        $settings = [];
        $previous = self::get();
        foreach (self::DEFAULTS as $field => $default) {
            if (in_array($field, self::FLAGS, true)) {
                $settings[$field] = isset($post[$field]) ? '1' : '0';
            } else {
                $settings[$field] = self::text($post, $field);
                if (isset(self::NUMBERS[$field]) && !array_key_exists($field, $post)) {
                    $settings[$field] = $previous[$field];
                }
            }
        }
        if (!in_array($settings['provider'], ['anthropic', 'openai'], true)) {
            throw new InvalidArgumentException('Choose a supported API provider.');
        }
        $settings['base_url'] = rtrim($settings['base_url'], '/');
        AiSupportProvider::approved($settings['provider'], $settings['base_url']);
        if (!isset(self::INSTRUCTIONS[$settings['instructions']])) {
            throw new InvalidArgumentException('Choose one of the approved system instructions.');
        }
        if ($settings['enabled'] === '1') {
            try {
                AiSupportPublicData::verifySource();
            } catch (Throwable $e) {
                throw new InvalidArgumentException('The configured AI public data source could not be verified. Check the database setup before enabling chat.');
            }
        }
        if (!preg_match('~^[\w][\w.:/-]{0,190}$~D', $settings['model'])) {
            throw new InvalidArgumentException('Enter a valid model ID.');
        }
        foreach (self::NUMBERS as $key => [$min, $max]) {
            if (!ctype_digit($settings[$key]) || (int) $settings[$key] < $min || (int) $settings[$key] > $max) {
                throw new InvalidArgumentException('Check the numeric limits on the form.');
            }
        }
        foreach (['name' => 60, 'welcome' => 350, 'questions' => 500, 'fallback' => 350] as $key => $limit) {
            if (($settings[$key] === '' && in_array($key, ['name', 'welcome', 'fallback'], true))
                || mb_strlen($settings[$key]) > $limit) {
                throw new InvalidArgumentException('Check the required text fields and their maximum lengths.');
            }
        }
        $questions = self::questions($settings['questions']);
        if (count($questions) > 6 || array_filter($questions, static fn ($q) => mb_strlen($q) > 80)) {
            throw new InvalidArgumentException('Enter up to six quick questions with up to 80 characters each.');
        }
        $key = self::text($post, 'api_key');
        if ($key !== '' && !preg_match('/^[!-~]{1,512}$/D', $key)) {
            throw new InvalidArgumentException('Enter a valid API key.');
        }
        Database::transaction(static function () use ($settings, $key, $post): void {
            // Serialize provider settings and key changes into one snapshot.
            AppSettings::set(self::PREFIX . 'configuration_lock', '1');
            if ($key === '' && empty($post['remove_key'])) {
                $stmt = Database::pdo()->query(
                    "SELECT setting_key, setting_value FROM settings WHERE setting_key IN
                     ('ai_support_provider', 'ai_support_base_url', 'ai_support_api_key') FOR UPDATE"
                );
                $current = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
                if (!empty($current[self::KEY]) && !self::sameProviderEndpoint(
                    $settings,
                    $current[self::PREFIX . 'provider'] ?? self::DEFAULTS['provider'],
                    $current[self::PREFIX . 'base_url'] ?? self::DEFAULTS['base_url']
                )) {
                    throw new InvalidArgumentException('Enter a replacement API key or remove the saved key when changing providers or URLs.');
                }
            }
            foreach ($settings as $field => $value) {
                AppSettings::set(self::PREFIX . $field, $value);
            }
            if ($key !== '' || !empty($post['remove_key'])) {
                if ($key !== '' && empty($post['remove_key'])) {
                    if (!self::externalEncryptionKeyAvailable()) {
                        throw new InvalidArgumentException('Configure a readable encryption key file outside the web root before saving an API key.');
                    }
                }
                AppSettings::set(self::KEY, empty($post['remove_key']) ? $key : '', true);
            }
        });
        AiSupportStore::purge();
    }

    public static function credential(array $settings): ?string
    {
        // Read provider identity and ciphertext together so a concurrent save cannot send a key to a different server.
        $rows = Database::pdo()->query(
            "SELECT setting_key, setting_value, is_encrypted FROM settings WHERE setting_key IN
             ('ai_support_provider', 'ai_support_base_url', 'ai_support_api_key')"
        )->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $key = $rows[self::KEY] ?? [];
        if (!self::sameProviderEndpoint(
            $settings,
            $rows[self::PREFIX . 'provider']['setting_value'] ?? self::DEFAULTS['provider'],
            $rows[self::PREFIX . 'base_url']['setting_value'] ?? self::DEFAULTS['base_url']
        )
            || (int) ($key['is_encrypted'] ?? 0) !== 1 || empty($key['setting_value']) || !self::externalEncryptionKeyAvailable()) {
            return null;
        }

        return SecretStore::decrypt((string) $key['setting_value']);
    }

    private static function sameProviderEndpoint(array $settings, string $storedProvider, string $storedBase): bool
    {
        if ($storedProvider !== $settings['provider']) {
            return false;
        }
        try {
            return AiSupportProvider::approvedBase($storedProvider, $storedBase)
                === AiSupportProvider::approvedBase($settings['provider'], $settings['base_url']);
        } catch (InvalidArgumentException $e) {
            return false;
        }
    }

    private static function externalEncryptionKeyAvailable(): bool
    {
        $path = InvoiceProductionSecurity::configuredMasterKeyPath();
        $resolved = $path !== '' ? realpath($path) : false;
        if ($resolved === false || !is_file($resolved) || !is_readable($resolved)
            || InvoiceProductionSecurity::isPathWithinDocumentRoot($path)
            || InvoiceProductionSecurity::isPathWithinDocumentRoot($resolved)) {
            return false;
        }
        $webRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));

        return $webRoot === false || !str_starts_with($resolved, rtrim($webRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }
}
