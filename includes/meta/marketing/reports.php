<?php

declare(strict_types=1);

final class MetaMarketingReports
{
    private static function select(string $sql, array $values = []): array
    {
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($values);
        return $stmt->fetchAll();
    }

    private static function offset(int $page, int $size): int
    {
        if ($page < 1 || $page > 100 || $size < 1 || $size > 100) {
            throw new InvalidArgumentException('Invalid report pagination.');
        }
        return ($page - 1) * $size;
    }

    private static function account($requested = null): string
    {
        $value = $requested ?? MetaMarketingSettings::config()['account_id'];
        $id = MetaMarketingSettings::accountId($value);
        if ($id === null || self::select('SELECT 1 FROM meta_marketing_accounts WHERE account_id=?', [$id]) === []) {
            throw new InvalidArgumentException('Select a locally configured Meta ad account.');
        }
        return $id;
    }

    public static function connections(): array
    {
        $config = MetaMarketingSettings::config();
        $id = $config['account_id'];
        $token = MetaMarketingSettings::readToken() !== null;
        $active = $id === null ? null : self::select('SELECT * FROM meta_marketing_accounts WHERE account_id=?', [$id])[0] ?? null;
        $connectionStatus = 'unconfigured';
        $series = null;
        if ($active !== null) {
            $connectionStatus = !$token ? 'configured_missing_token'
                : (MetaMarketingSettings::expired($config) ? 'expired'
                    : ($active['checked_revision'] === $config['revision'] ? $active['connection_status'] : 'configured'));
            if (isset($active['currency'], $active['timezone_name']) && is_string($config['version'])) {
                $series = MetaMarketingData::series($config, $active)['series_key'];
            }
            $active['verification_applies_to_current_configuration'] = $active['checked_revision'] === $config['revision'];
            if (!$active['verification_applies_to_current_configuration']) {
                $active['permission_status'] = 'unknown';
            }
            $active['connection_status'] = $connectionStatus;
            $active['last_error'] = MetaMarketingFailure::describe($active['last_error_code']);
            unset($active['checked_revision']);
        }
        unset($config['revision']);
        return [
            'configuration' => $config, 'connection_status' => $connectionStatus, 'token_configured' => $token,
            'token_expiry_source' => $config['token_expiry_utc'] !== null ? 'administrator' : null,
            'live_reads_enabled_on_host' => MetaMarketingSettings::liveReadsAllowed(), 'account' => $active,
            'current_series_key' => $series,
            'accounts' => self::select('SELECT account_id,name,currency,timezone_name,last_verified_at FROM meta_marketing_accounts ORDER BY account_id LIMIT 100'),
            'supported_attribution_windows' => MetaMarketingSettings::WINDOWS,
        ];
    }

    public static function diagnostics($requestedAccount): array
    {
        $id = self::account($requestedAccount);
        $state = self::select('SELECT * FROM meta_marketing_sync_state WHERE account_id=?', [$id])[0] ?? [];
        $job = json_decode((string) ($state['checkpoint'] ?? ''), true);
        $result = self::resultDetails($state['result'] ?? null);
        $verification = self::resultDetails($state['verification_result'] ?? null);
        $stage = null;
        if (is_array($job)) {
            $stage = ['kind' => $job['kind'], 'phase' => $job['phase'], 'entity_rows' => $job['entity_rows'],
                'insight_rows' => $job['insight_rows'], 'published_slices' => $job['published_slices']];
            if ($job['phase'] === 'insights') {
                $stage['report_date'] = $job['days'][$job['day_index']];
                [$stage['reporting_level'], $stage['dataset']] = MetaMarketingData::slices()[$job['slice_index']];
            }
        }
        $counts = ['campaign' => 0, 'adset' => 0, 'ad' => 0];
        foreach (self::select('SELECT entity_level, COUNT(*) n FROM meta_marketing_entities WHERE account_id=? GROUP BY entity_level', [$id]) as $row) {
            $counts[$row['entity_level']] = (int) $row['n'];
        }
        $state['last_error'] = MetaMarketingFailure::describe($state['last_error_code'] ?? null);
        unset($state['checkpoint'], $state['revision'], $state['result'], $state['verification_result']);
        return $state + ['account_id' => $id, 'entity_counts' => $counts, 'current_task' => $stage, 'last_result' => $result, 'last_verification_result' => $verification];
    }

