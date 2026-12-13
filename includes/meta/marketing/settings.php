<?php

declare(strict_types=1);

final class MetaMarketingSettings
{
    private const CONFIG_KEY = 'meta_marketing.configuration';
    private const TOKEN_KEY = 'meta_marketing.read_token';
    public const WINDOWS = ['1d_click', '7d_click', '1d_view', '1d_ev'];

    public static function ready(): bool
    {
        try {
            Database::pdo()->query('SELECT account_id FROM meta_marketing_sync_state LIMIT 0');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function config(): array
    {
        $saved = json_decode((string) AppSettings::get(self::CONFIG_KEY, ''), true);
        return (is_array($saved) ? $saved : []) + [
            'account_id' => null, 'portfolio_id' => null, 'page_id' => null, 'instagram_id' => null,
            'catalogue_id' => null, 'version' => null, 'enabled' => false, 'frequency_minutes' => 360,
            'history_days' => 30, 'refresh_days' => 7, 'attribution_windows' => [],
            'token_expiry_utc' => null, 'revision' => null,
        ];
    }

    public static function readToken(): ?string
    {
        $stmt = Database::pdo()->prepare('SELECT setting_value, is_encrypted FROM settings WHERE setting_key = ?');
        $stmt->execute([self::TOKEN_KEY]);
        $row = $stmt->fetch();
        if (!$row || ($row['setting_value'] ?? '') === '' || (int) $row['is_encrypted'] !== 1) {
            return null;
        }
        try {
            $token = SecretStore::decrypt((string) $row['setting_value']);
            return self::validToken($token) ? $token : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function validToken(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_.|~-]{20,2048}$/D', $token) === 1;
    }

    public static function liveReadsAllowed(): bool
    {
        return (App::config()['meta_marketing']['allow_live_reads'] ?? false) === true;
    }

    public static function validVersion(string $value): bool
    {
        return preg_match('/^v[1-9][0-9]{0,2}\.[0-9]{1,2}$/D', $value) === 1;
    }

    public static function id($value): ?string
    {
        return (is_string($value) || is_int($value)) && preg_match('/^[1-9][0-9]{0,24}$/D', (string) $value)
            ? (string) $value : null;
    }

    public static function accountId($value): ?string
    {
        return self::id(is_string($value) && str_starts_with($value, 'act_') ? substr($value, 4) : $value);
    }

    public static function expired(array $config): bool
    {
        $expiry = $config['token_expiry_utc'] ?? null;
        return is_string($expiry) && strtotime($expiry . ' UTC') <= time();
    }

    /** Shared with the worker. Admin requests do not wait for outbound requests. */
    public static function locked(callable $callback, ?callable $busy = null)
    {
        $pdo = Database::pdo();
        $name = 'meta-marketing:' . substr(hash('sha256', AppEnvironment::databaseName()), 0, 40);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) {
            if ($busy !== null) {
                return $busy();
            }
            throw new DomainException('Marketing synchronization is busy.');
        }
        try {
            AppSettings::resetCache();
            return $callback($pdo);
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$name]);
        }
    }

