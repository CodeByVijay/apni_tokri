<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/finance/reports.php';

final class MarketingAiTools
{
    private const MAP = [
        'get_marketing_overview'=>['kpi','overview',null,null],
        'get_campaign_performance'=>['kpi','overview','campaign',null],
        'compare_campaigns'=>['kpi','overview','campaign',null],
        'get_adset_performance'=>['kpi','overview','adset',null],
        'get_ad_performance'=>['kpi','overview','ad',null],
        'get_audience_performance'=>['kpi','groups','ad','audience'],
        'get_placement_performance'=>['kpi','groups','ad','placement'],
        'get_marketing_data_quality'=>['kpi','quality',null,null],
        'get_conversion_funnel'=>['kpi','overview',null,null],
        'get_website_traffic'=>['kpi','overview',null,null],
        'get_landing_page_performance'=>['kpi','landings',null,null],
        'get_checkout_diagnostics'=>['website','checkout',null,null],
        'get_payment_diagnostics'=>['website','payment',null,null],
        'get_delivery_diagnostics'=>['website','delivery',null,null],
        'get_attributed_orders'=>['kpi','overview',null,null],
        'get_product_performance'=>['kpi','products',null,null],
        'get_product_profitability'=>['finance','groups',null,'product'],
        'get_marketing_profitability'=>['finance','overview',null,null],
        'get_campaign_profitability'=>['finance','overview','campaign',null],
        'get_order_economics'=>['finance','order',null,null],
        'get_delivery_economics'=>['finance','groups',null,'zone'],
        'get_customer_acquisition_economics'=>['finance','cohort',null,null],
        'get_customer_retention'=>['finance','cohort',null,null],
        'calculate_break_even'=>['finance','overview',null,null],
        'simulate_marketing_budget'=>['context','simulate',null,null],
        'get_financial_data_quality'=>['finance','quality',null,null],
        'get_business_context'=>['context','business',null,null],
        'get_product_catalogue_summary'=>['context','catalogue',null,null],
        'get_serviceability_summary'=>['context','serviceability',null,null],
        'get_marketing_targets'=>['context','targets',null,null],
    ];

    private const FIELDS = [
        'from'=>['type'=>'string','description'=>'Inclusive ISO date.'],
        'to'=>['type'=>'string','description'=>'Inclusive ISO date.'],
        'account_id'=>['type'=>'string'], 'series_key'=>['type'=>'string'], 'entity_id'=>['type'=>'string'],
        'campaign_ids'=>['type'=>'array','items'=>['type'=>'string']],
        'product_id'=>['type'=>'integer'],'variant_id'=>['type'=>'integer'],'zone_id'=>['type'=>'integer'],
        'observation_days'=>['type'=>'integer'],'target_margin_pct'=>['type'=>'number'],
        'attribution_view'=>['type'=>'string','enum'=>['primary','first_touch','last_touch']],
        'group_by'=>['type'=>'string','enum'=>['zone','basket','distance','delivery_charge','basket_size','product','variant']],
    ];

    private static function fields(string $name, array $definition): array
    {
        [$service,$report,$level] = $definition;
        if ($service === 'context') {
            return $report === 'simulate' ? ['scenarios'] : [];
        }
        $base = ['from','to','account_id','series_key','attribution_view'];
        if ($name === 'compare_campaigns') {
            return [...$base,'campaign_ids'];
        }
        if ($level !== null && in_array($level,['campaign','adset'],true) || $name === 'get_ad_performance') {
            $base[] = 'entity_id';
        }
        return match($name) {
            'get_product_performance','get_product_profitability' => [...$base,'product_id','variant_id'],
            'get_order_economics' => ['from','to'],
            'get_delivery_economics' => [...$base,'zone_id','group_by'],
            'get_customer_acquisition_economics','get_customer_retention'=>[...$base,'observation_days'],
            'calculate_break_even'=>[...$base,'target_margin_pct'],
            default=>$base,
        };
    }

