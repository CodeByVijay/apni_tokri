<?php

declare(strict_types=1);

final class MarketingCampaignDecisions
{
    public static function schema(): array
    {
        $schema = MarketingAiSafety::schema();
        $string = ['type'=>'string'];
        $strings = ['type'=>'array','items'=>$string];
        $object = static fn (array $fields): array => ['type'=>'object','additionalProperties'=>false,
            'properties'=>$fields,'required'=>array_keys($fields)];
        $schema['properties']['recommended_actions']['items'] = $object([
            'type'=>['type'=>'string','enum'=>MarketingCampaignIntelligence::ACTIONS],
            'target_id'=>$string,'priority'=>['type'=>'string','enum'=>['high','medium','low']],
            'action'=>$string,'reasoning_summary'=>$string,'evidence_refs'=>$strings,
            'supporting_metrics'=>['type'=>'array','items'=>$object(['evidence_ref'=>$string,'metric_id'=>$string])],
            'alternative_explanations'=>$strings,'expected_benefit'=>$string,'risk'=>$string,
            'confidence_limitations'=>$strings,'missing_information'=>$strings,'manual_action'=>$string,
            'success_measure'=>$string,'review_period'=>$string,
        ]);
        $schema['properties']['hypothesis_assessments'] = ['type'=>'array','items'=>$object([
            'hypothesis'=>$string,'evidence_refs'=>$strings,'counter_evidence_refs'=>$strings,
            'missing_information'=>$strings,'validation_step'=>$string,
        ])];
        $schema['required'] = array_keys($schema['properties']);
        return $schema;
    }

    public static function result(string $text,array $evidence,string $key,array $investigation): array
    {
        $result = MarketingAiSafety::result($text,$evidence,$key,self::schema());
        foreach ($result['hypothesis_assessments'] as $item) {
            self::references([...$item['evidence_refs'],...$item['counter_evidence_refs']],$evidence);
            if (trim($item['hypothesis']) === '' || trim($item['validation_step']) === '' ||
                ($item['counter_evidence_refs'] === [] && $item['missing_information'] === [])) {
                throw new MarketingAiFailure('invalid_evidence_references');
            }
        }
        $decisions = [];
        $scope = $investigation['scope'];
        foreach ($result['recommended_actions'] as &$action) {
            self::references($action['evidence_refs'],$evidence);
            if (in_array('',array_map('trim',array_intersect_key($action,array_flip([
                'action','reasoning_summary','expected_benefit','risk','manual_action','success_measure','review_period',
            ]))),true) || preg_match('/\d\s*(?:%|percent|per cent)/iu',$action['expected_benefit'])) {
                throw new MarketingAiFailure('invalid_structured_output');
            }
            $target = self::target($action['target_id'],$scope,$evidence);
            $resolved = [];
            foreach ($action['supporting_metrics'] as $source) {
                $reference = $source['evidence_ref'];
                $metric = $source['metric_id'];
                if (!in_array($reference,$action['evidence_refs'],true) || !isset($evidence[$reference])) {
                    throw new MarketingAiFailure('invalid_evidence_references');
                }
                $measured = self::findMetric($evidence[$reference]['data'],$metric,$target);
                if ($measured === null || ($measured['value'] ?? null) === null) {
                    throw new MarketingAiFailure('invalid_evidence_references');
                }
                $resolved[] = $source + ['measured'=>$measured];
            }
            $diagnostic = in_array($action['type'],['monitor','wait_for_more_data','investigate_tracking','investigate_checkout',
                'investigate_payment_failures','retest_after_correction'],true);
            if (!$diagnostic && $resolved === []) {
                throw new MarketingAiFailure('invalid_evidence_references');
            }
            $id = $target['entity_id'];
            $decisionKey = $id ?? 'account';
            $decision = $decisions[$decisionKey] ??= self::evaluate($scope,$id);
            $action['supporting_metrics'] = $resolved;
            $action['target'] = $target;
            $action['financial_impact'] = $decision['financial_impact'];
            $action['decision_safety'] = $decision['safety'];
            $spendChange = in_array($action['type'],['scale_gradually','reduce_budget','pause_for_review'],true);
            $approved = $action['type'] === 'scale_gradually' ? $decision['safety']['scale_eligible'] : $decision['safety']['reduction_eligible'];
            if ($spendChange && (!$approved || $resolved === [])) {
                $action['withheld_type'] = $action['type'];
                $action['type'] = 'wait_for_more_data';
                $action['action'] = 'Review the missing decision evidence before changing spend.';
                $action['manual_action'] = 'Open the scoped results and verify the evidence listed in decision_safety.';
                $action['expected_benefit'] = 'A spend decision grounded in comparable results and recorded costs.';
                $action['reasoning_summary'] = 'The proposed spend change did not meet the configured decision safeguards.';
                $action['success_measure'] = 'Decision inputs and reporting coverage meet the configured checks.';
                $action['review_period'] = 'After the next eligible closed reporting period';
                $action['risk'] = 'Changing spend without adequate evidence can obscure the underlying cause.';
            }
            unset($action['target_id']);
        }
        unset($action);
        $result['investigation'] = $investigation;
        $result['review_status'] = 'pending_review';
        $result['data_freshness'] = [];
        foreach ($evidence as $reference=>$entry) {
            $data = $entry['data'];
            $sourceTimes = array_column($data['records'] ?? [],'freshness_utc');
            $sourceTimes[] = $data['freshness_utc'] ?? $data['facts']['last_successful_sync_utc'] ?? null;
            $result['data_freshness'][$reference] = ['read_at_utc'=>$entry['observed_at_utc'],
                'source_times_utc'=>array_values(array_unique(array_filter($sourceTimes)))];
        }
        return $result;
    }

