<?php

declare(strict_types=1);

final class MarketingCampaignEvidence
{
    public const FACETS = ['performance','financial','tracking','ranking'];
    private const CORE = ['spend','impressions','reach','frequency','link_clicks','link_ctr','link_cpc','cpm','landing_page_views',
        'landing_page_view_rate','meta_purchases','meta_purchase_value','meta_cost_per_purchase','meta_roas',
        'attributed_paid_orders','attributed_gross_paid_value','attributed_confirmed_refunds','attributed_net_revenue',
        'attributed_new_customers','attributed_returning_customers','website_cpa','website_net_roas','blended_cac'];

    public static function read(array $investigation,string $facet,?string $target=null,int $page=1): array
    {
        $scope = $investigation['scope'];
        if ($facet === 'tracking') {
            return self::tracking($scope);
        }
        if ($facet === 'ranking') {
            return self::ranking($investigation,$page);
        }
        $records = [];
        $ids = $scope['entity_ids'];
        if ($target !== null && !in_array($target,$ids,true)) {
            throw new MarketingAiFailure('tool_denied');
        }
        if (count($ids)>2 && $target === null) {
            throw new InvalidArgumentException('Select one of the queued entities to read its evidence.');
        }
        if ($target !== null) {
            $ids = [$target];
        }
        foreach ($ids === [] ? [null] : $ids as $id) {
            $records[] = self::record($scope,$id,$facet === 'financial',$investigation['metric']);
        }
        $period = array_intersect_key($scope,array_flip(['from','to','attribution_view']));
        return ['state'=>array_filter($records,static fn ($row)=>$row['state'] !== 'missing') ? 'partial' : 'missing',
            'facet'=>$facet,'period'=>$period,'records'=>$records];
    }

    public static function record(array $scope,?string $id,bool $financial,?string $metric=null): array
    {
        $query = array_intersect_key($scope,array_flip(['account_id','level','from','to','series_key','attribution_view']));
        if ($id !== null) {
            $query['entity_id'] = $id;
        } elseif ($query['level'] !== 'account') {
            $query['level'] = 'account';
        }
        $facts = $financial ? MarketingFinanceReports::report($query+['scope'=>'meta']) : MarketingKpis::report($query);
        $period = $facts['periods']['current'];
        $current = $facts['current'];
        $previous = $facts['previous'];
        $keys = array_keys($current['metrics']);
        if (!$financial) {
            $keys = array_unique([...self::CORE,...($metric === null ? [] : [$metric])]);
        }
        $quality = $financial ? array_intersect_key($current['quality'],array_flip(['missing_components','advertising','expense_freshness_utc'])) :
            self::kpiQuality($current['quality']);
        $metrics = self::metrics(array_intersect_key($current['metrics'],array_fill_keys($keys,true)));
        return [
            'state'=>array_filter($metrics,static fn ($value)=>$value['value'] !== null) ? 'partial' : 'missing',
            'basis'=>$facts['attribution_basis'] ?? $facts['attribution_view'],
            'scope'=>array_intersect_key($query,array_flip(['account_id','level','entity_id','from','to','series_key','attribution_view'])),
            'period'=>array_intersect_key($period,array_flip(['from','to','timezone','days','includes_today','calendar_end_utc'])),
            'previous_period'=>array_intersect_key($facts['periods']['previous'],array_flip(['from','to','timezone'])),
            'metadata'=>$financial || $id === null ? null : self::metadata($scope['account_id'],$scope['level'],$id),
            'metrics'=>$metrics,
            'previous'=>self::metrics(array_intersect_key($previous['metrics'],array_fill_keys($keys,true))),
            'comparison'=>array_intersect_key($facts['comparison'],array_fill_keys($keys,true)),
            'sample'=>$current['sample'] ?? null,
            'previous_sample'=>$previous['sample'] ?? null,
            'quality'=>$quality,
            'previous_quality'=>$financial ? null : self::kpiQuality($previous['quality']),
            'freshness_utc'=>$facts['freshness_utc'] ?? $quality['meta']['freshness_utc'] ?? null,
        ];
    }

