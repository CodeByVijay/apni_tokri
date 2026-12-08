<?php

declare(strict_types=1);

final class AiSupportStore
{
    private static function network(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $address = filter_var($ip, FILTER_VALIDATE_IP) ? inet_pton($ip) : false;
        if ($address !== false && strlen($address) === 16) {
            $address = substr($address, 0, 8);
        }

        return hash_hmac('sha256', $address === false ? 'unknown' : $address, session_save_path() . APNI_TOKRI_ROOT);
    }

    public static function takeRateLimit(string $channel = 'chat', array $settings = []): bool
    {
        $window = intdiv(time(), 60);
        $expires = date('Y-m-d H:i:s', ($window + 2) * 60);
        $suffix = ':' . $channel . ':' . $window;
        $network = self::network() . $suffix;
        $session = hash('sha256', Csrf::token()) . $suffix;
        $customer = $channel === 'admin' ? null : CustomerAuth::id();
        $account = $customer === null ? null : hash('sha256', 'ai-account:' . $customer) . $suffix;
        $sessionLimit = $channel === 'chat' ? (int) ($settings['session_rate'] ?? 8) : 20;
        $accountLimit = $channel === 'chat' ? (int) ($settings['account_rate'] ?? 12) : 30;
        $networkLimit = (int) ($settings['network_rate'] ?? 30);
        $global = $channel === 'chat' ? (int) ($settings['global_chat_rate'] ?? 240) : null;

        return Database::transaction(static function () use ($network, $session, $account, $expires, $sessionLimit, $accountLimit, $networkLimit, $global, $window): bool {
            // Always acquire shared counters in the same order.
            return self::take('ip', $network, $networkLimit, $expires)
                && ($account === null || self::take('account', $account, $accountLimit, $expires))
                && self::take('session', $session, $sessionLimit, $expires)
                && ($global === null || self::take('chat_global', (string) $window, $global, $expires));
        });
    }

    public static function guestIncidentAllowed(): bool
    {
        $window = intdiv(time(), 900);

        return self::take('guest_abuse', self::network() . ':' . $window, 8, date('Y-m-d H:i:s', ($window + 2) * 900));
    }

    public static function claimCartRequest(string $subject, string $nonce): bool
    {
        return self::take('cart_nonce', hash('sha256', $subject . ':' . $nonce), 1, date('Y-m-d H:i:s', time() + 900));
    }

    public static function providerSlot(int $timeout): ?string
    {
        $db = Database::pdo();
        $enabled = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'ai_support_enabled'")->fetchColumn();
        if ($enabled !== '1') {
            return null;
        }
        $check = $db->prepare("SELECT used FROM ai_support_limits WHERE scope = 'api_failure' AND bucket = ?");
        $check->execute([(string) intdiv(time(), 60)]);
        if ((int) $check->fetchColumn() >= 3) {
            return null;
        }

        $token = bin2hex(random_bytes(16));
        $claim = $db->prepare(
            'UPDATE ai_support_provider_slots SET token = ?, expires_at = TIMESTAMPADD(SECOND, ?, NOW())
             WHERE expires_at IS NULL OR expires_at <= NOW() ORDER BY slot LIMIT 1'
        );
        $claim->execute([$token, $timeout + 15]);

        return $claim->rowCount() === 1 ? $token : null;
    }

    public static function recordProviderFailure(): void
    {
        $window = intdiv(time(), 60);
        self::take('api_failure', (string) $window, 3, date('Y-m-d H:i:s', ($window + 2) * 60));
    }

    public static function closeProviderSlot(string $token, bool $failed): void
    {
        Database::pdo()->prepare('UPDATE ai_support_provider_slots SET token = NULL, expires_at = NULL WHERE token = ?')
            ->execute([$token]);
        if ($failed) {
            self::recordProviderFailure();
        }
    }

    public static function reserveApi(string $date, int $limit, int $tokenLimit = 0, int $estimate = 0): bool
    {
        // Keep quota independent of log retention and manual deletion.
        $expires = DeliveryConfig::now()->modify('+3 days')->format('Y-m-d') . ' 00:00:00';
        if ($estimate > $tokenLimit) {
            return false;
        }
        try {
            Database::transaction(static function () use ($date, $limit, $tokenLimit, $estimate, $expires): void {
                if (!self::take('api', $date, $limit, $expires)
                    || ($estimate > 0 && !self::take('api_tokens', $date, $tokenLimit, $expires, $estimate))) {
                    throw new OverflowException('AI daily quota reached.');
                }
            });

            return true;
        } catch (OverflowException $e) {
            return false;
        }
    }

