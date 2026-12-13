<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/marketing/load.php';
require_once dirname(__DIR__) . '/marketing/reports.php';
require_once dirname(__DIR__) . '/website_reports.php';
require_once __DIR__ . '/metrics.php';
require_once __DIR__ . '/meta.php';
require_once __DIR__ . '/website.php';

final class MarketingKpis
{
    public static function select(string $sql, array $params = []): array
    {
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function periods(array $filter, DateTimeImmutable $now): array
    {
        $timezone = new DateTimeZone((string) (App::config()['app']['timezone'] ?? 'Asia/Kolkata'));
        $today = $now->setTimezone($timezone)->setTime(0, 0);
        $month = $today->modify('first day of this month');
        $preset = $filter['period'] ?? (isset($filter['from']) || isset($filter['to']) ? 'custom' : 'last_7_days');
        if (!is_string($preset)) {
            throw new InvalidArgumentException('Choose a reporting period.');
        }
        $custom = $preset === 'custom';
        if ($custom) {
            $from = MetaMarketingData::date($filter['from'] ?? null);
            $to = MetaMarketingData::date($filter['to'] ?? null);
            if ($from === null || $to === null) {
                throw new InvalidArgumentException('Choose valid inclusive report dates.');
            }
        } else {
            if (isset($filter['from']) || isset($filter['to'])) {
                throw new InvalidArgumentException('Date fields require the custom period.');
            }
            [$first, $last] = match ($preset) {
                'today' => [$today, $today],
                'yesterday' => [$today->modify('-1 day'), $today->modify('-1 day')],
                'last_7_days' => [$today->modify('-7 days'), $today->modify('-1 day')],
                'last_14_days' => [$today->modify('-14 days'), $today->modify('-1 day')],
                'last_30_days' => [$today->modify('-30 days'), $today->modify('-1 day')],
                'current_month' => [$month, $today],
                'previous_month' => [$month->modify('-1 month'), $month->modify('-1 day')],
                default => throw new InvalidArgumentException('Choose a supported reporting period.'),
            };
            [$from, $to] = [$first->format('Y-m-d'), $last->format('Y-m-d')];
        }
        if ($to > $today->format('Y-m-d')) {
            throw new InvalidArgumentException('Choose dates through today.');
        }
        $current = self::range($from, $to, $today, $now);
        if ($preset === 'previous_month') {
            [$previousFrom, $previousTo] = [$month->modify('-2 months')->format('Y-m-d'), $month->modify('-1 month -1 day')->format('Y-m-d')];
        } else {
            [$previousFrom, $previousTo] = [$current['previous_from'], $current['previous_to']];
        }
        return ['preset' => $preset, 'comparison_basis' => $preset === 'previous_month' ? 'preceding_calendar_month' : 'preceding_equal_days',
            'current' => $current, 'previous' => self::range($previousFrom, $previousTo, $today, $now)];
    }

    private static function range(string $from, string $to, DateTimeImmutable $today, DateTimeImmutable $now): array
    {
        $range = WebsiteReports::range($from, $to);
        $range['includes_today'] = $to === $today->format('Y-m-d');
        $range['calendar_end_utc'] = $range['utc_end'];
        $range['as_of_utc'] = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        if ($range['includes_today']) {
            $range['utc_end'] = $range['as_of_utc'];
            $range['payment_end'] = $now->setTimezone(new DateTimeZone('+05:30'))->format('Y-m-d H:i:s');
        }
        return $range + ['days' => (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1];
    }

    public static function report(array $filter, ?DateTimeImmutable $now = null): array
    {
        $report = $filter['report'] ?? 'overview';
        $defs = MarketingKpiMetrics::definitions();
        if ($report === 'definitions') {
            return ['definitions' => $defs, 'sources' => MarketingKpiMetrics::SOURCES];
        }
        if (!in_array($report, ['overview','groups','products','landings','delivery','quality'], true)) {
            throw new InvalidArgumentException('Choose a supported KPI report.');
        }
        $now ??= new DateTimeImmutable('now');
        $periods = self::periods($filter, $now);
        $range = $periods['current'];
        $page = self::page($filter['page'] ?? 1);
        $size = self::page($filter['page_size'] ?? 25);
        if (in_array($report, ['products','landings','delivery'], true)) {
            if (!WebsiteAnalytics::ready()) {
                throw new DomainException('Website report storage is unavailable.');
            }
            $data = Database::transaction(static fn () => $report === 'delivery'
                ? ['current' => WebsiteReports::diagnostics($range,'delivery'),
                    'previous' => WebsiteReports::diagnostics($periods['previous'],'delivery')]
                : self::websiteRows($report, $filter, $periods, $page, $size));
            return ['periods' => $periods, 'source' => 'website', 'data' => $data, 'freshness_utc' => $range['as_of_utc']];
        }
        $view = $filter['attribution_view'] ?? 'primary';
        if (!in_array($view, ['primary','first_touch','last_touch','meta_reported'], true)) {
            throw new InvalidArgumentException('Choose a supported attribution view.');
        }
        return Database::transaction(static function () use ($report, $filter, $defs, $periods, $now, $view, $page, $size): array {
            $scope = MarketingKpiMeta::scope($filter);
            $publicScope = $scope;
            unset($publicScope['config'], $publicScope['action_key']);
            $base = ['periods' => $periods, 'scope' => $publicScope, 'attribution_view' => $view];
            if ($report === 'groups') {
                $base['groups'] = self::groups($scope, $periods['current'], $defs, $filter['group_by'] ?? 'date', $view, $now, $page, $size);
                return $base;
            }
            $current = self::overview($scope, $periods['current'], $view, $defs, $now, $report === 'quality');
            $previous = self::overview($scope, $periods['previous'], $view, $defs, $now, $report === 'quality');
            if ($report === 'quality') {
                return $base + ['current' => $current['quality'], 'previous' => $previous['quality']];
            }
            return $base + ['current' => $current, 'previous' => $previous,
                'comparison' => MarketingKpiMetrics::compare($current['metrics'], $previous['metrics'])];
        });
    }

    private static function websiteRows(string $report, array $filter, array $periods, int $page, int $size): array
    {
        $current = $periods['current'];
        $previous = $periods['previous'];
        $product = $report === 'products';
        if ($product && !in_array($filter['group_by'] ?? 'product', ['product','variant'], true)) {
            throw new InvalidArgumentException('Choose product or variant grouping.');
        }
        $rows = $product ? WebsiteReports::products($current, $filter, $page, $size) : WebsiteReports::landingPages($current, $page, $size);
        if ($rows['rows'] === []) {
            return $rows;
        }
        $identifier = $product ? 'item_id' : 'landing_path';
        $keys = array_column($rows['rows'], $identifier);
        $comparison = $product ? WebsiteReports::products($previous, $filter, 1, $size, $keys)
            : WebsiteReports::landingPages($previous, 1, $size, $keys);
        $previousRows = array_column($comparison['rows'], null, $identifier);
        $fields = $product ? ['viewing_sessions','cart_sessions','viewers_that_added','view_to_cart_rate','selection_sessions',
            'unavailable_events','paid_orders','paid_units'] : ['eligible_sessions','visitors'];
        foreach ($rows['rows'] as &$row) {
            foreach ($fields as $field) {
                $row['comparison'][$field] = MarketingKpiMetrics::comparison(MarketingKpiMetrics::value($row[$field], 'partial_data'),
                    MarketingKpiMetrics::value($previousRows[$row[$identifier]][$field] ?? null, 'partial_data'));
            }
        }
        unset($row);
        return $rows;
    }

    private static function page($value): int
    {
        $clean = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>100]]);
        if ($clean === false) {
            throw new InvalidArgumentException('Choose pagination values between 1 and 100.');
        }
        return $clean;
    }

    public static function exactEntity(array $scope): bool
    {
        return $scope['level'] === 'account' || isset($scope['entity_filters']['entity_id'])
            || ($scope['level'] === 'campaign' && isset($scope['entity_filters']['campaign_id']))
            || ($scope['level'] === 'adset' && isset($scope['entity_filters']['adset_id']));
    }

    public static function crossContext(array $scope, array $range, array $meta, array $website): array
    {
        $basis = $website['attribution_basis']['mode'];
        $metaZone = new DateTimeZone($meta['timezone']);
        $zone = new DateTimeZone($range['timezone']);
        $aligned = true;
        if ($zone->getName() !== $metaZone->getName()) {
            $local = new DateTimeImmutable($range['from'], $zone);
            for ($i = 0; $i <= $range['days']; $i++) {
                if ($local->getTimestamp() !== (new DateTimeImmutable($local->format('Y-m-d'), $metaZone))->getTimestamp()) {
                    $aligned = false;
                    break;
                }
                $local = $local->modify('+1 day');
            }
        }
        [$state, $reason] = match (true) {
            $website['state'] !== 'partial_data' => [$website['state'], $website['reason']],
            $scope['account_id'] === null => ['account_not_connected','no_ad_account'],
            $scope['dataset'] !== 'base' || !self::exactEntity($scope) => ['incompatible_scope','requires_account_or_exact_base_entity'],
            $scope['series'] === null => [$meta['state'],$meta['reason']],
            $meta['currency'] !== MarketingKpiWebsite::WEBSITE_CURRENCY => ['incompatible_scope','currency_mismatch'],
            !$aligned => ['incompatible_scope','reporting_day_boundaries_differ'],
            $meta['days_published'] === 0 => [$meta['state'], $meta['reason']],
            $range['includes_today'] => ['calculation_unavailable','current_day_cross_source_incomplete'],
            $meta['days_complete'] !== $range['days'] => ['calculation_unavailable','meta_spend_period_incomplete'],
            $meta['state'] === 'stale_data' => ['stale_data','recent_meta_refresh_overdue'],
            default => ['partial_data','consented_attribution_only'],
        };
        return ['state' => $state, 'reason' => $reason, 'currency' => MarketingKpiWebsite::WEBSITE_CURRENCY,
            'timezone' => $range['timezone'], 'freshness_utc' => $meta['freshness_utc'],
            'attribution_basis' => ['mode'=>$basis, 'period'=>'paid_capture_and_meta_delivery_dates', 'meta_action_windows_used'=>false],
            'limitations' => ['Period-based, with capture date for orders and delivery date for spend',
                'Blended CAC includes all compatible spend because acquisition-only spend is unavailable',
                'No currency conversion or attribution of Meta delivery by website demographics']];
    }

    private static function overview(array $scope, array $range, string $view, array $defs, DateTimeImmutable $now, bool $qualityOnly): array
    {
        $meta = MarketingKpiMeta::coverage($scope, $range, $now);
        $facts = [];
        if (!$qualityOnly) {
            $obs = $meta['days_published'] > 0 ? (MarketingKpiMeta::grouped($scope, $range)[0] ?? []) : [];
            $facts = MarketingKpiMeta::facts($scope, $meta, $obs, $range['days'] === 1 && self::exactEntity($scope));
        }
        if (WebsiteAnalytics::ready()) {
            [$websiteFacts, $website] = MarketingKpiWebsite::collect($range, $scope, $view, $now);
            $facts += $websiteFacts;
        } else {
            $website = array_fill_keys(['funnel','payment','attribution','delivery'],
                MarketingKpiWebsite::context($range, 'calculation_unavailable', 'website_schema_unavailable', $view, null, $now, []));
        }
        $contexts = ['meta'=>$meta] + $website;
        $cross = self::crossContext($scope, $range, $meta, $website['attribution']);
        $contexts['cross'] = $cross;
        if ($qualityOnly) {
            return ['quality' => $contexts];
        }
        if (!in_array($cross['state'], ['partial_data','stale_data'], true)) {
            foreach ($defs as $id => $def) {
                if ($def['source'] === 'cross') {
                    $facts[$id] = MarketingKpiMetrics::value(null, $cross['state'], $cross['reason']);
                }
            }
        }
        return ['metrics' => MarketingKpiMetrics::calculate($defs, $facts, $contexts, $range), 'quality' => $contexts];
    }

    private static function groups(array $scope, array $range, array $defs, $group, string $view, DateTimeImmutable $now, int $page, int $size): array
    {
        if (!in_array($group, ['date','entity','breakdown'], true) || ($group === 'breakdown' && $scope['dataset'] === 'base')
            || ($group === 'entity' && $scope['level'] === 'account')) {
            throw new InvalidArgumentException('Choose a grouping compatible with this Meta level and dataset.');
        }
        $meta = MarketingKpiMeta::coverage($scope, $range, $now);
        $rawRows = $meta['days_published'] > 0 ? MarketingKpiMeta::grouped($scope, $range, $group, $page, $size) : [];
        $metadata = [];
        $attribution = null;
        $entityTotals = [];
        $entityGroup = $group === 'entity' && $scope['dataset'] === 'base';
        if ($group === 'entity' && $rawRows !== []) {
            $ids = array_column($rawRows, 'g0');
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $stored = self::select("SELECT entity_id,campaign_id,adset_id,name,effective_status,attributes FROM meta_marketing_entities
                WHERE account_id=? AND entity_level=? AND entity_id IN ($marks)", [$scope['account_id'],$scope['level'], ...$ids]);
            foreach ($stored as $item) {
                $item['attributes'] = json_decode($item['attributes'], true);
                $metadata[$item['entity_id']] = $item;
            }
        }
        if ($entityGroup) {
            [$attribution,$entityTotals] = WebsiteAnalytics::ready()
                ? MarketingKpiWebsite::grouped($range,$scope,$view,array_column($rawRows,'g0'),$now)
                : [MarketingKpiWebsite::context($range,'calculation_unavailable','website_schema_unavailable',$view,
                    MarketingKpiWebsite::WEBSITE_CURRENCY,$now,[]),[]];
        }
        $defs = array_filter($defs, static fn ($def) => $def['source'] === 'meta' || ($entityGroup &&
            in_array($def['source'],['attribution','cross'],true) && $def['id'] !== 'unmatched_paid_orders'));
        $dayCoverage = array_column($meta['coverage'], null, 'report_date');
        $rows = [];
        foreach ($rawRows as $row) {
            $rowRange = $range;
            $context = $meta;
            $key = match ($group) {
                'date' => ['report_date' => $row['g0']],
                'entity' => ['entity_id' => $row['g0'], 'entity' => $metadata[$row['g0']] ?? null],
                default => ['dimensions' => array_combine(MetaMarketingData::BREAKDOWNS[$scope['dataset']],
                    array_map(static fn (int $i) => $row['g' . $i], array_keys(MetaMarketingData::BREAKDOWNS[$scope['dataset']])) )],
            };
            if ($group === 'date') {
                $rowRange = array_replace($range, ['from'=>$row['g0'],'to'=>$row['g0'],'days'=>1]);
                $context = MarketingKpiMeta::coverageForDay($meta, $dayCoverage[$row['g0']]);
            }
            $native = ($group === 'entity' && $range['days'] === 1) || ($group === 'date' && self::exactEntity($scope));
            $facts = MarketingKpiMeta::facts($scope, $context, $row, $native);
            $sources = ['meta'=>$context];
            if ($entityGroup) {
                $exact = $scope;
                $exact['entity_filters']['entity_id'] = $row['g0'];
                $cross = self::crossContext($exact,$range,$context,$attribution);
                $sources += ['attribution'=>$attribution,'cross'=>$cross];
                if ($attribution['state'] === 'partial_data') {
                    $totals = $entityTotals[$row['g0']] ?? array_fill_keys(['attributed_paid_orders','attributed_gross_paid_value',
                        'attributed_confirmed_refunds','attributed_new_customers','attributed_returning_customers'],0);
                    $verifiedZero = !$range['includes_today'] && ($attribution['coverage']['verified_store_orders'] ?? null) === 0;
                    foreach ($totals as $id=>$value) {
                        $facts[$id] = MarketingKpiMetrics::value($value,$verifiedZero ? 'available' : $attribution['state'],
                            $verifiedZero ? 'no_verified_store_captures_in_closed_period' : $attribution['reason']);
                    }
                }
                $key['website_attribution'] = ['state'=>$attribution['state'],'reason'=>$attribution['reason'],
                    'cross_source_state'=>$cross['state'],'cross_source_reason'=>$cross['reason'],
                    'basis'=>$attribution['attribution_basis'],'freshness_utc'=>$attribution['freshness_utc']];
            }
            $rows[] = $key + ['metrics' => MarketingKpiMetrics::calculate($defs, $facts, $sources, $rowRange)];
        }
        $result = ['group_by'=>$group, 'page'=>$page, 'page_size'=>$size, 'quality'=>$meta, 'rows'=>$rows];
        return $entityGroup ? $result + ['website_attribution'=>$attribution] : $result;
    }
}