    public static function specifications(array $permissions, array $context): array
    {
        $output = [];
        foreach (self::MAP as $tool=>$definition) {
            if ($tool === 'get_order_economics' && (!in_array('orders.manage',$permissions,true) || !isset($context['order_id']))) {
                continue;
            }
            $schema = array_intersect_key(self::FIELDS,array_fill_keys(self::fields($tool,$definition),true));
            if ($tool === 'simulate_marketing_budget') {
                $scenarioFields = array_fill_keys(['ad_budget','expected_orders','expected_sessions','conversion_rate_pct',
                    'gross_product_aov','product_margin_pct','delivery_expense_per_order','discount_per_order','gateway_charge_per_order',
                    'delivery_charged_per_order','partner_commission_per_order','target_margin_pct','expected_cac','expected_new_customers'],['type'=>'number']);
                $scenario = ['type'=>'object','properties'=>$scenarioFields,'additionalProperties'=>false];
                $schema['scenarios'] = ['type'=>'object','properties'=>array_fill_keys(['conservative','expected','optimistic'],$scenario),
                    'additionalProperties'=>false];
            }
            $description = ucfirst(str_replace('_',' ',$tool)) . '. Returns selected read-only evidence and coverage.';
            if ($tool === 'get_attributed_orders') {
                $description .= ' Returns aggregate paid-order metrics only.';
            } elseif ($tool === 'get_order_economics') {
                $description .= ' Uses the order already selected by the administrator. No order identifier argument is needed.';
            } elseif ($tool === 'simulate_marketing_budget') {
                $description .= ' Assumptions only; this operation has no financial or advertising side effects.';
            }
            $output[] = ['name'=>$tool,'description'=>$description,'input_schema'=>[
                'type'=>'object','properties'=>(object) $schema,'additionalProperties'=>false,
            ]];
        }
        if (isset($context['investigation'])) {
            $output[] = ['name'=>'get_investigation_evidence','description'=>'Read comparable evidence for the exact queued investigation. Choose performance, financial, tracking, or ranking.',
                'input_schema'=>['type'=>'object','properties'=>['facet'=>['type'=>'string','enum'=>MarketingCampaignEvidence::FACETS],
                    'entity_id'=>['type'=>'string','description'=>'A selected exact entity ID. Required when more than two entities are selected.'],
                    'page'=>['type'=>'integer','description'=>'Ranking only. Request another page when the result gives a next page.']],
                    'required'=>['facet'],'additionalProperties'=>false]];
        }
        return $output;
    }

    public static function context($input): array
    {
        $input = MarketingAiStore::object($input);
        $fields = ['from','to','account_id','series_key','campaign_id','adset_id','ad_id','product_id','variant_id','order_id','attribution_view'];
        if (array_diff(array_keys($input),$fields) !== []) {
            throw new InvalidArgumentException('The analysis context contains an unsupported field.');
        }
        return self::validate($input);
    }

    private static function validate(array $input): array
    {
        $validated = [];
        foreach ($input as $field=>$value) {
            $validated[$field] = match ($field) {
                'from','to'=>MetaMarketingData::date($value) ?? throw new InvalidArgumentException('Use inclusive ISO report dates.'),
                'account_id','entity_id','campaign_id','adset_id','ad_id'=>MetaMarketingSettings::accountId($value) ??
                    throw new InvalidArgumentException('Use a valid Meta identifier.'),
                'product_id','variant_id','order_id','zone_id'=>MarketingAiStore::id($value),
                'observation_days'=>MarketingAiStore::int($value,1,180),
                'target_margin_pct'=>MarketingAiStore::numeric($value,0,100) ?? throw new InvalidArgumentException('A target margin is required.'),
                'series_key'=>is_string($value) && preg_match('/^[a-f0-9]{64}$/D',$value) ? $value : throw new InvalidArgumentException('Choose a valid Meta reporting series.'),
                'attribution_view'=>MarketingAiStore::choice($value,['primary','first_touch','last_touch']),
                'group_by'=>MarketingAiStore::choice($value,['zone','basket','distance','delivery_charge','basket_size','product','variant']),
                'campaign_ids'=>self::campaigns($value),
                'scenarios'=>MarketingAiStore::object($value),
                default=>throw new InvalidArgumentException('Unsupported tool argument.'),
            };
        }
        if (isset($validated['from']) !== isset($validated['to'])) {
            throw new InvalidArgumentException('Provide both report dates.');
        }
        return $validated;
    }

