<?php

declare(strict_types=1);

final class MarketingCampaignTriggers
{
    private const ATTEMPT_FAILED = 'marketing_ai.campaign_trigger_failed';
    private const WORKFLOWS = [
        'morning_review'=>'account_review','evening_review'=>'period_comparison','weekly_review'=>'expert_review',
        'meta_sync'=>'account_review','performance_change'=>'unexpected_change','new_campaign'=>'entity_review',
        'negative_contribution'=>'negative_contribution','tracking_deterioration'=>'discrepancy',
        'financial_deterioration'=>'profitability',
    ];

    public static function configuration(): array
    {
        $result = [];
        foreach (self::WORKFLOWS as $kind=>$type) {
            $result[$kind] = self::settings($kind) + ['investigation_type'=>$type];
        }
        return $result;
    }

    private static function settings(string $kind): array
    {
        return MarketingAiStore::decode(AppSettings::get('marketing_ai.campaign_trigger.' . $kind)) +
            ['enabled'=>false,'account_id'=>null,'owner'=>null,'enabled_at'=>null,'cooldown_minutes'=>360,
                'poll_minutes'=>15,'lookback_days'=>7,'threshold'=>null,'minimum_observations'=>null,
                'metric'=>'attributed_net_revenue','local_time'=>null,'weekday'=>1];
    }

