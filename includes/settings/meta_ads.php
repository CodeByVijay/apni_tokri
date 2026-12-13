<?php

declare(strict_types=1);

final class MetaAdsSettings
{
    public const WEBSITE = 'website';
    public const PARTNER = 'partner';
    public const WEBSITE_DATASET_ID = '1681995776719108';
    public const KEY_TRACKING_MODE = 'meta.tracking_mode';
    public const KEY_PIXEL_ENABLED = 'meta.pixel_enabled';
    public const KEY_PIXEL_ID = 'meta.pixel_id';
    public const KEY_CAPI_ENABLED = 'meta.capi_enabled';
    public const KEY_DATASET_ID = 'meta.dataset_id';
    public const KEY_TEST_EVENT_CODE = 'meta.test_event_code';
    public const KEY_CAPI_ACCESS_TOKEN = 'meta.capi_access_token';

    public const TOKEN_STATE_NOT_SET = 'not_set';
    public const TOKEN_STATE_CONFIGURED = 'configured';
    public const TOKEN_STATE_UNREADABLE = 'unreadable';

    /** @var array<string, string> */
    public const SECTIONS = [
        'overview' => 'Overview',
        'pixel' => 'Pixel settings',
        'capi' => 'Conversions API',
        'status' => 'Connection & status',
    ];

    public static function normalizeSection(?string $section): string
    {
        $section = strtolower(trim((string) $section));

        return isset(self::SECTIONS[$section]) ? $section : 'overview';
    }

    public static function sectionUrl(string $section): string
    {
        $section = self::normalizeSection($section);

        return url_base() . '/admin/meta/index.php?section=' . rawurlencode($section);
    }

    public static function pixelEnabled(): bool
    {
        return AppSettings::get(self::KEY_PIXEL_ENABLED, '0') === '1';
    }

    /** Normalized numeric Meta Pixel ID, or null when unset/invalid. */
    public static function pixelId(): ?string
    {
        return self::normalizeNumericId(AppSettings::get(self::KEY_PIXEL_ID, ''));
    }

    public static function pixelConfigured(): bool
    {
        return self::pixelId() !== null;
    }

    public static function capiEnabled(): bool
    {
        return AppSettings::get(self::KEY_CAPI_ENABLED, '0') === '1';
    }

    /** Explicitly configured dataset ID, or null. */
    public static function datasetId(): ?string
    {
        return self::normalizeNumericId(AppSettings::get(self::KEY_DATASET_ID, ''));
    }

    /** Dataset used by the Conversions API; Meta datasets share the Pixel ID when not overridden. */
    public static function effectiveDatasetId(): ?string
    {
        return self::datasetId() ?? self::pixelId();
    }

    public static function testEventCode(): ?string
    {
        return self::normalizeTestEventCode(
            trim((string) (AppSettings::get(self::KEY_TEST_EVENT_CODE, '') ?? ''))
        );
    }

    public static function mode(): string
    {
        return AppSettings::get(self::KEY_TRACKING_MODE, 'disabled') ?? 'disabled';
    }

    public static function environment(): ?string
    {
        if (AppEnvironment::isProduction()) {
            return AppEnvironment::databaseRoleIsProduction() ? 'production' : null;
        }
        return match (AppEnvironment::env()) {
            'staging' => AppEnvironment::databaseRoleIsProduction() ? null : 'staging',
            'testing', 'test' => AppEnvironment::databaseRoleIsProduction() ? null : 'testing',
            default => null,
        };
    }

    /** Deployment-owned destination pins are independent of a copied database. */
    public static function destinationAllowed(string $mode, ?string $dataset, ?string $testCode): bool
    {
        $environment = self::environment();
        $pins = (array) (App::config()['meta_tracking'] ?? []);
        $production = self::normalizeNumericId((string) ($pins['production_dataset_id'] ?? ''));
        $test = self::normalizeNumericId((string) ($pins['test_dataset_id'] ?? ''));
        if ($dataset === null || $dataset === MetaPartnerEvents::DATASET_ID
            || $production !== self::WEBSITE_DATASET_ID || $production === $test) {
            return false;
        }
        if ($mode === 'production') {
            return $environment === 'production' && $dataset === $production && $testCode === null;
        }
        return $mode === 'test' && in_array($environment, ['staging', 'testing'], true)
            && $dataset === $test && $testCode !== null;
    }

