<?php

declare(strict_types=1);

final class MarketingKpiMeta
{
    public const PURCHASE_ACTIONS = ['purchase' => 'purchase', 'omni_purchase' => 'omni_purchase',
        'website_purchase' => 'offsite_conversion.fb_pixel_purchase'];
    private const DELIVERY = ['spend' => 'spend', 'impressions' => 'impressions', 'all_clicks' => 'clicks',
        'link_clicks' => 'inline_link_clicks'];

    public static function scope(array $filter): array
    {
        $level = $filter['level'] ?? 'account';
        $dataset = $filter['dataset'] ?? 'base';
        if (!is_string($level) || !isset(MetaMarketingData::LEVEL_IDS[$level]) || !is_string($dataset)
            || !array_key_exists($dataset, MetaMarketingData::BREAKDOWNS) || ($dataset !== 'base' && $level !== 'ad')) {
            throw new InvalidArgumentException('Choose a supported Meta reporting level and dataset.');
        }
        $ids = [];
        foreach (['entity_id', 'campaign_id', 'adset_id'] as $key) {
            if (array_key_exists($key, $filter)) {
                $id = MetaMarketingSettings::id($filter[$key]);
                if ($id === null) {
                    throw new InvalidArgumentException('Invalid Meta entity filter.');
                }
                $ids[$key] = $id;
            }
        }
        if (($level === 'account' && $ids !== []) || ($level === 'campaign' && isset($ids['adset_id']))) {
            throw new InvalidArgumentException('Choose a Meta level compatible with the entity filters.');
        }
        $dimensions = [];
        foreach (MetaMarketingData::BREAKDOWNS[$dataset] as $key) {
            if (array_key_exists($key, $filter)) {
                $value = $filter[$key];
                if (!is_string($value) || $value === '' || strlen($value) > 100 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                    throw new InvalidArgumentException('Invalid Meta breakdown filter.');
                }
                $dimensions[$key] = $value;
            }
        }
        $purchase = $filter['purchase_action'] ?? 'purchase';
        if (!is_string($purchase) || !isset(self::PURCHASE_ACTIONS[$purchase])) {
            throw new InvalidArgumentException('Choose a supported purchase action.');
        }
        $window = $filter['action_window'] ?? null;
        if ($window !== null && !in_array($window, [...MetaMarketingSettings::WINDOWS, 'provider_value'], true)) {
            throw new InvalidArgumentException('Choose a supported Meta action window.');
        }
        $account = null;
        if (array_key_exists('account_id', $filter)) {
            $account = MetaMarketingSettings::accountId($filter['account_id']);
            if ($account === null) {
                throw new InvalidArgumentException('Choose a valid Meta ad account.');
            }
        }
        $seriesKey = $filter['series_key'] ?? null;
        if ($seriesKey !== null && (!is_string($seriesKey) || !preg_match('/^[0-9a-f]{64}$/D', $seriesKey))) {
            throw new InvalidArgumentException('Choose a valid Meta reporting series.');
        }

        $config = null;
        $series = null;
        $connectionStatus = null;
        if (MetaMarketingSettings::ready()) {
            $connections = MetaMarketingReports::connections();
            $config = $connections['configuration'];
            $account ??= $config['account_id'];
            if ($account !== null) {
                $connectionStatus = $account === $config['account_id'] ? $connections['connection_status'] : 'historical_account';
                $history = MetaMarketingReports::series($account)['rows'];
                foreach ($history as $candidate) {
                    if ($seriesKey !== null && $candidate['series_key'] === $seriesKey) {
                        $series = $candidate;
                        break;
                    }
                    if ($seriesKey === null && $candidate['series_key'] === $connections['current_series_key']
                        && $account === $config['account_id']) {
                        $series = $candidate;
                        break;
                    }
                }
                if ($seriesKey === null && $account !== $config['account_id'] && $series === null) {
                    if (count($history) > 1) {
                        throw new InvalidArgumentException('Choose a historical reporting series.');
                    }
                    $series = $history[0] ?? null;
                }
                if ($seriesKey !== null && $series === null) {
                    throw new InvalidArgumentException('The selected series does not belong to this account.');
                }
            }
        }
        $windows = $series['attribution']['requested_windows'] ?? [];
        $actionKey = match (true) {
            $window === 'provider_value' => $windows === [] ? 'value' : null,
            $window !== null => in_array($window, $windows, true) ? $window : null,
            count($windows) === 1 => $windows[0],
            $windows === [] => 'value',
            default => null,
        };
        return ['account_id' => $account, 'series_key' => $series['series_key'] ?? null, 'series' => $series,
            'level' => $level, 'dataset' => $dataset, 'entity_filters' => $ids, 'dimension_filters' => $dimensions,
            'purchase_action' => $purchase, 'purchase_action_type' => self::PURCHASE_ACTIONS[$purchase],
            'action_window' => $actionKey === 'value' ? 'provider_value' : $actionKey,
            'requested_action_window' => $window, 'action_key' => $actionKey, 'config' => $config, 'connection_status' => $connectionStatus];
    }

