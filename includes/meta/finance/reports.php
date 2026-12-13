<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/kpi/reports.php';
require_once __DIR__ . '/evidence.php';
require_once __DIR__ . '/data.php';
require_once __DIR__ . '/calculations.php';

final class MarketingFinanceReports
{
    private const ORDER_FIELDS = [
        'gross_product_sales'=>'f.gross_product_sales', 'discounts'=>'f.discounts',
        'coupon_discount'=>'f.coupon_discount', 'offer_discount'=>'f.offer_discount',
        'net_product_before_refunds'=>'f.net_product_before_refunds', 'confirmed_refunds'=>'f.refunds',
        'allocated_product_refunds'=>'f.allocated_product_refunds', 'unallocated_refunds'=>'f.unallocated_refunds',
        'captured_revenue'=>'f.captured', 'refund_adjusted_revenue'=>'f.refund_adjusted_revenue',
        'net_product_sales'=>'f.net_product_sales', 'historical_product_cost'=>'f.historical_product_cost',
        'known_product_cost'=>'f.known_product_cost', 'raw_material_cost'=>'f.raw_material_cost',
        'processing_labour_cost'=>'f.processing_labour_cost', 'packaging_cost'=>'f.packaging_cost',
        'preparation_cost'=>'f.preparation_cost', 'other_product_cost'=>'f.other_product_cost',
        'delivery_charged'=>'f.delivery_charged', 'delivery_retained'=>'f.delivery_retained',
        'delivery_expense'=>'f.delivery_expense', 'gateway_charges'=>'f.gateway_charges',
        'partner_commissions'=>'f.partner_commissions', 'partner_reversals'=>'f.partner_reversals',
        'contribution_before_ads'=>'f.contribution_before_ads',
    ];
    private const ITEM_FIELDS = [
        'gross_product_sales'=>'f.line_sales', 'discounts'=>'f.line_discount',
        'net_product_before_refunds'=>'f.line_sales-f.line_discount',
        'allocated_product_refunds'=>'f.confirmed_line_refunds', 'net_product_sales'=>'f.line_net_sales',
        'historical_product_cost'=>'f.historical_product_cost', 'known_product_cost'=>'f.historical_product_cost',
        'raw_material_cost'=>'f.raw_material_cost','processing_labour_cost'=>'f.processing_labour_cost',
        'packaging_cost'=>'f.packaging_cost','preparation_cost'=>'f.preparation_cost','other_product_cost'=>'f.other_product_cost',
    ];

