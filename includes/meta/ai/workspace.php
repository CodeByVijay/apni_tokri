<?php

declare(strict_types=1);

final class MarketingAiWorkspace
{
    public static function range(array $input): array
    {
        $now = new DateTimeImmutable('now');
        $range = MarketingKpis::periods(array_intersect_key($input,array_flip(['period','from','to'])),$now)['current'];
        if ($range['includes_today']) {
            // Activity timestamps are stored to the second. Include records created this second.
            $end = $now->modify('+1 second');
            $range['utc_end'] = $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $range['payment_end'] = $end->setTimezone(new DateTimeZone('+05:30'))->format('Y-m-d H:i:s');
        }
        return $range;
    }

    public static function period(array $range): array
    {
        return array_intersect_key($range,array_flip(['from','to','timezone','as_of_utc','includes_today']));
    }

    public static function scope(array $input,int $actor,string $default='owner'): string
    {
        $scope = MarketingAiStore::choice($input['scope'] ?? $default,['owner','workspace']);
        MarketingAiStore::assertAccess($actor,$scope === 'workspace' ? ['settings.manage'] : []);
        return $scope;
    }

    public static function overview(array $input,int $actor): array
    {
        $scope = self::scope($input,$actor);
        $range = self::range($input);
        $owner = $scope === 'owner' ? $actor : null;
        return Database::transaction(static function () use ($scope,$range,$owner,$actor): array {
            $ownerFilter = $owner === null ? '' : ' AND owner_id=?';
            $parameters = [$range['utc_start'],$range['utc_end'],...($owner === null ? [] : [$owner])];
            $rows = MarketingAiStore::query("SELECT kind,status,COUNT(*) AS n FROM marketing_ai_jobs
                WHERE created_at>=? AND created_at<? $ownerFilter GROUP BY kind,status",$parameters)->fetchAll();
            $states = ['queued','running','retry','completed','failed','cancelled'];
            $groups = array_fill_keys(['analysis','verify','discover'],array_fill_keys($states,0));
            foreach ($rows as $row) {
                $groups[$row['kind']][$row['status']] = (int) $row['n'];
            }
            $jobs = array_fill_keys($states,0);
            foreach ($groups as $counts) {
                foreach ($counts as $status=>$count) {
                    $jobs[$status] += $count;
                }
            }
            $conversations = MarketingAiStore::query("SELECT COUNT(*) FROM marketing_ai_conversations
                WHERE created_at>=? AND created_at<? $ownerFilter",$parameters)->fetchColumn();
            $configuration = null;
            $usage = ['state'=>'restricted','totals'=>null];
            if (in_array('settings.manage',MarketingAiStore::perms($actor),true)) {
                $configuration = [
                    'enabled'=>MarketingAiStore::global()['enabled'],'live_requests_enabled'=>MarketingAiHttp::liveEnabled(),
                    'providers'=>self::configurationCounts('providers'),
                    'models'=>self::configurationCounts('models'),
                    'enabled_experts'=>count(array_filter(array_keys(MarketingAiStore::EXPERTS),
                        static fn ($expert)=>MarketingAiStore::expert($expert)['enabled'])),
                ];
                [$where,$args] = self::usageFilter([],$owner,$range);
                $usage = ['state'=>'available','totals'=>self::usageTotals($where,$args)];
            }
            return ['scope'=>$scope,'period'=>self::period($range),'configuration'=>$configuration,
                'jobs'=>['total'=>array_sum($jobs),'by_status'=>$jobs,'by_kind'=>$groups,'date_basis'=>'created_at'],
                'conversations'=>['total'=>(int) $conversations,'date_basis'=>'created_at'],
                'recommendations'=>MarketingAiReviews::totals($range,$owner)+['date_basis'=>'job_finished_at'],
                'usage'=>$usage];
        });
    }

    private static function configurationCounts(string $kind): array
    {
        // Only the two module inventory tables are passed by the caller.
        $from = $kind === 'providers' ? 'marketing_ai_providers p WHERE p.removed_at IS NULL' :
            'marketing_ai_models p JOIN marketing_ai_providers provider ON provider.id=p.provider_id
                WHERE p.removed_at IS NULL AND provider.removed_at IS NULL';
        $row = MarketingAiStore::query("SELECT COUNT(*) AS total,COUNT(CASE WHEN p.active=1 THEN 1 END) AS active FROM $from")->fetch();
        return array_map('intval',$row);
    }

    private const USAGE_FROM = ' FROM marketing_ai_usage u LEFT JOIN marketing_ai_jobs j ON j.id=u.job_id';
    private const USAGE_TOTALS = 'COUNT(*) AS requests, COUNT(input_tokens) AS input_token_reports,
        COUNT(output_tokens) AS output_token_reports, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens,
        COUNT(CASE WHEN input_tokens IS NOT NULL AND output_tokens IS NOT NULL THEN 1 END) AS complete_token_reports,
        SUM(CASE WHEN input_tokens IS NOT NULL AND output_tokens IS NOT NULL THEN input_tokens+output_tokens END) AS total_reported_tokens,
        COUNT(CASE WHEN u.status=\'success\' THEN 1 END) AS successful_requests,
        COUNT(CASE WHEN u.status=\'reserved\' THEN 1 END) AS reserved_requests,
        COUNT(CASE WHEN u.status NOT IN (\'success\',\'reserved\') THEN 1 END) AS failed_requests,
        COUNT(estimated_cost) AS priced_requests';

    public static function usage(array $input,int $actor,int $page): array
    {
        MarketingAiStore::assertAccess($actor,['settings.manage']);
        $scope = self::scope($input,$actor,'workspace');
        $range = isset($input['period']) || isset($input['from']) || isset($input['to']) ? self::range($input) : null;
        if (isset($input['conversation_id'])) {
            MarketingAiJobs::conversation(MarketingAiStore::id($input['conversation_id']),$actor);
            $scope = 'owner';
        }
        [$where,$arguments] = self::usageFilter($input,$scope === 'owner' ? $actor : null,$range);
        $summary = MarketingAiStore::choice($input['summary'] ?? '0',['0','1']) === '1';
        $group = isset($input['group_by']) ? MarketingAiStore::choice($input['group_by'],['provider','model','expert']) : null;
        $offset = ($page-1)*25;
        return Database::transaction(static function () use ($scope,$range,$where,$arguments,$summary,$group,$page,$offset): array {
            $rows = MarketingAiStore::query("SELECT u.id,u.job_id,u.provider_id,u.model_id,p.name AS provider_name,m.name AS model_name,
                u.feature,u.expert,u.retry_no,u.created_at,u.input_tokens,u.output_tokens,u.tool_calls,u.duration_ms,u.status,u.estimated_cost,u.cost_currency"
                . self::USAGE_FROM . " LEFT JOIN marketing_ai_providers p ON p.id=u.provider_id
                LEFT JOIN marketing_ai_models m ON m.id=u.model_id $where ORDER BY u.id DESC LIMIT 25 OFFSET $offset",$arguments)->fetchAll();
            $result = ['rows'=>$rows,'page'=>$page,'page_size'=>25,'scope'=>$scope,'period'=>$range === null ? null : self::period($range)];
            if ($summary || $group !== null) {
                $result['summary'] = self::usageTotals($where,$arguments,$group);
            }
            return $result;
        });
    }

    private static function usageFilter(array $input,?int $owner,?array $range): array
    {
        $conditions = ['TRUE'];
        $args = [];
        if ($owner !== null) {
            $conditions[] = 'j.owner_id=?';
            $args[] = $owner;
        }
        if ($range !== null) {
            $conditions[] = 'u.created_at>=? AND u.created_at<?';
            array_push($args,$range['utc_start'],$range['utc_end']);
        }
        foreach (['provider_id'=>'u.provider_id','model_id'=>'u.model_id','job_id'=>'u.job_id','conversation_id'=>'j.conversation_id',
            'feature'=>'u.feature','expert'=>'u.expert'] as $name=>$field) {
            if (isset($input[$name])) {
                $conditions[] = "$field=?";
                $args[] = in_array($name,['feature','expert'],true) ? MarketingAiStore::text($input[$name],32,true) :
                    MarketingAiStore::int($input[$name],$name === 'model_id' ? 0 : 1,PHP_INT_MAX);
            }
        }
        return [' WHERE ' . implode(' AND ',$conditions),$args];
    }

    private static function usageTotals(string $where,array $args,?string $group=null): array
    {
        $columns = self::USAGE_TOTALS;
        $query = self::USAGE_FROM . $where;
        $totals = MarketingAiStore::query("SELECT $columns" . $query,$args)->fetch();
        $totals = array_map(static fn ($value)=>$value === null ? null : (int) $value,$totals);
        $totals['cost_by_currency'] = MarketingAiStore::query("SELECT u.cost_currency AS currency,
            COUNT(*) AS priced_requests,SUM(u.estimated_cost) AS estimated_cost" . $query
            . ' AND u.estimated_cost IS NOT NULL AND u.cost_currency IS NOT NULL GROUP BY u.cost_currency ORDER BY u.cost_currency',$args)->fetchAll();
        if ($group !== null) {
            $field = ['provider'=>'u.provider_id','model'=>'u.model_id','expert'=>'u.expert'][$group];
            $totals['group_by'] = $group;
            $totals['groups'] = MarketingAiStore::query("SELECT $field AS group_key,$columns" . $query
                . ' GROUP BY group_key ORDER BY requests DESC,group_key',$args)->fetchAll();
        }
        return $totals;
    }
}
