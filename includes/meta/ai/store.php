<?php

declare(strict_types=1);

final class MarketingAiStore
{
    public const FEATURES = ['ask','overview','campaign','creative','conversion','profitability','acquisition','retention','strategy'];
    public const MODES = ['quick','detailed','deep','panel','complete'];
    public const EXPERTS = [
        'strategist'=>'Chief Marketing Strategist', 'advertising'=>'Advertisement Performance Analyst',
        'psychology'=>'Customer Psychology Expert', 'finance'=>'Financial Analyst', 'conversion'=>'Conversion Optimization Expert',
        'creative'=>'Creative Expert', 'local_market'=>'Local Market Research Expert', 'product'=>'Product Marketing Expert',
        'retention'=>'Customer Retention Expert', 'growth'=>'Growth Strategist', 'reviewer'=>'Critical Reviewer',
    ];
    public const CAPS = ['tools','vision','structured','reasoning'];
    private const KNOWLEDGE = ['name','description','goals','city','localities','service_area','customer_groups','languages',
        'positioning','selling_points','monthly_budget','target_cac','target_profitability','priorities','restrictions','instructions'];

    public static function ready(): bool
    {
        return (int) self::query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
            AND table_name IN ('marketing_ai_providers','marketing_ai_models','marketing_ai_conversations',
                'marketing_ai_jobs','marketing_ai_stages','marketing_ai_usage')")->fetchColumn() === 6;
    }

    public static function query(string $sql, array $args = []): PDOStatement
    {
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    public static function json(array $input): string
    {
        return json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function decode(?string $input): array
    {
        $decoded = json_decode($input ?? '', true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function id($value): int
    {
        return self::int($value, 1, PHP_INT_MAX);
    }

    public static function int($value, int $low, int $high): int
    {
        if ((!is_string($value) && !is_int($value)) ||
            ($parsed = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>$low,'max_range'=>$high]])) === false) {
            throw new InvalidArgumentException('An integer setting is outside its permitted range.');
        }
        return $parsed;
    }

    public static function text($value, int $limit, bool $required = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit || ($required && trim($value) === '')
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException('An AI text setting is invalid or too long.');
        }
        return trim($value);
    }

    public static function choice($value, array $choices): string
    {
        if (!is_string($value) || !in_array($value, $choices, true)) {
            throw new InvalidArgumentException('Choose a supported AI setting.');
        }
        return $value;
    }

    private static function flag($value): bool
    {
        if (!is_bool($value)) {
            throw new InvalidArgumentException('AI switches expect true or false.');
        }
        return $value;
    }