    public static function settleTokens(string $date, int $reserved, int $actual): void
    {
        $db = Database::pdo();
        if ($actual > $reserved) {
            $db->prepare("UPDATE ai_support_limits SET used = used + ? WHERE scope = 'api_tokens' AND bucket = ?")
                ->execute([$actual - $reserved, $date]);
        } elseif ($reserved > $actual) {
            $db->prepare("UPDATE ai_support_limits SET used = GREATEST(used - CAST(? AS SIGNED), 0) WHERE scope = 'api_tokens' AND bucket = ?")
                ->execute([$reserved - $actual, $date]);
        }
    }

    private static function take(string $scope, string $bucket, int $limit, string $expires, int $units = 1): bool
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO ai_support_limits (scope, bucket, used, expires_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE used = IF(used + ? <= ?, used + ?, used)'
        );
        $stmt->execute([$scope, $bucket, $units, $expires, $units, $limit, $units]);

        return $stmt->rowCount() > 0;
    }

    public static function record(string $conversation, string $date, string $question, array $result, int $elapsed, bool $storeConversation): void
    {
        $failed = !empty($result['provider_failed']) || $result['error'];
        $calls = (int) ($result['api_calls'] ?? (int) !empty($result['attempted']));
        if (!empty($result['attempted'])) {
            Database::pdo()->prepare(
                'INSERT INTO ai_support_usage
                 (usage_date, requests, failures, input_tokens, output_tokens, cache_read_tokens, cache_write_tokens)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE requests = requests + VALUES(requests), failures = failures + VALUES(failures),
                 input_tokens = input_tokens + VALUES(input_tokens), output_tokens = output_tokens + VALUES(output_tokens),
                 cache_read_tokens = cache_read_tokens + VALUES(cache_read_tokens),
                 cache_write_tokens = cache_write_tokens + VALUES(cache_write_tokens)'
            )->execute([
                $date, $calls, (int) $failed, max(0, $result['input'] ?? 0), max(0, $result['output'] ?? 0),
                max(0, $result['cache_read'] ?? 0), max(0, $result['cache_write'] ?? 0),
            ]);
        }
        if (!$storeConversation) {
            return;
        }
        Database::transaction(static function () use ($conversation, $date, $question, $result, $elapsed, $failed, $calls): void {
            // A retention change must also apply to requests already waiting on a provider.
            $db = Database::pdo();
            if (self::lockRetention($db) === 0) {
                return;
            }
            $active = $db->prepare('SELECT 1 FROM ai_support_memory WHERE conversation = ? LOCK IN SHARE MODE');
            $active->execute([$conversation]);
            if (!$active->fetchColumn()) {
                return;
            }
            $answer = $result['answer'];
            $db->prepare(
                'INSERT INTO ai_support_turns
                 (conversation, usage_date, question, answer, model, status, api_request, input_tokens, output_tokens,
                  cache_read_tokens, cache_write_tokens, elapsed_ms) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $conversation, $date,
                self::containsPrivateData($question) ? '[Redacted]' : $question,
                self::containsPrivateData($answer) ? '[Redacted]' : self::transcriptText($answer),
                $result['model'] ?? '', $failed ? 'failed' : 'success', $calls,
                max(0, $result['input'] ?? 0), max(0, $result['output'] ?? 0),
                max(0, $result['cache_read'] ?? 0), max(0, $result['cache_write'] ?? 0), $elapsed,
            ]);
        });
    }

    public static function containsPrivateData(string $text): bool
    {
        return (bool) preg_match(
            '~[\w.+-]+@[\w.-]+\.[a-z]{2,}|(?:\d[ .()-]*){8,}|\b(?:password|passcode|otp|cvv|upi\s+pin|api[ _-]*key|authorization|bearer|secret)\b|\b(?:sk|pk)[_-][\w-]{12,}|\b(?:my|mera|meri)\s+(?:name|address|number|phone|email)\b~iu',
            $text
        );
    }

    public static function transcriptText(string $text): string
    {
        // Screen free text independently of the intent classifier before persisting it.
        $screened = preg_replace('/(?:[^\P{Cc}\r\n\t]|\p{Cf})/u', '', $text) ?? '';
        if (preg_match("~^(?:(?:(?:how (?:do|can) i|can you|please) )?(?:reset|change|recover|send|resend|request|get) (?:my |(?:a|the) (?:new )?)?(?:password|otp|passcode)|i (?:did not|didn['’]t) (?:get|receive) (?:my |the )?otp)[.!?]*$~iuD", $screened)) {
            return $text;
        }
        $patterns = [
            '~[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)*~u',
            '~(?<!\p{N})\+?(?:\p{Nd}[ .()\-]*){7,}\p{Nd}(?!\p{N})~u',
            '~\b(?:sk|pk|rk|ghp|gho|github_pat|xox[baprs])[_-][\w-]{8,}|\b(?:AIza[\w-]{30,}|AKIA[A-Z0-9]{16}|eyJ[\w-]+\.[\w-]+\.[\w-]+)\b~u',
            '~\b(?:order|ticket|transaction|account)\s*(?:number|id|no\.?|#)\s*[:#=-]?\s*(?=[\w-]*\d)[\w-]+~iu',
            '~\b(?:my|mera|meri)\s+(?:name|address|number|phone|email)\s*(?:is\b|hai\b|[:=])?[^\r\n;!?]*~iu',
        ];
        $redacted = preg_replace($patterns, '[Redacted]', $screened) ?? '[Redacted]';
        // Mask ambiguous secret-bearing clauses in full, including phrases and unlabeled codes.
        if (preg_match('~^[\s\p{Nd}./()+\-]+$~uD', $redacted) && preg_match('/\p{Nd}/u', $redacted)) {
            return '[Redacted]';
        }
        if (preg_match('~\b(?:card\s*(?:number|no\.?|details?|expiry|expiration)|(?:security|verification|login|one[ -]time)\s+(?:code|token|pin)'
            . '|(?:client|api)[ _-]*secret|(?:access|refresh)[ _-]*token|private[ _-]*key|passphrase|passwd|pwd|cvc|upi\s*(?:id|pin))\b'
            . '|\b(?:pin|code)\s*(?:(?:is|hai)\s+|[:=]\s*)?\p{Nd}{3,8}\b'
            . '|\b(?:exp(?:iry|iration)?|valid\s+(?:thru|through))\s*(?:is\s+|[:=]\s*)?\p{Nd}{1,2}[/\-]\p{Nd}{2,4}'
            . '|पासवर्ड|ओटीपी|सीवीवी|पिन\s*[:=]~iu', $redacted)
            || self::containsPrivateData($redacted)) {
            return '[Redacted]';
        }

        return $redacted === $screened ? $text : $redacted;
    }

    public static function purge(bool $batch = false): void
    {
        $db = Database::pdo();
        // Keep this day's quotas even when conversation storage is disabled.
        $db->exec('DELETE FROM ai_support_limits WHERE expires_at < NOW()' . ($batch ? ' LIMIT 500' : ''));
        $db->exec('DELETE FROM ai_support_usage WHERE usage_date < CURRENT_DATE - INTERVAL 90 DAY');
        // Older code and disabled migrations can still run the legacy retention cleanup.
        $ready = AiSupportSettings::ready();
        if ($ready) {
            $limit = $batch ? ' LIMIT 500' : '';
            $db->exec('DELETE FROM ai_support_abuse_events WHERE created_at < NOW() - INTERVAL 30 DAY' . $limit);
            $db->exec('DELETE FROM ai_support_restrictions
                       WHERE last_incident_at < NOW() - INTERVAL 1 DAY AND (blocked_until IS NULL OR blocked_until <= NOW())' . $limit);
        }
        Database::transaction(static function () use ($db, $batch, $ready): void {
            $retention = self::lockRetention($db);
            $limit = $batch ? ' LIMIT 500' : '';
            if ($retention === 0) {
                $db->exec('DELETE FROM ai_support_memory' . $limit);
                $db->exec('DELETE FROM ai_support_turns' . $limit);
            } else {
                $db->prepare('DELETE FROM ai_support_memory WHERE updated_at < ?' . $limit)->execute([self::cutoff($retention)]);
                $db->prepare('DELETE FROM ai_support_turns WHERE created_at < ?' . $limit)->execute([self::cutoff($retention)]);
                if ($ready) {
                    $db->prepare('DELETE FROM ai_support_transcript WHERE asked_at < ?' . $limit)
                        ->execute([time() - $retention * 86400]);
                }
            }
        });
    }

    public static function lockRetention(PDO $db): int
    {
        $value = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'ai_support_retention' LOCK IN SHARE MODE")->fetchColumn();

        return (int) ($value === false ? AiSupportSettings::DEFAULT_RETENTION : $value);
    }

    public static function cutoff(int $retention): string
    {
        return date('Y-m-d H:i:s', time() - $retention * 86400);
    }

    public static function saveKnowledge(array $post): void
    {
        $fields = [];
        foreach (['question' => 300, 'answer' => 2500, 'category' => 100, 'keywords' => 500] as $key => $limit) {
            $text = AiSupportSettings::text($post, $key);
            if (mb_strlen($text) > $limit || ($text === '' && in_array($key, ['question', 'answer'], true))) {
                throw new InvalidArgumentException('Enter a question and answer within the displayed limits.');
            }
            $fields[] = $text;
        }
        $fields[] = isset($post['active']) ? 1 : 0;
        $id = max(0, (int) AiSupportSettings::text($post, 'id'));
        $db = Database::pdo();
        if ($id > 0) {
            $db->prepare('UPDATE ai_support_knowledge SET question = ?, answer = ?, category = ?, keywords = ?, is_active = ? WHERE id = ?')
                ->execute([...$fields, $id]);
        } else {
            $db->prepare('INSERT INTO ai_support_knowledge (question, answer, category, keywords, is_active) VALUES (?, ?, ?, ?, ?)')
                ->execute($fields);
        }
    }
}
