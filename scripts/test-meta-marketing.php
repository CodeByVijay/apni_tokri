<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/marketing/load.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/marketing/reports.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/lib/test_script_safety.php';
TestScriptSafety::assertDisposableDatabaseOrAbort();
$pdo = Database::pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== AppEnvironment::databaseName()) {
    throw new RuntimeException('Wrong fixture database.');
}

$checks = 0;
function marketingCheck(bool $pass, string $label): void
{
    if (!$pass) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $GLOBALS['checks']++;
    echo "PASS $label\n";
}

function marketingConfig(string $account = '174001', array $overrides = []): void
{
    MetaMarketingSettings::save(array_replace([
        'account_id' => 'act_' . $account, 'portfolio_id' => '991111', 'version' => 'v26.0',
        'enabled' => '1', 'frequency_minutes' => '60', 'history_days' => '3', 'refresh_days' => '1',
        'read_token' => 'MockReadCredential_' . $account . '_local_fixture',
    ], $overrides));
}

function marketingDrain(Closure $fixture): array
{
    for ($i = 0; $i < 30; $i++) {
        $status = MetaMarketingWorker::run($fixture);
        if ($status['status'] !== 'running') {
            return $status;
        }
    }
    throw new RuntimeException('Fixture could not complete a bounded synchronization.');
}

function marketingState(?string $account = null): array
{
    return MetaMarketingReports::diagnostics($account ?? '174001');
}