    private static function resultDetails(?string $json): ?array
    {
        $result = json_decode((string) $json, true);
        if (!is_array($result)) {
            return null;
        }
        foreach ($result['issues'] as &$issue) {
            $issue['description'] = MetaMarketingFailure::describe($issue['code']);
        }
        unset($issue);
        return $result;
    }

    public static function series($requestedAccount): array
    {
        $id = self::account($requestedAccount);
        $rows = self::select('SELECT series_key, version, currency, timezone_name, ANY_VALUE(attribution) attribution,
                MIN(report_date) first_report_date, MAX(report_date) last_report_date, MAX(synced_at) latest_sync_at
            FROM meta_marketing_slices WHERE account_id=? GROUP BY series_key,version,currency,timezone_name
            ORDER BY latest_sync_at DESC, series_key', [$id]);
        foreach ($rows as &$row) {
            $row['attribution'] = json_decode($row['attribution'], true);
        }
        unset($row);
        return ['account_id' => $id, 'rows' => $rows];
    }

    public static function entities(array $filter, int $page, int $size): array
    {
        $id = self::account($filter['account_id'] ?? null);
        $level = $filter['level'] ?? 'campaign';
        if (!is_string($level) || !isset(MetaMarketingData::EDGES[$level])) {
            throw new InvalidArgumentException('Select campaign, ad set or advertisement.');
        }
        $offset = self::offset($page, $size);
        $where = ['account_id=?', 'entity_level=?'];
        $params = [$id, $level];
        foreach (['entity_id', 'campaign_id', 'adset_id'] as $name) {
            if (isset($filter[$name])) {
                $value = MetaMarketingSettings::id($filter[$name]);
                if ($value === null) {
                    throw new InvalidArgumentException('Enter a valid entity ID.');
                }
                $where[] = "$name=?";
                $params[] = $value;
            }
        }
        if (isset($filter['status'])) {
            $status = $filter['status'];
            if (!is_string($status) || !preg_match('/^[A-Z_]{1,32}$/D', $status)) {
                throw new InvalidArgumentException('Invalid effective status.');
            }
            $where[] = 'effective_status=?';
            $params[] = $status;
        }
        $rows = self::select('SELECT entity_id,entity_level,campaign_id,adset_id,name,configured_status,effective_status,attributes,synced_at
            FROM meta_marketing_entities WHERE ' . implode(' AND ', $where) . " ORDER BY entity_id LIMIT $size OFFSET $offset", $params);
        foreach ($rows as &$row) {
            $row['attributes'] = json_decode($row['attributes'], true);
        }
        unset($row);
        return ['account_id' => $id, 'level' => $level, 'page' => $page, 'page_size' => $size, 'rows' => $rows];
    }

    private static function dateRange($from, $to): array
    {
        $start = MetaMarketingData::date($from);
        $end = MetaMarketingData::date($to);
        if ($start === null || $end === null || $end < $start
            || (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days >= 90) {
            throw new InvalidArgumentException('Choose an inclusive date range of 1–90 days.');
        }
        return [$start, $end];
    }

    public static function insights(array $filter, int $page, int $size): array
    {
        return Database::transaction(static fn (): array => self::insightSnapshot($filter, $page, $size));
    }

    private static function insightSnapshot(array $filter, int $page, int $size): array
    {
        $id = self::account($filter['account_id'] ?? null);
        $offset = self::offset($page, $size);
        [$from, $to] = self::dateRange($filter['from'] ?? null, $filter['to'] ?? null);
        $level = $filter['level'] ?? 'ad';
        $dataset = $filter['dataset'] ?? 'base';
        if (!is_string($level) || !isset(MetaMarketingData::LEVEL_IDS[$level]) || !is_string($dataset)
            || !array_key_exists($dataset, MetaMarketingData::BREAKDOWNS) || ($dataset !== 'base' && $level !== 'ad')) {
            throw new InvalidArgumentException('Choose a supported reporting level and dataset.');
        }
        $series = $filter['series_key'] ?? null;
        if ($series === null) {
            $connection = self::connections();
            if ($connection['configuration']['account_id'] === $id) {
                $series = $connection['current_series_key'];
            }
            if ($series === null) {
                $history = self::series($id)['rows'];
                if (count($history) > 1) {
                    throw new InvalidArgumentException('Choose an explicit historical data series.');
                }
                $series = $history[0]['series_key'] ?? null;
            }
        }
        if ($series !== null && (!is_string($series) || !preg_match('/^[0-9a-f]{64}$/D', $series))) {
            throw new InvalidArgumentException('Invalid insight series key.');
        }
        $identity = ['account_id' => $id, 'series_key' => $series, 'source' => 'meta_marketing_api',
            'reporting_level' => $level, 'dataset' => $dataset, 'breakdowns' => MetaMarketingData::BREAKDOWNS[$dataset],
            'date_from' => $from, 'date_to' => $to, 'page' => $page, 'page_size' => $size];
        $range = [$id, $series, $level, $dataset, $from, $to];
        $coverage = $series === null ? [] : self::select('SELECT report_date,version,currency,timezone_name,attribution,status,
            last_error_code,row_count,attempted_at,synced_at,published_quality FROM meta_marketing_slices
            WHERE account_id=? AND series_key=? AND reporting_level=? AND dataset=? AND report_date BETWEEN ? AND ? ORDER BY report_date', $range);
        foreach ($coverage as &$row) {
            $row['attribution'] = json_decode($row['attribution'], true);
            $row['last_error'] = MetaMarketingFailure::describe($row['last_error_code']);
        }
        unset($row);
        $where = [];
        $params = [];
        foreach (['entity_id','campaign_id','adset_id'] as $name) {
            if (isset($filter[$name])) {
                $value = MetaMarketingSettings::id($filter[$name]);
                if ($value === null) {
                    throw new InvalidArgumentException('Invalid insight entity filter.');
                }
                $where[] = "i.$name=?";
                $params[] = $value;
            }
        }
        foreach (MetaMarketingData::BREAKDOWNS[$dataset] as $name) {
            if (isset($filter[$name])) {
                $value = $filter[$name];
                if (!is_string($value) || strlen($value) > 100 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                    throw new InvalidArgumentException('Invalid breakdown filter.');
                }
                $where[] = "JSON_UNQUOTE(JSON_EXTRACT(i.dimensions,'$.{$name}'))=?";
                $params[] = $value;
            }
        }
        $extra = $where === [] ? '' : ' AND ' . implode(' AND ', $where);
        $rows = $series === null ? [] : self::select("SELECT i.entity_id,i.campaign_id,i.adset_id,i.report_date,
            i.dimensions,i.metrics,s.synced_at FROM meta_marketing_slices s
            JOIN meta_marketing_insights i ON i.account_id=s.account_id AND i.series_key=s.series_key AND i.report_date=s.report_date
               AND i.reporting_level=s.reporting_level AND i.dataset=s.dataset AND i.generation=s.active_generation
            WHERE s.account_id=? AND s.series_key=? AND s.reporting_level=? AND s.dataset=? AND s.report_date BETWEEN ? AND ? $extra
            ORDER BY i.report_date DESC,i.entity_id,i.dimensions_key LIMIT $size OFFSET $offset", [...$range, ...$params]);
        foreach ($rows as &$row) {
            $row['dimensions'] = (object) json_decode($row['dimensions'], true);
            $row['metrics'] = json_decode($row['metrics'], true);
            $row['action_breakout'] = $dataset === 'base' ? MetaMarketingData::actionBreakout($row['metrics']) : null;
        }
        unset($row);
        $days = (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
        $published = array_filter($coverage, static fn (array $item): bool => $item['synced_at'] !== null);
        $complete = count($published) === $days && count(array_filter($published,
            static fn (array $item): bool => $item['status'] === 'ready')) === $days;
        return $identity + [
            'status' => $published === [] ? 'unavailable' : ($complete ? 'available' : 'partial'),
            'currency' => $coverage[0]['currency'] ?? null, 'timezone_name' => $coverage[0]['timezone_name'] ?? null,
            'days_requested' => $days, 'days_published' => count($published),
            'coverage' => $coverage, 'rows' => $rows,
        ];
    }

    /** Decorate Phase 2 orders locally. This service never writes attribution snapshots. */
    public static function attribution(array $filter, int $page, int $size): array
    {
        require_once APNI_TOKRI_ROOT . '/includes/meta/website_reports.php';
        $id = self::account($filter['account_id'] ?? null);
        self::offset($page, $size);
        [$from, $to] = self::dateRange($filter['from'] ?? null, $filter['to'] ?? null);
        if (!WebsiteAnalytics::ready()) {
            throw new DomainException('Website attribution storage is unavailable.');
        }
        $result = WebsiteReports::paidOrders(WebsiteReports::range($from, $to), $filter, $page, $size);
        $ids = [];
        $keys = ['campaign' => 'campaign_id', 'adset' => 'adset_id', 'ad' => 'ad_id'];
        foreach ($result['rows'] as $row) {
            foreach (['first_touch', 'last_touch'] as $touch) {
                foreach ($keys as $level => $tag) {
                    $value = MetaMarketingSettings::id($row[$touch]['tags'][$tag] ?? null);
                    if ($value !== null) {
                        $ids[$value] = $value;
                    }
                }
            }
        }
        $entities = [];
        if ($ids !== []) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            foreach (self::select("SELECT entity_level,entity_id,campaign_id,adset_id,name FROM meta_marketing_entities
                WHERE account_id=? AND entity_id IN ($marks)", [$id, ...array_values($ids)]) as $entity) {
                $entities[$entity['entity_level']][$entity['entity_id']] = $entity;
            }
        }
        foreach ($result['rows'] as &$row) {
            $row['first_touch_match'] = self::match($row['first_touch'], $entities, $keys);
            $row['last_touch_match'] = self::match($row['last_touch'], $entities, $keys);
        }
        unset($row);
        return $result + ['meta_account_id' => $id, 'website_currency' => 'INR'];
    }

    private static function match(?array $touch, array $entities, array $keys): array
    {
        $submitted = [];
        $matched = [];
        foreach ($keys as $level => $tag) {
            $id = MetaMarketingSettings::id($touch['tags'][$tag] ?? null);
            if ($id !== null) {
                $submitted[$level] = $id;
                $matched[$level] = $entities[$level][$id] ?? null;
            }
        }
        $conflict = false;
        foreach ($matched as $entity) {
            if ($entity === null) {
                continue;
            }
            foreach (['campaign', 'adset'] as $parent) {
                if (isset($submitted[$parent], $entity[$parent . '_id'])
                    && $submitted[$parent] !== $entity[$parent . '_id']) {
                    $conflict = true;
                }
            }
        }
        $count = count(array_filter($matched));
        $status = match (true) {
            $conflict => 'conflict',
            $touch === null => 'no_touch',
            $count === 0 => 'unmatched',
            $count < count($submitted) => 'partial',
            default => 'matched',
        };
        return ['status' => $status, 'submitted_ids' => (object) $submitted, 'entities' => (object) $matched];
    }
}