    public static function coverage(array $scope, array $range, DateTimeImmutable $now): array
    {
        $timezone = $scope['series']['timezone_name'] ?? $range['timezone'];
        $basis = ['mode' => 'meta_reported', 'period' => 'meta_account_day',
            'report_time' => $scope['series']['attribution']['report_time'] ?? null,
            'requested_windows' => $scope['series']['attribution']['requested_windows'] ?? [],
            'action_window' => $scope['action_window'], 'purchase_action_type' => $scope['purchase_action_type']];
        $latestDate = $now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
        $disconnected = $scope['account_id'] === null || !in_array($scope['connection_status'], ['verified','connected','historical_account'], true);
        $context = [
            'state' => $disconnected ? 'account_not_connected' : 'sync_pending',
            'reason' => $scope['account_id'] === null ? 'no_ad_account' : ($disconnected ? 'account_not_verified' : 'no_published_series'),
            'currency' => $scope['series']['currency'] ?? null, 'timezone' => $timezone,
            'attribution_basis' => $basis, 'freshness_utc' => null, 'oldest_published_at_utc' => null,
            'days_published' => 0, 'days_requested' => $range['days'], 'current_day_included' => $range['to'] >= $latestDate,
            'days_complete' => 0, 'coverage' => [],
            'limitations' => ['Meta account dates and native level only', 'Advertiser report times and attribution are Meta-managed',
                'Reach is available only at the exact synchronized native daily scope'],
        ];
        if ($scope['series'] === null) {
            return $context;
        }
        $rows = MarketingKpis::select('SELECT report_date,status,row_count,synced_at,last_error_code
            FROM meta_marketing_slices WHERE account_id=? AND series_key=? AND reporting_level=? AND dataset=?
              AND report_date BETWEEN ? AND ? ORDER BY report_date', self::params($scope, $range));
        $fresh = [];
        $stale = false;
        $recentLimit = (new DateTimeImmutable($latestDate))->modify('-' . ($scope['config']['refresh_days'] ?? 7) . ' days')->format('Y-m-d');
        $threshold = max(86400, ($scope['config']['frequency_minutes'] ?? 360) * 120);
        foreach ($rows as &$row) {
            $row['stale'] = $row['synced_at'] !== null && $row['report_date'] >= $recentLimit
                && $now->getTimestamp() - strtotime($row['synced_at'] . ' UTC') > $threshold;
            $stale = $stale || $row['stale'];
            if ($row['synced_at'] !== null) {
                $context['days_published']++;
                $fresh[] = $row['synced_at'];
            }
            if ($row['synced_at'] !== null && $row['status'] === 'ready') {
                $context['days_complete']++;
            }
        }
        unset($row);
        $context['coverage'] = $rows;
        $context['freshness_utc'] = $fresh !== [] ? max($fresh) : null;
        $context['oldest_published_at_utc'] = $fresh !== [] ? min($fresh) : null;
        [$context['state'], $context['reason']] = match (true) {
            $context['days_published'] === 0 && in_array('unsupported', array_column($rows, 'status'), true)
                => ['unsupported_metric','dataset_unsupported'],
            $context['days_published'] === 0 && count($rows) > 0 && in_array('failed', array_column($rows, 'status'), true)
                => ['calculation_unavailable','dataset_sync_failed'],
            $context['days_published'] === 0 => ['sync_pending', $context['current_day_included'] ? 'current_day_not_synchronized' : 'no_published_days'],
            $context['days_complete'] !== $range['days'] => ['partial_data','incomplete_meta_period'],
            $stale => ['stale_data','recent_meta_refresh_overdue'],
            default => ['available', null],
        };
        return $context;
    }

    public static function coverageForDay(array $meta, array $day): array
    {
        $synced = $day['synced_at'];
        $full = $synced !== null && $day['status'] === 'ready';
        return array_replace($meta, ['state' => !$full ? 'partial_data' : ($day['stale'] ? 'stale_data' : 'available'),
            'reason' => !$full ? 'incomplete_meta_day' : ($day['stale'] ? 'recent_meta_refresh_overdue' : null),
            'freshness_utc' => $synced, 'oldest_published_at_utc' => $synced,
            'days_published' => (int) ($synced !== null), 'days_complete' => (int) $full, 'days_requested' => 1]);
    }

    private static function params(array $scope, array $range): array
    {
        return [$scope['account_id'], $scope['series_key'], $scope['level'], $scope['dataset'], $range['from'], $range['to']];
    }

    private static function decimal(string $field): string
    {
        return "CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(i.metrics, '$.$field')), 'null') AS DECIMAL(38,16))";
    }

    private static function action(string $field, string $type, string $key): string
    {
        // Field, type and window come only from the fixed metric and adapter definitions.
        return "(SELECT IF(COUNT(*) = 1, MAX(action.value), NULL)
            FROM JSON_TABLE(i.metrics, '$.{$field}[*]' COLUMNS (
                kind VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin PATH '$.action_type',
                value DECIMAL(38,16) PATH '$.\"$key\"' NULL ON EMPTY NULL ON ERROR
            )) AS action WHERE action.kind = '$type')";
    }