    public static function save(array $input): void
    {
        $configuration = [];
        foreach (['account_id', 'portfolio_id', 'page_id', 'instagram_id', 'catalogue_id'] as $field) {
            $raw = $input[$field] ?? '';
            $id = $field === 'account_id' ? self::accountId($raw) : self::id($raw);
            if (($raw !== '' || $field === 'account_id') && $id === null) {
                throw new InvalidArgumentException('Enter valid numeric Meta account and asset IDs.');
            }
            $configuration[$field] = $id;
        }
        $version = $input['version'] ?? null;
        if (!is_string($version) || !self::validVersion($version)) {
            throw new InvalidArgumentException('Enter a supported Graph version in vNN.N format.');
        }
        $configuration['version'] = $version;
        $configuration['enabled'] = ($input['enabled'] ?? '') === '1';
        foreach (['frequency_minutes' => [15, 1440, 360], 'history_days' => [1, 730, 30], 'refresh_days' => [1, 30, 7]] as $field => [$min, $max, $default]) {
            $value = filter_var($input[$field] ?? $default, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            if ($value === false) {
                throw new InvalidArgumentException('Select synchronization timing values within the supported ranges.');
            }
            $configuration[$field] = $value;
        }
        if ($configuration['refresh_days'] > $configuration['history_days']) {
            throw new InvalidArgumentException('The refresh window must fit within the history window.');
        }
        $windows = $input['attribution_windows'] ?? [];
        if (!is_array($windows) || count($windows) > count(self::WINDOWS)) {
            throw new InvalidArgumentException('Select supported attribution windows.');
        }
        foreach ($windows as $window) {
            if (!in_array($window, self::WINDOWS, true)) {
                throw new InvalidArgumentException('Select supported attribution windows.');
            }
        }
        $configuration['attribution_windows'] = array_values(array_intersect(self::WINDOWS, $windows));
        $expiry = $input['token_expiry_utc'] ?? '';
        $date = is_string($expiry) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $expiry, new DateTimeZone('UTC')) : false;
        if ($expiry !== '' && (!$date || $date->format('Y-m-d\TH:i') !== $expiry)) {
            throw new InvalidArgumentException('Enter a valid UTC token expiry or leave it blank.');
        }
        $configuration['token_expiry_utc'] = $date ? $date->format('Y-m-d H:i:s') : null;
        $token = $input['read_token'] ?? '';
        if (!is_string($token) || ($token !== '' && !self::validToken($token))) {
            throw new InvalidArgumentException('Enter a valid read-only token or leave the field blank.');
        }

        self::locked(static function () use ($configuration, $token): void {
            $old = self::config();
            $account = $configuration['account_id'];
            $changedAccount = $old['account_id'] !== $account;
            if ($configuration['enabled'] && $token === '' && ($changedAccount || self::readToken() === null)) {
                throw new InvalidArgumentException('Save a read-only token for this account before enabling synchronization.');
            }
            $configuration['revision'] = bin2hex(random_bytes(16));
            Database::transaction(static function (PDO $pdo) use ($configuration, $account, $changedAccount, $token): void {
                if ($changedAccount || $token !== '') {
                    AppSettings::set(self::TOKEN_KEY, $token === '' ? null : $token, $token !== '');
                }
                AppSettings::set(self::CONFIG_KEY, json_encode($configuration, JSON_THROW_ON_ERROR));
                $pdo->prepare('INSERT INTO meta_marketing_accounts (account_id) VALUES (?) ON DUPLICATE KEY UPDATE account_id = account_id')
                    ->execute([$account]);
                $pdo->prepare("INSERT INTO meta_marketing_sync_state (account_id, revision) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE revision = VALUES(revision), requested = NULL, checkpoint = NULL,
                    status = 'idle', due_at = NULL, retry_at = NULL, retry_count = 0")
                    ->execute([$account, $configuration['revision']]);
            });
            AuditLog::write('meta.marketing.configured', 'meta_marketing_accounts', $account, [
                'token_replaced' => $token !== '', 'account_changed' => $changedAccount, 'enabled' => $configuration['enabled'],
            ]);
        });
    }

    public static function removeToken(): void
    {
        self::locked(static function (PDO $pdo): void {
            $config = self::config();
            if ($config['account_id'] === null) {
                return;
            }
            $config['enabled'] = false;
            $config['token_expiry_utc'] = null;
            $config['revision'] = bin2hex(random_bytes(16));
            Database::transaction(static function (PDO $pdo) use ($config): void {
                AppSettings::set(self::TOKEN_KEY, null);
                AppSettings::set(self::CONFIG_KEY, json_encode($config, JSON_THROW_ON_ERROR));
                $pdo->prepare("UPDATE meta_marketing_sync_state SET revision = ?, status = 'idle', requested = NULL,
                    checkpoint = NULL, due_at = NULL, retry_at = NULL, retry_count = 0 WHERE account_id = ?")
                    ->execute([$config['revision'], $config['account_id']]);
            });
            AuditLog::write('meta.marketing.token_removed', 'meta_marketing_accounts', $config['account_id']);
        });
    }

    public static function queue(string $kind): void
    {
        self::locked(static function (PDO $pdo) use ($kind): void {
            $config = self::config();
            if ($config['account_id'] === null || self::readToken() === null || self::expired($config)) {
                throw new InvalidArgumentException('Configure a current read-only token and ad account first.');
            }
            if ($kind === 'sync' && !$config['enabled']) {
                throw new InvalidArgumentException('Enable synchronization before requesting it.');
            }
            if (!in_array($kind, ['verify', 'sync'], true)) {
                throw new InvalidArgumentException('Unknown Marketing API request.');
            }
            $pdo->prepare("UPDATE meta_marketing_sync_state
                SET requested = CASE WHEN requested = 'sync' THEN 'sync' ELSE ? END,
                    status = CASE WHEN checkpoint IS NULL AND retry_at IS NULL THEN 'queued' ELSE status END
                WHERE account_id = ? AND (checkpoint IS NULL OR (? = 'sync' AND JSON_UNQUOTE(JSON_EXTRACT(checkpoint,'$.kind')) <> 'sync'))")
                ->execute([$kind, $config['account_id'], $kind]);
            AuditLog::write('meta.marketing.requested', 'meta_marketing_accounts', $config['account_id'], ['job' => $kind]);
        });
    }
}
