<?php

declare(strict_types=1);

final class MarketingCampaignIntelligence
{
    private const CASES = [
        'entity_review'=>['campaign','advertising finance conversion','Compare the selected entity with its previous period. Explain objective, delivery and conversion.',false],
        'account_review'=>['campaign','advertising finance growth','Identify materially strong and weak parts of the account and explain the evidence behind each.',false],
        'compare_entities'=>['campaign','advertising finance creative','Compare the selected entities on equivalent dates, reporting definitions and sample sizes.',true],
        'period_comparison'=>['campaign','advertising finance growth','Explain current versus previous period changes, including changes in inputs and coverage.',false],
        'rank_entities'=>['campaign','advertising finance growth','Identify the strongest and weakest comparable candidates. Report how much of the account was evaluated.',false],
        'unexpected_change'=>['campaign','advertising conversion finance','Check timing, delivery, creative, audience, attribution delay, and downstream conversion for the observed change.',false],
        'explain_metric'=>['campaign','advertising finance conversion','Explain this metric, its source, denominator, changes, and limits. Retrieve the selected metric from PHP.',false],
        'underperformance'=>['campaign','advertising conversion creative finance','Investigate the bottleneck from delivery through cash capture and contribution before choosing a next action.',false],
        'low_roas'=>['profitability','finance advertising product','Separate falling revenue, conversion, delivery costs, offer mix, refunds and higher acquisition spend.',false],
        'high_cpa'=>['campaign','advertising conversion finance','Compare website CPA, Meta cost per purchase, and break-even CPA using compatible scopes.',false],
        'high_cac'=>['acquisition','finance advertising retention','Separate blended CAC from verified acquisition-only cost and compare against first-order economics.',false],
        'low_conversion'=>['conversion','conversion psychology product','Locate the funnel drop and compare offer, availability, delivery, checkout, payment and consent evidence.',false],
        'profitability'=>['profitability','finance product retention','Review contribution before and after advertising and verify historical cost, refund, gateway, delivery and Partner expenses.',false],
        'high_delivery_cost'=>['profitability','finance conversion local_market','Compare courier expense, delivery charges, minimum-order and free-delivery economics and observed serviceability.',false],
        'discrepancy'=>['campaign','advertising conversion finance','Compare Meta and first-party attribution, consent, event acceptance, deduplication, verified captures, refunds, timezones and incomplete periods. A discrepancy alone is insufficient grounds for a spend change.',false],
        'next_actions'=>['campaign','advertising finance growth','Prioritize reversible manual actions with clear success criteria and a review period.',false],
        'expert_review'=>['strategy','advertising finance conversion creative psychology product retention local_market growth','Review opposing explanations and identify the evidence that would change the decision.',false],
        'follow_up'=>['campaign','advertising finance conversion','Use the owner’s conversation context and recheck current evidence for the selected scope.',false],
        'high_spend_low_sales'=>['profitability','finance advertising conversion','Compare period-aligned spend, verified sales, acquisition and available contribution.',false],
        'low_click_through'=>['creative','creative advertising psychology','Test objective, placement, frequency, creative or audience explanations against impression and link-click evidence.',false],
        'low_landing_views'=>['conversion','conversion advertising creative','Investigate the gap between link clicks and landing views. Check measurement and page evidence.',false],
        'low_product_engagement'=>['conversion','conversion product psychology','Inspect landing and product engagement and test offer relevance, traffic quality and availability.',false],
        'low_add_to_cart'=>['conversion','conversion product psychology','Investigate product engagement without cart progress, including offer, assortment, availability and price hypotheses.',false],
        'low_checkout_completion'=>['conversion','conversion psychology finance','Compare strict checkout funnel with checkout and delivery diagnostics.',false],
        'payment_failures'=>['conversion','conversion finance advertising','Use payment-stage diagnostics and verified captures. Separate event counts, payment failure and cancellation.',false],
        'serviceability_dropoff'=>['conversion','conversion local_market finance','Compare recorded serviceability outcomes and the actual delivery setup. Keep local audience assumptions provisional.',false],
        'product_availability'=>['conversion','product conversion advertising','Use actual catalogue and product evidence, including observed unavailable and out-of-stock events.',false],
        'low_order_value'=>['profitability','finance product psychology','Compare order value and contribution with product mix, discounts, delivery and customer segments.',false],
        'high_refunds'=>['profitability','finance product conversion','Compare confirmed refunds on included captures, product evidence and possible alternative explanations.',false],
        'negative_contribution'=>['profitability','finance advertising product','Check which evidenced components explain negative contribution. Missing expenses remain unknown.',false],
        'low_repeat_purchase'=>['retention','retention finance product','Check maturity, observed repeat behavior and first versus repeat contribution.',false],
    ];