    public static function pixelReady(): bool
    {
        $mode = self::mode();
        if (!self::pixelEnabled()) {
            return false;
        }
        if ($mode === 'production') {
            $id = self::pixelId();
            return self::destinationAllowed('production', $id, self::testEventCode())
                && (!self::capiEnabled() || self::effectiveDatasetId() === $id);
        }
        if ($mode === 'test') {
            $dataset = self::effectiveDatasetId();
            return self::destinationAllowed('test', $dataset, self::testEventCode());
        }
        return false;
    }

    /** Dataset ID used by browser Pixel; uses test dataset in test mode, production pixelId in production. */
    public static function browserPixelId(): ?string
    {
        if (!self::pixelReady()) {
            return null;
        }
        return self::mode() === 'test' ? self::effectiveDatasetId() : self::pixelId();
    }

    public static function capiDestinationReady(): bool
    {
        $dataset = self::effectiveDatasetId();
        return self::capiEnabled()
            && self::destinationAllowed(self::mode(), $dataset, self::testEventCode())
            && (self::mode() === 'test' || !self::pixelEnabled() || self::pixelId() === $dataset);
    }

    public static function capiReady(): bool
    {
        return self::capiDestinationReady() && self::hasAccessToken();
    }

    private static function credentialKey(string $channel): string
    {
        return match ($channel) {
            self::WEBSITE => self::KEY_CAPI_ACCESS_TOKEN,
            self::PARTNER => 'meta.partner.capi_access_token',
        };
    }