    private static function expressions(array $scope): array
    {
        $fields = array_map(self::decimal(...), self::DELIVERY);
        if ($scope['dataset'] !== 'base') {
            return $fields;
        }
        $fields['reach'] = self::decimal('reach');
        $fields['outbound_clicks'] = self::action('outbound_clicks','outbound_click','value');
        if ($scope['action_key'] !== null) {
            foreach (['landing_page_views'=>'landing_page_view','meta_add_to_cart'=>'add_to_cart',
                'meta_initiate_checkout'=>'initiate_checkout','meta_purchases'=>$scope['purchase_action_type']] as $id => $type) {
                $fields[$id] = self::action('actions', $type, $scope['action_key']);
            }
            $fields['meta_purchase_value'] = self::action('action_values', $scope['purchase_action_type'], $scope['action_key']);
            $roasField = $scope['purchase_action'] === 'website_purchase' ? 'website_purchase_roas' : 'purchase_roas';
            $fields['meta_reported_roas'] = self::action($roasField, $scope['purchase_action_type'], $scope['action_key']);
        }
        foreach (['video_plays'=>'video_play_actions','video_p25'=>'video_p25_watched_actions',
            'video_p50'=>'video_p50_watched_actions','video_p75'=>'video_p75_watched_actions','video_p95'=>'video_p95_watched_actions',
            'video_p100'=>'video_p100_watched_actions','video_thruplays'=>'video_thruplay_watched_actions'] as $id => $field) {
            $fields[$id] = self::action($field, 'video_view', 'value');
        }
        return $fields;
    }

