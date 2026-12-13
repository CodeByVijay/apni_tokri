<?php

declare(strict_types=1);

final class MetaMarketingData
{
    public const LEVEL_IDS = ['account' => 'account_id', 'campaign' => 'campaign_id', 'adset' => 'adset_id', 'ad' => 'ad_id'];
    public const EDGES = ['campaign' => 'campaigns', 'adset' => 'adsets', 'ad' => 'ads'];
    public const BREAKDOWNS = [
        'base' => [],
        'platform' => ['publisher_platform'],
        'placement' => ['publisher_platform', 'platform_position'],
        'audience' => ['age', 'gender'],
        'device' => ['device_platform'],
        'region' => ['region'],
        'hour' => ['hourly_stats_aggregated_by_advertiser_time_zone'],
    ];
    private const DELIVERY_METRICS = ['spend', 'impressions', 'clicks', 'inline_link_clicks'];
    private const BASE_METRICS = ['reach', 'frequency', 'ctr', 'cpc', 'cpm'];
    public const ACTION_METRICS = ['actions', 'action_values', 'cost_per_action_type', 'purchase_roas', 'website_purchase_roas',
        'outbound_clicks', 'video_play_actions', 'video_p25_watched_actions', 'video_p50_watched_actions',
        'video_p75_watched_actions', 'video_p95_watched_actions', 'video_p100_watched_actions', 'video_thruplay_watched_actions'];

    public static function slices(): array
    {
        $slices = [];
        foreach (self::LEVEL_IDS as $level => $field) {
            $slices[] = [$level, 'base'];
        }
        foreach (array_keys(self::BREAKDOWNS) as $dataset) {
            if ($dataset !== 'base') {
                $slices[] = ['ad', $dataset];
            }
        }
        return $slices;
    }

    public static function series(array $config, array $account): array
    {
        $hash = [$config['version'], $account['currency'], $account['timezone_name'], $config['attribution_windows']];
        return [
            'series_key' => hash('sha256', json_encode($hash, JSON_THROW_ON_ERROR)),
            'version' => $config['version'], 'currency' => $account['currency'], 'timezone_name' => $account['timezone_name'],
            'attribution' => ['requested_windows' => $config['attribution_windows'], 'report_time' => 'meta_managed'],
        ];
    }

    public static function date($input): ?string
    {
        if (!is_string($input)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $input, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d') === $input ? $input : null;
    }

    public static function account(array $source, array $config): array
    {
        $expected = $config['account_id'];
        $id = MetaMarketingSettings::accountId($source['id'] ?? null);
        $accountId = MetaMarketingSettings::id($source['account_id'] ?? null);
        if (($id ?? $accountId) !== $expected || (isset($source['id']) && $id !== $expected)
            || (isset($source['account_id']) && $accountId !== $expected)) {
            throw new MetaMarketingFailure('account_mismatch');
        }
        $portfolio = MetaMarketingSettings::id($source['business']['id'] ?? null);
        if ($portfolio !== null && $config['portfolio_id'] !== null && $portfolio !== $config['portfolio_id']) {
            throw new MetaMarketingFailure('account_mismatch');
        }
        $currency = $source['currency'] ?? '';
        $zone = $source['timezone_name'] ?? '';
        if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D', $currency) || !is_string($zone) || strlen($zone) > 64) {
            throw new MetaMarketingFailure('invalid_response');
        }
        try {
            new DateTimeZone($zone);
        } catch (Throwable $e) {
            throw new MetaMarketingFailure('invalid_response');
        }
        return [
            'account_id' => $expected, 'name' => self::plain($source['name'] ?? null, 191),
            'currency' => $currency, 'timezone_name' => $zone, 'portfolio_id' => $portfolio,
            'account_status' => isset($source['account_status']) && is_numeric($source['account_status'])
                ? (int) $source['account_status'] : null,
        ];
    }

    public static function entityQuery(string $level, bool $archived, bool $reduced): array
    {
        $parents = match ($level) {
            'campaign' => '',
            'adset' => ',campaign_id',
            'ad' => ',campaign_id,adset_id',
        };
        $extra = match ($level) {
            'campaign' => ',objective,daily_budget,lifetime_budget,spend_cap',
            'adset' => ',optimization_goal,billing_event,daily_budget,lifetime_budget,start_time,end_time,targeting,attribution_spec',
            'ad' => ',creative{id,name,object_type,object_url,link_url,object_story_spec}',
        };
        $query = [
            'fields' => 'id,account_id,name,status,effective_status,created_time,updated_time' . $parents . ($reduced ? '' : $extra),
            'limit' => 75,
        ];
        if ($archived) {
            $query['effective_status'] = '["ARCHIVED","DELETED"]';
        }
        return $query;
    }

