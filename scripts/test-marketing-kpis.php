<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/kpi/reports.php';
require_once __DIR__ . '/lib/test_script_safety.php';
TestScriptSafety::assertDisposableDatabaseOrAbort();
$fixtureConfig = App::config();
$fixtureConfig['app']['timezone'] = 'Asia/Kolkata';
$fixtureConfig['meta_marketing']['allow_live_reads'] = false;
App::setConfig($fixtureConfig);
$pdo = Database::pdo();

$checks = 0;
function kpiCheck(bool $ok, string $description): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL ' . $description);
    }
    $GLOBALS['checks']++;
    echo "PASS $description\n";
}

function kpiEqual(array $metrics, string $id, float $expected): bool
{
    $actual = $metrics[$id]['value'];
    if ($actual === null || abs($actual - $expected) > 0.000001) {
        throw new RuntimeException("Expected $id=$expected. Got " . json_encode($metrics[$id], JSON_THROW_ON_ERROR));
    }
    return true;
}

$clock = new DateTimeImmutable('2026-06-12 12:00:00 Asia/Kolkata');
$period = ['from'=>'2026-06-10', 'to'=>'2026-06-11'];
$recentSync = '2026-06-12 03:00:00';
AppSettings::set('website.analytics_enabled', '1');
AppSettings::set('website.attribution_enabled', '1');
AppSettings::set('website.diagnostics_enabled', '1');
MetaMarketingSettings::save(['account_id'=>'11001','version'=>'v26.0','enabled'=>'0','history_days'=>'30','refresh_days'=>'7']);
$pdo->exec("UPDATE meta_marketing_accounts SET currency='INR',timezone_name='Asia/Kolkata',name='Fixture advertising',last_verified_at='2026-06-12' WHERE account_id='11001'");
$pdo->exec("INSERT INTO meta_marketing_accounts (account_id,currency,timezone_name,name,last_verified_at) VALUES
    ('11002','USD','Asia/Kolkata','Other account','2026-06-12'),('11003','INR','America/Los_Angeles','Other clock','2026-06-12')");
$pdo->exec("INSERT INTO meta_marketing_entities (account_id,entity_level,entity_id,campaign_id,adset_id,name,attributes,synced_at) VALUES
    ('11001','campaign','21001','21001',NULL,'First campaign',JSON_OBJECT(),UTC_TIMESTAMP()),
    ('11001','campaign','21002','21002',NULL,'Second campaign',JSON_OBJECT(),UTC_TIMESTAMP()),
    ('11001','adset','31001','21001','31001','Ad set',JSON_OBJECT(),UTC_TIMESTAMP()),
    ('11001','ad','41001','21001','31001','Ad',JSON_OBJECT(),UTC_TIMESTAMP()),
    ('11002','campaign','22001','22001',NULL,'Other account campaign',JSON_OBJECT(),UTC_TIMESTAMP()),
    ('11003','campaign','23001','23001',NULL,'Other clock campaign',JSON_OBJECT(),UTC_TIMESTAMP())");
$config = MetaMarketingSettings::config();
$inr = MetaMarketingData::series($config, ['currency'=>'INR','timezone_name'=>'Asia/Kolkata']);
$usd = MetaMarketingData::series($config, ['currency'=>'USD','timezone_name'=>'Asia/Kolkata']);
$pacific = MetaMarketingData::series($config, ['currency'=>'INR','timezone_name'=>'America/Los_Angeles']);
$otherWindows = MetaMarketingData::series(array_replace($config, ['attribution_windows'=>['1d_click','7d_click']]),
    ['currency'=>'INR','timezone_name'=>'Asia/Kolkata']);

function kpiSlice(PDO $pdo, string $account, array $series, string $day, string $level, string $dataset, array $rows,
    string $synced = '2026-06-12 03:00:00', string $status = 'ready'): void
{
    $generation = str_repeat('a', 32);
    $key = [$account,$series['series_key'],$day,$level,$dataset];
    $quality = $status === 'ready' ? 'full' : 'limited';
    $pdo->prepare("INSERT INTO meta_marketing_slices
        (account_id,series_key,report_date,reporting_level,dataset,version,currency,timezone_name,attribution,
         active_generation,published_quality,status,row_count,attempted_at,synced_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([...$key,$series['version'],$series['currency'],$series['timezone_name'],json_encode($series['attribution']),
            $generation,$quality,$status,count($rows),$synced,$synced]);
    foreach ($rows as [$entity,$campaign,$adset,$metrics,$dimensions]) {
        $json = json_encode((object) $dimensions, JSON_THROW_ON_ERROR);
        $pdo->prepare("INSERT INTO meta_marketing_insights
            (account_id,series_key,report_date,reporting_level,dataset,generation,entity_id,dimensions_key,campaign_id,adset_id,dimensions,metrics,received_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([...$key,$generation,$entity,hash('sha256',$json),$campaign,$adset,$json,json_encode($metrics),$synced]);
    }
}

function kpiMetaValues(int $spend, int $imp, int $reach, int $all, int $link, int $landing, int $orders, int $revenue): array
{
    return [
        'spend'=>(string) $spend, 'impressions'=>(string) $imp, 'reach'=>(string) $reach,
        'clicks'=>(string) $all, 'inline_link_clicks'=>(string) $link,
        'outbound_clicks'=>[['action_type'=>'outbound_click','value'=>(string) ($link - 5)]],
        'actions'=>[
            ['action_type'=>'landing_page_view','value'=>(string) $landing],
            ['action_type'=>'add_to_cart','value'=>(string) ($landing / 2)],
            ['action_type'=>'initiate_checkout','value'=>(string) ($orders + 1)],
            ['action_type'=>'purchase','value'=>(string) $orders,'1d_click'=>'1','7d_click'=>'4'],
            ['action_type'=>'omni_purchase','value'=>'10'],
        ],
        'action_values'=>[['action_type'=>'purchase','value'=>(string) $revenue,'1d_click'=>'100','7d_click'=>'300']],
        'purchase_roas'=>[['action_type'=>'purchase','value'=>(string) ($revenue / $spend)]],
        'video_play_actions'=>[['action_type'=>'video_view','value'=>'17']],
    ];
}

$a = kpiMetaValues(100, 1000, 500, 40, 20, 10, 2, 400);
$b = kpiMetaValues(300, 9000, 4500, 180, 90, 30, 3, 900);
$zero = ['spend'=>'0','impressions'=>'0','reach'=>'0','clicks'=>'0','inline_link_clicks'=>'0',
    'actions'=>[['action_type'=>'purchase','value'=>'0']]];
foreach (['2026-06-08'=>$zero, '2026-06-09'=>$zero, '2026-06-10'=>$a, '2026-06-11'=>$b] as $day => $metrics) {
    kpiSlice($pdo, '11001', $inr, $day, 'account','base', [['11001',null,null,$metrics,[]]]);
}
kpiSlice($pdo,'11001',$inr,'2026-06-10','campaign','base',[['21001','21001',null,$a,[]],['21002','21002',null,$zero,[]]]);
kpiSlice($pdo,'11001',$inr,'2026-06-11','campaign','base',[['21001','21001',null,$b,[]]]);
kpiSlice($pdo,'11001',$inr,'2026-06-10','adset','base',[['31001','21001','31001',$a,[]]]);
kpiSlice($pdo,'11001',$inr,'2026-06-10','ad','base',[['41001','21001','31001',$a,[]]]);
kpiSlice($pdo,'11001',$inr,'2026-06-10','ad','platform',[
    ['41001','21001','31001',array_replace($a,['spend'=>'40']),['publisher_platform'=>'facebook']],
    ['41001','21001','31001',array_replace($a,['spend'=>'60']),['publisher_platform'=>'instagram']],
]);
kpiSlice($pdo,'11001',$inr,'2026-06-10','ad','placement',[
    ['41001','21001','31001',$a,['publisher_platform'=>'instagram','platform_position'=>'story']],
]);
kpiSlice($pdo,'11001',$inr,'2026-06-10','ad','audience',[
    ['41001','21001','31001',$a,['age'=>'25-34','gender'=>'female']],
]);
kpiSlice($pdo,'11001',$inr,'2026-06-10','ad','device',[
    ['41001','21001','31001',$a,['device_platform'=>'mobile']],
]);
kpiSlice($pdo,'11001',$otherWindows,'2026-06-10','account','base',[['11001',null,null,$a,[]]]);
kpiSlice($pdo,'11002',$usd,'2026-06-10','account','base',[['11002',null,null,$a,[]]]);
kpiSlice($pdo,'11003',$pacific,'2026-06-10','account','base',[['11003',null,null,$a,[]]]);
kpiSlice($pdo,'11001',$inr,'2026-06-07','account','base',[['11001',null,null,$a,[]]]);
kpiSlice($pdo,'11001',$inr,'2026-06-06','account','base',[]);
$missing = $b;
unset($missing['outbound_clicks'], $missing['inline_link_clicks']);
kpiSlice($pdo,'11001',$inr,'2026-06-06','campaign','base',[
    ['21001','21001',null,$a,[]], ['21002','21002',null,$missing,[]],
]);

$pdo->exec("INSERT INTO customers (id,mobile,name) VALUES
    (901,'9999990901','New fixture'),(902,'9999990902','Returning fixture'),(903,'9999990903','Unmatched fixture')");
$visitor = str_repeat('f', 32);
$visitor2 = str_repeat('e', 32);
$vp = $pdo->prepare('INSERT INTO website_visitors (id,last_seen_at) VALUES (?, ?)');
foreach ([$visitor,$visitor2] as $v) {
    $vp->execute([$v,'2026-06-11 13:00:00']);
}
$visit = $pdo->prepare('INSERT INTO website_visits (id,visitor_id,started_at,last_seen_at,landing_path) VALUES (?,?,?,?,?)');
$visit->execute([901,$visitor,'2026-06-09 18:30:00','2026-06-10 08:00:00','/fixture']);
$visit->execute([902,$visitor,'2026-06-10 05:00:00','2026-06-10 08:00:00','/other']);
$visit->execute([903,$visitor2,'2026-06-11 05:00:00','2026-06-11 08:00:00','/fixture']);
$visit->execute([904,$visitor2,'2026-06-09 18:29:59','2026-06-10 05:00:00','/before']);
$event = $pdo->prepare('INSERT INTO website_funnel_events (visit_id,event_name,occurred_at,product_id,variant_id,order_id,serviceable) VALUES (?,?,?,?,?,?,?)');

function kpiCapture(PDO $pdo, string $number, int $customer, string $time, int $amount, int $refund = 0, string $mode = 'production'): int
{
    $pdo->prepare("INSERT INTO orders (order_number,customer_id,order_source,status,payment_status,subtotal,grand_total)
        VALUES (?,?,'storefront','confirmed','paid',?,?)")->execute([$number,$customer,$amount,$amount]);
    $order = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payments (order_id,gateway,gateway_payment_id,amount,amount_refunded_inr,currency,status,captured_at,metadata_json)
        VALUES (?,'cashfree',?,?,?,'INR',?,?,JSON_OBJECT('payment_environment',?))")
        ->execute([$order,'gateway-'.$number,$amount,$refund,$refund > 0 ? 'partially_refunded' : 'captured',$time,$mode]);
    return $order;
}

function kpiTouch(string $campaign, ?string $adset = null, ?string $ad = null): string
{
    return json_encode(['source'=>'fb','medium'=>'paid_social','evidence'=>'url_tags',
        'tags'=>array_filter(['campaign_id'=>$campaign,'adset_id'=>$adset,'ad_id'=>$ad])], JSON_THROW_ON_ERROR);
}

kpiCapture($pdo,'KPI-OLD',902,'2026-05-28 09:00:00',200);
$one = kpiCapture($pdo,'KPI-1',901,'2026-06-10 06:00:00',1000,100);
$two = kpiCapture($pdo,'KPI-2',901,'2026-06-10 15:00:00',500);
$three = kpiCapture($pdo,'KPI-3',902,'2026-06-11 13:00:00',800,100);
$four = kpiCapture($pdo,'KPI-4',903,'2026-06-11 22:00:00',600);
$today = kpiCapture($pdo,'KPI-TODAY',902,'2026-06-12 00:00:00',300);
$afterQuery = kpiCapture($pdo,'KPI-LATER',902,'2026-06-12 16:00:00',100);
$outside = kpiCapture($pdo,'KPI-BEFORE',902,'2026-06-09 23:59:59',900);
$conflict = kpiCapture($pdo,'KPI-CONFLICT',902,'2026-06-05 10:00:00',300);
kpiCapture($pdo,'KPI-SANDBOX',903,'2026-06-11 22:30:00',2500,0,'sandbox');
$pdo->prepare("INSERT INTO payments (order_id,gateway,gateway_payment_id,amount,currency,status,captured_at,metadata_json)
    VALUES (?,'razorpay','duplicate-fixture',1000,'INR','captured','2026-06-10 07:00:00',JSON_OBJECT('payment_environment','production'))")->execute([$one]);
$snapshot = $pdo->prepare("INSERT INTO website_order_attribution (order_id,visit_id,created_at,marketing_observed,first_touch,last_touch)
    VALUES (?, ?, '2026-06-10 00:15:00',1,?,?)");
$main = kpiTouch('21001','31001','41001');
$snapshot->execute([$one,901,$main,$main]);
$snapshot->execute([$two,null,kpiTouch('21002'),$main]);
$snapshot->execute([$three,902,$main,$main]);
$snapshot->execute([$four,null,$main,kpiTouch('21001','31001','49999')]);
$snapshot->execute([$today,null,$main,$main]);
$snapshot->execute([$afterQuery,null,$main,$main]);
$snapshot->execute([$outside,null,$main,$main]);
$snapshot->execute([$conflict,null,$main,kpiTouch('21002','31001','41001')]);

$pdo->exec("INSERT INTO categories (id,name,slug,status) VALUES (920,'Fixture category','fixture-kpi','published')");
$pdo->exec("INSERT INTO products (id,category_id,name,slug,status) VALUES (920,920,'Fixture cabbage','fixture-cabbage','published'),
    (921,920,'Archive product','fixture-archive','archived')");
$pdo->exec("INSERT INTO product_variants (id,product_id,name,price,stock_qty,is_active) VALUES
    (920,920,'250 g',30,25,1),(921,921,'500 g',50,4,0)");
$pdo->exec("INSERT INTO product_images (product_id,file_path,sort_order,is_primary) VALUES
    (920,'uploads/secondary-kpi.webp',0,0),(920,'uploads/primary-kpi.webp',10,1)");
foreach (['product_view','add_to_cart','checkout_started','delivery_quote_displayed','payment_initiated'] as $idx => $name) {
    $event->execute([901,$name,'2026-06-10 00:0'.$idx.':00',920,920,$name === 'payment_initiated' ? $one : null,null]);
}
$event->execute([902,'checkout_started','2026-06-10 06:00:00',null,null,null,null]);
$event->execute([903,'product_view','2026-06-11 06:00:00',921,921,null,null]);
$event->execute([903,'product_view','2026-06-11 06:01:00',922,922,null,null]);
$event->execute([903,'product_view','2026-06-11 06:02:00',920,923,null,null]);
$event->execute([904,'product_view','2026-06-09 18:29:59',920,920,null,null]);
foreach ([[901,1],[902,0],[903,0],[903,1]] as [$visitId,$state]) {
    $event->execute([$visitId,'delivery_serviceability_checked','2026-06-11 06:10:00',null,null,null,$state]);
}

$result = MarketingKpis::report($period, $clock);
$m = $result['current']['metrics'];
kpiCheck(kpiEqual($m,'spend',400) && kpiEqual($m,'link_ctr',1.1) && kpiEqual($m,'all_click_ctr',2.2)
    && kpiEqual($m,'link_cpc',3.636364) && kpiEqual($m,'cpm',40), 'delivery ratios use aggregate denominators');
kpiCheck(kpiEqual($m,'landing_page_views',40) && kpiEqual($m,'cost_per_landing_page_view',10)
    && kpiEqual($m,'landing_page_view_rate',36.363636) && kpiEqual($m,'outbound_clicks',100), 'landing and outbound measures preserve definitions');
kpiCheck(kpiEqual($m,'meta_purchases',5) && kpiEqual($m,'meta_purchase_value',1300) && kpiEqual($m,'meta_roas',3.25)
    && kpiEqual($m,'meta_cost_per_purchase',80) && kpiEqual($m,'video_plays',34)
    && kpiEqual($m,'meta_cost_per_add_to_cart',20) && kpiEqual($m,'meta_cost_per_initiate_checkout',57.142857),
    'Meta purchase actions, costs and video values remain separate');
kpiCheck($m['reach']['state'] === 'incompatible_scope' && $m['frequency']['value'] === null,
    'daily reach cannot be added across days');
$sameDay = ['from'=>'2026-06-10','to'=>'2026-06-10'];
$daily = MarketingKpis::report($sameDay,$clock)['current']['metrics'];
kpiCheck(kpiEqual($daily,'reach',500) && kpiEqual($daily,'frequency',2), 'single native daily frequency uses matching impressions and reach');
kpiCheck(kpiEqual($daily,'meta_reported_roas',4) && $m['meta_reported_roas']['state'] === 'incompatible_scope',
    'native Meta ROAS is exposed on the exact daily row; only weighted ROAS is calculated over days');
kpiCheck(kpiEqual($m,'paid_orders',4) && kpiEqual($m,'gross_paid_value',2900) && kpiEqual($m,'average_order_value',725)
    && kpiEqual($m,'confirmed_refunds',200), 'verified captures, deduplication, midnight boundaries, AOV and refunds');
kpiCheck(kpiEqual($m,'purchasing_customers',3) && kpiEqual($m,'new_purchasing_customers',2) &&
    kpiEqual($m,'returning_purchasing_customers',1), 'repeat orders do not inflate unique customers or disjoint classes');
kpiCheck(kpiEqual($m,'attributed_paid_orders',3) && kpiEqual($m,'attributed_new_customers',1)
    && kpiEqual($m,'unmatched_paid_orders',1) && kpiEqual($m,'attributed_net_revenue',2100),
    'matched attribution excludes an unknown ad even with valid parents and subtracts refunds once');
kpiCheck(kpiEqual($m,'website_cpa',133.333333) && kpiEqual($m,'blended_cac',400) &&
    kpiEqual($m,'website_gross_roas',5.75) && kpiEqual($m,'website_net_roas',5.25), 'website CPA, blended CAC, gross and net ROAS');
$first = MarketingKpis::report($period+['attribution_view'=>'first_touch','level'=>'campaign','entity_id'=>'21001'],$clock)['current']['metrics'];
$last = MarketingKpis::report($period+['attribution_view'=>'last_touch','level'=>'campaign','entity_id'=>'21001'],$clock)['current']['metrics'];
kpiCheck(kpiEqual($first,'attributed_gross_paid_value',2400) && kpiEqual($last,'attributed_gross_paid_value',2300)
    && kpiEqual($first,'attributed_new_customers',2), 'first and last touches use their own matched scopes');
kpiCheck(kpiEqual($m,'observed_visitors',2) && kpiEqual($m,'website_sessions',3)
    && kpiEqual($m,'session_conversion_rate',33.333333) && kpiEqual($m,'product_view_stage_abandonment',33.333333)
    && kpiEqual($m,'checkout_started_sessions',2) && kpiEqual($m,'strict_checkout_started_sessions',1)
    && kpiEqual($m,'paid_sessions',2) && kpiEqual($m,'strict_paid_sessions',1), 'strict funnel and independently observed stages and paid sessions');
kpiCheck(kpiEqual($m,'serviceability_checked',3) && kpiEqual($m,'serviceable_only',1)
    && kpiEqual($m,'non_serviceable_only',1) && kpiEqual($m,'mixed_serviceability',1), 'local delivery checks avoid overlapping serviceability buckets');
kpiCheck($result['comparison']['spend']['state'] === 'previous_zero' && $result['comparison']['spend']['percent_change'] === null
    && $result['previous']['metrics']['link_ctr']['reason'] === 'zero_denominator'
    && $result['previous']['metrics']['meta_purchases']['state'] === 'actual_zero'
    && $result['previous']['metrics']['meta_purchase_value']['value'] === null, 'previous real zero, missing values and zero denominators stay distinct');
$justToday = MarketingKpis::report(['period'=>'today'],$clock);
kpiCheck($justToday['current']['metrics']['spend']['state'] === 'sync_pending'
    && kpiEqual($justToday['current']['metrics'],'attributed_paid_orders',1)
    && kpiEqual($justToday['current']['metrics'],'paid_orders',1)
    && $justToday['current']['metrics']['website_cpa']['value'] === null
    && $justToday['current']['metrics']['paid_orders']['state'] === 'partial_data',
    'current day preserves verified orders and suppresses cross-source ratios with pending spend');
$zeroWebsite = MarketingKpis::report(['from'=>'2026-06-07','to'=>'2026-06-07'],$clock)['current']['metrics'];
kpiCheck(kpiEqual($zeroWebsite,'meta_purchases',2) && kpiEqual($zeroWebsite,'attributed_paid_orders',0)
    && $zeroWebsite['website_cpa']['reason'] === 'zero_denominator', 'Meta purchases do not manufacture verified orders');
$partial = MarketingKpis::report(['from'=>'2026-06-06','to'=>'2026-06-06','level'=>'campaign'],$clock)['current']['metrics'];
kpiCheck($partial['outbound_clicks']['state'] === 'partial_data' && $partial['outbound_clicks']['complete'] === false
    && $partial['link_ctr']['value'] === null && $partial['link_ctr']['reason'] === 'incomplete_formula_inputs',
    'missing metrics are visible as incomplete totals and cannot enter mismatched ratios');
$conflictingDay = MarketingKpis::report(['from'=>'2026-06-05','to'=>'2026-06-05'],$clock)['current']['metrics'];
kpiCheck(kpiEqual($conflictingDay,'unmatched_paid_orders',1) && kpiEqual($conflictingDay,'attributed_paid_orders',0),
    'a known ad with a conflicting campaign is excluded from Meta attribution');
$empty = MarketingKpis::report(['from'=>'2026-06-06','to'=>'2026-06-06'],$clock)['current']['metrics'];
kpiCheck(kpiEqual($empty,'spend',0) && $empty['meta_purchases']['value'] === null, 'published empty delivery slice is zero only for base delivery counts');
$fx = MarketingKpis::report($sameDay+['account_id'=>'11002'],$clock)['current']['metrics'];
$tz = MarketingKpis::report($sameDay+['account_id'=>'11003'],$clock)['current']['metrics'];
kpiCheck($fx['spend']['currency'] === 'USD' && $fx['website_gross_roas']['reason'] === 'currency_mismatch'
    && $tz['website_cpa']['reason'] === 'reporting_day_boundaries_differ'
    && kpiEqual($fx,'attributed_paid_orders',0), 'account, currency and reporting timezone all guard cross-source calculations');
$windows = MarketingKpis::report($sameDay+['series_key'=>$otherWindows['series_key']],$clock)['current']['metrics'];
$clickWindow = MarketingKpis::report($sameDay+['series_key'=>$otherWindows['series_key'],'action_window'=>'7d_click'],$clock)['current']['metrics'];
kpiCheck($windows['meta_purchases']['state'] === 'incompatible_scope' && kpiEqual($clickWindow,'meta_purchases',4)
    && kpiEqual($clickWindow,'meta_purchase_value',300) && kpiEqual($clickWindow,'spend',100),
    'Meta window must be selected individually and leaves delivery spend unchanged');
$omni = MarketingKpis::report($sameDay+['purchase_action'=>'omni_purchase'],$clock)['current']['metrics'];
kpiCheck(kpiEqual($omni,'meta_purchases',10) && $omni['meta_roas']['value'] === null, 'action families never substitute their values');
$rows = MarketingKpis::report($sameDay+['report'=>'groups','level'=>'ad','dataset'=>'platform','group_by'=>'breakdown'],$clock)['groups']['rows'];
$platform = MarketingKpis::report($sameDay+['level'=>'ad','dataset'=>'platform'],$clock)['current']['metrics'];
$placement = MarketingKpis::report($sameDay+['report'=>'groups','level'=>'ad','dataset'=>'placement','group_by'=>'breakdown'],$clock)['groups']['rows'];
kpiCheck(count($rows) === 2 && kpiEqual($platform,'spend',100) && $platform['meta_purchases']['state'] === 'unsupported_metric'
    && $placement[0]['dimensions']['platform_position'] === 'story' && $platform['website_cpa']['state'] === 'incompatible_scope',
    'platform totals exclude adjacent placement, account and audience datasets');
foreach (['audience','device'] as $dataset) {
    $group = MarketingKpis::report($sameDay+['report'=>'groups','level'=>'ad','dataset'=>$dataset,'group_by'=>'breakdown'],$clock);
    kpiCheck(count($group['groups']['rows']) === 1 && kpiEqual($group['groups']['rows'][0]['metrics'],'spend',100), "independent $dataset grouping");
}
$groups = MarketingKpis::report($sameDay+['report'=>'groups','level'=>'campaign','group_by'=>'entity','page_size'=>1],$clock)['groups']['rows'];
$dates = MarketingKpis::report($period+['report'=>'groups','group_by'=>'date'],$clock)['groups']['rows'];
kpiCheck(count($groups) === 1 && $groups[0]['entity']['name'] === 'First campaign' &&
    kpiEqual($groups[0]['metrics'],'reach',500) && $dates[0]['report_date'] === '2026-06-11' &&
    kpiEqual($dates[0]['metrics'],'frequency',2), 'bounded entity and date rows use only their own native reach');
$products = MarketingKpis::report($period+['report'=>'products','group_by'=>'variant'],$clock)['data'];
$listed = array_column($products['rows'],null,'item_id');
kpiCheck($listed[920]['product_id'] === 920 && $listed[920]['variant_id'] === 920 && $listed[920]['product_name'] === 'Fixture cabbage'
    && $listed[920]['variant_label'] === '250 g' && str_contains($listed[920]['thumbnail_url'],'primary-kpi.webp')
    && (int) $listed[920]['viewing_sessions'] === 1 && $listed[920]['comparison']['viewing_sessions']['absolute_change'] === 0.0,
    'product enrichment supplies real metadata, primary image, original counts and aligned comparisons');
kpiCheck($listed[921]['availability_status'] === 'unavailable' && $listed[922]['product_name'] === null
    && $listed[922]['thumbnail_url'] === null && $listed[922]['availability_status'] === 'deleted_or_unknown'
    && $listed[923]['product_id'] === 920 && $listed[923]['variant_label'] === null, 'historical rows survive unavailable products and missing variants');
$landings = MarketingKpis::report($period+['report'=>'landings'],$clock)['data']['rows'];
kpiCheck($landings[0]['landing_path'] === '/fixture' && (int) $landings[0]['eligible_sessions'] === 2,
    'landing report lists measured sessions without allocated spend');
$delivery = MarketingKpis::report($period+['report'=>'delivery'],$clock)['data'];
kpiCheck((int) $delivery['current']['paid_orders_after_quote'] === 1 && is_array($delivery['previous']['quote_outcomes']),
    'observed quote outcomes reuse Phase 2 verified captures and provide previous-period evidence');

foreach (['today'=>1,'yesterday'=>1,'last_7_days'=>7,'last_14_days'=>14,'last_30_days'=>30,'current_month'=>12,'previous_month'=>31] as $preset=>$days) {
    $chosen = MarketingKpis::periods(['period'=>$preset],$clock);
    kpiCheck($chosen['current']['days'] === $days && $chosen['previous']['to'] < $chosen['current']['from'], "valid $preset period and prior boundaries");
}
try {
    MarketingKpis::periods(['from'=>'2026-06-10','to'=>'2026-06-13'],$clock);
    throw new RuntimeException('Accepted a future date');
} catch (InvalidArgumentException $expected) {
    kpiCheck(true, 'future dates are rejected');
}
$pdo->exec("UPDATE meta_marketing_slices SET synced_at='2026-06-10 00:00:00' WHERE account_id='11001' AND report_date='2026-06-11'");
$stale = MarketingKpis::report($period,$clock)['current'];
kpiCheck($stale['metrics']['spend']['state'] === 'stale_data' && $stale['metrics']['website_net_roas']['state'] === 'stale_data'
    && $stale['quality']['meta']['oldest_published_at_utc'] === '2026-06-10 00:00:00',
    'stale day is visible even if another day in the same period was freshly synced');
AppSettings::set('website.analytics_enabled','0');
$off = MarketingKpis::report(['from'=>'2026-06-01','to'=>'2026-06-01'],$clock)['current']['metrics'];
kpiCheck($off['website_sessions']['state'] === 'tracking_disabled' && $off['website_sessions']['value'] === null,
    'disabled tracking does not become zero sessions');
echo "PASS $checks KPI checks\n";