    public static function credential(string $channel = self::WEBSITE): array
    {
        if (!Install::isSchemaReady()) {
            return ['state' => self::TOKEN_STATE_NOT_SET, 'value' => null];
        }
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                'SELECT setting_value, is_encrypted FROM settings WHERE setting_key = ? LIMIT 1'
            );
            $stmt->execute([self::credentialKey($channel)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || ($row['setting_value'] ?? '') === '') {
                return ['state' => self::TOKEN_STATE_NOT_SET, 'value' => null];
            }
            if ((int) $row['is_encrypted'] === 1) {
                $value = SecretStore::decrypt((string) $row['setting_value']);
                if (self::accessTokenLooksValid($value)) {
                    return ['state' => self::TOKEN_STATE_CONFIGURED, 'value' => $value];
                }
            }
        } catch (Throwable $e) {
            error_log('Meta tracking credential could not be read.');
        }
        return ['state' => self::TOKEN_STATE_UNREADABLE, 'value' => null];
    }

    public static function accessTokenState(string $channel = self::WEBSITE): string
    {
        return self::credential($channel)['state'];
    }

    public static function hasAccessToken(): bool
    {
        return self::accessTokenState() === self::TOKEN_STATE_CONFIGURED;
    }

    /** @return array{tracking_mode: string, pixel_enabled: bool, pixel_id: string, capi_enabled: bool, dataset_id: string, test_event_code: string, token_state: string} */
    public static function adminFormState(): array
    {
        return [
            'tracking_mode' => self::mode(),
            'pixel_enabled' => self::pixelEnabled(),
            'pixel_id' => trim((string) (AppSettings::get(self::KEY_PIXEL_ID, '') ?? '')),
            'capi_enabled' => self::capiEnabled(),
            'dataset_id' => trim((string) (AppSettings::get(self::KEY_DATASET_ID, '') ?? '')),
            'test_event_code' => trim((string) (AppSettings::get(self::KEY_TEST_EVENT_CODE, '') ?? '')),
            'token_state' => self::accessTokenState(),
        ];
    }

    /** @return array<string, bool|string|null> */
    public static function statusSummary(): array
    {
        $tokenState = self::accessTokenState();
        $datasetId = self::effectiveDatasetId();

        return [
            'tracking_mode' => self::mode(),
            'pixel_enabled' => self::pixelEnabled(),
            'pixel_configured' => self::pixelConfigured(),
            'pixel_ready' => self::pixelReady(),
            'capi_enabled' => self::capiEnabled(),
            'capi_configured' => $datasetId !== null && $tokenState === self::TOKEN_STATE_CONFIGURED,
            'capi_ready' => self::capiReady(),
            'token_state' => $tokenState,
            'effective_dataset_id' => $datasetId,
            'test_event_code' => self::testEventCode(),
            'environment' => AppEnvironment::env(),
        ];
    }

    public static function partnerFormState(): array
    {
        $settings = MetaPartnerEvents::configuration(Database::pdo());
        return [
            'tracking_mode' => $settings[self::KEY_TRACKING_MODE] ?? 'disabled',
            'pixel_enabled' => ($settings[self::KEY_PIXEL_ENABLED] ?? '') === '1',
            'pixel_id' => MetaPartnerEvents::DATASET_ID,
            'capi_enabled' => ($settings[self::KEY_CAPI_ENABLED] ?? '') === '1',
            'dataset_id' => MetaPartnerEvents::DATASET_ID,
            'test_event_code' => $settings[self::KEY_TEST_EVENT_CODE] ?? '',
            'token_state' => self::accessTokenState(self::PARTNER),
        ];
    }

    public static function saveChannel(string $channel, array $post): array
    {
        $partner = $channel === self::PARTNER;
        if ($partner && !MetaCapi::partnerTableReady()) {
            return ['ok' => false, 'message' => 'Apply the Partner Hub tracking migration before saving settings.'];
        }
        $fields = ['tracking_mode', 'pixel_enabled', 'pixel_id', 'capi_enabled', 'dataset_id', 'test_event_code', 'capi_access_token'];
        if (self::unexpectedFields($post, array_merge($fields, ['channel'])) !== []
            || array_filter($post, static fn($value) => !is_string($value))) {
            return ['ok' => false, 'message' => 'Invalid form values.'];
        }
        $mode = $post['tracking_mode'] ?? '';
        if (!in_array($mode, ['disabled', 'test', 'production'], true)) {
            return ['ok' => false, 'message' => 'Choose a valid tracking mode.'];
        }
        $pixelEnabled = ($post['pixel_enabled'] ?? '') === '1';
        $capiEnabled = ($post['capi_enabled'] ?? '') === '1';
        $id = $partner ? MetaPartnerEvents::DATASET_ID : self::WEBSITE_DATASET_ID;
        $pixel = trim($post['pixel_id'] ?? '');
        $dataset = trim($post['dataset_id'] ?? '') ?: $id;
        $codeRaw = trim($post['test_event_code'] ?? '');
        $code = self::normalizeTestEventCode($codeRaw);
        $token = trim($post['capi_access_token'] ?? '');
        $errors = [];
        if ($pixel !== $id) {
            $errors['pixel_id'] = 'Use the Pixel ID assigned to this portal.';
        }
        if ((!$partner && $mode === 'test') ? !self::destinationAllowed('test', $dataset, $code) : $dataset !== $id) {
            $errors['dataset_id'] = 'Use the dataset assigned to this portal and environment.';
        }
        if (($mode === 'production' && $codeRaw !== '') || ($codeRaw !== '' && $code === null)
            || ($mode === 'test' && $code === null)) {
            $errors['test_event_code'] = 'Enter a valid test code in test mode. Keep this field empty in production mode.';
        }
        if (!$partner && $mode === 'production' && ($pixelEnabled || $capiEnabled)
            && !self::destinationAllowed($mode, $dataset, $code)) {
            $errors['dataset_id'] = 'The Website production destination must be pinned in the production deployment.';
        }
        if ($partner && $mode === 'production' && ($pixelEnabled || $capiEnabled) && self::environment() !== 'production') {
            $errors['dataset_id'] = 'Partner Hub visitor tracking requires the production deployment.';
        }
        if (($token !== '' && !self::accessTokenLooksValid($token)) ||
            ($capiEnabled && $mode !== 'disabled' && $token === '' && self::accessTokenState($channel) !== self::TOKEN_STATE_CONFIGURED)) {
            $errors['capi_access_token'] = 'Enter a valid Conversions API token for this portal.';
        }
        if ($errors !== []) {
            return ['ok' => false, 'message' => 'Fix the highlighted fields.', 'errors' => $errors];
        }

        $values = [
            self::KEY_TRACKING_MODE => $mode,
            self::KEY_PIXEL_ENABLED => $pixelEnabled ? '1' : '0',
            self::KEY_CAPI_ENABLED => $capiEnabled ? '1' : '0',
            self::KEY_TEST_EVENT_CODE => $code ?? '',
        ];
        if (!$partner) {
            $values += [self::KEY_PIXEL_ID => $pixel, self::KEY_DATASET_ID => $dataset];
        }
        $changed = array_map(static fn(string $key): string => $partner ? 'partner_settings.' . $key : $key, array_keys($values));
        $tokenKey = self::credentialKey($channel);
        Database::transaction(static function (PDO $pdo) use ($partner, $channel, $values, $token, $tokenKey): void {
            if ($partner) {
                $stmt = $pdo->prepare('INSERT INTO partner_settings (setting_key, setting_value) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
                foreach ($values as $key => $value) {
                    $stmt->execute([$key, $value]);
                }
            } else {
                foreach ($values as $key => $value) {
                    AppSettings::set($key, $value);
                }
            }
            if ($token !== '') {
                AppSettings::set($tokenKey, $token, true);
                AppSettings::set(self::connectionTestKey($channel), null);
            }
        });
        if ($token !== '') {
            $changed[] = $tokenKey;
        }
        return ['ok' => true, 'message' => 'Tracking settings saved.', 'changed' => $changed];
    }

    public static function connectionTestKey(string $channel): string
    {
        return 'meta.connection_test.' . $channel;
    }

    public static function removeChannelToken(string $channel, array $post): array
    {
        if (self::unexpectedFields($post, ['channel', 'confirm_clear']) !== [] || ($post['confirm_clear'] ?? null) !== '1') {
            return ['ok' => false, 'message' => 'Token removal was not confirmed.'];
        }
        $partner = $channel === self::PARTNER;
        if ($partner && !MetaCapi::partnerTableReady()) {
            return ['ok' => false, 'message' => 'Partner Hub tracking is unavailable.'];
        }
        $key = self::credentialKey($channel);
        Database::transaction(static function (PDO $pdo) use ($channel, $key, $partner): void {
            if ($partner) {
                $pdo->exec("UPDATE partner_settings SET setting_value = '0' WHERE setting_key = 'meta.capi_enabled'");
            } else {
                AppSettings::set(self::KEY_CAPI_ENABLED, '0');
            }
            AppSettings::set($key, null);
            AppSettings::set(self::connectionTestKey($channel), null);
        });
        return ['ok' => true, 'message' => 'Access token removed and Conversions API disabled.', 'changed' => [$key]];
    }

    public static function testConnection(string $channel, array $post): array
    {
        $partner = $channel === self::PARTNER;
        if (self::unexpectedFields($post, ['channel', 'connection_test_code']) !== []
            || !is_string($post['connection_test_code'] ?? null)) {
            return ['ok' => false, 'message' => 'Invalid test request.'];
        }
        $settings = $partner ? self::partnerFormState() : self::adminFormState();
        $requested = trim($post['connection_test_code']);
        $code = self::normalizeTestEventCode($requested !== '' ? $requested : $settings['test_event_code']);
        if ($code === null) {
            return ['ok' => false, 'message' => 'Enter the Test Event Code from the channel’s dataset in Meta Events Manager.'];
        }
        $dataset = $partner ? MetaPartnerEvents::DATASET_ID : self::WEBSITE_DATASET_ID;
        $channelMode = $settings['tracking_mode'] ?? 'disabled';
        if ($partner) {
            $allowed = ($channelMode === 'test' && in_array(self::environment(), ['staging', 'testing', null], true))
                || (self::environment() === 'production' && in_array($channelMode, ['test', 'production'], true));
        } elseif (self::environment() !== 'production') {
            $dataset = self::effectiveDatasetId();
            $allowed = $channelMode === 'test' && self::destinationAllowed('test', $dataset, $code);
        } else {
            $allowed = self::environment() === 'production' && self::destinationAllowed('production', $dataset, null);
        }
        $token = $allowed ? self::credential($channel)['value'] : null;
        if ($token === null) {
            return ['ok' => false, 'message' => 'Testing requires an approved destination and a saved token for this portal.'];
        }
        $event = [
            'event_name' => 'VeggieTokriConnectionTest',
            'event_time' => time(),
            'event_id' => 'vt-test-' . bin2hex(random_bytes(16)),
            'action_source' => 'system_generated',
            'user_data' => ['em' => [hash('sha256', 'meta-test@example.invalid')]],
        ];
        [$accepted, , $error] = MetaCapi::sendEvent($dataset, $token, $code, $event);
        AppSettings::set(self::connectionTestKey($channel), json_encode([
            'dataset' => $dataset, 'at' => date('c'), 'accepted' => $accepted, 'error' => $error,
        ], JSON_THROW_ON_ERROR));
        return ['ok' => $accepted, 'message' => $accepted
            ? 'Meta accepted the synthetic connection test. Check Test Events for this dataset.' : $error];
    }

    /**
     * @param array<string, mixed> $post
     * @return array{ok: bool, message?: string, errors?: array<string, string>, changed?: list<string>}
     */
    public static function savePixelFromPost(array $post): array
    {
        if (!Install::isSchemaReady()) {
            return ['ok' => false, 'message' => AdminPersistence::unavailableMessage()];
        }
        $unexpected = self::unexpectedFields($post, ['pixel_enabled', 'pixel_id']);
        if ($unexpected !== []) {
            return ['ok' => false, 'message' => 'Unexpected form fields.'];
        }

        foreach ($post as $value) {
            if (!is_string($value)) {
                return ['ok' => false, 'message' => 'Invalid form values.'];
            }
        }
        $enabled = ($post['pixel_enabled'] ?? '') === '1';
        $idRaw = trim((string) ($post['pixel_id'] ?? ''));
        $id = self::normalizeNumericId($idRaw);

        $errors = [];
        if ($idRaw !== '' && $id === null) {
            $errors['pixel_id'] = 'Meta Pixel ID must be 5–25 digits (numbers only).';
        }
        if ($enabled && $id === null) {
            $errors['pixel_id'] = $errors['pixel_id']
                ?? 'Enter a valid Meta Pixel ID to enable the pixel.';
        }
        if ($enabled && (self::mode() !== 'production'
            || !self::destinationAllowed('production', $id, self::testEventCode())
            || (self::capiEnabled() && self::datasetId() !== null && self::datasetId() !== $id))) {
            $errors['pixel_id'] ??= 'Select production mode first and use the approved production Dataset ID.';
        }
        if ($errors !== []) {
            return ['ok' => false, 'message' => 'Fix the highlighted fields.', 'errors' => $errors];
        }

        $changed = [];
        $newEnabled = $enabled ? '1' : '0';
        if ((string) (AppSettings::get(self::KEY_PIXEL_ENABLED, '0') ?? '0') !== $newEnabled) {
            $changed[] = self::KEY_PIXEL_ENABLED;
        }
        $storedId = trim((string) (AppSettings::get(self::KEY_PIXEL_ID, '') ?? ''));
        $newId = $id ?? '';
        if ($storedId !== $newId) {
            $changed[] = self::KEY_PIXEL_ID;
        }

        Database::transaction(static function () use ($newEnabled, $id): void {
            AppSettings::set(self::KEY_PIXEL_ENABLED, $newEnabled);
            AppSettings::set(self::KEY_PIXEL_ID, $id);
        });

        return ['ok' => true, 'message' => 'Pixel settings saved.', 'changed' => $changed];
    }

    /**
     * @param array<string, mixed> $post
     * @return array{ok: bool, message?: string, errors?: array<string, string>, changed?: list<string>}
     */
    public static function saveCapiFromPost(array $post): array
    {
        if (!Install::isSchemaReady()) {
            return ['ok' => false, 'message' => AdminPersistence::unavailableMessage()];
        }
        $unexpected = self::unexpectedFields(
            $post,
            ['tracking_mode', 'capi_enabled', 'dataset_id', 'test_event_code', 'capi_access_token']
        );
        if ($unexpected !== []) {
            return ['ok' => false, 'message' => 'Unexpected form fields.'];
        }

        foreach ($post as $value) {
            if (!is_string($value)) {
                return ['ok' => false, 'message' => 'Invalid form values.'];
            }
        }
        $enabled = ($post['capi_enabled'] ?? '') === '1';
        $mode = $post['tracking_mode'] ?? '';
        if (!in_array($mode, ['disabled', 'test', 'production'], true)) {
            return ['ok' => false, 'message' => 'Choose a valid tracking mode.'];
        }
        $datasetRaw = trim((string) ($post['dataset_id'] ?? ''));
        $dataset = self::normalizeNumericId($datasetRaw);
        $codeRaw = trim((string) ($post['test_event_code'] ?? ''));
        $code = self::normalizeTestEventCode($codeRaw);
        $tokenRaw = trim((string) ($post['capi_access_token'] ?? ''));

        $errors = [];
        if ($datasetRaw !== '' && $dataset === null) {
            $errors['dataset_id'] = 'Dataset ID must be 5–25 digits (numbers only).';
        }
        if ($mode === 'production' && $codeRaw !== '') {
            $errors['test_event_code'] = 'Clear the test event code before selecting production mode.';
        } elseif ($codeRaw !== '' && $code === null) {
            $errors['test_event_code'] = 'Test event code must be 4–32 letters or digits (for example TEST12345).';
        }
        if ($tokenRaw !== '' && !self::accessTokenLooksValid($tokenRaw)) {
            $errors['capi_access_token'] = 'Access token looks invalid (20–512 characters, no spaces).';
        }
        if ($enabled && $mode !== 'disabled') {
            $effective = $dataset ?? self::pixelId();
            if (!self::destinationAllowed($mode, $effective, $code)
                || ($mode === 'production' && self::pixelEnabled() && self::pixelId() !== $effective)) {
                $errors['dataset_id'] = 'Use the approved Dataset ID for this environment and match the enabled production Pixel. A test code is required only in test mode.';
            }
            $willHaveToken = $tokenRaw !== ''
                || self::accessTokenState() === self::TOKEN_STATE_CONFIGURED;
            if (!$willHaveToken) {
                $errors['capi_access_token'] = 'A valid access token is required to enable the Conversions API.';
            }
        }
        if ($errors !== []) {
            return ['ok' => false, 'message' => 'Fix the highlighted fields.', 'errors' => $errors];
        }

        $changed = self::mode() === $mode ? [] : [self::KEY_TRACKING_MODE];
        $newEnabled = $enabled && $mode !== 'disabled' ? '1' : '0';
        if ((string) (AppSettings::get(self::KEY_CAPI_ENABLED, '0') ?? '0') !== $newEnabled) {
            $changed[] = self::KEY_CAPI_ENABLED;
        }
        if (trim((string) (AppSettings::get(self::KEY_DATASET_ID, '') ?? '')) !== ($dataset ?? '')) {
            $changed[] = self::KEY_DATASET_ID;
        }
        if (trim((string) (AppSettings::get(self::KEY_TEST_EVENT_CODE, '') ?? '')) !== ($code ?? '')) {
            $changed[] = self::KEY_TEST_EVENT_CODE;
        }

        Database::transaction(static function () use ($mode, $newEnabled, $dataset, $code, $tokenRaw): void {
            AppSettings::set(self::KEY_TRACKING_MODE, $mode);
            AppSettings::set(self::KEY_CAPI_ENABLED, $newEnabled);
            AppSettings::set(self::KEY_DATASET_ID, $dataset);
            AppSettings::set(self::KEY_TEST_EVENT_CODE, $code);
            if ($tokenRaw !== '') {
                AppSettings::set(self::KEY_CAPI_ACCESS_TOKEN, $tokenRaw, true);
                AppSettings::set(self::connectionTestKey(self::WEBSITE), null);
            }
        });
        if ($tokenRaw !== '') {
            $changed[] = self::KEY_CAPI_ACCESS_TOKEN;
        }

        return ['ok' => true, 'message' => 'Conversions API settings saved.', 'changed' => $changed];
    }

    /**
     * Remove the stored access token after an explicit, confirmed admin action.
     * CAPI is force-disabled since a removed token cannot send events.
     *
     * @param array<string, mixed> $post
     * @return array{ok: bool, message?: string, changed?: list<string>}
     */
    public static function clearAccessToken(array $post): array
    {
        if (!Install::isSchemaReady()) {
            return ['ok' => false, 'message' => AdminPersistence::unavailableMessage()];
        }
        $unexpected = self::unexpectedFields($post, ['confirm_clear']);
        if ($unexpected !== []) {
            return ['ok' => false, 'message' => 'Unexpected form fields.'];
        }
        if (($post['confirm_clear'] ?? '') !== '1') {
            return ['ok' => false, 'message' => 'Token removal was not confirmed.'];
        }
        Database::transaction(static function (): void {
            AppSettings::set(self::KEY_CAPI_ENABLED, '0');
            AppSettings::set(self::KEY_CAPI_ACCESS_TOKEN, null);
            AppSettings::set(self::connectionTestKey(self::WEBSITE), null);
        });

        return ['ok' => true, 'message' => 'Access token removed.', 'changed' => [
            self::KEY_CAPI_ENABLED, self::KEY_CAPI_ACCESS_TOKEN,
        ]];
    }

    public static function disableTracking(): array
    {
        Database::transaction(static function (): void {
            AppSettings::set(self::KEY_TRACKING_MODE, 'disabled');
            AppSettings::set(self::KEY_PIXEL_ENABLED, '0');
            AppSettings::set(self::KEY_CAPI_ENABLED, '0');
        });
        return ['ok' => true, 'message' => 'Meta tracking disabled.', 'changed' => [
            self::KEY_TRACKING_MODE, self::KEY_PIXEL_ENABLED, self::KEY_CAPI_ENABLED,
        ]];
    }

    /** Meta Pixel and Dataset IDs are numeric strings. */
    private static function normalizeNumericId(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || preg_match('/^\d{5,25}$/', $raw) !== 1) {
            return null;
        }

        return $raw;
    }

    /** Meta test event codes are short alphanumeric tokens (e.g. TEST12345). */
    private static function normalizeTestEventCode(string $raw): ?string
    {
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9]{4,32}$/', $raw) !== 1) {
            return null;
        }

        return $raw;
    }

    /** Plausibility check only — no outbound validation against Meta in Phase 1. */
    private static function accessTokenLooksValid(string $token): bool
    {
        $len = strlen($token);

        return $len >= 20 && $len <= 512 && preg_match('/^[\x21-\x7E]+$/', $token) === 1;
    }

    /**
     * Reject anything outside the expected field set for the action.
     *
     * @param array<string, mixed> $post
     * @param list<string> $allowed
     * @return list<string>
     */
    private static function unexpectedFields(array $post, array $allowed): array
    {
        $known = array_merge(['_csrf_token', 'section', 'meta_action'], $allowed);
        $extra = [];
        foreach ($post as $key => $_) {
            if (!in_array((string) $key, $known, true)) {
                $extra[] = (string) $key;
            }
        }
        sort($extra);

        return $extra;
    }
}