    public static function bools(array $data, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = self::flag($data[$key] ?? false);
        }
        return $out;
    }

    public static function numeric($value, float $min, float $max): ?float
    {
        if ($value === null) {
            return null;
        }
        if (!is_numeric($value) || !is_finite((float) $value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException('An AI numeric setting is outside its permitted range.');
        }
        return (float) $value;
    }

    public static function perms(int $user): array
    {
        return self::query('SELECT DISTINCT p.slug FROM admin_permissions p JOIN admin_role_permissions rp ON rp.permission_id=p.id
            JOIN admin_user_roles ur ON ur.role_id=rp.role_id JOIN admin_users u ON u.id=ur.user_id
            WHERE u.id=? AND u.is_active=1', [$user])->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function assertAccess(int $owner, array $extra = []): void
    {
        if (array_diff(['meta.manage', 'reports.view', ...$extra], self::perms($owner)) !== []) {
            throw new MarketingAiFailure('permission_denied');
        }
    }

    public static function global(): array
    {
        return self::decode(AppSettings::get('marketing_ai.global')) + ['enabled'=>false, 'default_model_id'=>null,'default_provider_id'=>null,
            'max_requests_daily'=>null, 'max_tokens_daily'=>null,'max_pending_jobs_per_admin'=>20];
    }

    public static function feature(string $feature): array
    {
        self::choice($feature, self::FEATURES);
        return self::decode(AppSettings::get('marketing_ai.feature.' . $feature)) + [
            'enabled'=>false,'model_id'=>null,'provider_id'=>null,'fallback_model_ids'=>[],'allow_fallback_business_data'=>false,
            'mode'=>'detailed','max_tool_rounds'=>6,'max_expert_calls'=>5,'max_duration'=>900,
            'max_requests_daily'=>null,'max_tokens_daily'=>null,'schedule_minutes'=>null,'schedule_owner'=>null,
            'schedule_question'=>'','language'=>'','instructions'=>'','experts'=>[],
        ];
    }

    public static function expert(string $expert): array
    {
        self::choice($expert, array_keys(self::EXPERTS));
        return self::decode(AppSettings::get('marketing_ai.expert.' . $expert)) + [
            'enabled'=>true,'model_id'=>null,'name'=>self::EXPERTS[$expert],'instructions'=>'',
        ];
    }

    public static function knowledge(): array
    {
        return self::decode(AppSettings::get('marketing_ai.knowledge'));
    }

    private static function limits(array $data): array
    {
        return ['max_requests_daily'=>isset($data['max_requests_daily']) ? self::int($data['max_requests_daily'],1,1000000) : null,
            'max_tokens_daily'=>isset($data['max_tokens_daily']) ? self::int($data['max_tokens_daily'],1,PHP_INT_MAX) : null];
    }

    private static function modelReference($value): ?int
    {
        if ($value === null) {
            return null;
        }
        $model = self::model(self::id($value));
        if (!$model || !$model['active'] || !$model['provider_active'] || !$model['key_configured']) {
            throw new InvalidArgumentException('Reference an active AI model and provider with a configured key.');
        }
        return (int) $model['id'];
    }

    public static function providerDefault(?int $providerId): ?int
    {
        if ($providerId === null) {
            return null;
        }
        $provider = self::provider($providerId);
        if (!$provider || !$provider['active'] || !$provider['key_configured']) {
            return null;
        }
        $found = self::query("SELECT id FROM marketing_ai_models WHERE provider_id=? AND active=1 AND removed_at IS NULL
            AND JSON_EXTRACT(config,'$.default_model')=TRUE LIMIT 1",[$providerId])->fetchColumn();
        return $found === false ? null : (int) $found;
    }

    private static function providerReference($raw, ?int $model): ?int
    {
        if ($raw === null) {
            return null;
        }
        $id = self::id($raw);
        if (($model !== null && (int) (self::model($model)['provider_id'] ?? 0) !== $id) ||
            ($model === null && self::providerDefault($id) === null)) {
            throw new InvalidArgumentException('Choose a matching active provider and model, or configure the provider default model.');
        }
        return $id;
    }

    public static function saveSettings(string $kind, array $input, int $actor): string
    {
        return self::configLock(static function () use ($kind, $input, $actor): string {
            return self::saveSettingsLocked($kind, $input, $actor);
        });
    }

    private static function saveSettingsLocked(string $kind, array $input, int $actor): string
    {
        $key = 'marketing_ai.' . $kind;
        if ($kind === 'global') {
            $data = self::bools($input, ['enabled']) + self::limits($input);
            $data['default_model_id'] = self::modelReference($input['default_model_id'] ?? null);
            $data['default_provider_id'] = self::providerReference($input['default_provider_id'] ?? null,$data['default_model_id']);
            $data['max_pending_jobs_per_admin'] = self::int($input['max_pending_jobs_per_admin'] ?? 20,1,200);
        } elseif ($kind === 'knowledge') {
            $data = [];
            foreach (self::KNOWLEDGE as $field) {
                if (array_key_exists($field, $input)) {
                    $data[$field] = in_array($field, ['monthly_budget','target_cac','target_profitability'], true)
                        ? self::numeric($input[$field], 0, 1000000000000) : MarketingAiSafety::clean(self::text($input[$field], 5000));
                }
            }
        } elseif ($kind === 'expert') {
            $expert = self::choice($input['expert'] ?? null, array_keys(self::EXPERTS));
            $key .= '.' . $expert;
            $data = self::bools($input, ['enabled']);
            $data['model_id'] = self::modelReference($input['model_id'] ?? null);
            $data['name'] = self::text($input['name'] ?? self::EXPERTS[$expert], 100, true);
            $data['instructions'] = MarketingAiSafety::clean(self::text($input['instructions'] ?? '', 5000));
        } elseif ($kind === 'feature') {
            $feature = self::choice($input['feature'] ?? null, self::FEATURES);
            $key .= '.' . $feature;
            $data = self::bools($input, ['enabled','allow_fallback_business_data']) + self::limits($input);
            $data['model_id'] = self::modelReference($input['model_id'] ?? null);
            $data['mode'] = self::choice($input['mode'] ?? 'detailed', self::MODES);
            $data['provider_id'] = self::providerReference($input['provider_id'] ?? null,$data['model_id']);
            foreach (['max_tool_rounds'=>[6,20], 'max_expert_calls'=>[5,15], 'max_duration'=>[900,7200]] as $field=>[$default,$high]) {
                $data[$field] = self::int($input[$field] ?? $default, $field === 'max_duration' ? 30 : 1, $high);
            }
            $data['language'] = self::text($input['language'] ?? '',80);
            $data['instructions'] = MarketingAiSafety::clean(self::text($input['instructions'] ?? '',5000));
            $data['schedule_minutes'] = isset($input['schedule_minutes']) ? self::int($input['schedule_minutes'],15,10080) : null;
            $data['schedule_owner'] = $data['schedule_minutes'] === null ? null : $actor;
            $data['schedule_question'] = MarketingAiSafety::clean(self::text($input['schedule_question'] ?? '',2500,$data['schedule_minutes'] !== null));
            $fallback = $input['fallback_model_ids'] ?? [];
            $experts = $input['experts'] ?? [];
            if (!is_array($fallback) || !array_is_list($fallback) || count($fallback) > 10 ||
                !is_array($experts) || !array_is_list($experts) || count($experts) > count(self::EXPERTS)) {
                throw new InvalidArgumentException('Choose a valid set of fallback models and experts.');
            }
            $data['fallback_model_ids'] = array_values(array_unique(array_map(static fn ($v) => self::modelReference(self::id($v)), $fallback)));
            $data['experts'] = array_values(array_unique(array_map(static fn ($v) => self::choice($v, array_keys(self::EXPERTS)), $experts)));
        } else {
            throw new InvalidArgumentException('Choose a supported AI settings group.');
        }
        AppSettings::set($key, self::json($data));
        AuditLog::write('marketing_ai.settings_saved','marketing_ai',$key,['kind'=>$kind],$actor);
        return $key;
    }

    public static function provider(int $id): ?array
    {
        $row = self::query('SELECT * FROM marketing_ai_providers WHERE id=? AND removed_at IS NULL',[$id])->fetch();
        if (!$row) {
            return null;
        }
        $row['active'] = (bool) $row['active'];
        $row['config'] = self::decode($row['config']);
        $row['key_configured'] = self::hasKey($id);
        return $row;
    }

    private static function keyName(int $id): string
    {
        return 'marketing_ai.provider.' . $id . '.key';
    }

    private static function hasKey(int $id): bool
    {
        return self::query("SELECT 1 FROM settings WHERE setting_key=? AND is_encrypted=1 AND setting_value<>''",[self::keyName($id)])->fetchColumn() !== false;
    }

    public static function key(int $id): string
    {
        if (PHP_SAPI !== 'cli') {
            throw new MarketingAiFailure('permission_denied');
        }
        $value = self::query("SELECT setting_value FROM settings WHERE setting_key=? AND is_encrypted=1 AND setting_value<>''",[self::keyName($id)])->fetchColumn();
        if (!is_string($value)) {
            throw new MarketingAiFailure('missing_key');
        }
        try {
            return SecretStore::decrypt($value);
        } catch (Throwable) {
            throw new MarketingAiFailure('missing_key');
        }
    }

    public static function model(int $id): ?array
    {
        $row = self::query('SELECT m.*,p.active AS provider_active,p.revision AS provider_revision FROM marketing_ai_models m
            JOIN marketing_ai_providers p ON p.id=m.provider_id WHERE m.id=? AND m.removed_at IS NULL AND p.removed_at IS NULL',[$id])->fetch();
        if (!$row) {
            return null;
        }
        return self::modelRecord($row,self::hasKey((int) $row['provider_id']));
    }

    private static function modelRecord(array $row, bool $keyConfigured): array
    {
        $row['active'] = (bool) $row['active'];
        $row['provider_active'] = (bool) $row['provider_active'];
        $row['key_configured'] = $keyConfigured;
        $row['config'] = self::decode($row['config']);
        $row['verification'] = self::decode($row['verification']);
        $row['verification_current'] = ($row['verification']['provider_revision'] ?? null) === $row['provider_revision'] &&
            ($row['verification']['model_revision'] ?? null) === $row['revision'];
        return $row;
    }

    /** Called under the configuration lock, in the transaction completing the discovery job. */
    public static function registerDiscoveredModels(array $provider, array $models, int $actor): int
    {
        $id = (int) $provider['id'];
        $current = self::provider($id);
        if (!$current || !$current['key_configured'] || $current['revision'] !== $provider['revision']) {
            throw new MarketingAiFailure('route_unavailable');
        }
        $config = self::json([
            'context_window'=>null,'max_input_tokens'=>null,'max_output_tokens'=>null,
            'input_price_per_million'=>null,'output_price_per_million'=>null,'price_currency'=>'',
            'capabilities'=>self::bools([],self::CAPS),'default_model'=>false,
        ]);
        $inserted = 0;
        foreach ($models as $model) {
            // The existing unique key also protects profiles an administrator removed.
            $inserted += self::query('INSERT INTO marketing_ai_models(provider_id,identifier,name,config,revision) VALUES (?,?,?,?,?)
                ON DUPLICATE KEY UPDATE id=id',[$id,$model['identifier'],$model['display_name'],$config,bin2hex(random_bytes(16))])->rowCount();
        }
        if ($inserted > 0) {
            AuditLog::write('marketing_ai.models_discovered','marketing_ai_provider',(string) $id,['imported_count'=>$inserted],$actor);
        }
        return $inserted;
    }

    public static function saveProvider(array $input, int $actor): int
    {
        $id = isset($input['id']) ? self::id($input['id']) : null;
        $protocol = self::choice($input['protocol'] ?? null,['anthropic_messages','openai_chat']);
        $name = self::text($input['name'] ?? '',100,true);
        $secret = $input['api_key'] ?? null;
        if ($secret !== null && (!is_string($secret) || !preg_match('/^[\x21-\x7e]{8,2048}$/D', $secret))) {
            throw new InvalidArgumentException('Enter a valid API key or omit the key to keep it.');
        }
        $config = [
            'type'=>self::text($input['type'] ?? '',80), 'base_url'=>MarketingAiHttp::baseUrl(self::text($input['base_url'] ?? '',512,true)),
            'endpoint'=>MarketingAiHttp::endpoint(self::text($input['endpoint'] ?? '',240,true)),
            'models_endpoint'=>isset($input['models_endpoint']) ? MarketingAiHttp::endpoint(self::text($input['models_endpoint'],240,true)) : null,
            'tokens_endpoint'=>isset($input['tokens_endpoint']) ? MarketingAiHttp::endpoint(self::text($input['tokens_endpoint'],240,true)) : null,
            'api_version'=>self::text($input['api_version'] ?? '',40),
            'auth_style'=>self::choice($input['auth_style'] ?? ($protocol === 'anthropic_messages' ? 'key' : 'bearer'),
                $protocol === 'anthropic_messages' ? ['key','bearer'] : ['bearer']),
            'fallback_priority'=>self::int($input['fallback_priority'] ?? 100,0,10000),
            'timeout'=>self::int($input['timeout'] ?? 40,1,120),
            'connect_timeout'=>self::int($input['connect_timeout'] ?? 5,1,30),
            'retries'=>self::int($input['retries'] ?? 2,0,5),
            'retry_delay'=>self::int($input['retry_delay'] ?? 60,15,1800),
            'allow_business_data'=>self::flag($input['allow_business_data'] ?? false),
            'capabilities'=>self::bools(self::object($input['capabilities'] ?? []), self::CAPS),
        ] + self::limits($input);
        if ($protocol === 'anthropic_messages' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$config['api_version'])) {
            throw new InvalidArgumentException('Enter the Messages API version date for this provider.');
        }
        if ($protocol === 'openai_chat' && $config['tokens_endpoint'] !== null) {
            throw new InvalidArgumentException('This protocol does not use the Messages token-count endpoint.');
        }
        $active = self::flag($input['active'] ?? false);
        return self::configLock(static function () use ($id,$protocol,$name,$secret,$active,$config,$actor): int {
            return Database::transaction(static function (PDO $pdo) use ($id,$protocol,$name,$secret,$active,$config,$actor): int {
                $old = $id === null ? null : self::provider($id);
                if ($id !== null && $old === null) {
                    throw new DomainException('The provider is unavailable.');
                }
                // An existing credential is scoped to its configured origin and protocol.
                if ($old !== null && $secret === null && $old['key_configured'] &&
                    ($old['protocol'] !== $protocol || $old['config']['base_url'] !== $config['base_url'])) {
                    throw new InvalidArgumentException('Supply a replacement key when changing the provider URL or protocol.');
                }
                if ($active && $secret === null && !($old['key_configured'] ?? false)) {
                    throw new InvalidArgumentException('Configure a key before activating this provider.');
                }
                $revision = $old !== null && $old['protocol'] === $protocol && $old['config'] == $config && $secret === null
                    ? $old['revision'] : bin2hex(random_bytes(16));
                if ($id === null) {
                    self::query('INSERT INTO marketing_ai_providers(name,protocol,config,active,revision) VALUES (?,?,?,?,?)',
                        [$name,$protocol,self::json($config),(int) $active,$revision]);
                    $id = (int) $pdo->lastInsertId();
                } else {
                    self::query('UPDATE marketing_ai_providers SET name=?,protocol=?,config=?,active=?,revision=? WHERE id=?',
                        [$name,$protocol,self::json($config),(int) $active,$revision,$id]);
                }
                if ($secret !== null) {
                    AppSettings::set(self::keyName($id),$secret,true);
                }
                AuditLog::write('marketing_ai.provider_saved','marketing_ai_provider',(string) $id,
                    ['key_replaced'=>$secret !== null,'active'=>$active,'business_data_approved'=>$config['allow_business_data']],$actor);
                return $id;
            });
        });
    }

    public static function object($value): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidArgumentException('An AI settings object is required.');
        }
        return $value;
    }

    public static function saveModel(array $input, int $actor): int
    {
        $id = isset($input['id']) ? self::id($input['id']) : null;
        $providerId = self::id($input['provider_id'] ?? null);
        $identifier = self::text($input['identifier'] ?? '',191,true);
        if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9_.:/-]*$#D',$identifier)) {
            throw new InvalidArgumentException('The model identifier has invalid characters.');
        }
        $name = self::text($input['name'] ?? '',100,true);
        $active = self::flag($input['active'] ?? false);
        $config = [
            'capabilities'=>self::bools(self::object($input['capabilities'] ?? []),self::CAPS),
            'context_window'=>self::int($input['context_window'] ?? null,256,10000000),
            'max_input_tokens'=>self::int($input['max_input_tokens'] ?? null,128,9000000),
            'max_output_tokens'=>self::int($input['max_output_tokens'] ?? null,64,1000000),
            'temperature'=>self::numeric($input['temperature'] ?? null,0,2),
            'reasoning'=>self::choice($input['reasoning'] ?? 'off',['off','adaptive','budget','minimal','low','medium','high','xhigh','max']),
            'thinking_budget'=>isset($input['thinking_budget']) ? self::int($input['thinking_budget'],1024,1000000) : null,
            'output_field'=>self::choice($input['output_field'] ?? 'max_completion_tokens',['max_completion_tokens','max_tokens']),
            'input_price_per_million'=>self::numeric($input['input_price_per_million'] ?? null,0,1000000),
            'output_price_per_million'=>self::numeric($input['output_price_per_million'] ?? null,0,1000000),
            'price_currency'=>self::text($input['price_currency'] ?? '',3),
            'default_model'=>self::flag($input['default_model'] ?? false),
        ];
        if ($config['max_input_tokens'] + $config['max_output_tokens'] > $config['context_window'] ||
            ($config['reasoning'] === 'budget' && ($config['thinking_budget'] === null || $config['thinking_budget'] >= $config['max_output_tokens'])) ||
            ($config['reasoning'] !== 'off' && (!$config['capabilities']['reasoning'] || $config['temperature'] !== null)) ||
            (($config['input_price_per_million'] !== null || $config['output_price_per_million'] !== null) &&
                !preg_match('/^[A-Z]{3}$/D',$config['price_currency']))) {
            throw new InvalidArgumentException('The model token, reasoning, temperature or pricing settings are incompatible.');
        }
        return self::configLock(static function () use ($id,$providerId,$identifier,$name,$active,$config,$actor): int {
            return Database::transaction(static function (PDO $pdo) use ($id,$providerId,$identifier,$name,$active,$config,$actor): int {
                $provider = self::provider($providerId);
                $old = $id === null ? null : self::model($id);
                if ($provider === null || ($id !== null && (!$old || (int) $old['provider_id'] !== $providerId))) {
                    throw new DomainException('Choose an available provider and model.');
                }
                $anthropic = $provider['protocol'] === 'anthropic_messages';
                if (($anthropic && (!in_array($config['reasoning'],['off','adaptive','budget'],true) || ($config['temperature'] ?? 0) > 1))
                    || (!$anthropic && in_array($config['reasoning'],['adaptive','budget'],true))) {
                    throw new InvalidArgumentException('The model options do not match the provider protocol.');
                }
                $technical = array_diff_key($config,array_flip(['default_model','input_price_per_million','output_price_per_million','price_currency']));
                $revision = $old !== null && $old['identifier'] === $identifier && array_intersect_key($old['config'],$technical) == $technical
                    ? $old['revision'] : bin2hex(random_bytes(16));
                if ($id === null) {
                    self::query('INSERT INTO marketing_ai_models(provider_id,identifier,name,active,config,revision) VALUES (?,?,?,?,?,?)',
                        [$providerId,$identifier,$name,(int) $active,self::json($config),$revision]);
                    $id = (int) $pdo->lastInsertId();
                } else {
                    self::query('UPDATE marketing_ai_models SET identifier=?,name=?,active=?,config=?,revision=? WHERE id=?',
                        [$identifier,$name,(int) $active,self::json($config),$revision,$id]);
                }
                if ($config['default_model']) {
                    self::query("UPDATE marketing_ai_models SET config=JSON_SET(config,'$.default_model',CAST('false' AS JSON))
                        WHERE provider_id=? AND id<>? AND JSON_EXTRACT(config,'$.default_model')=TRUE",[$providerId,$id]);
                }
                AuditLog::write('marketing_ai.model_saved','marketing_ai_model',(string) $id,['provider_id'=>$providerId,'active'=>$active],$actor);
                return $id;
            });
        });
    }

    public static function remove(string $kind, int $id, int $actor): void
    {
        self::choice($kind,['model','provider','key']);
        self::configLock(static function () use ($kind,$id,$actor): void {
            Database::transaction(static function () use ($kind,$id,$actor): void {
                if ($kind === 'model') {
                    $model = self::model($id);
                    if (!$model) {
                        throw new DomainException('The model is unavailable.');
                    }
                    self::checkReference($id);
                    self::query('UPDATE marketing_ai_models SET active=0,removed_at=UTC_TIMESTAMP() WHERE id=?',[$id]);
                } else {
                    if (!self::provider($id)) {
                        throw new DomainException('The provider is unavailable.');
                    }
                    if ($kind === 'provider') {
                        if (self::global()['default_provider_id'] === $id) {
                            throw new DomainException('Reassign the default AI provider before removing it.');
                        }
                        foreach (self::FEATURES as $feature) {
                            if (self::feature($feature)['provider_id'] === $id) {
                                throw new DomainException('Reassign features using this AI provider before removing it.');
                            }
                        }
                        $models = self::query('SELECT id FROM marketing_ai_models WHERE provider_id=? AND removed_at IS NULL',[$id])->fetchAll(PDO::FETCH_COLUMN);
                        foreach ($models as $model) {
                            self::checkReference((int) $model);
                        }
                        self::query('UPDATE marketing_ai_models SET active=0,removed_at=UTC_TIMESTAMP() WHERE provider_id=? AND removed_at IS NULL',[$id]);
                        self::query('UPDATE marketing_ai_providers SET removed_at=UTC_TIMESTAMP() WHERE id=?',[$id]);
                    }
                    AppSettings::set(self::keyName($id),null);
                    self::query('UPDATE marketing_ai_providers SET active=0,revision=? WHERE id=?',[bin2hex(random_bytes(16)),$id]);
                }
                AuditLog::write('marketing_ai.' . $kind . '_removed','marketing_ai',(string) $id,null,$actor);
            });
        });
    }

    private static function checkReference(int $id): void
    {
        $ids = [self::global()['default_model_id']];
        $ids[] = self::providerDefault(self::global()['default_provider_id']);
        foreach (self::FEATURES as $feature) {
            $config = self::feature($feature);
            array_push($ids,$config['model_id'],self::providerDefault($config['provider_id']),...$config['fallback_model_ids']);
        }
        foreach (array_keys(self::EXPERTS) as $expert) {
            $ids[] = self::expert($expert)['model_id'];
        }
        if (in_array($id,$ids,true)) {
            throw new DomainException('Reassign the default, feature, fallback or expert model before removing it.');
        }
    }

    public static function configLock(callable $call)
    {
        $lock = 'marketing-ai-config:' . substr(hash('sha256', AppEnvironment::databaseName()),0,40);
        if ((int) self::query('SELECT GET_LOCK(?,2)',[$lock])->fetchColumn() !== 1) {
            throw new DomainException('AI configuration is busy. Try again.');
        }
        AppSettings::resetCache();
        try {
            return $call();
        } finally {
            self::query('SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }

    public static function inventory(): array
    {
        $providers = [];
        foreach (self::query('SELECT id FROM marketing_ai_providers WHERE removed_at IS NULL ORDER BY id LIMIT 100')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $row = self::provider((int) $id);
            $row['default_model_id'] = self::providerDefault((int) $id);
            $row['is_global_default'] = self::global()['default_provider_id'] === (int) $id ||
                (int) (self::model(self::global()['default_model_id'] ?? 0)['provider_id'] ?? 0) === (int) $id;
            $row['last_verification'] = self::decode(self::query("SELECT verification FROM marketing_ai_models WHERE provider_id=? AND
                verification IS NOT NULL ORDER BY JSON_UNQUOTE(JSON_EXTRACT(verification,'$.checked_at_utc')) DESC,id DESC LIMIT 1",[$id])->fetchColumn() ?: null);
            unset($row['last_verification']['model_revision'],$row['last_verification']['provider_revision']);
            $row['last_failure'] = self::query("SELECT status,created_at FROM marketing_ai_usage WHERE provider_id=? AND status NOT IN
                ('reserved','success') ORDER BY id DESC LIMIT 1",[$id])->fetch() ?: null;
            unset($row['revision']);
            $providers[] = $row;
        }
        $models = [];
        $providerKeys = array_column($providers,'key_configured','id');
        foreach (self::query('SELECT m.*,p.active AS provider_active,p.revision AS provider_revision
            FROM marketing_ai_models m JOIN marketing_ai_providers p ON p.id=m.provider_id
            WHERE m.removed_at IS NULL AND p.removed_at IS NULL ORDER BY m.id')->fetchAll() as $row) {
            $providerId = (int) $row['provider_id'];
            $providerKeys[$providerId] ??= self::hasKey($providerId);
            $row = self::modelRecord($row,$providerKeys[$providerId]);
            unset($row['revision'],$row['provider_revision'],$row['verification']['provider_revision'],$row['verification']['model_revision']);
            $models[] = $row;
        }
        $features = [];
        $experts = [];
        foreach (self::FEATURES as $feature) {
            $features[$feature] = self::feature($feature);
        }
        foreach (array_keys(self::EXPERTS) as $expert) {
            $experts[$expert] = self::expert($expert);
        }
        return ['providers'=>$providers,'models'=>$models,'global'=>self::global(),'features'=>$features,
            'experts'=>$experts,'knowledge'=>self::knowledge(),'modes'=>self::MODES,'live_requests_enabled'=>MarketingAiHttp::liveEnabled()];
    }
}