    public static function grouped(array $scope, array $range, ?string $group = null, int $page = 1, int $size = 25): array
    {
        if ($scope['series_key'] === null) {
            return [];
        }
        $where = [];
        $params = self::params($scope, $range);
        foreach ($scope['entity_filters'] as $key => $id) {
            $where[] = "i.$key = ?";
            $params[] = $id;
        }
        foreach ($scope['dimension_filters'] as $key => $value) {
            $where[] = "JSON_UNQUOTE(JSON_EXTRACT(i.dimensions, '$.$key')) = ?";
            $params[] = $value;
        }
        $dimensions = match ($group) {
            'date' => ['i.report_date'], 'entity' => ['i.entity_id'],
            'breakdown' => array_map(static fn ($key) => "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(i.dimensions, '$.$key')), 'null')",
                MetaMarketingData::BREAKDOWNS[$scope['dataset']]),
            default => [],
        };
        $keys = [];
        $select = ['COUNT(*) AS observations'];
        $columns = [];
        foreach ($dimensions as $index => $dimension) {
            $keys[] = "g$index";
            $columns[] = "$dimension AS g$index";
        }
        foreach (self::expressions($scope) as $key => $expression) {
            $columns[] = "$expression AS $key";
            $select[] = "SUM($key) AS $key";
            $select[] = "COUNT($key) AS seen_$key";
        }
        $filter = $where === [] ? '' : ' AND ' . implode(' AND ', $where);
        $paging = '';
        if ($keys !== []) {
            $groupBy = implode(', ', $keys);
            $offset = ($page - 1) * $size;
            $orderBy = $group === 'date' ? 'g0 DESC' : $groupBy;
            $paging = " GROUP BY $groupBy ORDER BY $orderBy LIMIT $size OFFSET $offset";
        }
        return MarketingKpis::select('SELECT ' . implode(', ', [...$keys, ...$select]) . ' FROM (SELECT ' . implode(', ', $columns) . "
            FROM meta_marketing_slices s JOIN meta_marketing_insights i
              ON i.account_id=s.account_id AND i.series_key=s.series_key AND i.report_date=s.report_date
              AND i.reporting_level=s.reporting_level AND i.dataset=s.dataset AND i.generation=s.active_generation
            WHERE s.account_id=? AND s.series_key=? AND s.reporting_level=? AND s.dataset=?
              AND s.report_date BETWEEN ? AND ?$filter) observations$paging", $params);
    }

    public static function facts(array $scope, array $context, array $row, bool $nativeReach): array
    {
        $facts = [];
        $state = $context['state'];
        $reason = $context['reason'];
        foreach (self::expressions($scope) as $id => $expression) {
            if (in_array($id, ['reach','meta_reported_roas'], true) && (!$nativeReach || (int) ($row['observations'] ?? 0) > 1)) {
                $facts[$id] = MarketingKpiMetrics::value(null, 'incompatible_scope', 'requires_one_native_daily_total');
                continue;
            }
            if ($context['days_published'] === 0) {
                continue;
            }
            $observations = (int) ($row['observations'] ?? 0);
            $seen = (int) ($row['seen_' . $id] ?? 0);
            if ($seen === 0 && $observations === 0 && isset(self::DELIVERY[$id]) && $scope['entity_filters'] === []
                && $scope['dimension_filters'] === [] && $context['days_complete'] === $context['days_requested']) {
                $facts[$id] = MarketingKpiMetrics::value(0, $state, $reason);
            } elseif ($seen === 0) {
                $facts[$id] = MarketingKpiMetrics::value(null, 'calculation_unavailable', 'metric_missing_in_source');
            } else {
                $facts[$id] = MarketingKpiMetrics::value($row[$id], $seen < $observations ? 'partial_data' : $state,
                    $seen < $observations ? 'metric_missing_in_some_rows' : $reason) + ['complete' => $seen === $observations];
            }
        }
        $scopedDefs = MarketingKpiMetrics::definitions();
        foreach ($scopedDefs as $id => $definition) {
            if ($definition['source'] !== 'meta' || isset($facts[$id])) {
                continue;
            }
            if ($scope['dataset'] !== 'base' && $id !== 'reach' && !isset(self::DELIVERY[$id]) && !in_array($id,
                ['link_ctr','all_click_ctr','link_cpc','cpm'], true)) {
                $facts[$id] = MarketingKpiMetrics::value(null, 'unsupported_metric', 'delivery_only_breakdown');
            } elseif ($scope['dataset'] === 'base' && $scope['action_key'] === null && in_array($id, [
                'landing_page_views','meta_add_to_cart','meta_initiate_checkout','meta_purchases','meta_purchase_value','meta_reported_roas',
            ], true)) {
                $facts[$id] = MarketingKpiMetrics::value(null, 'incompatible_scope', 'select_one_compatible_action_window');
            }
        }
        return $facts;
    }
}
