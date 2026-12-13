<?php

declare(strict_types=1);

final class MarketingKpiWebsite
{
    public const WEBSITE_CURRENCY = 'INR';

    public static function collect(array $range, array $scope, string $view, DateTimeImmutable $now): array
    {
        $analytics = WebsiteAnalyticsSettings::enabled('analytics_enabled');
        $attribution = WebsiteAnalyticsSettings::enabled('attribution_enabled');
        $diagnostics = WebsiteAnalyticsSettings::enabled('diagnostics_enabled');
        $funnel = WebsiteReports::funnel($range);
        $sessions = $funnel['eligible_sessions'];
        $followupComplete = strtotime($range['calendar_end_utc'] . ' UTC') + 7 * 86400 <= $now->getTimestamp();
        $funnelState = $sessions !== null ? 'partial_data' : ($analytics ? 'calculation_unavailable' : 'tracking_disabled');
        $funnelReason = $sessions !== null ? ($followupComplete ? 'consented_sessions_only' : 'session_followup_open') : 'no_observed_sessions';
        $facts = [
            'observed_visitors' => MarketingKpiMetrics::value($funnel['unique_visitors'], $funnelState, $funnelReason),
            'website_sessions' => MarketingKpiMetrics::value($sessions, $funnelState, $funnelReason),
        ];
        $observed = array_column($funnel['observed_stages'], 'sessions', 'event_name');
        $strict = array_column($funnel['funnel'], 'count', 'stage');
        if ($sessions !== null) {
            $observed['paid_session'] = self::observedPaidSessions($range);
        }
        foreach (MarketingKpiMetrics::STAGES as $stage => $label) {
            $id = MarketingKpiMetrics::sessionMetric($stage);
            $facts[$id] = MarketingKpiMetrics::value($sessions === null ? null : ($observed[$stage] ?? 0), $funnelState, $funnelReason);
            $facts['strict_' . $id] = MarketingKpiMetrics::value($strict[$stage], $funnelState, $funnelReason);
        }
        $paid = self::paid($range);
        $matched = self::attributed($range, $scope, $view);
        $delivery = self::delivery($range);
        $sites = [
            'funnel' => self::context($range, $funnelState, $funnelReason, 'consented_session_cohort', null, $now,
                ['Seven-day follow-up from visit start', 'Unique visitors are observed browser identifiers']),
            'payment' => self::context($range, $range['includes_today'] ? 'partial_data' : 'available',
                $range['includes_today'] ? 'current_day_open' : null, 'capture_period_all_storefront', self::WEBSITE_CURRENCY, $now,
                ['Gross captures include charged delivery and taxes where applicable and are after discounts',
                    'Confirmed refunds are cumulative against included captures at query time']),
            'attribution' => self::context($range, $matched['state'], $matched['reason'], $view === 'primary' ? 'last_touch' : $view,
                self::WEBSITE_CURRENCY, $now, ['Capture-period website snapshot model', 'Coverage depends on consent and complete tags',
                    'Account-scoped matches require exact Meta IDs and a paid medium; tags are URL evidence']),
            'delivery' => self::context($range, $delivery['serviceability_checked'] > 0 ? 'partial_data' : ($diagnostics ? 'calculation_unavailable' : 'tracking_disabled'),
                $delivery['serviceability_checked'] > 0 ? 'observed_serviceability_checks_only' : 'no_recorded_serviceability_checks',
                'event_period_observed_checks', null, $now, ['A session may check several areas; mixed outcomes are reported separately']),
        ];
        foreach (['payment' => $paid, 'attribution' => $matched['values'], 'delivery' => $delivery] as $source => $values) {
            foreach ($values as $id => $number) {
                $context = $sites[$source];
                if ($source === 'delivery' && $delivery['serviceability_checked'] === 0) {
                    $number = null;
                }
                $facts[$id] = MarketingKpiMetrics::value($number, $context['state'], $context['reason']);
            }
        }
        $sites['funnel']['analytics_enabled'] = $analytics;
        $sites['funnel']['followup_complete'] = $followupComplete;
        $sites['attribution']['attribution_enabled'] = $attribution;
        $sites['attribution']['has_observed_tags'] = $matched['observed'];
        $sites['attribution']['coverage'] = $matched['coverage'] ?? null;
        $sites['delivery']['diagnostics_enabled'] = $diagnostics;
        return [$facts, $sites];
    }