    public static function save(array $input,int $owner): array
    {
        MarketingAiStore::assertAccess($owner,['settings.manage']);
        $kind = MarketingAiStore::choice($input['trigger'] ?? null,array_keys(self::WORKFLOWS));
        $data = MarketingAiStore::bools($input,['enabled']);
        $existing = self::settings($kind);
        $data['account_id'] = MetaMarketingSettings::accountId($input['account_id'] ?? null);
        if ($data['enabled'] || $data['account_id'] !== null) {
            if ($data['account_id'] === null || !MarketingAiStore::query('SELECT 1 FROM meta_marketing_accounts WHERE account_id=?',[$data['account_id']])->fetchColumn()) {
                throw new InvalidArgumentException('Choose an available Meta account for the trigger.');
            }
        }
        $data['owner'] = $owner;
        $same = $existing['enabled'] && $existing['account_id'] === $data['account_id'] && $existing['owner'] === $owner;
        $data['enabled_at'] = $same ? $existing['enabled_at'] : gmdate('Y-m-d H:i:s');
        foreach (['cooldown_minutes'=>[360,1,10080],'poll_minutes'=>[15,5,1440],'lookback_days'=>[7,1,30],
            'minimum_observations'=>[null,1,1000000],'weekday'=>[1,1,7]] as $field=>[$default,$low,$high]) {
            $data[$field] = isset($input[$field]) ? MarketingAiStore::int($input[$field],$low,$high) : $default;
        }
        $data['threshold'] = MarketingAiStore::numeric($input['threshold'] ?? null,0,$kind === 'negative_contribution' ? 1000000000000 : 100);
        if ($data['enabled'] && in_array($kind,['performance_change','negative_contribution','tracking_deterioration','financial_deterioration'],true)
            && ($data['threshold'] === null || $data['minimum_observations'] === null)) {
            throw new InvalidArgumentException('Configure the trigger threshold and minimum evidence sample.');
        }
        $data['metric'] = MarketingAiStore::choice($input['metric'] ?? 'attributed_net_revenue',
            ['attributed_net_revenue','website_net_roas','website_cpa','attributed_paid_orders','link_ctr']);
        $data['local_time'] = $input['local_time'] ?? null;
        if (($data['local_time'] !== null || $data['enabled'] && self::isClock($kind))
            && (!is_string($data['local_time']) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$data['local_time']))) {
            throw new InvalidArgumentException('Choose a local time in HH:MM format.');
        }
        return MarketingAiStore::configLock(static function () use ($kind,$data,$owner): array {
            AppSettings::set('marketing_ai.campaign_trigger.' . $kind,MarketingAiStore::json($data));
            AuditLog::write('marketing_ai.campaign_trigger_saved','marketing_ai_setting',$kind,null,$owner);
            return $data;
        });
    }

    private static function isClock(string $kind): bool
    {
        return in_array($kind,['morning_review','evening_review','weekly_review'],true);
    }

    public static function history(array $input,int $actor,int $page): array
    {
        $scope = MarketingAiWorkspace::scope($input,$actor);
        $range = MarketingAiWorkspace::range($input);
        $jobOwner = $scope === 'owner' ? ' AND j.owner_id=?' : '';
        $attemptOwner = $scope === 'owner' ? ' AND a.admin_user_id=?' : '';
        $trigger = "JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.investigation.trigger'))";
        $runs = " FROM (
            SELECT j.id AS reference_id,j.id AS job_id,NULL AS audit_id,$trigger AS trigger_kind,
                JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.investigation.scope.account_id')) AS account_id,
                JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.investigation.type')) AS investigation_type,
                JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.investigation.trigger_source_reference')) AS source_reference,
                j.status,j.stage,j.error_code,j.attempts,j.created_at,j.started_at,j.finished_at
            FROM marketing_ai_jobs j WHERE j.kind='analysis' AND j.created_at>=? AND j.created_at<?
                AND $trigger IS NOT NULL $jobOwner
            UNION ALL
            SELECT a.id,NULL,a.id,a.entity_id,JSON_UNQUOTE(JSON_EXTRACT(a.payload_json,'$.account_id')),
                JSON_UNQUOTE(JSON_EXTRACT(a.payload_json,'$.investigation_type')),
                JSON_UNQUOTE(JSON_EXTRACT(a.payload_json,'$.source_reference')),
                'failed','evaluation',JSON_UNQUOTE(JSON_EXTRACT(a.payload_json,'$.error_code')),NULL,
                CONVERT_TZ(a.created_at,'+05:30','+00:00'),NULL,CONVERT_TZ(a.created_at,'+05:30','+00:00')
            FROM admin_audit_logs a WHERE a.action=? AND a.created_at>=? AND a.created_at<? $attemptOwner
        ) runs WHERE TRUE";
        $args = [$range['utc_start'],$range['utc_end'],...($scope === 'owner' ? [$actor] : []),
            self::ATTEMPT_FAILED,$range['payment_start'],$range['payment_end'],...($scope === 'owner' ? [$actor] : [])];
        if (isset($input['trigger'])) {
            $runs .= ' AND trigger_kind=?';
            $args[] = MarketingAiStore::choice($input['trigger'],array_keys(self::WORKFLOWS));
        }
        if (isset($input['status'])) {
            $runs .= ' AND status=?';
            $args[] = MarketingAiStore::choice($input['status'],['queued','running','retry','completed','failed','cancelled']);
        }
        if (isset($input['account_id'])) {
            $runs .= ' AND account_id=?';
            $args[] = MetaMarketingSettings::accountId($input['account_id']) ?? throw new InvalidArgumentException('Choose a valid Meta account.');
        }
        return Database::transaction(static function () use ($runs,$args,$scope,$range,$page): array {
            $offset = ($page-1)*25;
            $total = (int) MarketingAiStore::query('SELECT COUNT(*)' . $runs,$args)->fetchColumn();
            $rows = MarketingAiStore::query('SELECT *' . $runs .
                " ORDER BY created_at DESC,reference_id DESC,job_id DESC LIMIT 25 OFFSET $offset",$args)->fetchAll();
            foreach ($rows as &$row) {
                $row['error_message'] = match ($row['error_code']) {
                    null => null,
                    'trigger_queue_unavailable' => 'The trigger could not queue an investigation.',
                    'trigger_input_unavailable' => 'The trigger inputs were unavailable or invalid.',
                    'trigger_evaluation_failed' => 'The trigger could not evaluate local evidence.',
                    default => (new MarketingAiFailure($row['error_code']))->getMessage(),
                };
            }
            unset($row);
            return ['scope'=>$scope,'period'=>MarketingAiWorkspace::period($range),'total'=>$total,
                'page'=>$page,'page_size'=>25,'rows'=>$rows];
        });
    }

    /** The AI worker calls this under its advisory lock. Polling failures do not block previously queued work. */
    public static function poll(?DateTimeImmutable $now = null): ?int
    {
        if (PHP_SAPI !== 'cli' || !MarketingAiStore::global()['enabled']) {
            return null;
        }
        $now ??= new DateTimeImmutable('now');
        foreach (self::WORKFLOWS as $kind=>$type) {
            $config = self::settings($kind);
            if (!$config['enabled'] || !$config['owner'] || !$config['account_id']) {
                continue;
            }
            $feature = MarketingCampaignIntelligence::catalogue()[$type]['feature'];
            if (!MarketingAiStore::feature($feature)['enabled']) {
                continue;
            }
            $account = $config['account_id'];
            $key = 'marketing_ai.campaign_trigger_cursor.' . $kind;
            $cursor = MarketingAiStore::decode(AppSettings::get($key));
            $activeFor = hash('sha256',MarketingAiStore::json($config));
            if (($cursor['config'] ?? '') !== $activeFor) {
                $cursor = ['config'=>$activeFor];
            }
            $seconds = $now->getTimestamp();
            if (($cursor['checked'] ?? 0)+$config['poll_minutes']*60 > $seconds ||
                ($cursor['queued'] ?? 0)+$config['cooldown_minutes']*60 > $seconds) {
                continue;
            }
            $candidate = null;
            $job = null;
            try {
                MarketingAiStore::assertAccess((int) $config['owner'],['settings.manage']);
                $open = MarketingAiStore::query("SELECT 1 FROM marketing_ai_jobs WHERE status IN ('queued','running','retry')
                    AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.investigation.scope.account_id'))=? LIMIT 1",[$account])->fetchColumn();
                if ($open) {
                    continue;
                }
                $candidate = self::candidate($kind,$config,$cursor,$now);
                $cursor['checked'] = $seconds;
                if ($candidate === null || ($cursor['event'] ?? null) === $candidate['event']) {
                    AppSettings::set($key,MarketingAiStore::json($cursor));
                    continue;
                }
                $fingerprint = hash('sha256',MarketingAiStore::json([$kind,$account,$candidate['event']]));
                $job = MarketingCampaignIntelligence::queue(['type'=>$type,'scope'=>$candidate['scope'],
                    'metric'=>$kind === 'performance_change' ? $config['metric'] : null],(int) $config['owner'],
                    'campaign_trigger:' . $fingerprint,$kind,$candidate['event']);
                $cursor['queued'] = $seconds;
                $cursor['event'] = $candidate['event'];
                if (isset($candidate['observed'])) {
                    $cursor['observed'] = $candidate['observed'];
                    $cursor['entity_id'] = $candidate['scope']['entity_id'];
                }
                AppSettings::set($key,MarketingAiStore::json($cursor));
                return $job;
            } catch (Throwable $error) {
                if ($job !== null) {
                    return $job; // The job row records the actual outcome, even if updating its cursor failed.
                }
                $code = match (true) {
                    $error instanceof MarketingAiFailure => $error->reason,
                    $error instanceof DomainException => 'trigger_queue_unavailable',
                    $error instanceof InvalidArgumentException => 'trigger_input_unavailable',
                    default => 'trigger_evaluation_failed',
                };
                AuditLog::write(self::ATTEMPT_FAILED,'marketing_ai_trigger',$kind,array_filter([
                    'account_id'=>$account,'investigation_type'=>$type,'source_reference'=>$candidate['event'] ?? null,
                    'error_code'=>$code,
                ],static fn ($value)=>$value !== null),(int) $config['owner']);
                // Keep persistent evaluation failures from creating an audit row on every cron tick.
                $cursor['checked'] = $seconds;
                try {
                    AppSettings::set($key,MarketingAiStore::json($cursor));
                } catch (Throwable) {
                    error_log('Marketing campaign trigger could not save its evaluation cursor.');
                }
            }
        }
        return null;
    }

    private static function candidate(string $kind,array $config,array $cursor,DateTimeImmutable $now): ?array
    {
        $zone = new DateTimeZone((string) (App::config()['app']['timezone'] ?? 'UTC'));
        $local = $now->setTimezone($zone);
        $scope = ['account_id'=>$config['account_id'],'level'=>'account','from'=>$local->modify('-'.$config['lookback_days'].' days')->format('Y-m-d'),
            'to'=>$local->modify('-1 day')->format('Y-m-d')];
        if (self::isClock($kind)) {
            $date = $local->format('Y-m-d');
            if ($local->format('H:i') < $config['local_time'] || ($kind==='weekly_review' && (int) $local->format('N') !== $config['weekday'])) {
                return null;
            }
            return ['scope'=>$scope,'event'=>$date];
        }
        if ($kind === 'tracking_deterioration') {
            $facts = MarketingCampaignEvidence::tracking($scope)['facts']['production_purchase_queue'];
            $drop = self::acceptanceDrop($facts,$config['minimum_observations']);
            return $drop !== null && $drop > 0 && $drop >= $config['threshold'] ?
                ['scope'=>$scope,'event'=>$scope['to']] : null;
        }
        $sync = MarketingAiStore::query('SELECT last_success_at,last_synced_date FROM meta_marketing_sync_state WHERE account_id=?',
            [$scope['account_id']])->fetch();
        $event = $sync['last_success_at'] ?? null;
        if (in_array($kind,['meta_sync','new_campaign'],true) && ($event === null || $event < $config['enabled_at'])) {
            return null;
        }
        if ($kind === 'meta_sync') {
            return ['scope'=>$scope,'event'=>$event];
        }
        if ($kind === 'new_campaign') {
            $column = MarketingAiStore::query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
                AND TABLE_NAME='meta_marketing_entities' AND COLUMN_NAME='first_observed_at_utc'")->fetchColumn();
            if (!$column) {
                return null;
            }
            $after = $cursor['observed'] ?? $config['enabled_at'];
            $entityId = $cursor['entity_id'] ?? '';
            $entity = MarketingAiStore::query("SELECT entity_id,first_observed_at_utc FROM meta_marketing_entities
                WHERE account_id=? AND entity_level='campaign' AND first_observed_at_utc <= ?
                  AND (first_observed_at_utc > ? OR (first_observed_at_utc=? AND entity_id>?))
                ORDER BY first_observed_at_utc,entity_id LIMIT 1",[$scope['account_id'],$event,$after,$after,$entityId])->fetch();
            if (!$entity) {
                return null;
            }
            $scope['level'] = 'campaign';
            $scope['entity_id'] = $entity['entity_id'];
            return ['scope'=>$scope,'event'=>$entity['entity_id'],'observed'=>$entity['first_observed_at_utc']];
        }
        $scope['to'] = min($scope['to'],$sync['last_synced_date'] ?? $scope['to']);
        $scope['from'] = (new DateTimeImmutable($scope['to'],$zone))->modify('-'.($config['lookback_days']-1).' days')->format('Y-m-d');
        $finance = $kind !== 'performance_change';
        $fields = MarketingCampaignEvidence::record($scope,null,$finance,$config['metric']);
        $signal = match ($kind) {
            'performance_change'=>self::performanceChanged($fields,$config),
            'negative_contribution'=>self::negative($fields,$config),
            'financial_deterioration'=>self::completenessDrop($fields,$config),
        };
        return $signal ? ['scope'=>$scope,'event'=>$scope['to']] : null;
    }

    private static function acceptanceDrop(array $facts,int $minimum): ?float
    {
        $current = $facts['current'] ?? [];
        $previous = $facts['previous'] ?? [];
        $count = static fn ($row)=>($row['accepted'] ?? 0)+($row['failed'] ?? 0);
        if ($count($current)<$minimum || $count($previous)<$minimum) {
            return null;
        }
        return 100*($previous['accepted']/$count($previous)-$current['accepted']/$count($current));
    }

    private static function performanceChanged(array $fields,array $config): bool
    {
        $change = $fields['comparison'][$config['metric']]['percent_change'] ?? null;
        $source = $fields['quality']['meta'];
        $prior = $fields['previous_quality']['meta'];
        $sample = 'link_ctr' === $config['metric'] ? 'impressions' : 'attributed_paid_orders';
        return $change !== null && abs($change)>0 && abs($change)>=$config['threshold']
            && $source['days_complete']===$source['days_requested']
            && $prior['days_complete']===$prior['days_requested']
            && ($fields['metrics'][$sample]['value'] ?? 0)>=$config['minimum_observations']
            && ($fields['previous'][$sample]['value'] ?? 0)>=$config['minimum_observations'];
    }

    private static function negative(array $fields,array $config): bool
    {
        $value = $fields['metrics']['contribution_after_ads']['value'];
        return $value !== null && $value < 0 && -$value >= $config['threshold'] && !$fields['quality']['missing_components']
            && ($fields['sample']['paid_orders'] ?? 0) >= $config['minimum_observations'];
    }

    private static function completenessDrop(array $fields,array $config): bool
    {
        $drop = 0.0;
        foreach (['historical_product_cost','gateway_charges','delivery_expense','partner_commissions'] as $id) {
            $current = $fields['metrics'][$id]['coverage'] ?? [];
            $previous = $fields['previous'][$id]['coverage'] ?? [];
            if (($current['observations'] ?? 0)>=$config['minimum_observations'] && ($previous['observations'] ?? 0)>=$config['minimum_observations']) {
                $drop = max($drop,100*($previous['covered']/$previous['observations']-$current['covered']/$current['observations']));
            }
        }
        return $drop>0 && $drop >= $config['threshold'];
    }
}