    private static function references(array $references,array $evidence): void
    {
        foreach ($references as $reference) {
            if (!isset($evidence[$reference])) {
                throw new MarketingAiFailure('invalid_evidence_references');
            }
        }
    }

    private static function target(string $id,array $scope,array $evidence): array
    {
        if ($id === '' && $scope['level'] === 'account') {
            return ['account_id'=>$scope['account_id'],'level'=>'account','entity_id'=>null];
        }
        if (in_array($id,$scope['entity_ids'],true)) {
            return ['account_id'=>$scope['account_id'],'level'=>$scope['level'],'entity_id'=>$id];
        }
        if ($scope['entity_ids'] === [] && $id !== '') {
            foreach ($evidence as $entry) {
                $data = $entry['data'];
                if (($data['facet'] ?? null) !== 'ranking') {
                    continue;
                }
                foreach ([...$data['high_values'],...$data['low_values']] as $row) {
                    $target = $row['scope'];
                    if ($target['entity_id'] === $id && $target['account_id'] === $scope['account_id']) {
                        return array_intersect_key($target,array_flip(['account_id','level','entity_id']));
                    }
                }
            }
        }
        throw new MarketingAiFailure('invalid_evidence_references');
    }

    private static function findMetric(array $record,string $metric,array $target): ?array
    {
        $scope = $record['scope'] ?? [];
        if (($scope['account_id'] ?? null) === $target['account_id'] && ($scope['level'] ?? null) === $target['level'] &&
            ($scope['entity_id'] ?? null) === $target['entity_id'] && isset($record['metrics'][$metric])) {
            return $record['metrics'][$metric];
        }
        foreach (['records','high_values','low_values'] as $group) {
            foreach ($record[$group] ?? [] as $child) {
                $found = self::findMetric($child,$metric,$target);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    public static function evaluate(array $scope,?string $id): array
    {
        if ($id !== null && !in_array($id,$scope['entity_ids'],true)) {
            return ['financial_impact'=>null,'safety'=>['scale_eligible'=>false,'reduction_eligible'=>false,
                'limitations'=>['open_an_exact_entity_investigation']]];
        }
        $performance = MarketingCampaignEvidence::record($scope,$id,false);
        $finance = MarketingCampaignEvidence::record($scope,$id,true);
        $policy = MarketingCampaignIntelligence::policy();
        $metrics = $performance['metrics'];
        $period = $performance['period'];
        $meta = $performance['quality']['meta'];
        $financial = $finance['metrics'];
        $checked = [];
        foreach (['minimum_closed_days'=>$period['days'],'minimum_clicks'=>$metrics['link_clicks']['value'],
            'minimum_conversions'=>$metrics['attributed_paid_orders']['value'],'minimum_spend'=>$metrics['spend']['value']] as $setting=>$observed) {
            if ($policy[$setting] === null || $observed === null || $observed < $policy[$setting]) {
                $checked[] = $setting;
            }
        }
        $now = time();
        $end = strtotime($period['calendar_end_utc'].' UTC');
        $fresh = isset($meta['freshness_utc']) ? strtotime($meta['freshness_utc'].' UTC') : false;
        if ($period['includes_today'] || $policy['maturity_delay_days'] === null || $now-$end < $policy['maturity_delay_days']*86400) {
            $checked[] = 'closed_period_and_attribution_delay';
        }
        if (!$fresh || $policy['maximum_sync_age_hours'] === null || $now-$fresh > $policy['maximum_sync_age_hours']*3600 ||
            ($meta['days_complete'] ?? 0) !== $period['days']) {
            $checked[] = 'complete_and_fresh_meta_period';
        }
        $attrs = $performance['metadata']['attributes'] ?? [];
        $created = self::timestamp($attrs['created_time'] ?? null);
        $updated = self::timestamp($attrs['updated_time'] ?? null);
        if ($id === null || !$created || $policy['minimum_entity_age_days'] === null ||
            $end-$created < $policy['minimum_entity_age_days']*86400) {
            $checked[] = 'minimum_entity_age_days';
        }
        if ($updated && ($updated >= $end || ($policy['maturity_delay_days'] !== null && $now-$updated < $policy['maturity_delay_days']*86400))) {
            $checked[] = 'recent_entity_change';
        }
        $status = $performance['metadata']['effective_status'] ?? null;
        if ($status !== null && $status !== 'ACTIVE') {
            $checked[] = 'current_entity_delivery_status';
        }
        if ($performance['quality']['cross']['state'] !== 'partial_data') {
            $checked[] = 'cross_source_compatibility';
        }
        $after = $financial['contribution_after_ads']['value'] ?? null;
        if ($after === null || !empty($finance['quality']['missing_components']) ||
            !in_array($financial['contribution_after_ads']['state'],['available','actual_zero','partial_data'],true)) {
            $checked[] = 'complete_financial_evidence';
        }
        $impact = $after === null || !empty($finance['quality']['missing_components']) ? null : [
            'basis'=>'historical_attributed_contribution_estimate','currency'=>'INR','period'=>$finance['period'],
            'metrics'=>array_intersect_key($financial,array_flip(['refund_adjusted_revenue','contribution_before_ads','contribution_after_ads',
                'first_order_contribution','repeat_order_contribution','break_even_cpa','break_even_cac','break_even_roas'])),
        ];
        return ['financial_impact'=>$impact,'safety'=>['scale_eligible'=>$checked === [] && $after > 0,
            'reduction_eligible'=>$checked === [] && $after < 0,'limitations'=>$checked]];
    }

    private static function timestamp(?string $value): int|false
    {
        return $value === null || $value === '' ? false : strtotime($value);
    }
}