    private static function campaigns($value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value)<2 || count($value)>5) {
            throw new InvalidArgumentException('Choose two to five campaign IDs.');
        }
        return array_values(array_unique(array_map(static fn ($id) => MetaMarketingSettings::id($id)
            ?? throw new InvalidArgumentException('Choose numeric campaign IDs.'), $value)));
    }

    public static function execute(string $tool, $raw, int $owner, array $context): array
    {
        if ($tool === 'get_investigation_evidence' && isset($context['investigation'])) {
            MarketingAiStore::assertAccess($owner);
            $args = MarketingAiStore::object($raw);
            if (!isset($args['facet']) || array_diff(array_keys($args),['facet','entity_id','page']) !== []) {
                throw new InvalidArgumentException('Choose an investigation evidence facet and optionally a selected entity.');
            }
            $facet = MarketingAiStore::choice($args['facet'],MarketingCampaignEvidence::FACETS);
            if ((isset($args['page']) && $facet !== 'ranking') || (isset($args['entity_id']) && !in_array($facet,['performance','financial'],true))) {
                throw new InvalidArgumentException('Choose arguments compatible with the investigation evidence facet.');
            }
            $id = isset($args['entity_id']) ? (MetaMarketingSettings::id($args['entity_id']) ?? throw new InvalidArgumentException('Use an exact Meta entity ID.')) : null;
            return MarketingCampaignEvidence::read($context['investigation'],$facet,$id,MarketingAiStore::int($args['page'] ?? 1,1,100));
        }
        $definition = self::MAP[$tool] ?? null;
        if ($definition === null) {
            throw new MarketingAiFailure('tool_denied');
        }
        MarketingAiStore::assertAccess($owner, $tool === 'get_order_economics' ? ['orders.manage'] : []);
        $raw = MarketingAiStore::object($raw);
        if (array_diff(array_keys($raw), self::fields($tool,$definition)) !== []) {
            throw new InvalidArgumentException('The tool received unsupported arguments.');
        }
        $args = self::validate($raw);
        if ($tool === 'get_order_economics' && !isset($context['order_id'])) {
            throw new MarketingAiFailure('tool_denied');
        }
        foreach (['account_id','series_key','product_id','variant_id'] as $field) {
            if (isset($context[$field],$args[$field]) && $context[$field] !== $args[$field]) {
                throw new MarketingAiFailure('tool_denied');
            }
        }
        [$service,$report,$level,$group] = $definition;
        if ($service === 'context') {
            return self::business($report,$args);
        }
        foreach (['from','to','account_id','series_key','attribution_view'] as $field) {
            if (isset($context[$field]) && !isset($args[$field])) {
                $args[$field] = $context[$field];
            }
        }
        $query = $args + ['report'=>$report,'page_size'=>12];
        unset($query['group_by'],$query['campaign_ids']);
        $selector = ['campaign'=>'campaign_id','adset'=>'adset_id','ad'=>'ad_id'];
        if ($level !== null) {
            $query['level'] = $level;
            if ($group === null && $tool !== 'compare_campaigns') {
                $chosen = $context[$selector[$level]] ?? null;
                if ($chosen !== null && isset($args['entity_id']) && $args['entity_id'] !== $chosen) {
                    throw new MarketingAiFailure('tool_denied');
                }
                $query['entity_id'] = $args['entity_id'] ?? $chosen ?? throw new InvalidArgumentException('Select one Meta entity.');
            }
        }
        if ($service === 'website') {
            $range = MarketingKpis::periods($query,new DateTimeImmutable('now'))['current'];
            $value = WebsiteReports::diagnostics($range,$report);
            $facts = [
                'event_counts'=>array_map(static fn (array $row): array => ['event'=>$row['event_name'],
                    'reason'=>$row['reason'],'count'=>(int) $row['event_count'],'sessions'=>(int) $row['sessions']],$value['events']),
                'sample'=>$value['eligible_sessions_started'],'total_observed_events'=>$value['total_observed_events'],
            ];
            if (isset($value['quote_outcomes'])) {
                $facts['quote_outcomes'] = array_slice($value['quote_outcomes'],0,12);
            }
            return ['state'=>$value['status'] === 'unavailable' ? 'missing' : 'partial','period'=>self::period($range),'facts'=>$facts];
        }
        if ($tool === 'compare_campaigns') {
            if (isset($context['campaign_id'])) {
                throw new MarketingAiFailure('tool_denied');
            }
            $list = $args['campaign_ids'] ?? throw new InvalidArgumentException('Supply campaign IDs for comparison.');
            $comparisons = [];
            foreach ($list as $id) {
                $comparisons[] = ['campaign_id'=>$id] + self::compact(MarketingKpis::report($query + ['entity_id'=>$id]),false);
            }
            return ['state'=>'available','campaigns'=>$comparisons];
        }
        if ($service === 'kpi' && $group !== null) {
            $query += ['dataset'=>$group,'group_by'=>'breakdown'];
        }
        if ($report === 'products' || $tool === 'get_product_profitability') {
            $query['product_id'] = $args['product_id'] ?? $context['product_id'] ?? null;
            $query['variant_id'] = $args['variant_id'] ?? $context['variant_id'] ?? null;
            $query['group_by'] = $query['variant_id'] === null ? 'product' : 'variant';
            $query = array_filter($query, static fn ($item) => $item !== null);
        }
        if ($tool === 'get_delivery_economics') {
            $query['group_by'] = MarketingAiStore::choice($args['group_by'] ?? 'zone',['zone','basket','distance','delivery_charge','basket_size']);
        }
        if ($tool === 'get_order_economics') {
            $query['order_id'] = $context['order_id'];
            unset($query['account_id'],$query['series_key'],$query['attribution_view']);
        }
        if ($tool === 'get_campaign_profitability') {
            $query['scope'] = 'meta';
        }
        $data = $service === 'finance' ? MarketingFinanceReports::report($query) : MarketingKpis::report($query);
        return self::compact($data,$service === 'finance',$tool);
    }

    private static function period(array $range): array
    {
        return array_intersect_key($range,array_flip(['from','to','timezone','includes_today']));
    }

    private static function metrics(array $input, ?array $select = null): array
    {
        if ($select !== null) {
            $input = array_intersect_key($input,array_fill_keys($select,true));
        }
        return array_map(static fn ($row) => array_intersect_key($row,
            array_flip(['value','state','reason','unit','currency','freshness_utc','numerator','denominator','coverage','formula'])), $input);
    }

    private static function compact(array $data, bool $finance, string $tool = ''): array
    {
        $period = self::period($data['periods']['current'] ?? []);
        $result = ['state'=>'available','period'=>$period,'previous_period'=>self::period($data['periods']['previous'] ?? []),
            'attribution'=>$data['attribution_basis'] ?? $data['attribution_view'] ?? null,'currency'=>$data['currency'] ?? null,
            'freshness'=>$data['freshness_utc'] ?? $data['generated_at_utc'] ?? null];
        if ($tool === 'get_order_economics' && $data['order'] === null) {
            return array_replace($result,['state'=>'missing','reason'=>'no_verified_order_in_period']);
        }
        if (isset($data['cohort'])) {
            $cohort = $data['cohort'];
            return $result + ['metrics'=>self::metrics($cohort['metrics']),'cohort'=>array_intersect_key($cohort,
                array_flip(['observation_days','customers','matured_customers','repeat_customers','observed_orders']))];
        }
        if (isset($data['groups'])) {
            $rows = [];
            foreach ($data['groups']['rows'] as $row) {
                $rows[] = array_intersect_key($row,array_flip(['group_key','entity_id','website_attribution','dimensions','product_name','variant_name','report_date']))
                    + ['metrics'=>self::metrics($row['metrics'])];
            }
            $result['state'] = $rows === [] ? 'missing' : 'available';
            return $result + ['rows'=>$rows];
        }
        if (isset($data['data']['rows'])) {
            $rows = [];
            foreach ($data['data']['rows'] as $row) {
                if (isset($row['landing_path']) && !preg_match('#^/(?:$|(?:shop|products?|category|collections?)(?:/[a-z0-9._-]+)*/?$)#iD',$row['landing_path'])) {
                    continue;
                }
                $rows[] = array_intersect_key($row,array_flip(['product_id','variant_id','product_name','variant_label','availability_status',
                    'viewing_sessions','cart_sessions','view_to_cart_rate','paid_orders','paid_units','landing_path','eligible_sessions','visitors']));
            }
            return array_replace($result,['state'=>$rows === [] ? 'missing' : 'partial','facts'=>$rows]);
        }
        $current = $data['current'] ?? [];
        if (isset($current['metrics'])) {
            $select = match($tool) {
                'get_conversion_funnel' => array_values(array_filter(array_keys($current['metrics']),static fn ($key) =>
                    str_contains($key,'stage_') || str_starts_with($key,'strict_') || $key === 'session_conversion_rate' || $key === 'website_sessions')),
                'get_website_traffic'=>['observed_visitors','website_sessions','product_view_sessions','paid_sessions'],
                'get_attributed_orders'=>['attributed_paid_orders','attributed_gross_paid_value','attributed_confirmed_refunds','unmatched_paid_orders','attributed_net_revenue'],
                'calculate_break_even'=>['break_even_cac','break_even_cpa','break_even_roas','max_affordable_ad_spend',
                    'max_spend_at_target_margin','required_orders','required_revenue','target_contribution_margin'],
                default=>null,
            };
            return $result + ['metrics'=>self::metrics($current['metrics'],$select),
                'previous'=>self::metrics($data['previous']['metrics'] ?? [],$select),'sample'=>$current['sample'] ?? null,
                'website_attribution'=>array_intersect_key($current['quality']['attribution'] ?? [],
                    array_flip(['state','reason','coverage','freshness_utc','attribution_basis']))];
        }
        $quality = [];
        foreach (($finance ? ['current'=>$current,'previous'=>$data['previous'] ?? []] : $current) as $source=>$row) {
            $quality[$source] = array_intersect_key($row,array_flip(['state','reason','days_published','days_complete','days_requested',
                'freshness_utc','timezone','currency','sources','missing_components','sample','expense_freshness_utc']));
        }
        return $result + ['quality'=>$quality];
    }

    private static function business(string $report, array $args): array
    {
        $context = MarketingAiStore::knowledge();
        $facts = match($report) {
            'simulate'=>MarketingFinanceCalculations::simulate($args['scenarios'] ?? throw new InvalidArgumentException('Supply scenario assumptions.')),
            'targets'=>array_intersect_key($context,array_flip(['goals','monthly_budget','target_cac','target_profitability','priorities','restrictions'])),
            'business'=>$context + ['name'=>(string) AppSettings::get('site.name','')],
            'catalogue'=>MarketingAiStore::query("SELECT c.name AS category,COUNT(*) AS product_count
                FROM products p LEFT JOIN categories c ON c.id=p.category_id
                WHERE p.status='published' GROUP BY c.id,c.name ORDER BY COUNT(*) DESC LIMIT 12")->fetchAll(),
            'serviceability'=>MarketingAiStore::query("SELECT name,zone_kind,min_distance_km,max_distance_km,flat_fee,free_above,minimum_order_amount
                FROM delivery_zones WHERE is_active=1 ORDER BY sort_order,id LIMIT 20")->fetchAll(),
        };
        return ['state'=>$facts === [] ? 'missing' : 'available','source'=>$report === 'simulate' ? 'administrator_assumptions' : 'application_records',
            'facts'=>$facts,'freshness_utc'=>gmdate('c')];
    }
}