    private static function metadata(string $account,string $level,string $id): ?array
    {
        $data = MarketingAiStore::query('SELECT campaign_id,adset_id,effective_status,attributes,synced_at
            FROM meta_marketing_entities WHERE account_id=? AND entity_level=? AND entity_id=?',[$account,$level,$id])->fetch();
        if (!$data) {
            return null;
        }
        $attrs = MarketingAiStore::decode($data['attributes']);
        $data['attributes'] = array_intersect_key($attrs,array_flip(['objective','optimization_goal','billing_event','created_time',
            'updated_time','start_time','end_time','attribution_spec']));
        if ($level !== 'campaign' && $data['campaign_id'] !== null) {
            $parent = MarketingAiStore::query("SELECT attributes FROM meta_marketing_entities WHERE account_id=? AND entity_level='campaign' AND entity_id=?",
                [$account,$data['campaign_id']])->fetchColumn();
            $data['attributes']['campaign_objective'] = MarketingAiStore::decode($parent ?: null)['objective'] ?? null;
        }
        if ($level === 'ad' && $data['adset_id'] !== null) {
            $parent = MarketingAiStore::query("SELECT attributes FROM meta_marketing_entities WHERE account_id=? AND entity_level='adset' AND entity_id=?",
                [$account,$data['adset_id']])->fetchColumn();
            $data['attributes']['attribution_spec'] = MarketingAiStore::decode($parent ?: null)['attribution_spec'] ?? null;
        }
        return $data;
    }

    private static function kpiQuality(array $quality): array
    {
        $fields = array_flip(['state','reason','days_requested','days_complete','days_published','attribution_basis','freshness_utc',
            'currency','timezone','coverage','analytics_enabled','attribution_enabled','followup_complete']);
        return array_map(static fn ($source)=>array_intersect_key($source,$fields),$quality);
    }

    private static function metrics(array $metrics): array
    {
        $fields = array_flip(['value','state','reason','unit','currency','freshness_utc','coverage','is_zero']);
        return array_map(static fn ($metric)=>array_intersect_key($metric,$fields),$metrics);
    }

    private static function ranking(array $investigation,int $page): array
    {
        $scope = $investigation['scope'];
        if ($scope['entity_ids'] !== []) {
            throw new InvalidArgumentException('Rankings do not expand an explicitly selected entity scope.');
        }
        $level = $scope['level'] === 'account' ? 'campaign' : $scope['level'];
        $query = array_intersect_key($scope,array_flip(['account_id','from','to','series_key','attribution_view']))
            + ['level'=>$level,'report'=>'groups','group_by'=>'entity','page_size'=>100,'page'=>$page];
        $rows = MarketingKpis::report($query)['groups']['rows'];
        $metric = $investigation['type'] === 'rank_entities' ? $investigation['metric'] : 'website_net_roas';
        $valid = [];
        foreach ($rows as $row) {
            $value = $row['metrics'][$metric] ?? [];
            if (($value['value'] ?? null) === null || !in_array($value['state'],['available','actual_zero','partial_data'],true)) {
                continue;
            }
            $valid[] = ['scope'=>['account_id'=>$scope['account_id'],'level'=>$level,'entity_id'=>$row['entity_id'],
                'from'=>$scope['from'],'to'=>$scope['to']],'metrics'=>self::metrics([$metric=>$value])];
        }
        usort($valid,static fn ($left,$right)=>$left['metrics'][$metric]['value'] <=> $right['metrics'][$metric]['value']);
        return ['state'=>$valid === [] ? 'missing' : 'partial','facet'=>'ranking','metric'=>$metric,'rows_evaluated'=>count($rows),
            'entities_with_metric'=>count($valid),'page'=>$page,'next_page'=>count($rows)===100 && $page<100 ? $page+1 : null,
            'possibly_truncated'=>count($rows)===100 || $page>1,
            'high_values'=>array_reverse(array_slice($valid,-5)),'low_values'=>array_slice($valid,0,5)];
    }

    public static function tracking(array $scope): array
    {
        $periods = MarketingKpis::periods($scope,new DateTimeImmutable('now'));
        $stats = [];
        $ready = MetaAdsSettings::effectiveDatasetId() !== null && MetaCapi::tableReady();
        if ($ready) {
            foreach (['current','previous'] as $window) {
                $range = $periods[$window];
                $stats[$window] = self::acceptance($range);
            }
        }
        $sync = MetaMarketingReports::diagnostics($scope['account_id']);
        return ['state'=>$ready ? 'partial' : 'missing','facet'=>'tracking',
            'scope'=>['account_id'=>$scope['account_id'],'from'=>$scope['from'],'to'=>$scope['to']],
            'facts'=>['pixel_configured'=>MetaAdsSettings::pixelConfigured(),'pixel_enabled'=>MetaAdsSettings::pixelEnabled(),
                'capi_enabled'=>MetaAdsSettings::capiEnabled(),'tracking_mode'=>MetaAdsSettings::mode(),
                'production_purchase_queue'=>$stats,'last_successful_sync_utc'=>$sync['last_success_at'] ?? null,
                'last_partial_sync_utc'=>$sync['last_partial_at'] ?? null,'last_synced_date'=>$sync['last_synced_date'] ?? null,
                'requested_meta_windows'=>MetaMarketingSettings::config()['account_id'] === $scope['account_id']
                    ? MetaMarketingSettings::config()['attribution_windows'] : null,
                'deduplication_basis'=>'One local queue row per deterministic Purchase event ID shared by eligible browser and CAPI paths.',
                'limitation'=>'The current store dataset is used. Its ownership by the selected ad account and live browser delivery, consent coverage, or Meta deduplication are not verified by this report.']];
    }

    private static function acceptance(array $range): array
    {
        $row = MarketingAiStore::query("SELECT COUNT(*) AS rows_seen,
            COUNT(CASE WHEN status='sent' THEN 1 END) AS accepted,
            COUNT(CASE WHEN status='failed' AND next_attempt_at IS NULL THEN 1 END) AS failed,
            COUNT(CASE WHEN status IN ('pending','processing') OR (status='failed' AND next_attempt_at IS NOT NULL) THEN 1 END) AS waiting,
            COUNT(CASE WHEN status='suppressed' THEN 1 END) AS suppressed,
            COUNT(CASE WHEN status='browser_only' THEN 1 END) AS browser_only,
            COUNT(CASE WHEN browser_claimed_at IS NOT NULL THEN 1 END) AS browser_claims,
            COUNT(CASE WHEN status='sent' AND browser_claimed_at IS NOT NULL THEN 1 END) AS accepted_with_browser_claim
            FROM meta_capi_events WHERE dataset_id=? AND tracking_mode='production' AND tracking_environment='production'
                AND created_at>=? AND created_at<?",
            [MetaAdsSettings::effectiveDatasetId(),$range['payment_start'],$range['payment_end']])->fetch();
        return array_map('intval',$row);
    }
}