    public static function report(array $query, ?DateTimeImmutable $now = null): array
    {
        $report = $query['report'] ?? 'overview';
        if ($report === 'definitions') {
            return ['definitions'=>MarketingFinanceCalculations::definitions()];
        }
        if (!in_array($report,['overview','groups','order','cohort','quality'],true)) {
            throw new InvalidArgumentException('Choose a supported financial report.');
        }
        $now ??= new DateTimeImmutable('now');
        $periods = MarketingKpis::periods($query,$now);
        $range = $periods['current'];
        $filters = self::filters($query);
        if ($report !== 'groups' && (isset($query['product_id']) || isset($query['variant_id']))) {
            throw new InvalidArgumentException('Choose a product or variant grouping to filter by a catalogue item.');
        }
        $target = isset($query['target_margin_pct'])
            ? MarketingFinanceCalculations::number($query['target_margin_pct'],'target_margin_pct',0,100) : null;
        $view = $query['attribution_view'] ?? 'primary';
        if (!in_array($view,['primary','first_touch','last_touch'],true)) {
            throw new InvalidArgumentException('Choose a first-party attribution view.');
        }
        $metaFields = array_intersect(array_keys($query),
            ['account_id','series_key','level','dataset','entity_id','campaign_id','adset_id','action_window','purchase_action']);
        $scopeType = $query['scope'] ?? ($metaFields !== [] ? 'meta' : 'business');
        if (!in_array($scopeType,['meta','business'],true) || ($scopeType === 'business' && $metaFields !== [])) {
            throw new InvalidArgumentException('Choose business or Meta scope.');
        }
        if ($report === 'order' && !isset($filters['order_id'])) {
            throw new InvalidArgumentException('Provide an order ID for the order economics report.');
        }
        if ($report === 'cohort' && $filters !== []) {
            throw new InvalidArgumentException('Cohorts use a business or exact Meta scope without order filters.');
        }
        return Database::transaction(static function () use ($query,$scopeType,$range,$periods,$report,$view,$now,$filters,$target): array {
            $scope = $scopeType === 'meta' ? MarketingKpiMeta::scope($query) : null;
            if ($scope !== null && ($scope['account_id'] === null || $scope['dataset'] !== 'base' || !MarketingKpis::exactEntity($scope))) {
                throw new InvalidArgumentException('Choose an account or exact Meta campaign, ad set, or ad in the base dataset.');
            }
            if ($scope !== null && !WebsiteAnalytics::ready()) {
                throw new DomainException('Website attribution tables are unavailable.');
            }
            $metaScope = $scope;
            if ($metaScope !== null) {
                unset($metaScope['config'],$metaScope['action_key']);
            }
            $base = ['kind'=>'historical','currency'=>'INR','periods'=>$periods,'scope'=>$scopeType,
                'meta_scope'=>$metaScope,'attribution_basis'=>$scope === null ? 'verified_storefront_capture' : ($view === 'primary' ? 'last_touch' : $view),
                'freshness_utc'=>$range['as_of_utc'],
                'limitations'=>['Verified production storefront Cashfree and Razorpay captures only',
                    'Cumulative refunds and cost evidence as of query time', 'Contribution excludes fixed overhead and assumes no inventory recovery',
                    'Campaign spend is not allocated to orders, line items, delivery groups or customer types']];
            if ($report === 'cohort') {
                return $base + ['cohort'=>self::cohort($query,$range,$scope,$view,$now)];
            }
            if ($report === 'groups') {
                return $base + ['groups'=>self::groups($query,$range,$scope,$view,$filters,$target)];
            }
            $current = self::overview($range,$scope,$view,$filters,$now,$target);
            if ($report === 'order') {
                if ($current['sample']['paid_orders'] === 0) {
                    return $base + ['current'=>$current,'order'=>null,'items'=>[]];
                }
                $pageSize = self::integer($query['page_size'] ?? 25,'page_size',1,100);
                $page = self::integer($query['page'] ?? 1,'page',1,100);
                [$sql,$params] = MarketingFinanceData::facts($range,$scope,$view,$filters);
                $details = MarketingKpis::select($sql . ' SELECT order_id,order_number,order_status,snapshot_distance_km,snapshot_free_threshold,delivery_zone_id
                    FROM order_values',$params)[0];
                $offset = ($page-1)*$pageSize;
                $rows = MarketingKpis::select($sql . ' SELECT line_id,product_id,variant_id,product_name,variant_name,quantity,
                    snapshot_id IS NOT NULL AS snapshot_recorded,quantity_mismatch,line_sales,line_discount,confirmed_line_refunds,
                    line_net_sales,historical_product_cost FROM product_values ORDER BY line_id LIMIT ' . $pageSize . ' OFFSET ' . $offset,$params);
                return $base + ['current'=>$current,'order'=>$details,'items'=>$rows,'page'=>$page,'page_size'=>$pageSize];
            }
            $previous = self::overview($periods['previous'],$scope,$view,$filters,$now,$target);
            if ($report === 'quality') {
                return $base + ['current'=>$current['quality'],'previous'=>$previous['quality']];
            }
            $comparison = [];
            foreach ($current['metrics'] as $id=>$metric) {
                if (isset($previous['metrics'][$id])) {
                    $comparison[$id] = MarketingKpiMetrics::comparison($metric,$previous['metrics'][$id]);
                }
            }
            return $base + ['current'=>$current,'previous'=>$previous,'comparison'=>$comparison];
        });
    }

    public static function partnerGeneratedOrders(array $range): array
    {
        // The Partner acquisition report checks the attribution schema and gateway source first.
        [$sql,$params,$sources] = MarketingFinanceData::facts($range,null,'primary',['partner_generated'=>true]);
        return self::present(self::aggregateRow($sql,$params),$sources,[
            'value'=>null,'state'=>'incompatible_scope','reason'=>'partner_recruitment_spend_unavailable','freshness_utc'=>null,
        ],null);
    }

    private static function integer($value, string $key, int $min, int $max): int
    {
        $parsed = filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
        if ($parsed === false) {
            throw new InvalidArgumentException("Invalid $key.");
        }
        return $parsed;
    }

    private static function filters(array $query): array
    {
        $filters = [];
        foreach (['order_id','zone_id'] as $field) {
            if (array_key_exists($field,$query)) {
                $filters[$field] = self::integer($query[$field],$field,1,PHP_INT_MAX);
            }
        }
        if (isset($query['customer_type'])) {
            if (!in_array($query['customer_type'],['new','returning'],true)) {
                throw new InvalidArgumentException('Choose new or returning customers.');
            }
            $filters['customer_type'] = $query['customer_type'];
        }
        return $filters;
    }

    private static function aggregate(bool $items): string
    {
        $fields = $items ? self::ITEM_FIELDS : self::ORDER_FIELDS;
        $output = ['COUNT(*) AS observations'];
        foreach ($fields as $key=>$expression) {
            $output[] = "SUM($expression) AS $key";
            $output[] = "COUNT($expression) AS seen_$key";
        }
        $other = $items ? [
            'COUNT(DISTINCT f.order_id) AS paid_orders','SUM(f.quantity) AS units',
            'COUNT(f.snapshot_id) AS snapshots_found','COUNT(f.historical_product_cost) AS costed_lines',
            'COALESCE(SUM(f.quantity_mismatch),0) AS quantity_mismatch_lines','COUNT(*) AS item_lines',
        ] : [
            'COUNT(*) AS paid_orders','SUM(f.units) AS units','SUM(f.item_lines) AS item_lines',
            'SUM(f.snapshots_found) AS snapshots_found','SUM(f.costed_lines) AS costed_lines',
            'SUM(f.quantity_mismatch_lines) AS quantity_mismatch_lines','SUM(NOT f.reconciled) AS unreconciled_orders',
            'SUM(f.fully_refunded) AS fully_refunded_orders','SUM(f.order_status=\'cancelled\') AS cancelled_paid_orders',
            'SUM(f.refunds>0 AND NOT f.fully_refunded) AS partially_refunded_orders',
            'SUM(f.partner_review) AS partner_review_orders','SUM(f.unallocated_refunds>0) AS unallocated_refund_orders',
            'COUNT(DISTINCT f.customer_id) AS customers',
            "COUNT(DISTINCT IF(f.customer_type='new', f.customer_id,NULL)) AS new_customers",
            "COUNT(IF(f.customer_type='new',1,NULL)) AS first_orders",
            "COUNT(IF(f.customer_type='returning',1,NULL)) AS repeat_orders",
            "COUNT(IF(f.customer_type='new',f.contribution_before_ads,NULL)) AS first_costed",
            "COUNT(IF(f.customer_type='returning',f.contribution_before_ads,NULL)) AS repeat_costed",
            "SUM(IF(f.customer_type='new',f.contribution_before_ads,NULL)) AS first_contribution",
            "SUM(IF(f.customer_type='returning',f.contribution_before_ads,NULL)) AS repeat_contribution",
            'SUM(IF(f.customer_id IS NOT NULL,f.refund_adjusted_revenue,NULL)) AS known_customer_revenue',
            'MAX(f.expense_freshness) AS expense_freshness',
        ];
        return implode(",\n", [...$output,...$other]);
    }

    private static function aggregateRow(string $sql, array $params): array
    {
        return MarketingKpis::select($sql . ' SELECT ' . self::aggregate(false) . ' FROM order_values f',$params)[0];
    }

    private static function advertising(array $range, ?array $scope, string $view, DateTimeImmutable $now): array
    {
        if ($scope === null) {
            return ['value'=>null,'state'=>'incompatible_scope','reason'=>'select_compatible_meta_scope','freshness_utc'=>null];
        }
        $meta = MarketingKpiMeta::coverage($scope,$range,$now);
        $site = MarketingKpiWebsite::attributed($range,$scope,$view);
        $site['attribution_basis'] = ['mode'=>$view];
        $cross = MarketingKpis::crossContext($scope,$range,$meta,$site);
        $amount = null;
        $reason = $cross['reason'];
        $state = $cross['state'];
        $metaReported = null;
        $facts = [];
        if ($meta['days_published'] > 0) {
            $observations = MarketingKpiMeta::grouped($scope,$range)[0] ?? [];
            $facts = MarketingKpiMeta::facts($scope,$meta,$observations,false);
            $metaReported = ($facts['meta_purchase_value'] ?? null);
        }
        if (in_array($state,['partial_data','stale_data'],true)) {
            $fact = $facts['spend'] ?? [];
            if (($fact['complete'] ?? ($fact['value'] ?? null) !== null) && isset($fact['value'])) {
                $amount = $fact['value'];
            } else {
                $reason = 'incomplete_spend_observations';
                $state = 'unavailable';
            }
        }
        return ['value'=>$amount,'reason'=>$reason,'state'=>$state,'freshness_utc'=>$meta['freshness_utc'],
            'published_days'=>$meta['days_published'],'requested_days'=>$meta['days_requested'],
            'meta_reported_purchase_value'=>$metaReported === null ? null : $metaReported + ['currency'=>$meta['currency'],
                'attribution_basis'=>$meta['attribution_basis'],'timezone'=>$meta['timezone']],
            'acquisition_evidence'=>$amount === null ? null : self::acquisitionEvidence($scope,$range)];
    }

    /** Explicit reconciliation evidence designates a complete, exact acquisition-only scope. */
    private static function acquisitionEvidence(array $scope, array $range): ?array
    {
        $fields = ['campaign'=>'campaign_id','adset'=>'adset_id','ad'=>'ad_id'];
        $level = $scope['level'];
        if (!isset($fields[$level])) {
            return null;
        }
        $id = $scope['entity_filters']['entity_id'] ?? $scope['entity_filters'][$fields[$level]] ?? null;
        if ($id === null || count($scope['entity_filters']) !== 1) {
            return null;
        }
        $entries = App::config()['marketing_finance']['verified_acquisition_scopes'] ?? [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (!is_array($entry) || ($entry['account_id'] ?? null) !== $scope['account_id']
                || ($entry['level'] ?? null) !== $level || ($entry['entity_id'] ?? null) !== $id
                || ($entry['series_key'] ?? null) !== $scope['series_key']) {
                continue;
            }
            $from = MetaMarketingData::date($entry['from'] ?? null);
            $to = MetaMarketingData::date($entry['to'] ?? null);
            $reference = $entry['source_reference'] ?? null;
            if ($from !== null && $to !== null && $from <= $range['from'] && $to >= $range['to'] &&
                is_string($reference) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,99}$/D',$reference)) {
                return ['from'=>$from,'to'=>$to,'source_reference'=>$reference,'basis'=>'reconciled_acquisition_only_scope'];
            }
        }
        return null;
    }

    private static function overview(array $range, ?array $scope, string $view, array $filters, DateTimeImmutable $now, ?float $target): array
    {
        [$sql,$params,$sources] = MarketingFinanceData::facts($range,$scope,$view,$filters);
        $row = self::aggregateRow($sql,$params);
        $ads = $filters === [] ? self::advertising($range,$scope,$view,$now)
            : ['value'=>null,'reason'=>'no_spend_allocation_for_filtered_orders','state'=>'incompatible_scope','freshness_utc'=>null];
        return self::present($row,$sources,$ads,$target);
    }

    private static function groups(array $query, array $range, ?array $scope, string $view, array $filters, ?float $target): array
    {
        $by = $query['group_by'] ?? 'date';
        if (!in_array($by,['date','order','product','variant','customer_type','zone','distance','delivery_charge','basket','basket_size'],true)) {
            throw new InvalidArgumentException('Choose a supported financial grouping.');
        }
        $page = self::integer($query['page'] ?? 1,'page',1,100);
        $size = self::integer($query['page_size'] ?? 25,'page_size',1,100);
        $offset = ($page-1)*$size;
        [$sql,$params,$sources] = MarketingFinanceData::facts($range,$scope,$view,$filters);
        $items = in_array($by,['product','variant'],true);
        $joins = '';
        if ($by === 'date') {
            $days = [];
            $zone = new DateTimeZone($range['timezone']);
            $payments = new DateTimeZone('+05:30');
            $day = new DateTimeImmutable($range['from'],$zone);
            for ($i=0; $i<$range['days']; $i++) {
                $next = $day->modify('+1 day');
                $days[] = ['date'=>$day->format('Y-m-d'),'start'=>$day->setTimezone($payments)->format('Y-m-d H:i:s'),
                    'end'=>$next->setTimezone($payments)->format('Y-m-d H:i:s')];
                $day = $next;
            }
            $joins = " JOIN JSON_TABLE(?, '$[*]' COLUMNS (report_date DATE PATH '$.date',
                start_time DATETIME PATH '$.start', end_time DATETIME PATH '$.end')) d
                ON f.captured_at >= d.start_time AND f.captured_at < d.end_time";
            $params[] = json_encode($days,JSON_THROW_ON_ERROR);
        }
        $group = match ($by) {
            'date'=>'d.report_date','order'=>'f.order_id','product'=>'f.product_id','variant'=>'f.variant_id',
            'customer_type'=>"COALESCE(f.customer_type,'unknown')",'zone'=>'f.delivery_zone_id',
            'distance'=>'f.snapshot_distance_km','delivery_charge'=>"CASE WHEN f.delivery_charged=0 THEN 'free' ELSE 'charged' END",
            'basket'=>'f.net_product_before_refunds','basket_size'=>'f.units',
        };
        if (in_array($by,['basket','distance'],true) && isset($query['band_width'])) {
            $width = MarketingFinanceCalculations::number($query['band_width'],'band_width',0.01);
            // Bounded numeric value supplied by the administrator and formatted as a SQL decimal.
            $safeWidth = number_format($width,4,'.','');
            $group = "FLOOR(($group)/$safeWidth)*$safeWidth";
        }
        $from = $items ? 'product_values' : 'order_values';
        $itemWhere = [];
        foreach (['product_id','variant_id'] as $field) {
            if (isset($query[$field])) {
                if (!$items || ($field === 'variant_id' && $by !== 'variant')) {
                    throw new InvalidArgumentException('Choose the appropriate catalogue grouping for the item filter.');
                }
                $itemWhere[] = "f.$field=?";
                $params[] = self::integer($query[$field],$field,1,PHP_INT_MAX);
            }
        }
        $where = $itemWhere === [] ? '' : ' WHERE ' . implode(' AND ',$itemWhere);
        $names = match ($by) {
            'product'=>', IF(COUNT(DISTINCT f.product_name)=1,MIN(f.product_name),NULL) AS product_name',
            'variant'=>', IF(COUNT(DISTINCT f.product_name)=1,MIN(f.product_name),NULL) AS product_name,
                          IF(COUNT(DISTINCT f.variant_name)=1,MIN(f.variant_name),NULL) AS variant_name',
            'order'=>', MIN(f.order_number) AS order_number',
            default=>'',
        };
        $rows = MarketingKpis::select($sql . " SELECT $group AS group_key $names," . self::aggregate($items)
            . " FROM $from f $joins $where GROUP BY group_key ORDER BY group_key DESC LIMIT $size OFFSET $offset",$params);
        $policies = [];
        if ($by === 'zone' && $rows !== []) {
            $ids = array_values(array_filter(array_column($rows,'group_key'),static fn ($id)=>$id !== null));
            if ($ids !== []) {
                $marks = implode(',',array_fill(0,count($ids),'?'));
                $policies = array_column(MarketingKpis::select("SELECT id,name,is_active,minimum_order_amount,free_above,flat_fee
                    FROM delivery_zones WHERE id IN ($marks)",$ids),null,'id');
            }
        }
        $result = [];
        foreach ($rows as $row) {
            $context = ['group_key'=>$row['group_key']];
            if ($by === 'zone') {
                $context['current_zone_policy'] = $policies[$row['group_key']] ?? null;
            }
            foreach (['product_name','variant_name','order_number'] as $name) {
                if (array_key_exists($name,$row)) {
                    $context[$name] = $row[$name];
                }
            }
            $result[] = $context + self::present($row,$sources,['value'=>null,'reason'=>'no_spend_allocation_for_groups',
                'state'=>'incompatible_scope','freshness_utc'=>null],$target,$items);
        }
        return ['group_by'=>$by,'page'=>$page,'page_size'=>$size,'rows'=>$result];
    }

    private static function present(array $row, array $sources, array $ads, ?float $target, bool $items = false): array
    {
        $n = (int) $row['observations'];
        $metrics = [];
        foreach (($items ? self::ITEM_FIELDS : self::ORDER_FIELDS) as $id=>$expression) {
            $seen = (int) $row['seen_'.$id];
            $complete = $seen === $n;
            $value = $complete ? (float) ($row[$id] ?? 0) : ($id === 'known_product_cost' && $seen>0 ? (float) $row[$id] : null);
            $metrics[$id] = MarketingFinanceCalculations::metric($value,$complete ? null : 'missing_or_unreconciled_observations',
                $complete ? null : ($seen>0 ? 'partial_data' : 'unavailable'),['observations'=>$n,'covered'=>$seen,'known_sum'=>$seen>0 ? (float) $row[$id] : null]);
        }
        $value = static fn (string $key): ?float => $metrics[$key]['value'] ?? null;
        $productProfit = self::difference($value('net_product_sales'),$value('historical_product_cost'));
        $derived = ['gross_product_profit'=>$productProfit,
            'gross_product_margin'=>MarketingFinanceCalculations::ratio($productProfit,$value('net_product_sales'),100),
            'discount_revenue_effect'=>self::difference(0,$value('discounts'))];
        $orders = (int) $row['paid_orders'];
        $sample = ['paid_orders'=>$orders,'units'=>(int) $row['units'],'line_items'=>(int) $row['item_lines'],
            'snapshots_found'=>(int) $row['snapshots_found'],'costed_lines'=>(int) $row['costed_lines'],
            'quantity_mismatch_lines'=>(int) $row['quantity_mismatch_lines']];
        if (!$items) {
            $first = (int) $row['first_orders'] === (int) $row['first_costed'] ? (float) ($row['first_contribution'] ?? 0) : null;
            $repeat = (int) $row['repeat_orders'] === (int) $row['repeat_costed'] ? (float) ($row['repeat_contribution'] ?? 0) : null;
            $revenues = $value('refund_adjusted_revenue');
            $net = $value('contribution_before_ads');
            $afterAds = self::difference($net,$ads['value']);
            $subsidy = self::difference($value('delivery_expense'),$value('delivery_retained'));
            $new = (int) $row['new_customers'];
            $customers = (int) $row['customers'];
            $derived += ['net_delivery_subsidy'=>$subsidy,'delivery_subsidy_contribution_effect'=>self::difference(0,$subsidy),
                'contribution_after_ads'=>$afterAds,'contribution_margin'=>MarketingFinanceCalculations::ratio($afterAds,$revenues,100),
                'contribution_margin_before_ads'=>MarketingFinanceCalculations::ratio($net,$revenues,100),
                'average_customer_revenue'=>MarketingFinanceCalculations::ratio(isset($row['known_customer_revenue']) ? (float) $row['known_customer_revenue'] : null,(float) $customers),
                'first_order_contribution'=>$first,'repeat_order_contribution'=>$repeat,
                'blended_cac'=>MarketingFinanceCalculations::ratio($ads['value'],(float) $new)];
            $derived += MarketingFinanceCalculations::breakEven($net,$revenues,$orders,$ads['value'],$first,$new,$target);
            $metrics['ad_spend'] = MarketingFinanceCalculations::metric($ads['value'],$ads['reason'],$ads['state']);
            $certified = $ads['acquisition_evidence'] ?? null;
            $verifiedCac = $certified === null ? null : MarketingFinanceCalculations::ratio($ads['value'],(float) $new);
            $metrics['verified_cac'] = MarketingFinanceCalculations::metric($verifiedCac,
                $verifiedCac !== null ? $ads['reason'] : ($certified === null ? 'acquisition_only_spend_not_recorded' : 'no_new_customers'),
                $verifiedCac === null ? null : $ads['state']);
            $sample += ['customers'=>$customers,'new_customers'=>$new,'returning_customers'=>$customers-$new,
                'first_orders'=>(int) $row['first_orders'],'repeat_orders'=>(int) $row['repeat_orders'],
                'unreconciled_orders'=>(int) $row['unreconciled_orders'],'unallocated_refund_orders'=>(int) $row['unallocated_refund_orders'],
                'fully_refunded_orders'=>(int) $row['fully_refunded_orders'],'partially_refunded_orders'=>(int) $row['partially_refunded_orders'],
                'cancelled_paid_orders'=>(int) $row['cancelled_paid_orders'],'partner_review_orders'=>(int) $row['partner_review_orders']];
        }
        foreach ($derived as $id=>$number) {
            $adDerived = in_array($id,['contribution_after_ads','contribution_margin','blended_cac','required_orders','required_revenue'],true);
            $reason = $number === null ? ($adDerived && $ads['value'] === null ? $ads['reason'] : 'missing_inputs_or_non_positive_denominator') : null;
            $metrics[$id] = MarketingFinanceCalculations::metric($number,$reason,$number !== null && $adDerived ? $ads['state'] : null);
        }
        $defs = MarketingFinanceCalculations::definitions();
        foreach ($metrics as $id=>&$metric) {
            $metric += $defs[$id];
        }
        unset($metric);
        $missing = array_values(array_filter(['historical_product_cost','raw_material_cost','processing_labour_cost','packaging_cost',
            'preparation_cost','other_product_cost','delivery_expense','gateway_charges','partner_commissions'],
            static fn ($key) => isset($metrics[$key]) && $metrics[$key]['state'] !== 'available' && $metrics[$key]['state'] !== 'actual_zero'));
        return ['metrics'=>$metrics,'sample'=>$sample,'quality'=>['sources'=>$sources,'missing_components'=>$missing,
            'expense_freshness_utc'=>$row['expense_freshness'] ?? null,'advertising'=>$ads,'sample'=>$sample]];
    }

    private static function difference(?float $one, ?float $two): ?float
    {
        return $one !== null && $two !== null ? $one-$two : null;
    }

    private static function cohort(array $query, array $range, ?array $scope, string $view, DateTimeImmutable $now): array
    {
        $days = self::integer($query['observation_days'] ?? 30,'observation_days',1,180);
        $paymentZone = new DateTimeZone('+05:30');
        $asOf = $now->setTimezone($paymentZone)->format('Y-m-d H:i:s');
        $captureRange = $range;
        $captureRange['payment_end'] = min($asOf,(new DateTimeImmutable($range['payment_end'],$paymentZone))->modify("+$days days")->format('Y-m-d H:i:s'));
        [$sql,$params,$sources] = MarketingFinanceData::facts($captureRange,$scope,$view,[],
            ['from'=>$range['payment_start'],'to'=>$range['payment_end'],'days'=>$days]);
        $summary = self::aggregateRow($sql,$params);
        $ads = self::advertising($range,$scope,$view,$now);
        // Capture-based cohort return is compared separately from ordinary period contribution.
        $analysis = self::present($summary,$sources,
            ['value'=>null,'state'=>'incompatible_scope','reason'=>'cohort_followup_has_a_different_capture_scope','freshness_utc'=>null],null);
        $retention = MarketingKpis::select($sql . ", cohort_customers AS (
                SELECT customer_id, COUNT(*) AS orders, MIN(first_capture) AS entry
                FROM order_values GROUP BY customer_id)
            SELECT COUNT(*) AS customers, COUNT(IF(orders>=2,1,NULL)) AS repeated,
                COUNT(IF(DATE_ADD(entry,INTERVAL ? DAY)<=?,1,NULL)) AS matured
            FROM cohort_customers",[...$params,$days,$asOf])[0];
        $customers = (int) $retention['customers'];
        $matured = (int) $retention['matured'];
        $repeated = (int) $retention['repeated'];
        $revenue = $analysis['metrics']['refund_adjusted_revenue']['value'];
        $contribution = $analysis['metrics']['contribution_before_ads']['value'];
        $cost = $ads['value'];
        $certified = $ads['acquisition_evidence'] ?? null;
        $rate = MarketingFinanceCalculations::ratio($cost,(float) $customers);
        $payback = null;
        $paybackReason = match (true) {
            $customers === 0 => 'empty_cohort',
            $cost === null => $ads['reason'],
            $contribution === null => 'incomplete_contribution_coverage',
            $matured < $customers => 'observation_horizon_open',
            default => 'not_recovered_within_observation',
        };
        if ($customers>0 && $cost !== null && $contribution !== null && $matured===$customers) {
            $buckets = MarketingKpis::select($sql . ' SELECT cohort_age, SUM(contribution_before_ads) AS contribution
                FROM order_values GROUP BY cohort_age ORDER BY cohort_age',$params);
            $running = 0.0;
            foreach ($buckets as $bucket) {
                $running += (float) $bucket['contribution'];
                if ($running >= $cost) {
                    $payback = (float) $bucket['cohort_age'];
                    $paybackReason = null;
                    break;
                }
            }
        }
        $limits = $matured < $customers ? 'observation_horizon_open' : null;
        $extra = ['observed_lifetime_revenue'=>[$revenue,$limits],'observed_lifetime_contribution'=>[$contribution,$contribution===null ? 'incomplete_contribution_coverage' : $limits],
            'repeat_purchase_rate'=>[MarketingFinanceCalculations::ratio((float) $repeated,(float) $customers,100),$limits],
            'purchase_frequency'=>[MarketingFinanceCalculations::ratio((float) $analysis['sample']['paid_orders'],(float) $customers),$limits],
            'blended_cac'=>[$rate,$rate===null ? ($ads['reason'] ?? 'empty_cohort') : $ads['reason']],
            'verified_cac'=>[$certified === null ? null : $rate,$certified === null ? 'acquisition_only_spend_not_recorded' : ($rate === null ? 'empty_cohort' : $ads['reason'])],
            'blended_payback_day'=>[$payback,$paybackReason],
            'verified_payback_day'=>[$certified === null ? null : $payback,$certified === null ? 'acquisition_only_spend_not_recorded' : $paybackReason]];
        $summaryKeys = ['refund_adjusted_revenue','historical_product_cost','contribution_before_ads','average_customer_revenue',
            'first_order_contribution','repeat_order_contribution'];
        $metrics = array_intersect_key($analysis['metrics'],array_fill_keys($summaryKeys,true));
        foreach ($extra as $id=>[$number,$reason]) {
            $state = $number !== null && $limits !== null ? 'partial_data' : null;
            if ($number !== null && in_array($id,['blended_cac','blended_payback_day','verified_cac','verified_payback_day'],true)) {
                $state = $ads['state'];
            }
            $metrics[$id] = MarketingFinanceCalculations::metric($number,$reason,$state)
                + MarketingFinanceCalculations::definitions()[$id];
        }
        return ['entry_from'=>$range['from'],'entry_to'=>$range['to'],'observation_days'=>$days,'as_of_utc'=>$range['as_of_utc'],
            'customers'=>$customers,'matured_customers'=>$matured,'repeat_customers'=>$repeated,
            'observed_orders'=>$analysis['sample']['paid_orders'],'metrics'=>$metrics,'cost_quality'=>$analysis['quality'],
            'acquisition_spend'=>$ads,'basis'=>'first_verified_order_and_elapsed_days','historical_observation'=>true];
    }
}