    public static function insightQuery(string $date, string $level, string $dataset, array $config, bool $reduced = false): array
    {
        $parents = match ($level) {
            'account' => [],
            'campaign' => ['campaign_id'],
            'adset' => ['campaign_id', 'adset_id'],
            'ad' => ['campaign_id', 'adset_id', 'ad_id'],
        };
        $fields = ['account_id', 'account_currency', 'date_start', 'date_stop', ...$parents, ...self::DELIVERY_METRICS];
        if (!$reduced && $dataset === 'base') {
            array_push($fields, ...self::BASE_METRICS, ...self::ACTION_METRICS);
        }
        $query = [
            'fields' => implode(',', $fields), 'level' => $level, 'time_increment' => 1, 'limit' => 75,
            'time_range' => json_encode(['since' => $date, 'until' => $date], JSON_THROW_ON_ERROR),
        ];
        if ($dataset !== 'base') {
            $query['breakdowns'] = implode(',', self::BREAKDOWNS[$dataset]);
        } elseif ($config['attribution_windows'] !== []) {
            $query['action_attribution_windows'] = json_encode($config['attribution_windows'], JSON_THROW_ON_ERROR);
        }
        return $query;
    }

    public static function entity(array $row, string $level, string $account): array
    {
        $id = MetaMarketingSettings::id($row['id'] ?? null);
        if ($id === null) {
            throw new MetaMarketingFailure('invalid_response');
        }
        self::checkAccount($row, $account);
        $attributes = [];
        foreach (['objective', 'optimization_goal', 'billing_event', 'created_time', 'updated_time', 'start_time', 'end_time'] as $field) {
            $attributes[$field] = self::plain($row[$field] ?? null, 70);
        }
        foreach (['daily_budget','lifetime_budget','spend_cap'] as $field) {
            $attributes[$field . '_minor'] = self::decimal($row[$field] ?? null, true);
        }
        if ($level === 'adset') {
            $attributes['targeting'] = self::targeting($row['targeting'] ?? null);
            $attributes['attribution_spec'] = null;
            if (is_array($row['attribution_spec'] ?? null)) {
                $rules = [];
                foreach (array_slice($row['attribution_spec'], 0, 20) as $rule) {
                    if (is_array($rule)) {
                        $rules[] = ['event_type' => self::plain($rule['event_type'] ?? null, 40),
                            'window_days' => self::decimal($rule['window_days'] ?? null, true)];
                    }
                }
                $attributes['attribution_spec'] = $rules;
            }
        }
        if ($level === 'ad') {
            $attributes['creative'] = self::creative($row['creative'] ?? null);
        }
        return [
            'entity_id' => $id,
            'campaign_id' => $level === 'campaign' ? $id : MetaMarketingSettings::id($row['campaign_id'] ?? null),
            'adset_id' => $level === 'adset' ? $id : MetaMarketingSettings::id($row['adset_id'] ?? null),
            'name' => self::plain($row['name'] ?? null, 191),
            'configured_status' => self::plain($row['configured_status'] ?? $row['status'] ?? null, 32),
            'effective_status' => self::plain($row['effective_status'] ?? null, 32),
            'attributes' => $attributes,
        ];
    }

    public static function insight(array $row, string $account, array $series, string $date, string $level, string $dataset): array
    {
        self::checkAccount($row, $account);
        if (($row['date_start'] ?? '') !== $date || ($row['date_stop'] ?? '') !== $date
            || (isset($row['account_currency']) && $row['account_currency'] !== $series['currency'])) {
            throw new MetaMarketingFailure('metadata_mismatch');
        }
        $id = $level === 'account' ? $account : MetaMarketingSettings::id($row[self::LEVEL_IDS[$level]] ?? null);
        if ($id === null) {
            throw new MetaMarketingFailure('invalid_response');
        }
        $metrics = [];
        foreach ([...self::DELIVERY_METRICS, ...self::BASE_METRICS] as $field) {
            $metrics[$field] = self::decimal($row[$field] ?? null);
        }
        foreach (self::ACTION_METRICS as $field) {
            $metrics[$field] = isset($row[$field]) && is_array($row[$field]) ? self::actions($row[$field]) : null;
        }
        $dimensions = [];
        foreach (self::BREAKDOWNS[$dataset] as $key) {
            $dimensions[$key] = self::plain($row[$key] ?? null, 100);
        }
        return [
            'entity_id' => $id,
            'campaign_id' => MetaMarketingSettings::id($row['campaign_id'] ?? null),
            'adset_id' => MetaMarketingSettings::id($row['adset_id'] ?? null),
            'dimensions' => $dimensions,
            'dimensions_key' => hash('sha256', json_encode($dimensions, JSON_THROW_ON_ERROR)),
            'metrics' => $metrics,
        ];
    }

    private static function checkAccount(array $row, string $account): void
    {
        if (isset($row['account_id']) && MetaMarketingSettings::accountId($row['account_id']) !== $account) {
            throw new MetaMarketingFailure('account_mismatch');
        }
    }