$fixtureMode = 'normal';
$placementSupported = false;
$baseSpend = '42.15';
$currencyA = 'INR';
$requests = [];
$fixture = static function (string $url, array $headers) use (
    &$fixtureMode, &$placementSupported, &$baseSpend, &$currencyA, &$requests
): array {
    $path = parse_url($url, PHP_URL_PATH);
    if (parse_url($url, PHP_URL_HOST) !== 'graph.facebook.com' || !preg_match('~^/v[0-9]+\.[0-9]+/(?:act_[0-9]+|me)/?~', $path)
        || str_contains($url, 'access_token') || !str_starts_with($headers[0] ?? '', 'Authorization: Bearer MockReadCredential_')) {
        throw new RuntimeException('Transport target or credential placement did not match the test contract.');
    }
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $requests[] = [$path, $query];
    $response = static fn (array $body, int $status = 200, array $meta = []): array =>
        ['status' => $status, 'body' => $body, 'headers' => $meta];
    $accepted = static fn (array $rows, ?string $next = null): array => $response(['data' => $rows]
        + ($next === null ? [] : ['paging' => ['cursors' => ['after' => $next],
            'next' => 'https://untrusted.example.invalid/ignored?access_token=MockReadCredential_174001_local_fixture']]));

    if ($fixtureMode === 'expired' || $fixtureMode === 'invalid') {
        return $response(['error' => ['code' => 190, 'error_subcode' => $fixtureMode === 'expired' ? 463 : 467,
            'message' => 'MockReadCredential_174001_local_fixture should never reach diagnostics']], 400);
    }
    if ($fixtureMode === 'network') {
        return $response([], 0);
    }
    if ($fixtureMode === 'service_error') {
        return $response([], 503);
    }
    if ($fixtureMode === 'rate_http') {
        return $response(['error' => ['code' => 4]], 429, ['Retry-After' => '350']);
    }
    if ($fixtureMode === 'version_mismatch') {
        return $response([], 200, ['facebook-api-version' => 'v95.0']);
    }
    if (str_ends_with($path, '/me/permissions')) {
        return match ($fixtureMode) {
            'missing_permission' => $accepted([['permission' => 'public_profile', 'status' => 'granted']]),
            'write_permission' => $accepted([['permission' => 'ads_read', 'status' => 'granted'],
                ['permission' => 'ads_management', 'status' => 'granted']]),
            'permission_unavailable' => $response(['error' => ['code' => 100]], 400),
            default => $accepted([['permission' => 'ads_read', 'status' => 'granted']]),
        };
    }

    preg_match('~/(act_([0-9]+))(/([a-z]+))?$~', $path, $pathParts);
    $account = $pathParts[2];
    $edge = $pathParts[4] ?? '';
    $currency = $account === '174001' ? $currencyA : 'USD';
    $timezone = $account === '174001' ? 'Asia/Kolkata' : 'America/Los_Angeles';
    if ($edge === '') {
        $data = ['id' => 'act_' . $account, 'account_id' => $fixtureMode === 'wrong_account' ? '999999' : $account,
            'currency' => $currency, 'timezone_name' => $timezone, 'name' => 'Fixture account ' . $account,
            'account_status' => 1, 'business' => ['id' => '991111']];
        return $fixtureMode === 'rate_header'
            ? $response($data, 200, ['x-business-use-case-usage' => '{"fixture":[{"call_count":94,"estimated_time_to_regain_access":3}]}'])
            : $response($data);
    }
    if ($edge !== 'insights') {
        $archived = isset($query['effective_status']);
        if ($edge === 'campaigns') {
            if ($archived) {
                return $accepted([]);
            }
            if (!isset($query['after'])) {
                return $accepted([['id' => '27001', 'account_id' => $account, 'name' => 'Campaign fixture',
                    'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'objective' => 'OUTCOME_SALES', 'daily_budget' => '5000']], 'campaign-1');
            }
            if ($query['after'] === 'campaign-1') {
                return $accepted([], 'campaign-2');
            }
            return $accepted([['id' => '27002', 'name' => 'Second campaign']]);
        }
        if ($edge === 'adsets') {
            return $archived ? $accepted([]) : $accepted([['id' => '28001', 'campaign_id' => '27001', 'name' => 'Ad Set',
                'targeting' => ['age_min' => 21, 'custom_audiences' => [['id' => '89999']], 'geo_locations' => ['countries' => ['IN']]],
                'optimization_goal' => 'OFFSITE_CONVERSIONS', 'attribution_spec' => [['event_type' => 'CLICK_THROUGH', 'window_days' => 7]]]]);
        }
        return $archived ? $accepted([['id' => '29002', 'adset_id' => '28001', 'campaign_id' => '27001',
            'status' => 'ARCHIVED', 'effective_status' => 'ARCHIVED']])
            : $accepted([['id' => '29001', 'adset_id' => '28001', 'campaign_id' => '27001', 'name' => 'Ad fixture',
            'creative' => ['id' => '31001', 'name' => 'MockReadCredential_174001_local_fixture',
                'object_story_spec' => ['link_data' => ['link' => 'https://fixture.example.test/product/?credential=secret_fixture']]]]]);
    }
    $level = $query['level'] ?? '';
    $breakdown = $query['breakdowns'] ?? '';
    $queryDate = json_decode($query['time_range'], true)['since'];
    $base = ['account_id' => $account, 'account_currency' => $currency, 'date_start' => $queryDate,
        'date_stop' => $queryDate, 'impressions' => '320'];
    if (($query['limit'] ?? null) === '1') {
        return $fixtureMode === 'permission_denied' ? $response(['error' => ['code' => 200]], 403) : $accepted([$base]);
    }
    if ($fixtureMode === 'mismatched_currency') {
        $base['account_currency'] = 'CAD';
    }
    $row = $base + ['spend' => $baseSpend, 'clicks' => '11', 'inline_link_clicks' => '7', 'reach' => '220', 'frequency' => '1.45'];
    if ($level !== 'account') {
        $row['campaign_id'] = '27001';
    }
    if (in_array($level, ['adset','ad'], true)) {
        $row['adset_id'] = '28001';
    }
    if ($level === 'ad') {
        $row['ad_id'] = '29001';
    }
    if ($breakdown === 'publisher_platform,platform_position' && !$placementSupported) {
        return $response(['error' => ['code' => 100, 'message' => 'arbitrary field name and MockReadCredential_174001_local_fixture']], 400);
    }
    $dimensions = match ($breakdown) {
        'publisher_platform' => ['publisher_platform' => 'instagram'],
        'publisher_platform,platform_position' => ['publisher_platform' => 'instagram', 'platform_position' => 'story'],
        'age,gender' => ['age' => '25-34', 'gender' => 'unknown'],
        'device_platform' => ['device_platform' => 'mobile'],
        'region' => ['region' => 'Fixture region'],
        'hourly_stats_aggregated_by_advertiser_time_zone' => ['hourly_stats_aggregated_by_advertiser_time_zone' => '10:00:00 - 10:59:59'],
        '' => [],
        default => throw new RuntimeException('Unexpected breakdown combination.'),
    };
    if ($breakdown !== '') {
        return $breakdown === 'region' ? $accepted([]) : $accepted([$row + $dimensions]);
    }
    if ($level === 'ad' && $fixtureMode === 'staged' && !isset($query['after'])) {
        return $accepted([$row], 'staged-page-2');
    }
    if ($level === 'ad' && $fixtureMode === 'staged' && isset($query['after'])) {
        return $response([], 503);
    }
    if (isset($query['after']) && $fixtureMode === 'cursor_expired') {
        return $response(['error' => ['code' => 100]], 400);
    }
    if ($account === '174001') {
        $row['actions'] = [['action_type' => 'omni_purchase', 'value' => '3'], ['action_type' => 'purchase', 'value' => '2'],
            ['action_type' => 'landing_page_view', 'value' => '0']];
        $row['action_values'] = [['action_type' => 'purchase', 'value' => '580.75']];
        $row['purchase_roas'] = [['action_type' => 'omni_purchase', 'value' => '3.8']];
    }
    return $accepted([$row]);
};

marketingCheck(MetaMarketingSettings::ready() && MetaMarketingSettings::config()['account_id'] === null, 'clean installer disables Marketing API');
try {
    marketingConfig('174001', ['version' => '../unsafe']);
    marketingCheck(false, 'rejects invalid version');
} catch (InvalidArgumentException $e) {
    marketingCheck(true, 'rejects invalid version');
}
try {
    marketingConfig('174001', ['attribution_windows' => ['unsupported']]);
    marketingCheck(false, 'rejects unsupported attribution setting');
} catch (InvalidArgumentException $e) {
    marketingCheck(true, 'rejects unsupported attribution setting');
}
marketingConfig();
$initial = MetaMarketingReports::connections();
$raw = $pdo->query("SELECT setting_value,is_encrypted FROM settings WHERE setting_key='meta_marketing.read_token'")->fetch();
marketingCheck($initial['connection_status'] === 'configured' && $initial['token_configured']
    && (int) $raw['is_encrypted'] === 1 && !str_contains($raw['setting_value'], 'MockReadCredential')
    && !str_contains(json_encode($initial), 'MockReadCredential')
    && AppSettings::get(MetaAdsSettings::KEY_CAPI_ACCESS_TOKEN, '') === '', 'encrypted, masked token separate from CAPI');

foreach (['missing_permission'=>'permission_denied','write_permission'=>'excessive_permissions','expired'=>'expired',
    'invalid'=>'invalid_token','wrong_account'=>'account_mismatch','permission_denied'=>'permission_denied',
    'version_mismatch'=>'version_mismatch'] as $fixtureMode => $status) {
    MetaMarketingSettings::queue('verify');
    $result = marketingDrain($fixture);
    marketingCheck($result['status'] === 'failed' && MetaMarketingReports::connections()['connection_status'] === $status
        && !str_contains(json_encode(marketingState()), 'MockReadCredential'), 'safe verification result for ' . $fixtureMode . ' (' . ($result['reason'] ?? $result['status']) . '/' . MetaMarketingReports::connections()['connection_status'] . ')');
}
$fixtureMode = 'permission_unavailable';
MetaMarketingSettings::queue('verify');
marketingCheck(marketingDrain($fixture)['status'] === 'partial'
    && MetaMarketingReports::connections()['account']['permission_status'] === 'unavailable'
    && MetaMarketingReports::connections()['connection_status'] === 'verified', 'account and Insights access verified when scope introspection is unavailable');
$fixtureMode = 'normal';
MetaMarketingSettings::queue('verify');
marketingCheck(marketingDrain($fixture)['status'] === 'complete'
    && MetaMarketingReports::connections()['account']['permission_status'] === 'ads_read', 'read-only scope and account verified');

$secondPdo = disposable_connect_pdo(AppEnvironment::databaseConfig(), AppEnvironment::databaseName());
$lock = 'meta-marketing:' . substr(hash('sha256', AppEnvironment::databaseName()), 0, 40);
$secondPdo->prepare('SELECT GET_LOCK(?,0)')->execute([$lock]);
marketingCheck(MetaMarketingWorker::run($fixture)['status'] === 'busy', 'independent database connection excludes overlapping worker');
$secondPdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);

foreach (['network'=>'network','service_error'=>'unavailable','rate_http'=>'rate_limited'] as $fixtureMode => $reason) {
    MetaMarketingSettings::queue('verify');
    $result = MetaMarketingWorker::run($fixture, 1);
    $state = marketingState();
    marketingCheck($result['status'] === 'retry' && $result['reason'] === $reason && $state['retry_at'] !== null
        && strtotime($state['retry_at'] . ' UTC') >= time() + ($fixtureMode === 'rate_http' ? 340 : 50),
        'recoverable ' . $fixtureMode . ' persists safe backoff');
    marketingCheck(MetaMarketingWorker::run($fixture, 1)['requests'] === 0, 'no request before saved backoff for ' . $fixtureMode);
    $pdo->exec("UPDATE meta_marketing_sync_state SET retry_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE account_id='174001'");
    $fixtureMode = 'normal';
    marketingCheck(marketingDrain($fixture)['status'] === 'complete', 'successful recovery from ' . $reason);
}
$fixtureMode = 'rate_header';
MetaMarketingSettings::queue('verify');
marketingCheck(MetaMarketingWorker::run($fixture, 1)['status'] === 'waiting'
    && (int) marketingState()['rate_percent'] === 94, 'supported business usage header delays the next call');
$pdo->exec("UPDATE meta_marketing_sync_state SET retry_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE account_id='174001'");
$fixtureMode = 'normal';
marketingDrain($fixture);

MetaMarketingSettings::queue('sync');
$result = marketingDrain($fixture);
marketingCheck($result['status'] === 'partial' && marketingState()['last_partial_at'] !== null
    && marketingState()['last_success_at'] === null, 'unsupported placement breakdown yields partial run without false success');
$entities = MetaMarketingReports::entities(['level' => 'ad'], 1, 20)['rows'];
marketingCheck(count($entities) === 2 && $entities[1]['effective_status'] === 'ARCHIVED'
    && $entities[0]['attributes']['creative']['destination_url'] === 'https://fixture.example.test/product/'
    && $entities[0]['attributes']['creative']['name'] === null, 'active/archived identities and redacted creative data persisted');
marketingCheck(MetaMarketingReports::entities(['level' => 'adset'], 1, 20)['rows'][0]['attributes']['targeting']['country_codes'] === ['IN']
    && !str_contains(json_encode(MetaMarketingReports::entities(['level' => 'adset'], 1, 20)), '89999'),
    'targeting stores allowlisted aggregate settings only');
marketingCheck((int) marketingState()['entity_counts']['campaign'] === 2 && count(array_filter($requests,
    static fn (array $call): bool => ($call[1]['after'] ?? null) === 'campaign-2')) > 0,
    'pagination follows its cursor across an empty page and ignores response URLs');

$day = (new DateTimeImmutable('yesterday', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$filter = ['from' => $day, 'to' => $day, 'level' => 'ad'];
$insights = MetaMarketingReports::insights($filter, 1, 25);
$seriesA = $insights['series_key'];
$metrics = $insights['rows'][0]['metrics'];
marketingCheck($insights['status'] === 'available' && $metrics['spend'] === '42.15' && $metrics['clicks'] === '11'
    && $metrics['inline_link_clicks'] === '7' && $metrics['reach'] === '220' && $metrics['actions'][2]['value'] === '0'
    && $metrics['outbound_clicks'] === null, 'stored fixture preserves spend, link and all clicks, source rows, zero and missing metrics');
$placement = MetaMarketingReports::insights($filter + ['dataset' => 'placement'], 1, 25);
marketingCheck($placement['status'] === 'unavailable' && $placement['coverage'][0]['status'] === 'unsupported'
    && $placement['rows'] === [], 'disabled breakdown never falls back to base totals');
marketingCheck(count(MetaMarketingReports::insights(['from' => $day, 'to' => $day, 'level' => 'campaign'], 1, 25)['rows']) === 1,
    'base campaign and ad scopes can be read independently');
$emptyDay = MetaMarketingReports::insights($filter + ['dataset' => 'region'], 1, 25);
marketingCheck($emptyDay['status'] === 'available' && $emptyDay['rows'] === []
    && (int) $emptyDay['coverage'][0]['row_count'] === 0, 'completed empty slice is distinct from missing data');
$actionSummary = $insights['rows'][0]['action_breakout'];
marketingCheck($actionSummary['purchase']['count']['value'] === '2'
    && $actionSummary['omni_purchase']['count']['value'] === '3'
    && $actionSummary['website_purchase']['count'] === null,
    'purchase action families and missing values remain separate');
marketingCheck($insights['coverage'][0]['synced_at'] !== null && $insights['timezone_name'] === 'Asia/Kolkata'
    && $insights['days_published'] === 1 && $insights['days_requested'] === 1, 'report exposes precise date and freshness coverage');

$fixtureMode = 'staged';
$baseSpend = '49.99';
MetaMarketingSettings::queue('sync');
marketingCheck(marketingDrain($fixture)['status'] === 'retry'
    && MetaMarketingReports::insights($filter, 1, 25)['rows'][0]['metrics']['spend'] === '42.15',
    'retry during partial pagination leaves last complete slice visible');
$pdo->exec("UPDATE meta_marketing_sync_state SET retry_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE account_id='174001'");
$fixtureMode = 'cursor_expired';
$placementSupported = true;
marketingCheck(marketingDrain($fixture)['status'] === 'complete', 'expired cursor restarts the slice and recovers');
$adjusted = MetaMarketingReports::insights($filter, 1, 25);
marketingCheck(count($adjusted['rows']) === 1 && $adjusted['rows'][0]['metrics']['spend'] === '49.99'
    && $adjusted['coverage'][0]['row_count'] === 1 && marketingState()['last_success_at'] !== null,
    'late adjustment replaces the same logical slice without multiplying insight totals');
$breakdown = MetaMarketingReports::insights($filter + ['dataset'=>'placement','publisher_platform'=>'instagram'], 1, 25);
marketingCheck(count($breakdown['rows']) === 1 && $breakdown['rows'][0]['dimensions']->platform_position === 'story',
    'placement query returns the documented dimensions and its own rows');

marketingConfig('174001', ['attribution_windows' => ['1d_view','7d_click'], 'history_days' => '1']);
$fixtureMode = 'normal';
marketingDrain($fixture);
$seriesB = MetaMarketingReports::insights($filter, 1, 25)['series_key'];
marketingCheck($seriesB !== $seriesA && count(MetaMarketingReports::series('174001')['rows']) === 2
    && MetaMarketingReports::insights($filter + ['series_key' => $seriesA], 1, 25)['rows'][0]['metrics']['spend'] === '49.99',
    'new attribution windows produce a distinct and queryable historical series');

marketingConfig('174002', ['history_days' => '1']);
marketingDrain($fixture);
$dayB = (new DateTimeImmutable('yesterday', new DateTimeZone('America/Los_Angeles')))->format('Y-m-d');
$reportB = MetaMarketingReports::insights(['from'=>$dayB,'to'=>$dayB,'level'=>'ad'], 1, 25);
marketingCheck($reportB['currency'] === 'USD' && $reportB['timezone_name'] === 'America/Los_Angeles'
    && $reportB['rows'][0]['metrics']['actions'] === null
    && MetaMarketingReports::insights($filter + ['account_id'=>'174001','series_key'=>$seriesA], 1, 25)['currency'] === 'INR',
    'account switches preserve independent currencies, timezones and absent action metrics');
MetaMarketingSettings::removeToken();
marketingCheck(!MetaMarketingReports::connections()['token_configured'] && !MetaMarketingSettings::config()['enabled']
    && MetaMarketingReports::insights(['from'=>$dayB,'to'=>$dayB,'level'=>'ad'], 1, 25)['currency'] === 'USD',
    'credential removal leaves historical data available');

$customer = (int) $pdo->query('SELECT MIN(id) FROM customers')->fetchColumn();
$pdo->prepare("INSERT INTO orders(order_number,customer_id,order_source,status,payment_status,subtotal,grand_total)
    VALUES ('MARKETING-FIXTURE',?,'storefront','confirmed','paid',250,250)")->execute([$customer]);
$order = (int) $pdo->lastInsertId();
$utc = gmdate('Y-m-d H:i:s');
$pdo->prepare("INSERT INTO payments(order_id,gateway,idempotency_key,gateway_payment_id,currency,amount,metadata_json,status,captured_at)
    VALUES (?,'cashfree','marketing-idem','marketing-paid','INR',250,JSON_OBJECT('payment_environment','production'),'captured',NOW())")
    ->execute([$order]);
$first = json_encode(['tags'=>['campaign_id'=>'27001','adset_id'=>'28001','ad_id'=>'29001']]);
$last = json_encode(['tags'=>['campaign_id'=>'27002','adset_id'=>'28001','ad_id'=>'92999']]);
$pdo->prepare('INSERT INTO website_order_attribution(order_id,created_at,marketing_observed,first_touch,last_touch) VALUES (?,?,1,?,?)')
    ->execute([$order,$utc,$first,$last]);
$beforeMatching = $pdo->query('SELECT last_touch FROM website_order_attribution WHERE order_id=' . $order)->fetchColumn();
$websiteDay = date('Y-m-d');
$website = MetaMarketingReports::attribution(['account_id'=>'174001','from'=>$websiteDay,'to'=>$websiteDay],1,25);
marketingCheck(count($website['rows']) === 1 && $website['rows'][0]['first_touch_match']['status'] === 'matched'
    && $website['rows'][0]['last_touch_match']['status'] === 'conflict'
    && $website['rows'][0]['last_touch_match']['entities']->ad === null
    && (int) $website['totals']['paid_orders'] === 1 && (float) $website['totals']['gross_paid_inr'] === 250.0,
    'exact per-account matching preserves unmatched IDs, detects hierarchy conflicts and retains one website payment');
$stored = $pdo->query('SELECT last_touch FROM website_order_attribution WHERE order_id=' . $order)->fetchColumn();
marketingCheck($stored === $beforeMatching, 'Meta attribution matching does not rewrite website evidence');

marketingConfig('174001', ['history_days' => '1']);
$fixtureMode = 'mismatched_currency';
marketingCheck(marketingDrain($fixture)['reason'] === 'metadata_mismatch'
    && MetaMarketingReports::insights($filter + ['series_key'=>$seriesA], 1, 25)['rows'][0]['metrics']['spend'] === '49.99',
    'wrong-currency response cannot overwrite a published slice');
$fixtureMode = 'normal';
$currencyA = 'CAD';
MetaMarketingSettings::queue('sync');
marketingDrain($fixture);
$changedCurrency = MetaMarketingReports::insights($filter, 1, 25);
marketingCheck($changedCurrency['currency'] === 'CAD' && $changedCurrency['series_key'] !== $seriesA
    && marketingState()['last_synced_series_key'] === $changedCurrency['series_key'],
    'same-account currency changes produce a new series and separate freshness marker');

$config = App::config();
$config['meta_marketing']['allow_live_reads'] = false;
App::setConfig($config);
MetaMarketingSettings::queue('verify');
marketingCheck(MetaMarketingWorker::run()['reason'] === 'disabled', 'default live-read gate blocks a queued real request');

echo "PASS $checks Marketing API checks\n";
