<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/finance/reports.php';
require_once __DIR__ . '/lib/test_script_safety.php';
TestScriptSafety::assertDisposableDatabaseOrAbort();

$config = App::config();
$config['app']['timezone'] = 'Asia/Kolkata';
$config['meta_marketing']['allow_live_reads'] = false;
App::setConfig($config);
$pdo = Database::pdo();
$now = new DateTimeImmutable('2026-06-20 12:00:00 Asia/Kolkata');
$checks = 0;
function financeCheck(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL ' . $description);
    }
    $GLOBALS['checks']++;
    echo "PASS $description\n";
}

function financeEquals(array $m, string $key, float $expected): bool
{
    $value = $m[$key]['value'];
    if ($value === null || abs($value-$expected)>0.000001) {
        throw new RuntimeException("Expected $key $expected, got " . json_encode($m[$key],JSON_THROW_ON_ERROR));
    }
    return true;
}

AppSettings::set('website.attribution_enabled','1');
$pdo->exec("INSERT INTO customers (id,mobile,name) VALUES
    (701,'9999990701','Fixture one'),(702,'9999990702','Fixture two'),(703,'9999990703','Fixture three')");
$pdo->exec("INSERT INTO products (id,name,slug,status) VALUES (701,'Fixture greens','fixture-finance-greens','published'),
    (702,'Fixture fruit','fixture-finance-fruit','published')");
$pdo->exec("INSERT INTO product_variants (id,product_id,name,price,stock_qty) VALUES
    (701,701,'250 g',60,8),(702,702,'500 g',80,9)");
$pdo->exec("CREATE TABLE partner_order_attributions (order_id BIGINT UNSIGNED PRIMARY KEY);
    CREATE TABLE partner_commissions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id BIGINT UNSIGNED UNIQUE,
        commission_paise BIGINT NOT NULL, reversed_paise BIGINT NOT NULL, status VARCHAR(24) NOT NULL, review_required TINYINT NOT NULL);
    CREATE TABLE partner_commission_overrides (creator_id BIGINT UNSIGNED PRIMARY KEY);
    CREATE TABLE partner_commission_ledger (id BIGINT UNSIGNED PRIMARY KEY)");
PartnerCommissionService::clearCache();

function financeOrder(PDO $pdo, int $id, int $customer, string $paidAt, int $gross, int $disc, int $delivery,
    int $refunded, string $status = 'confirmed', string $mode = 'production'): void
{
    $amount = $gross-$disc+$delivery;
    $fulfilment = json_encode(['distance_km'=>$delivery === 0 ? 1.2 : 3.6, 'free_delivery_threshold'=>150],JSON_THROW_ON_ERROR);
    $pdo->prepare("INSERT INTO orders (id,order_number,customer_id,order_source,status,subtotal,discount_total,delivery_fee,grand_total,
        currency,payment_status,delivery_snapshot_json,coupon_discount,offer_discount,coupon_code) VALUES
        (?,?,?,'storefront',?,?,?,?,?,'INR','paid',?,?,?,?)")
        ->execute([$id,'FIN-'.$id,$customer,$status,$gross,$disc,$delivery,$amount,$fulfilment,$disc ? 12 : 0,$disc ? $disc-12 : 0,$disc ? 'FIXTURE' : null]);
    $pdo->prepare("INSERT INTO payments (id,order_id,gateway,gateway_payment_id,currency,amount,amount_refunded_inr,
        status,captured_at,metadata_json) VALUES (?,?,'cashfree',?,'INR',?,?,?,?,JSON_OBJECT('payment_environment',?))")
        ->execute([$id,$id,'fi-'.$id,$amount,$refunded,$refunded === $amount ? 'refunded' : ($refunded ? 'partially_refunded' : 'captured'),$paidAt,$mode]);
}
function financeLine(PDO $pdo,int $order,int $line,int $variant,int $qty,int $sales,?array $costs,?int $snapshotQty = null): void
{
    $pdo->prepare("INSERT INTO order_items (id,order_id,variant_id,product_name,variant_name,quantity,unit_price,line_total)
        VALUES (?,?,?,?,?,?,?,?)")->execute([$line,$order,$variant,$variant===701 ? 'Fixture greens' : 'Fixture fruit',
            $variant===701 ? '250 g' : '500 g',$qty,$sales/$qty,$sales]);
    if ($costs!==null) {
        $units = $snapshotQty ?? $qty;
        $pdo->prepare("INSERT INTO order_item_cost_snapshots (order_id,order_item_id,product_id,variant_id,quantity,cost_status,
            raw_material_cost_per_pack,processing_cost_per_pack,packaging_cost_per_pack,prep_cost_per_pack,other_cost_per_pack,total_cost_per_pack,total_cost,calculated_at)
            VALUES (?,?,?,?,?,'available',?,?,?,?,?,?,?,'2026-06-09 12:00:00')")
            ->execute([$order,$line,$variant,$variant,$units,...$costs,array_sum($costs),array_sum($costs)*$units]);
    }
}
financeOrder($pdo,701,701,'2026-06-10 10:00:00',200,20,30,40);
financeOrder($pdo,702,702,'2026-06-10 11:00:00',120,0,0,120,'cancelled');
financeOrder($pdo,703,701,'2026-06-11 10:00:00',300,0,20,0);
financeOrder($pdo,704,703,'2026-06-13 14:00:00',500,0,30,20);
financeOrder($pdo,705,703,'2026-06-10 11:00:00',400,0,0,0,'confirmed','sandbox');
financeLine($pdo,701,701,701,2,120,[25,5,3,2,0]);
financeLine($pdo,701,702,702,1,80,[18,6,4,2,0]);
financeLine($pdo,702,703,701,1,120,[25,5,6,4,0]);
financeLine($pdo,703,704,702,2,300,[30,10,6,4,0]);
financeLine($pdo,704,705,701,2,300,[40,10,10,5,0],1);
financeLine($pdo,704,706,702,1,100,null);
financeLine($pdo,704,707,702,1,100,[20,5,3,2,0]);

$pdo->exec("INSERT INTO refund_requests (id,request_number,customer_id,order_id,reason_code,status) VALUES
    (701,'RF-FIN-1',701,701,'fixture','refunded'),(702,'RF-FIN-2',701,701,'fixture','requested')");
$pdo->exec("INSERT INTO refund_request_items (refund_request_id,order_item_id,quantity,amount_inr) VALUES (701,701,1,40),(702,702,1,15)");
$pdo->exec("INSERT INTO payment_refunds (refund_request_id,payment_id,gateway,amount_inr,idempotency_key,gateway_status,completed_at)
    VALUES (701,701,'cashfree',40,'fin-r1','processed','2026-06-12 10:00:00'),(702,701,'cashfree',15,'fin-r2','pending',NULL)");
$pdo->exec("INSERT INTO partner_order_attributions (order_id) VALUES (701),(704)");
$pdo->exec("INSERT INTO partner_commissions (order_id,commission_paise,reversed_paise,status,review_required) VALUES
    (701,1200,400,'available',0),(704,2000,0,'on_hold',1)");

$evidence = static fn (int $order, string $kind, string $amount, string $ref='batch-a') =>
    ['order_id'=>$order,'expense_kind'=>$kind,'amount_inr'=>$amount,'source_reference'=>$ref,'currency'=>'INR'];
$list = [$evidence(701,'delivery','50.00'),$evidence(701,'gateway','5.00'),$evidence(702,'delivery','20.00'),
    $evidence(702,'gateway','0.00'),$evidence(703,'delivery','40.00'),$evidence(703,'gateway','10.00'),$evidence(704,'delivery','0.00')];
financeCheck(MarketingExpenseEvidence::import($list)['new']===7 && (int) $pdo->query('SELECT COUNT(*) FROM marketing_order_expense_evidence')->fetchColumn()===0,
    'evidence validation is read-only by default');
financeCheck(MarketingExpenseEvidence::import($list,true)['new']===7 && MarketingExpenseEvidence::import($list,true)['unchanged']===7,
    'verified cost evidence import is idempotent');
try {
    MarketingExpenseEvidence::import([$evidence(701,'gateway','6.00')],true);
    throw new RuntimeException('Existing evidence overwritten');
} catch (DomainException $expected) {
    financeCheck(true,'different amount under an existing reference is rejected');
}
MarketingExpenseEvidence::import([$evidence(701,'gateway','6.00','correction'),$evidence(702,'gateway','0.00','zero-correction')],true);
MarketingExpenseEvidence::import([$evidence(701,'gateway','5.00','correction-final')],true);
try {
    MarketingExpenseEvidence::import([$evidence(701,'gateway','19.00','rolled-back'),$evidence(999,'delivery','3.00')],true);
    throw new RuntimeException('Evidence accepted an unknown order');
} catch (InvalidArgumentException $expected) {
    financeCheck((int) $pdo->query("SELECT COUNT(*) FROM marketing_order_expense_evidence WHERE source_reference='rolled-back'")->fetchColumn()===0,
        'a bad record rolls back the complete expense file');
}

MetaMarketingSettings::save(['account_id'=>'17001','version'=>'v26.0','enabled'=>'0','history_days'=>'30','refresh_days'=>'7']);
$pdo->exec("UPDATE meta_marketing_accounts SET currency='INR',timezone_name='Asia/Kolkata',last_verified_at='2026-06-10' WHERE account_id='17001'");
$pdo->exec("INSERT INTO meta_marketing_accounts (account_id,currency,timezone_name,last_verified_at) VALUES
    ('17002','USD','Asia/Kolkata','2026-06-10'),('17003','INR','America/Los_Angeles','2026-06-10')");
$pdo->exec("INSERT INTO meta_marketing_entities (account_id,entity_level,entity_id,campaign_id,adset_id,name,attributes,synced_at) VALUES
    ('17001','campaign','27001','27001',NULL,'Fixture campaign',JSON_OBJECT(),UTC_TIMESTAMP()),
    ('17001','adset','37001','27001','37001','Fixture adset',JSON_OBJECT(),UTC_TIMESTAMP()),
    ('17001','ad','47001','27001','37001','Fixture ad',JSON_OBJECT(),UTC_TIMESTAMP())");
$touch = json_encode(['source'=>'fb','medium'=>'paid_social','evidence'=>'url_tags','tags'=>['campaign_id'=>'27001','adset_id'=>'37001','ad_id'=>'47001']]);
$alternate = json_encode(['source'=>'fb','medium'=>'paid_social','evidence'=>'url_tags','tags'=>['campaign_id'=>'27999']]);
$save = $pdo->prepare("INSERT INTO website_order_attribution (order_id,created_at,marketing_observed,first_touch,last_touch)
    VALUES (?, '2026-06-10 05:00:00',1,?,?)");
foreach ([701,702,703,704] as $id) {
    $save->execute([$id,$id===702 ? $alternate : $touch,$touch]);
}
function financeSpend(PDO $pdo,string $account,string $currency,string $timezone,string $day,string $level,string $entity,int $amount): string
{
    $series = MetaMarketingData::series(MetaMarketingSettings::config(),['currency'=>$currency,'timezone_name'=>$timezone]);
    $identity = [$account,$series['series_key'],$day,$level,'base'];
    $generation = str_repeat('b',32);
    $pdo->prepare("INSERT INTO meta_marketing_slices (account_id,series_key,report_date,reporting_level,dataset,version,currency,timezone_name,
        attribution,active_generation,published_quality,status,row_count,attempted_at,synced_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,'full','ready',1,'2026-06-12','2026-06-12')")
        ->execute([...$identity,$series['version'],$currency,$timezone,json_encode($series['attribution']),$generation]);
    $pdo->prepare("INSERT INTO meta_marketing_insights (account_id,series_key,report_date,reporting_level,dataset,generation,entity_id,
        dimensions_key,dimensions,metrics,received_at) VALUES (?,?,?,?,?,?,?,REPEAT('a',64),JSON_OBJECT(),JSON_OBJECT('spend',?),'2026-06-12')")
        ->execute([...$identity,$generation,$entity,(string) $amount]);
    return $series['series_key'];
}
foreach (['2026-06-10'=>60,'2026-06-11'=>20] as $day=>$spend) {
    financeSpend($pdo,'17001','INR','Asia/Kolkata',$day,'account','17001',$spend);
    financeSpend($pdo,'17001','INR','Asia/Kolkata',$day,'campaign','27001',$spend);
    financeSpend($pdo,'17001','INR','Asia/Kolkata',$day,'adset','37001',$spend);
    financeSpend($pdo,'17001','INR','Asia/Kolkata',$day,'ad','47001',$spend);
}
$usd = financeSpend($pdo,'17002','USD','Asia/Kolkata','2026-06-10','account','17002',60);
$pacific = financeSpend($pdo,'17003','INR','America/Los_Angeles','2026-06-10','account','17003',60);
$period = ['from'=>'2026-06-10','to'=>'2026-06-11'];
$one = MarketingFinanceReports::report($period+['report'=>'order','order_id'=>701],$now)['current']['metrics'];
financeCheck(financeEquals($one,'gross_product_sales',200) && financeEquals($one,'discounts',20)
    && financeEquals($one,'coupon_discount',12) && financeEquals($one,'offer_discount',8)
    && financeEquals($one,'net_product_before_refunds',180),'gross product sales and historical coupon/offer breakdown count discounts once');
financeCheck(financeEquals($one,'confirmed_refunds',40) && financeEquals($one,'allocated_product_refunds',40)
    && financeEquals($one,'unallocated_refunds',0) && financeEquals($one,'net_product_sales',140)
    && financeEquals($one,'gross_product_profit',40) && financeEquals($one,'gross_product_margin',100*40/140),
    'only completed linked item refunds reduce product sales and margins');
financeCheck(financeEquals($one,'historical_product_cost',100) && financeEquals($one,'raw_material_cost',68)
    && financeEquals($one,'processing_labour_cost',16) && financeEquals($one,'packaging_cost',10)
    && financeEquals($one,'preparation_cost',6),'immutable historical cost components match quantities');
financeCheck(financeEquals($one,'delivery_charged',30) && financeEquals($one,'delivery_expense',50)
    && financeEquals($one,'net_delivery_subsidy',20) && financeEquals($one,'gateway_charges',5)
    && financeEquals($one,'partner_commissions',8) && financeEquals($one,'partner_reversals',4)
    && financeEquals($one,'contribution_before_ads',7),'delivery revenue, actual expenses, commission reversals and contribution reconcile');
$pdo->exec("UPDATE product_variants SET price=999 WHERE id IN (701,702)");
$afterPrice = MarketingFinanceReports::report($period+['order_id'=>701],$now)['current']['metrics'];
financeCheck(financeEquals($afterPrice,'historical_product_cost',100) && financeEquals($afterPrice,'gross_product_profit',40),
    'current catalogue price changes do not change historical economics');
$cancelled = MarketingFinanceReports::report($period+['order_id'=>702],$now)['current'];
financeCheck(financeEquals($cancelled['metrics'],'refund_adjusted_revenue',0) &&
    financeEquals($cancelled['metrics'],'net_product_sales',0) && financeEquals($cancelled['metrics'],'historical_product_cost',40)
    && financeEquals($cancelled['metrics'],'contribution_before_ads',-60) && $cancelled['metrics']['gateway_charges']['state']==='actual_zero'
    && $cancelled['sample']['cancelled_paid_orders']===1 && $cancelled['metrics']['gross_product_margin']['value']===null,
    'full refund and cancellation retain historical cost and distinguish verified zero expenses');
$incomplete = MarketingFinanceReports::report(['from'=>'2026-06-13','to'=>'2026-06-13'],$now)['current'];
financeCheck($incomplete['metrics']['gateway_charges']['value']===null && $incomplete['metrics']['delivery_expense']['is_zero']
    && $incomplete['metrics']['historical_product_cost']['value']===null && financeEquals($incomplete['metrics'],'known_product_cost',30)
    && $incomplete['sample']['snapshots_found']===2 && $incomplete['sample']['costed_lines']===1
    && $incomplete['sample']['quantity_mismatch_lines']===1 && $incomplete['sample']['partner_review_orders']===1,
    'missing expenses, missing snapshots, quantity mismatch and commission review stay visible');
financeCheck(financeEquals($incomplete['metrics'],'unallocated_refunds',20)
    && financeEquals($incomplete['metrics'],'refund_adjusted_revenue',510) && $incomplete['metrics']['net_product_sales']['value']===null
    && $incomplete['metrics']['contribution_before_ads']['value']===null && $incomplete['metrics']['break_even_cpa']['value']===null,
    'unallocated partial refund preserves order net cash and suppresses unsupported product net and break-even');
$business = MarketingFinanceReports::report($period,$now)['current'];
financeCheck($business['sample']['paid_orders']===3 && $business['sample']['customers']===2 &&
    financeEquals($business['metrics'],'refund_adjusted_revenue',490) && financeEquals($business['metrics'],'contribution_before_ads',117)
    && financeEquals($business['metrics'],'average_customer_revenue',245) && $business['metrics']['ad_spend']['value']===null,
    'business verified captures exclude sandbox and do not assume zero advertising');
$campaign = $period+['scope'=>'meta','account_id'=>'17001','level'=>'campaign','entity_id'=>'27001'];
$m = MarketingFinanceReports::report($campaign+['target_margin_pct'=>10],$now)['current']['metrics'];
financeCheck(financeEquals($m,'ad_spend',80) && financeEquals($m,'contribution_after_ads',37)
    && financeEquals($m,'contribution_margin',100*37/490) && financeEquals($m,'blended_cac',40)
    && $m['verified_cac']['reason']==='acquisition_only_spend_not_recorded','same-scope paid attribution supplies contribution and blended CAC');
financeCheck(financeEquals($m,'break_even_cpa',39) && financeEquals($m,'break_even_cac',0)
    && financeEquals($m,'break_even_roas',490/117) && financeEquals($m,'required_orders',3)
    && financeEquals($m,'required_revenue',335.05) && financeEquals($m,'max_spend_at_target_margin',68),
    'positive break-even basis, negative first-order economics and rounded recovery targets');
$firstTouch = MarketingFinanceReports::report($campaign+['attribution_view'=>'first_touch'],$now)['current'];
financeCheck($firstTouch['sample']['paid_orders']===2 && financeEquals($firstTouch['metrics'],'refund_adjusted_revenue',490)
    && financeEquals($firstTouch['metrics'],'contribution_before_ads',177),'first touch excludes conflicting claim and has distinct contribution');
foreach (['adset'=>'37001','ad'=>'47001'] as $level=>$entity) {
    $result=MarketingFinanceReports::report(array_replace($campaign,['level'=>$level,'entity_id'=>$entity]),$now)['current'];
    financeCheck(financeEquals($result['metrics'],'ad_spend',80) && financeEquals($result['metrics'],'contribution_after_ads',37),"exact $level profitability");
}
foreach ([['17002',$usd,'currency_mismatch'],['17003',$pacific,'reporting_day_boundaries_differ']] as [$id,$key,$reason]) {
    $other=MarketingFinanceReports::report(['from'=>'2026-06-10','to'=>'2026-06-10','account_id'=>$id,'series_key'=>$key],$now)['current']['metrics'];
    financeCheck($other['ad_spend']['reason']===$reason && $other['contribution_after_ads']['value']===null,"Meta scope rejects $reason");
}
$missing = MarketingFinanceReports::report(array_replace($campaign,['to'=>'2026-06-12']),$now)['current']['metrics'];
financeCheck($missing['ad_spend']['reason']==='meta_spend_period_incomplete' && $missing['contribution_after_ads']['value']===null,
    'incomplete dates suppress the scope spend deduction');
$details = MarketingFinanceReports::report($period+['report'=>'order','order_id'=>701],$now);
financeCheck((float) $details['items'][0]['line_discount']===12.0 && (float) $details['items'][1]['line_discount']===8.0
    && (float) $details['items'][0]['confirmed_line_refunds']===40.0,'line allocation follows exact original basket values');
$group = MarketingFinanceReports::report($campaign+['report'=>'groups','group_by'=>'variant'],$now)['groups']['rows'];
financeCheck(count($group)===2 && !isset($group[0]['metrics']['ad_spend']) && financeEquals($group[0]['metrics'],'historical_product_cost',130),
    'variant reporting retains product costs without allocating campaign spend');
$product = MarketingFinanceReports::report($period+['report'=>'groups','group_by'=>'variant','product_id'=>701],$now)['groups']['rows'];
financeCheck(count($product)===1 && (int) $product[0]['group_key']===701 && financeEquals($product[0]['metrics'],'discounts',12),
    'product filtering preserves the original full-basket discount allocation');
$pdo->exec("UPDATE orders SET delivery_zone_id=1 WHERE id=701");
$pdo->exec("UPDATE delivery_zones SET minimum_order_amount=173 WHERE id=1");
$zone = MarketingFinanceReports::report($period+['report'=>'groups','group_by'=>'zone'],$now)['groups']['rows'];
financeCheck((float) $zone[0]['current_zone_policy']['minimum_order_amount']===173.0,
    'observed zone reports include the configured minimum independently of historical order expenses');
foreach (['date','order','product','customer_type','zone','distance','delivery_charge','basket','basket_size'] as $by) {
    $rows = MarketingFinanceReports::report($period+['report'=>'groups','group_by'=>$by,'band_width'=>1],$now)['groups']['rows'];
    financeCheck(count($rows)>0,"financial grouping $by");
}
$cohort = MarketingFinanceReports::report(array_replace($campaign,['report'=>'cohort','to'=>'2026-06-10','observation_days'=>7]),$now)['cohort'];
financeCheck($cohort['customers']===2 && $cohort['matured_customers']===2 && $cohort['repeat_customers']===1
    && $cohort['observed_orders']===3 && financeEquals($cohort['metrics'],'repeat_purchase_rate',50)
    && financeEquals($cohort['metrics'],'purchase_frequency',1.5) && financeEquals($cohort['metrics'],'observed_lifetime_revenue',490)
    && financeEquals($cohort['metrics'],'observed_lifetime_contribution',117),'acquired customers are followed over an explicit horizon with unique denominators');
financeCheck(financeEquals($cohort['metrics'],'blended_cac',30) && financeEquals($cohort['metrics'],'blended_payback_day',1)
    && $cohort['metrics']['verified_payback_day']['value']===null,'blended cohort payback measures first recovery; acquisition-only spend is unavailable');
$open = MarketingFinanceReports::report(array_replace($campaign,['report'=>'cohort','to'=>'2026-06-10','observation_days'=>30]),$now)['cohort'];
financeCheck($open['matured_customers']===0 && $open['metrics']['blended_payback_day']['reason']==='observation_horizon_open',
    'right-censored cohorts cannot claim a completed payback');
$verifiedConfig = App::config();
$verifiedConfig['marketing_finance']['verified_acquisition_scopes'] = [
    ['account_id'=>'17001','level'=>'campaign','entity_id'=>'27001',
        'series_key'=>MetaMarketingReports::series('17001')['rows'][0]['series_key'],
        'from'=>'2026-06-10','to'=>'2026-06-10','source_reference'=>'signed-acquisition-fixture'],
];
App::setConfig($verifiedConfig);
$verifiedDay = array_replace($campaign,['to'=>'2026-06-10']);
$verified = MarketingFinanceReports::report($verifiedDay,$now)['current'];
$verifiedCohort = MarketingFinanceReports::report($verifiedDay+['report'=>'cohort','observation_days'=>7],$now)['cohort'];
$outOfEvidence = MarketingFinanceReports::report($campaign,$now)['current']['metrics'];
financeCheck(financeEquals($verified['metrics'],'verified_cac',30) && financeEquals($verifiedCohort['metrics'],'verified_payback_day',1)
    && $verified['quality']['advertising']['acquisition_evidence']['source_reference']==='signed-acquisition-fixture'
    && $outOfEvidence['verified_cac']['value']===null,'verified CAC and payback require an exact reconciled acquisition-only scope covering every date');
$assumptions = ['ad_budget'=>400,'expected_sessions'=>1000,'conversion_rate_pct'=>2,
    'gross_product_aov'=>250,'product_margin_pct'=>40,'delivery_expense_per_order'=>30,'discount_per_order'=>20,
    'gateway_charge_per_order'=>5,'expected_new_customers'=>10];
$sim = MarketingFinanceCalculations::simulate(['conservative'=>array_replace($assumptions,['expected_orders'=>0,'expected_new_customers'=>0]),
    'expected'=>$assumptions,'optimistic'=>array_replace($assumptions,['expected_orders'=>30])]);
$expected = $sim['scenarios']['expected'];
financeCheck($sim['basis']==='administrator_assumptions' && $expected['expected_orders']===20.0
    && $expected['amounts']['revenue']===4600.0 && $expected['amounts']['expenses_after_ads']===4100.0
    && $expected['amounts']['contribution_after_ads']===500.0 && $expected['amounts']['expected_acquisition_cost']===40.0,
    'budget simulator reproduces independently calculated revenue, contribution and CAC');
$zero = MarketingFinanceCalculations::simulate(['expected'=>array_replace($assumptions,['expected_orders'=>0,'expected_new_customers'=>0])]);
financeCheck($zero['scenarios']['expected']['amounts']['expected_acquisition_cost']===null
    && $zero['scenarios']['expected']['break_even']['required_orders']===null,'zero scenario orders never divide by zero');
$negative = MarketingFinanceCalculations::breakEven(-10,100,1,100,-10,1,0);
financeCheck($negative['max_affordable_ad_spend']===0 && $negative['break_even_roas']===null
    && $negative['required_orders']===null && $negative['required_revenue']===null,'negative unit economics cannot imply a finite recovery target');
echo "PASS $checks Phase 5 financial checks\n";