    public static function context(array $range, string $state, ?string $reason, string $basis, ?string $currency,
        DateTimeImmutable $now, array $limitations): array
    {
        return ['state' => $state, 'reason' => $reason, 'timezone' => $range['timezone'], 'currency' => $currency,
            'attribution_basis' => ['mode' => $basis, 'period' => 'application_local_dates'],
            'freshness_utc' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'limitations' => $limitations];
    }

    private static function captureParams(array $range): array
    {
        return [$range['payment_start'], $range['payment_end']];
    }

    private static function paid(array $range): array
    {
        // A customer with a first and repeat purchase in the same period is new for that period.
        return MarketingKpis::select(WebsiteReports::paidCte() . " SELECT
            COUNT(*) AS paid_orders, COUNT(DISTINCT customer_id) AS purchasing_customers,
            COUNT(DISTINCT CASE WHEN customer_type='new' THEN customer_id END) AS new_purchasing_customers,
            COUNT(DISTINCT customer_id) - COUNT(DISTINCT CASE WHEN customer_type='new' THEN customer_id END) AS returning_purchasing_customers,
            COALESCE(SUM(amount),0) AS gross_paid_value, COALESCE(SUM(amount_refunded_inr),0) AS confirmed_refunds
            FROM paid", self::captureParams($range))[0];
    }

    private static function observedPaidSessions(array $range): int
    {
        // The capture window extends through the latest selected session's follow-up.
        $start = $range['payment_start'];
        $paymentZone = new DateTimeZone('+05:30');
        $asOf = (new DateTimeImmutable($range['as_of_utc'], new DateTimeZone('UTC')))->setTimezone($paymentZone)->format('Y-m-d H:i:s');
        $end = min($asOf, (new DateTimeImmutable($range['payment_end'], $paymentZone))->modify('+7 days')->format('Y-m-d H:i:s'));
        $rows = MarketingKpis::select(WebsiteReports::paidCte() . " SELECT COUNT(DISTINCT v.id) AS sessions
            FROM website_visits v JOIN website_order_attribution a ON a.visit_id = v.id
            JOIN paid f ON f.order_id = a.order_id
            WHERE v.started_at >= ? AND v.started_at < ?
                AND f.captured_at >= CONVERT_TZ(v.started_at,'+00:00','+05:30')
                AND f.captured_at < CONVERT_TZ(v.started_at + INTERVAL 7 DAY,'+00:00','+05:30')",
            [$start, $end, $range['utc_start'], $range['utc_end']]);
        return (int) $rows[0]['sessions'];
    }

    public static function attributed(array $range, array $scope, string $view): array
    {
        if ($view === 'meta_reported') {
            return ['values' => [], 'state' => 'incompatible_scope', 'reason' => 'meta_attribution_is_separate', 'observed' => false];
        }
        if ($scope['dataset'] !== 'base') {
            return ['values' => [], 'state' => 'incompatible_scope', 'reason' => 'website_tags_cannot_allocate_meta_breakdown', 'observed' => false];
        }
        if ($scope['account_id'] === null && $scope['entity_filters'] !== []) {
            return ['values' => [], 'state' => 'account_not_connected', 'reason' => 'no_ad_account', 'observed' => false];
        }
        $account = $scope['account_id'] !== null;
        $entityFilters = $scope['entity_filters'];
        [$cte, $params] = self::attributionCte($range, $scope, $view);
        $row = MarketingKpis::select($cte . ' SELECT ' . self::orderTotals() . ",
            COUNT(CASE WHEN matched THEN 1 END) AS matched_orders,
            COUNT(CASE WHEN paid_tag AND NOT matched THEN 1 END) AS unmatched_paid_orders,
            COUNT(CASE WHEN observed THEN 1 END) AS observed_orders, COUNT(*) AS verified_orders
            FROM classified", $params)[0];
        $observed = (int) $row['observed_orders'] > 0;
        $verifiedOrders = (int) $row['verified_orders'];
        $coverage = ['verified_store_orders'=>$verifiedOrders,'orders_with_selected_touch'=>(int) $row['observed_orders'],
            'orders_matched_to_account'=>$account ? (int) $row['matched_orders'] : null,
            'paid_tag_orders_with_unmatched_ids'=>$account ? (int) $row['unmatched_paid_orders'] : null];
        $row = self::customerTotals($row);
        unset($row['observed_orders'], $row['verified_orders'], $row['matched_orders']);
        if (!$account || $entityFilters !== []) {
            unset($row['unmatched_paid_orders']);
        }
        if (!$observed && !WebsiteAnalyticsSettings::enabled('attribution_enabled')) {
            return ['values' => [], 'state' => 'tracking_disabled', 'reason' => 'no_observed_attribution', 'observed' => false,'coverage'=>$coverage];
        }
        if (!$observed && $verifiedOrders > 0) {
            return ['values' => [], 'state' => 'calculation_unavailable', 'reason' => 'no_observed_attribution', 'observed' => false,'coverage'=>$coverage];
        }
        return ['values' => $row, 'state' => 'partial_data',
            'reason' => $observed ? 'consented_attribution_only' : 'no_observed_attribution',
            'observed' => $observed,'coverage'=>$coverage];
    }

    private static function orderTotals(): string
    {
        return "COUNT(CASE WHEN matched AND selected THEN 1 END) AS attributed_paid_orders,
            COALESCE(SUM(CASE WHEN matched AND selected THEN amount END),0) AS attributed_gross_paid_value,
            COALESCE(SUM(CASE WHEN matched AND selected THEN amount_refunded_inr END),0) AS attributed_confirmed_refunds,
            COUNT(DISTINCT CASE WHEN matched AND selected THEN customer_id END) AS distinct_customers,
            COUNT(DISTINCT CASE WHEN matched AND selected AND customer_type='new' THEN customer_id END) AS attributed_new_customers";
    }

    private static function customerTotals(array $row): array
    {
        $row['attributed_returning_customers'] = (int) $row['distinct_customers'] - (int) $row['attributed_new_customers'];
        unset($row['distinct_customers']);
        return $row;
    }

    public static function grouped(array $range, array $scope, string $view, array $ids, DateTimeImmutable $now): array
    {
        $account = self::attributed($range,$scope,$view);
        $context = self::context($range,$account['state'],$account['reason'],$view === 'primary' ? 'last_touch' : $view,
            self::WEBSITE_CURRENCY,$now,['Verified capture dates. Only consistent, account-scoped paid URL tag IDs are credited.',
                'Coverage counts describe all verified storefront orders and the selected account. Unmatched orders cannot be allocated to entities.']);
        $context['coverage'] = $account['coverage'] ?? null;
        if ($account['state'] !== 'partial_data' || $ids === []) {
            return [$context,[]];
        }
        [$cte,$params] = self::attributionCte($range,$scope,$view);
        $marks = implode(',',array_fill(0,count($ids),'?'));
        $rows = MarketingKpis::select($cte . ' SELECT attribution_entity_id,' . self::orderTotals() .
            " FROM classified WHERE matched AND selected AND attribution_entity_id IN ($marks) GROUP BY attribution_entity_id",[...$params,...$ids]);
        $totals = [];
        foreach ($rows as $row) {
            $id = $row['attribution_entity_id'];
            unset($row['attribution_entity_id']);
            $totals[$id] = self::customerTotals($row);
        }
        return [$context,$totals];
    }

    /** Verified captures with reusable account and exact touch evidence flags. */
    public static function attributionCte(array $range, array $scope, string $view): array
    {
        $touch = $view === 'first_touch' ? 'a.first_touch' : 'a.last_touch';
        $scopeId = $scope['account_id'];
        $entityFilters = $scope['entity_filters'];
        $account = $scopeId !== null;
        $accountParams = [];
        $entityParams = [];
        $joins = '';
        $condition = "JSON_TYPE(JSON_EXTRACT($touch,'$.source')) = 'STRING' AND JSON_TYPE(JSON_EXTRACT($touch,'$.medium')) = 'STRING'";
        $paidTag = 'FALSE';
        $resolved = ['campaign_id'=>'NULL','adset_id'=>'NULL','ad_id'=>'NULL'];
        if ($account) {
            $resolved = ['campaign_id'=>'COALESCE(c.entity_id,s.campaign_id,d.campaign_id)',
                'adset_id'=>'COALESCE(s.entity_id,d.adset_id)','ad_id'=>'d.entity_id'];
            $parts = ['campaign_id'=>'c', 'adset_id'=>'s', 'ad_id'=>'d'];
            $columns = [];
            $valid = [];
            foreach ($parts as $id => $alias) {
                $column = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT($touch,'$.tags.$id')), 'null')";
                $columns[$id] = $column;
                $level = $id === 'adset_id' ? 'adset' : substr($id, 0, -3);
                $joins .= " LEFT JOIN meta_marketing_entities $alias ON $alias.account_id = ? AND $alias.entity_level = '$level'
                    AND $alias.entity_id = CONVERT($column USING ascii) COLLATE ascii_bin";
                $accountParams[] = $scopeId;
                $valid[] = "($column IS NULL OR ($column REGEXP '^[1-9][0-9]{0,24}$' AND $alias.entity_id IS NOT NULL))";
            }
            $valid[] = '(c.entity_id IS NOT NULL OR s.entity_id IS NOT NULL OR d.entity_id IS NOT NULL)';
            $valid[] = '(c.entity_id IS NULL OR s.entity_id IS NULL OR c.entity_id = s.campaign_id)';
            $valid[] = '(c.entity_id IS NULL OR d.entity_id IS NULL OR c.entity_id = d.campaign_id)';
            $valid[] = '(s.entity_id IS NULL OR d.entity_id IS NULL OR (s.entity_id = d.adset_id AND s.campaign_id = d.campaign_id))';
            $paidTag = "JSON_UNQUOTE(JSON_EXTRACT($touch,'$.evidence')) = 'url_tags'
                AND LOWER(JSON_UNQUOTE(JSON_EXTRACT($touch,'$.medium'))) IN ('paid_social','paid-social','paidsocial','paid','cpc','ppc','cpm')
                AND COALESCE(" . implode(',', $columns) . ") IS NOT NULL";
            $condition = "($paidTag) AND " . implode(' AND ', $valid);
        }
        $scopeClauses = [];
        foreach ($entityFilters as $name => $value) {
            $column = match ($name) {
                'campaign_id' => 'campaign_id', 'adset_id' => 'adset_id',
                default => MetaMarketingData::LEVEL_IDS[$scope['level']],
            };
            $field = $resolved[$column];
            $scopeClauses[] = "$field = ?";
            $entityParams[] = $value;
        }
        $selected = $scopeClauses === [] ? 'TRUE' : implode(' AND ', $scopeClauses);
        $reportingId = $resolved[MetaMarketingData::LEVEL_IDS[$scope['level']]] ?? 'NULL';
        $cte = WebsiteReports::paidCte() . ", classified AS (
            SELECT f.*, COALESCE(($condition),FALSE) AS matched, COALESCE(($paidTag),FALSE) AS paid_tag,
                COALESCE(($selected),FALSE) AS selected, $touch IS NOT NULL AS observed, $reportingId AS attribution_entity_id
            FROM paid f LEFT JOIN website_order_attribution a ON a.order_id=f.order_id $joins
        )";
        return [$cte, [...self::captureParams($range), ...$entityParams, ...$accountParams]];
    }

    private static function delivery(array $range): array
    {
        return MarketingKpis::select("WITH checks AS (
            SELECT visit_id, MIN(serviceable) AS low, MAX(serviceable) AS high FROM website_funnel_events
            WHERE event_name = 'delivery_serviceability_checked' AND occurred_at >= ? AND occurred_at < ?
              AND serviceable IN (0,1) GROUP BY visit_id
        )
        SELECT COUNT(CASE WHEN low=1 THEN 1 END) AS serviceable_only,
            COUNT(CASE WHEN high=0 THEN 1 END) AS non_serviceable_only,
            COUNT(CASE WHEN low=0 AND high=1 THEN 1 END) AS mixed_serviceability,
            COUNT(*) AS serviceability_checked FROM checks", [$range['utc_start'], $range['utc_end']])[0];
    }
}