    public const ACTIONS = ['continue','monitor','wait_for_more_data','scale_gradually','reduce_budget','pause_for_review',
        'replace_creative','test_new_creative','change_audience_strategy','review_placement_strategy','improve_landing_page',
        'improve_product_offer','improve_delivery_economics','investigate_tracking','investigate_checkout',
        'investigate_payment_failures','retest_after_correction'];

    public static function catalogue(): array
    {
        $result = [];
        foreach (self::CASES as $id=>[$feature,$experts,$summary,$multiple]) {
            $result[$id] = ['feature'=>$feature,'experts'=>explode(' ',$experts),'focus'=>$summary,'comparison'=>$multiple];
        }
        return $result;
    }

    public static function prepare(array $input): array
    {
        $case = MarketingAiStore::choice($input['type'] ?? null,array_keys(self::CASES));
        $scope = MarketingAiStore::object($input['scope'] ?? []);
        if (array_diff(array_keys($scope),['account_id','level','entity_id','entity_ids','series_key','from','to','attribution_view']) !== []) {
            throw new InvalidArgumentException('Supply only recognized investigation scope fields.');
        }
        $level = MarketingAiStore::choice($scope['level'] ?? 'account',['account','campaign','adset','ad']);
        $account = MetaMarketingSettings::accountId($scope['account_id'] ?? null);
        if ($account === null || !MarketingAiStore::query('SELECT 1 FROM meta_marketing_accounts WHERE account_id=?',[$account])->fetchColumn()) {
            throw new InvalidArgumentException('Choose a stored Meta account.');
        }
        $ids = $scope['entity_ids'] ?? (isset($scope['entity_id']) ? [$scope['entity_id']] : []);
        if ((isset($scope['entity_ids'],$scope['entity_id'])) || !is_array($ids) || !array_is_list($ids) || count($ids)>5) {
            throw new InvalidArgumentException('Choose up to five exact Meta entities.');
        }
        $multiple = self::CASES[$case][3];
        $group = $case === 'rank_entities';
        if (($multiple && (count($ids)<2 || $level==='account')) || ($group && ($ids!==[] || $level==='account')) ||
            (!$multiple && !$group && count($ids)!==($level==='account' ? 0 : 1))) {
            throw new InvalidArgumentException('Select the account or exact entities required by this investigation.');
        }
        foreach ($ids as &$id) {
            $id = MetaMarketingSettings::id($id) ?? throw new InvalidArgumentException('Use exact numeric Meta IDs.');
            if (!MarketingAiStore::query('SELECT 1 FROM meta_marketing_entities WHERE account_id=? AND entity_level=? AND entity_id=?',
                [$account,$level,$id])->fetchColumn()) {
                throw new InvalidArgumentException('The selected entity is unavailable in this account.');
            }
        }
        unset($id);
        if (count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('Select distinct entities.');
        }
        sort($ids,SORT_STRING);
        $dates = MarketingKpis::periods(array_intersect_key($scope,array_flip(['from','to'])),new DateTimeImmutable('now'))['current'];
        $context = MarketingAiTools::context(array_intersect_key($scope,array_flip(['series_key','attribution_view']))
            + ['account_id'=>$account,'from'=>$dates['from'],'to'=>$dates['to'],'attribution_view'=>'primary']);
        if (isset($context['series_key'])) {
            MarketingKpiMeta::scope($context + ['level'=>$level]);
        }
        $metric = $input['metric'] ?? ($group ? 'website_net_roas' : null);
        if ($metric !== null) {
            $metric = MarketingAiStore::choice($metric,array_keys(MarketingKpiMetrics::definitions()+MarketingFinanceCalculations::definitions()));
        } elseif ($case === 'explain_metric') {
            throw new InvalidArgumentException('Select the metric to explain.');
        }
        if ($group && !in_array($metric,['spend','link_ctr','link_cpc','meta_cost_per_purchase','meta_roas','attributed_paid_orders',
            'website_cpa','website_net_roas','attributed_net_revenue'],true)) {
            throw new InvalidArgumentException('Choose a metric that supports entity ranking.');
        }
        return ['type'=>$case,'scope'=>$context+['level'=>$level,'entity_ids'=>$ids],'metric'=>$metric];
    }