    /** Identify exact source action types without combining overlapping Meta conversion families. */
    public static function actionBreakout(array $metrics): array
    {
        $types = [
            'landing_page_views' => 'landing_page_view', 'add_to_cart' => 'add_to_cart',
            'initiate_checkout' => 'initiate_checkout', 'purchase' => 'purchase',
            'omni_purchase' => 'omni_purchase', 'website_purchase' => 'offsite_conversion.fb_pixel_purchase',
        ];
        $fields = ['count' => 'actions', 'value' => 'action_values', 'cost_per_action' => 'cost_per_action_type',
            'purchase_roas' => 'purchase_roas', 'website_purchase_roas' => 'website_purchase_roas'];
        $out = [];
        foreach ($types as $label => $type) {
            $out[$label] = ['action_type' => $type];
            foreach ($fields as $key => $field) {
                $matching = array_values(array_filter($metrics[$field] ?? [], static fn (array $row): bool =>
                    $row['action_type'] === $type));
                $out[$label][$key] = count($matching) === 1 ? $matching[0] : null;
            }
        }
        return $out;
    }

    private static function actions(array $values): array
    {
        $result = [];
        foreach (array_slice($values, 0, 200) as $item) {
            if (!is_array($item) || !is_string($item['action_type'] ?? null)
                || !preg_match('/^[a-zA-Z0-9_.-]{1,120}$/D', $item['action_type'])) {
                continue;
            }
            $count = ['action_type' => $item['action_type']];
            foreach (['value', ...MetaMarketingSettings::WINDOWS] as $key) {
                $count[$key] = self::decimal($item[$key] ?? null);
            }
            $result[] = $count;
        }
        return $result;
    }

    private static function targeting($source): ?array
    {
        if (!is_array($source)) {
            return null;
        }
        $result = [];
        foreach (['age_min', 'age_max'] as $field) {
            $result[$field] = self::decimal($source[$field] ?? null, true);
        }
        foreach (['genders', 'publisher_platforms', 'facebook_positions', 'instagram_positions', 'device_platforms'] as $field) {
            $values = $source[$field] ?? null;
            $result[$field] = is_array($values) ? array_values(array_filter(array_map(
                static fn ($value): ?string => self::plain(is_int($value) ? (string) $value : $value, 60),
                array_slice($values, 0, 30)
            ))) : null;
        }
        $geo = $source['geo_locations'] ?? null;
        $result['country_codes'] = is_array($geo['countries'] ?? null) ? array_values(array_filter(
            array_slice($geo['countries'], 0, 70), static fn ($code): bool => is_string($code) && preg_match('/^[A-Z]{2}$/D', $code)
        )) : null;
        foreach (['regions','cities'] as $type) {
            $result[$type] = null;
            if (is_array($geo[$type] ?? null)) {
                $result[$type] = [];
                foreach (array_slice($geo[$type], 0, 50) as $location) {
                    if (is_array($location)) {
                        $result[$type][] = ['key' => MetaMarketingSettings::id($location['key'] ?? null),
                            'name' => self::plain($location['name'] ?? null, 80)];
                    }
                }
            }
        }
        return $result;
    }

    private static function creative($creative): ?array
    {
        if (!is_array($creative)) {
            return null;
        }
        $story = $creative['object_story_spec'] ?? [];
        $link = $story['link_data']['link'] ?? $story['video_data']['call_to_action']['value']['link']
            ?? $story['template_data']['link'] ?? $creative['object_url'] ?? $creative['link_url'] ?? null;
        $destination = null;
        if (is_string($link) && strlen($link) <= 2048) {
            $parts = parse_url($link);
            if (is_array($parts) && in_array($parts['scheme'] ?? null, ['https', 'http'], true)
                && !isset($parts['user']) && !isset($parts['pass'])
                && isset($parts['host']) && str_contains($parts['host'], '.')
                && filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                $path = $parts['path'] ?? '';
                if (preg_match('#^[A-Za-z0-9/%_.~+&=:@-]{0,300}$#D', $path)) {
                    $destination = $parts['scheme'] . '://' . $parts['host'] . $path;
                }
            }
        }
        return ['id' => MetaMarketingSettings::id($creative['id'] ?? null), 'name' => self::plain($creative['name'] ?? null, 100),
            'object_type' => self::plain($creative['object_type'] ?? null, 40), 'destination_url' => $destination];
    }

    private static function decimal($value, bool $integer = false): ?string
    {
        if (is_float($value) && is_finite($value) && !$integer) {
            $value = rtrim(rtrim(sprintf('%.12F', $value), '0'), '.');
        }
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $pattern = $integer ? '/^[0-9]{1,20}$/D' : '/^-?[0-9]{1,20}(?:\.[0-9]{1,16})?$/D';
        return preg_match($pattern, (string) $value) ? (string) $value : null;
    }

    private static function plain($value, int $length): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', strip_tags($value)) ?? '');
        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