    public static function queue(array $input,int $owner,?string $scheduleKey=null,?string $trigger=null,?string $sourceReference=null): int
    {
        $investigation = self::prepare($input);
        if ($investigation['type'] === 'follow_up' && !isset($input['conversation_id'])) {
            throw new InvalidArgumentException('Select a conversation for the follow-up investigation.');
        }
        if ($trigger !== null) {
            $investigation['trigger'] = $trigger;
            if ($sourceReference !== null) {
                $investigation['trigger_source_reference'] = $sourceReference;
            }
        }
        [$feature,$experts,$focus] = self::CASES[$investigation['type']];
        $context = $investigation['scope'];
        $ids = $context['entity_ids'];
        if (count($ids)===1) {
            $context[MetaMarketingData::LEVEL_IDS[$context['level']]] = $ids[0];
        }
        unset($context['level'],$context['entity_ids']);
        $mode = $investigation['type'] === 'expert_review' ? 'complete' :
            ($investigation['type'] === 'explain_metric' ? 'detailed' : 'deep');
        $question = MarketingAiStore::text($input['question'] ?? '',6000) ?: $focus;
        $request = array_intersect_key($input,array_flip(['conversation_id','idempotency_key','mode','model_id']));
        $policy = MarketingAiStore::feature($feature);
        $experts = array_values(array_unique([...explode(' ',$experts),...$policy['experts']]));
        return MarketingAiJobs::queue('analysis',$request+['question'=>$question,'feature'=>$feature,'context'=>$context,
            'mode'=>$mode,'experts'=>$experts],$owner,$scheduleKey,$investigation);
    }

    public static function focus(array $investigation): string
    {
        return self::CASES[$investigation['type']][2];
    }

    public static function policy(): array
    {
        return MarketingAiStore::decode(AppSettings::get('marketing_ai.campaign_decisions')) + [
            'minimum_closed_days'=>null,'minimum_clicks'=>null,'minimum_conversions'=>null,'minimum_spend'=>null,
            'minimum_entity_age_days'=>null,'maturity_delay_days'=>null,'maximum_sync_age_hours'=>null,
        ];
    }

    public static function savePolicy(array $input,int $owner): array
    {
        MarketingAiStore::assertAccess($owner,['settings.manage']);
        $new = array_fill_keys(array_keys(self::policy()),null);
        foreach (['minimum_closed_days'=>90,'minimum_clicks'=>100000000,'minimum_conversions'=>10000000,
            'minimum_entity_age_days'=>3650,'maturity_delay_days'=>60,'maximum_sync_age_hours'=>720] as $field=>$high) {
            $new[$field] = isset($input[$field]) ? MarketingAiStore::int($input[$field],$field==='maturity_delay_days' ? 0 : 1,$high) : null;
        }
        $new['minimum_spend'] = MarketingAiStore::numeric($input['minimum_spend'] ?? null,0,1000000000000);
        AppSettings::set('marketing_ai.campaign_decisions',MarketingAiStore::json($new));
        AuditLog::write('marketing_ai.campaign_decisions_saved','marketing_ai_setting','campaign_decisions',null,$owner);
        return $new;
    }
}
