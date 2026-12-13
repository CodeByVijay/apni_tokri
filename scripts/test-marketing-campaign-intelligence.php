<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/ai/load.php';
require_once __DIR__ . '/lib/test_script_safety.php';
TestScriptSafety::assertDisposableDatabaseOrAbort();

$checks=0;
function campaignCheck(bool $passed,string $label): void
{
    if (!$passed) {
        throw new RuntimeException('FAIL ' . $label);
    }
    $GLOBALS['checks']++;
    echo "PASS $label\n";
}
function campaignRejects(callable $callback,string $type,?string $reason=null): bool
{
    try {
        $callback();
        return false;
    } catch (Throwable $error) {
        if ($error instanceof $type && ($reason === null || $error->reason === $reason)) {
            return true;
        }
        throw $error;
    }
}

$pdo = Database::pdo();
$pdo->exec("INSERT INTO admin_users(id,email,name,password_hash) VALUES (411,'campaign@example.test','Analyst','fixture'),
    (412,'someone@example.test','Other owner','fixture'),(413,'limited-campaign@example.test','Limited','fixture')");
$pdo->exec("INSERT INTO admin_roles(id,slug,name) VALUES (57,'campaign_fixture_limited','Campaign Fixture limited')");
$pdo->exec("INSERT INTO admin_role_permissions(role_id,permission_id) SELECT 57,id FROM admin_permissions WHERE slug IN ('meta.manage','reports.view')");
$pdo->exec("INSERT INTO admin_user_roles(user_id,role_id) VALUES (411,1),(412,1),(413,57)");
$owner = 411;
$now = new DateTimeImmutable('now',new DateTimeZone('Asia/Kolkata'));
$day = $now->modify('-1 day')->format('Y-m-d');
$prior = $now->modify('-2 day')->format('Y-m-d');
$emptyDay = $now->modify('-3 day')->format('Y-m-d');
$noTagsDay = $now->modify('-4 day')->format('Y-m-d');
AppSettings::set('website.analytics_enabled','1');
AppSettings::set('website.attribution_enabled','1');
MetaMarketingSettings::save(['account_id'=>'11001','version'=>'v26.0','enabled'=>'0','history_days'=>'30','refresh_days'=>'7']);
$pdo->exec("UPDATE meta_marketing_accounts SET name='Account fixture',currency='INR',timezone_name='Asia/Kolkata' WHERE account_id='11001'");
$pdo->exec("INSERT INTO meta_marketing_accounts(account_id,currency,timezone_name) VALUES ('11002','USD','America/Los_Angeles')");
$pdo->exec("INSERT INTO meta_marketing_entities(account_id,entity_level,entity_id,campaign_id,adset_id,name,attributes,synced_at,first_observed_at_utc) VALUES
    ('11001','campaign','21001','21001',NULL,'A',JSON_OBJECT('objective','OUTCOME_SALES','created_time','2025-01-01T00:00:00Z'),UTC_TIMESTAMP(),NULL),
    ('11001','campaign','21002','21002',NULL,'B',JSON_OBJECT('objective','OUTCOME_SALES','created_time','2025-01-01T00:00:00Z'),UTC_TIMESTAMP(),NULL),
    ('11001','adset','31001','21001','31001','Ad Set A',JSON_OBJECT('created_time','2025-01-01T00:00:00Z'),UTC_TIMESTAMP(),NULL),
    ('11001','ad','41001','21001','31001','Ad A',JSON_OBJECT('created_time','2025-01-01T00:00:00Z'),UTC_TIMESTAMP(),NULL),
    ('11001','ad','41002','21001','31001','Ad B',JSON_OBJECT('created_time','2025-01-01T00:00:00Z'),UTC_TIMESTAMP(),NULL),
    ('11002','campaign','22001','22001',NULL,'Other scope',JSON_OBJECT(),UTC_TIMESTAMP(),NULL)");
$series = MetaMarketingData::series(MetaMarketingSettings::config(),['currency'=>'INR','timezone_name'=>'Asia/Kolkata']);
$generation = str_repeat('a',32);
$createSlice = $pdo->prepare("INSERT INTO meta_marketing_slices(account_id,series_key,report_date,reporting_level,dataset,
    version,currency,timezone_name,attribution,active_generation,published_quality,status,row_count,attempted_at,synced_at)
    VALUES ('11001',?,?,?,'base',?,'INR','Asia/Kolkata',?,?,'full','ready',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$insight = $pdo->prepare("INSERT INTO meta_marketing_insights(account_id,series_key,report_date,reporting_level,dataset,
    generation,entity_id,dimensions_key,campaign_id,adset_id,dimensions,metrics,received_at)
    VALUES ('11001',?,?,?,'base',?,?,?,?,?,JSON_OBJECT(),?,UTC_TIMESTAMP())");
$entities = [
    'account'=>[['11001',null,null]],
    'campaign'=>[['21001','21001',null],['21002','21002',null]],
    'adset'=>[['31001','21001','31001']],
    'ad'=>[['41001','21001','31001'],['41002','21001','31001']],
];
foreach ([$day,$prior,$emptyDay,$noTagsDay] as $date) {
    foreach ($entities as $level=>$ids) {
        $createSlice->execute([$series['series_key'],$date,$level,$series['version'],json_encode($series['attribution']),$generation,count($ids)]);
        foreach ($ids as [$id,$campaign,$adset]) {
            $stats = ['spend'=>'300','impressions'=>'3000','reach'=>'1700','clicks'=>'150','inline_link_clicks'=>'120',
                'actions'=>[['action_type'=>'landing_page_view','value'=>'100'],['action_type'=>'purchase','value'=>'6']],
                'action_values'=>[['action_type'=>'purchase','value'=>'850']]];
            $insight->execute([$series['series_key'],$date,$level,$generation,$id,hash('sha256','{}'),$campaign,$adset,json_encode($stats)]);
        }
    }
}

$pdo->exec("INSERT INTO customers(id,mobile,name) VALUES
    (981,'9999990981','Sample contact'),(982,'9999990982','Sample contact two'),(983,'9999990983','Sample contact three')");
$pdo->exec("INSERT INTO products(id,name,slug,status) VALUES (981,'Fixture salad','fixture-salad','published')");
$pdo->exec("INSERT INTO product_variants(id,product_id,name,price,stock_qty) VALUES (981,981,'Single',100,5)");
$pdo->exec("CREATE TABLE partner_order_attributions (order_id BIGINT UNSIGNED PRIMARY KEY);
    CREATE TABLE partner_commissions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,order_id BIGINT UNSIGNED UNIQUE,
        commission_paise BIGINT NOT NULL,reversed_paise BIGINT NOT NULL,status VARCHAR(24) NOT NULL,review_required TINYINT NOT NULL);
    CREATE TABLE partner_commission_overrides (creator_id BIGINT UNSIGNED PRIMARY KEY);
    CREATE TABLE partner_commission_ledger (id BIGINT UNSIGNED PRIMARY KEY)");
PartnerCommissionService::clearCache();

function campaignOrder(PDO $pdo,int $id,int $customer,string $date,int $sale,int $refund,?array $tags,bool $financial=true): void
{
    $pdo->prepare("INSERT INTO orders(id,order_number,customer_id,order_source,status,currency,subtotal,grand_total,payment_status)
        VALUES (?, ?,?,'storefront','confirmed','INR',?,?,'paid')")->execute([$id,'CAM-'.$id,$customer,$sale,$sale]);
    $pdo->prepare("INSERT INTO payments(id,order_id,gateway,gateway_payment_id,currency,amount,amount_refunded_inr,status,captured_at,metadata_json)
        VALUES (?,?, 'cashfree',?,'INR',?,?,?,?,JSON_OBJECT('payment_environment','production'))")
        ->execute([$id,$id,'fixture-'.$id,$sale,$refund,$refund?'partially_refunded':'captured',$date.' 12:00:00']);
    if ($tags !== null) {
        $touch = json_encode(['source'=>'fb','medium'=>'paid_social','evidence'=>'url_tags','tags'=>$tags],JSON_THROW_ON_ERROR);
        $pdo->prepare("INSERT INTO website_order_attribution(order_id,created_at,marketing_observed,first_touch,last_touch)
            VALUES (?,UTC_TIMESTAMP(),1,?,?)")->execute([$id,$touch,$touch]);
    }
    if (!$financial) {
        return;
    }
    $pdo->prepare("INSERT INTO order_items(id,order_id,variant_id,product_name,variant_name,quantity,unit_price,line_total)
        VALUES (?,?,981,'Fixture salad','Single',1,?,?)")->execute([$id,$id,$sale,$sale]);
    $pdo->prepare("INSERT INTO order_item_cost_snapshots(order_id,order_item_id,product_id,variant_id,quantity,cost_status,
        raw_material_cost_per_pack,processing_cost_per_pack,packaging_cost_per_pack,prep_cost_per_pack,other_cost_per_pack,total_cost_per_pack,total_cost,calculated_at)
        VALUES (?,?,981,981,1,'available',90,5,3,2,0,100,100,UTC_TIMESTAMP())")->execute([$id,$id]);
    $pdo->prepare("INSERT INTO marketing_order_expense_evidence(order_id,expense_kind,amount_inr,source_reference,recorded_at_utc)
        VALUES (?,'delivery',20,'fixture',UTC_TIMESTAMP()),(?,'gateway',5,'fixture',UTC_TIMESTAMP())")->execute([$id,$id]);
}

$main = ['campaign_id'=>'21001','adset_id'=>'31001','ad_id'=>'41001'];
campaignOrder($pdo,981,981,$day,500,50,$main);
$pdo->exec("INSERT INTO refund_requests(id,request_number,customer_id,order_id,reason_code,status)
    VALUES (981,'CAM-RF-981',981,981,'fixture','refunded')");
$pdo->exec("INSERT INTO refund_request_items(refund_request_id,order_item_id,quantity,amount_inr) VALUES (981,981,1,50)");
$pdo->exec("INSERT INTO payment_refunds(refund_request_id,payment_id,gateway,amount_inr,idempotency_key,gateway_status,completed_at)
    VALUES (981,981,'cashfree',50,'fixture-campaign-refund','processed',NOW())");
campaignOrder($pdo,982,981,$day,250,0,['ad_id'=>'41001']);
campaignOrder($pdo,983,982,$day,240,0,['campaign_id'=>'21002'],false);
campaignOrder($pdo,984,983,$day,130,0,['campaign_id'=>'21002','ad_id'=>'41001'],false);
campaignOrder($pdo,985,983,$day,100,0,['ad_id'=>'41001 '],false);
campaignOrder($pdo,986,983,$prior,150,0,$main,false);
campaignOrder($pdo,987,983,$noTagsDay,100,0,null,false);
$pdo->prepare("INSERT INTO payments(order_id,gateway,gateway_payment_id,currency,amount,status,captured_at,metadata_json)
    VALUES (981,'razorpay','campaign-duplicate','INR',500,'captured',?,JSON_OBJECT('payment_environment','production'))")->execute([$day.' 12:01:00']);

$scope = ['account_id'=>'11001','from'=>$day,'to'=>$day];
$group = static fn ($level,$period=[],$extra=[]) => MarketingKpis::report($extra+$period+$scope+['level'=>$level,'report'=>'groups','group_by'=>'entity'],$now)['groups'];
foreach (['campaign'=>'21001','adset'=>'31001','ad'=>'41001'] as $level=>$id) {
    $result = $group($level);
    $first = array_column($result['rows'],null,'entity_id')[$id];
    $metrics = $first['metrics'];
    campaignCheck($metrics['attributed_paid_orders']['value']===2.0 && $metrics['attributed_gross_paid_value']['value']===750.0
        && $metrics['attributed_confirmed_refunds']['value']===50.0 && $metrics['attributed_net_revenue']['value']===700.0
        && $metrics['website_cpa']['value']===150.0 && abs($metrics['website_net_roas']['value']-7/3)<0.00001
        && $metrics['attributed_new_customers']['value']===1.0 && $metrics['meta_purchases']['value']===6.0,
        "$level paid capture, parent matching, deduplication, refunds and parallel Meta metrics");
}
$campaignGroups = $group('campaign');
$ads = array_column($group('ad')['rows'],null,'entity_id');
campaignCheck(array_column(array_column($campaignGroups['rows'],'metrics'),'attributed_paid_orders')[1]['value']===1.0
    && $ads['41002']['metrics']['attributed_paid_orders']['value']===0.0 && $ads['41002']['metrics']['attributed_paid_orders']['state']==='partial_data'
    && $campaignGroups['website_attribution']['coverage']['paid_tag_orders_with_unmatched_ids']===2,
    'conflicting, malformed and parent-only tags never fall through to other entities');
$zero = $group('campaign',['from'=>$emptyDay,'to'=>$emptyDay])['rows'][0]['metrics']['attributed_paid_orders'];
$unknown = $group('campaign',['from'=>$noTagsDay,'to'=>$noTagsDay])['rows'][0]['metrics']['attributed_paid_orders'];
$separate = $group('campaign',[],['attribution_view'=>'meta_reported'])['rows'][0]['metrics'];
campaignCheck($zero['state']==='actual_zero' && $unknown['value']===null && $unknown['state']==='calculation_unavailable'
    && $separate['attributed_paid_orders']['state']==='incompatible_scope' && $separate['meta_purchases']['value']===6.0,
    'closed storewide zero, unavailable tags and Meta-only attribution are distinct');

$exact = $scope+['level'=>'campaign','entity_id'=>'21001'];
$definition = MarketingCampaignIntelligence::prepare(['type'=>'explain_metric','scope'=>$exact,'metric'=>'website_net_roas','metric_value'=>99999]);
$performance = MarketingCampaignEvidence::read($definition,'performance')['records'][0];
campaignCheck($performance['metrics']['attributed_paid_orders']['value']===2.0 && $performance['previous']['attributed_paid_orders']['value']===1.0
    && $performance['metadata']['attributes']['objective']==='OUTCOME_SALES' && !isset($definition['metric_value']),
    'contextual metric investigation reloads selected factual data and comparable prior window');
campaignCheck(campaignRejects(fn()=>MarketingCampaignIntelligence::prepare(['type'=>'entity_review','scope'=>array_replace($exact,['entity_id'=>'22001'])]),InvalidArgumentException::class)
    && campaignRejects(fn()=>MarketingAiTools::execute('get_investigation_evidence',['facet'=>'financial','entity_id'=>'22001'],$owner,['investigation'=>$definition]),
        MarketingAiFailure::class,'tool_denied') && campaignRejects(fn()=>MarketingAiTools::execute('get_investigation_evidence',['facet'=>'performance'],$owner,[]),
        MarketingAiFailure::class,'tool_denied'), 'foreign account scope and unregistered or out-of-scope investigation tools are rejected');
$compare = MarketingCampaignIntelligence::prepare(['type'=>'compare_entities','scope'=>$scope+['level'=>'ad','entity_ids'=>['41001','41002']]]);
$rank = MarketingCampaignIntelligence::prepare(['type'=>'rank_entities','scope'=>$scope+['level'=>'campaign']]);
campaignCheck(count(MarketingCampaignEvidence::read($compare,'performance')['records'])===2
    && MarketingCampaignEvidence::read($rank,'ranking')['entities_with_metric']===2,'comparison and rankings reuse correctly scoped grouped and exact KPI data');
$track = MarketingCampaignEvidence::read(MarketingCampaignIntelligence::prepare(['type'=>'discrepancy','scope'=>$exact]),'tracking');
campaignCheck($track['facts']['production_purchase_queue']===[] && str_contains($track['facts']['deduplication_basis'],'event ID')
    && $performance['metrics']['meta_purchases']['value']===6.0 && $performance['metrics']['attributed_paid_orders']['value']===2.0,
    'discrepancy preserves separate attribution bases and unavailable tracking acceptance');
$decision = MarketingCampaignDecisions::evaluate($definition['scope'],'21001');
campaignCheck(!$decision['safety']['scale_eligible'] && in_array('minimum_conversions',$decision['safety']['limitations'],true),
    'unconfigured decision thresholds block spend changes');
$policy = ['minimum_closed_days'=>1,'minimum_clicks'=>50,'minimum_conversions'=>2,'minimum_spend'=>100,
    'minimum_entity_age_days'=>7,'maturity_delay_days'=>0,'maximum_sync_age_hours'=>24];
MarketingCampaignIntelligence::savePolicy($policy,$owner);
$decision = MarketingCampaignDecisions::evaluate($definition['scope'],'21001');
campaignCheck($decision['safety']['scale_eligible'] && $decision['financial_impact']['metrics']['contribution_after_ads']['value']===150.0,
    'historical costs, expenses and refunds support a positive contribution decision');
$pdo->prepare("UPDATE meta_marketing_insights SET metrics=JSON_SET(metrics,'$.spend','900') WHERE report_date=? AND reporting_level='campaign' AND entity_id='21001'")->execute([$day]);
$negative = MarketingCampaignDecisions::evaluate($definition['scope'],'21001');
campaignCheck(!$negative['safety']['scale_eligible'] && $negative['safety']['reduction_eligible']
    && $negative['financial_impact']['metrics']['contribution_after_ads']['value']===-450.0,'negative verified contribution qualifies only a manual reduction review');
$pdo->prepare("UPDATE meta_marketing_insights SET metrics=JSON_SET(metrics,'$.spend','300') WHERE report_date=? AND reporting_level='campaign' AND entity_id='21001'")->execute([$day]);
$missingScope = $definition['scope'];
$missingScope['entity_ids'] = ['21002'];
$missing = MarketingCampaignDecisions::evaluate($missingScope,'21002');
campaignCheck(!$missing['safety']['scale_eligible'] && $missing['financial_impact']===null
    && in_array('complete_financial_evidence',$missing['safety']['limitations'],true),'missing historical or operating costs cannot become zero or authorize scaling');
MarketingCampaignIntelligence::savePolicy(array_replace($policy,['minimum_conversions'=>3]),$owner);
campaignCheck(!MarketingCampaignDecisions::evaluate($definition['scope'],'21001')['safety']['scale_eligible'],
    'insufficient conversion sample blocks an otherwise supportable spend change');
campaignCheck(campaignRejects(fn()=>MarketingCampaignIntelligence::savePolicy($policy,413),MarketingAiFailure::class,'permission_denied'),
    'decision configuration is restricted to settings permission');

$provider = MarketingAiStore::saveProvider(['name'=>'Fixture Campaign','protocol'=>'openai_chat','base_url'=>'https://campaign-model.example.net',
    'endpoint'=>'/messages','api_key'=>'campaign-fixture-key-34235','active'=>true,'allow_business_data'=>true,'capabilities'=>['tools'=>true]],$owner);
$model = MarketingAiStore::saveModel(['provider_id'=>$provider,'identifier'=>'campaign-fixture','name'=>'Campaign model','active'=>true,
    'context_window'=>1000000,'max_input_tokens'=>900000,'max_output_tokens'=>4000,'capabilities'=>['tools'=>true]],$owner);
$p = MarketingAiStore::provider($provider);
$m = MarketingAiStore::model($model);
$verification = ['source'=>'mock','provider_revision'=>$p['revision'],'model_revision'=>$m['revision'],'checked_at_utc'=>gmdate('c'),
    'checks'=>['text'=>['state'=>'passed'],'multiple_tool_rounds'=>['state'=>'passed']]];
$pdo->prepare('UPDATE marketing_ai_models SET verification=? WHERE id=?')->execute([MarketingAiStore::json($verification),$model]);
MarketingAiStore::saveSettings('global',['enabled'=>true,'default_model_id'=>$model],$owner);
foreach (['campaign','profitability','strategy'] as $feature) {
    MarketingAiStore::saveSettings('feature',['feature'=>$feature,'model_id'=>$model,'enabled'=>true,'max_tool_rounds'=>15,'max_expert_calls'=>5],$owner);
}
$mode = 'normal';
$blocked = false;
$roles = [];
$mock = static function (string $url,array $headers,?string $body,int $timeout) use (&$mode,&$blocked,&$roles): array {
    $input = json_decode($body,true,40,JSON_THROW_ON_ERROR);
    $messages = $input['messages'];
    $system = $messages[0]['content'];
    $rounds = count(array_filter($messages,static fn ($message)=>$message['role']==='tool'));
    $final = str_contains($system,'final strategist');
    $reply = ['role'=>'assistant'];
    if (isset($input['tools']) && ($rounds === 0 || ($final && $rounds===1))) {
        $call = ['name'=>'get_investigation_evidence','arguments'=>json_encode(['facet'=>$rounds === 0 ? 'performance' : 'financial'])];
    } elseif ($final && $rounds===2 && $mode==='inject') {
        $call = ['name'=>'read_provider_secret','arguments'=>'{}'];
    }
    if (isset($call)) {
        $reply['tool_calls'] = [['id'=>'fixture_'.($rounds+1),'type'=>'function','function'=>$call]];
    } elseif (!$final) {
        preg_match('/You are the (.+?) in a marketing review/',$system,$role);
        $roles[] = $role[1] ?? 'unknown';
        $reply['content'] = 'Compare the latest observed evidence and alternative explanations.';
    } elseif ($mode === 'invalid') {
        $reply['content'] = 'not structured';
    } else {
        $last = end($messages);
        $blocked |= $last['role']==='tool' && str_contains($last['content'],'tool_denied_or_limited');
        $ref = $mode==='invented' ? 'E999' : 'E1';
        $output = ['executive_summary'=>'The review uses two measured sources.',
            'key_findings'=>[['statement'=>'Two verified orders were included.','basis'=>'confirmed','evidence_refs'=>[$ref]]],
            'identified_problems'=>[],'possible_causes'=>[],'alternative_explanations'=>['Attribution timing can differ.'],
            'recommended_actions'=>[['type'=>'scale_gradually','target_id'=>'21001','priority'=>'high','action'=>'Review scale',
                'reasoning_summary'=>'This proposal considers recorded orders.','evidence_refs'=>[$ref],
                'supporting_metrics'=>[['evidence_ref'=>$ref,'metric_id'=>'attributed_paid_orders']],
                'alternative_explanations'=>['Different attribution windows.'],'expected_benefit'=>'Comparable spend decisions.',
                'risk'=>'Attribution coverage is partial.','confidence_limitations'=>['Check the sample size.'],'missing_information'=>[],
                'manual_action'=>'Review evidence in Ads Manager.','success_measure'=>'Record comparable captured sales.','review_period'=>'Next closed period']],
            'confidence_limitations'=>['Captured data is partial.'],'missing_information'=>[],'follow_up_questions'=>[],
            'hypothesis_assessments'=>[['hypothesis'=>'Attribution lag could affect the result.','evidence_refs'=>[$ref],
                'counter_evidence_refs'=>[],'missing_information'=>['Actual reporting lag'],'validation_step'=>'Recheck after the configured delay.']]];
        $reply['content'] = json_encode($output,JSON_THROW_ON_ERROR);
    }
    return ['status'=>200,'body'=>json_encode(['choices'=>[['finish_reason'=>isset($call) ? 'tool_calls' : 'stop','message'=>$reply]],
        'usage'=>['prompt_tokens'=>100,'completion_tokens'=>30]],JSON_THROW_ON_ERROR)];
};

function campaignDrain(int $job,int $owner,Closure $mock): array
{
    for ($stage=0;$stage<12;$stage++) {
        $row = MarketingAiJobs::detail($job,$owner);
        if (!in_array($row['status'],['queued','running'],true)) {
            return $row;
        }
        MarketingAiWorker::run($mock);
    }
    throw new RuntimeException('Campaign investigation did not finish.');
}

$conversation = MarketingAiJobs::createConversation('Campaign fixture',$owner);
$request = ['type'=>'entity_review','scope'=>$exact,'conversation_id'=>$conversation,'idempotency_key'=>'campaign-analysis'];
$id = MarketingCampaignIntelligence::queue($request,$owner);
campaignCheck($id===MarketingCampaignIntelligence::queue($request,$owner)
    && campaignRejects(fn()=>MarketingAiJobs::detail($id,412),DomainException::class),'investigation requests are durable, idempotent and owner-scoped');
$mode = 'inject';
$row = campaignDrain($id,$owner,$mock);
$status = $row['status'] . '/' . ($row['error_code'] ?? 'none');
campaignCheck($row['status']==='completed' && in_array('Critical Reviewer',$roles,true)
    && count($row['result']['expert_roles'])>=4 && $blocked,'multi-expert job uses repeated scoped tools and rejects a requested privileged tool (' . $status . ')');
$action = $row['result']['recommended_actions'][0];
campaignCheck($action['supporting_metrics'][0]['measured']['value']==2 && $action['type']==='wait_for_more_data'
    && $action['withheld_type']==='scale_gradually' && $row['result']['review_status']==='pending_review'
    && $row['result']['investigation']['scope']['entity_ids']===['21001'],'PHP attaches exact measured evidence, filters unsafe proposals and stores the Action Center contract');
$mode = 'invented';
$bad = campaignDrain(MarketingCampaignIntelligence::queue(['type'=>'follow_up','scope'=>$exact,'conversation_id'=>$conversation,'mode'=>'quick'],$owner),$owner,$mock);
campaignCheck($bad['status']==='failed' && $bad['error_code']==='invalid_evidence_references' && $bad['result']===null,
    'invented evidence cannot be published after structured repair');
$mode = 'invalid';
$bad = campaignDrain(MarketingCampaignIntelligence::queue(['type'=>'discrepancy','scope'=>$exact,'mode'=>'quick'],$owner),$owner,$mock);
campaignCheck($bad['status']==='failed' && $bad['error_code']==='invalid_structured_output','a malformed provider response cannot be persisted as analysis');
campaignCheck(MarketingCampaignTriggers::poll()===null,'all automated investigation triggers initially disabled');
$first = MarketingCampaignTriggers::save(['trigger'=>'morning_review','enabled'=>true,'account_id'=>'11001','local_time'=>'00:00',
    'cooldown_minutes'=>1,'poll_minutes'=>5],$owner);
$clock = new DateTimeImmutable('now',new DateTimeZone('UTC'));
$automatic = MarketingCampaignTriggers::poll($clock);
campaignCheck($automatic!==null && MarketingCampaignTriggers::poll($clock->modify('+6 minutes'))===null
    && MarketingAiJobs::detail($automatic,$owner)['investigation']['trigger']==='morning_review','configured clock trigger queues one idempotent investigation and avoids overlap');
MarketingAiJobs::cancel($automatic,$owner);
campaignCheck(MarketingCampaignTriggers::poll($clock->modify('+6 minutes'))===null,'completed or cancelled scheduled slots cannot enqueue duplicates');
MarketingCampaignTriggers::save(['trigger'=>'morning_review','enabled'=>false],$owner);
MarketingCampaignTriggers::save(['trigger'=>'meta_sync','enabled'=>true,'account_id'=>'11001','poll_minutes'=>5],$owner);
$pdo->prepare("UPDATE meta_marketing_sync_state SET last_success_at=UTC_TIMESTAMP(),last_synced_date=? WHERE account_id='11001'")->execute([$day]);
$syncJob = MarketingCampaignTriggers::poll($clock->modify('+12 minutes'));
campaignCheck($syncJob!==null && MarketingAiJobs::detail($syncJob,$owner)['investigation']['trigger']==='meta_sync','new successful Meta snapshot triggers a local queued investigation');
MarketingAiJobs::cancel($syncJob,$owner);
MarketingCampaignTriggers::save(['trigger'=>'meta_sync','enabled'=>false],$owner);
MarketingCampaignTriggers::save(['trigger'=>'new_campaign','enabled'=>true,'account_id'=>'11001'], $owner);
$pdo->exec("INSERT INTO meta_marketing_entities(account_id,entity_level,entity_id,campaign_id,name,attributes,synced_at)
    VALUES ('11001','campaign','21003','21003','New fixture',JSON_OBJECT(),UTC_TIMESTAMP())");
$pdo->exec("UPDATE meta_marketing_sync_state SET last_success_at=UTC_TIMESTAMP() WHERE account_id='11001'");
$new = MarketingCampaignTriggers::poll($clock->modify('+18 minutes'));
campaignCheck($new!==null && MarketingAiJobs::detail($new,$owner)['investigation']['scope']['entity_ids']===['21003'],
    'new campaign trigger uses its first stored observation and excludes legacy entities');
MarketingCampaignTriggers::save(['trigger'=>'new_campaign','enabled'=>false],$owner);
$disarmed = campaignDrain($new,$owner,$mock);
campaignCheck($disarmed['error_code']==='feature_disabled','revoking an automatic trigger stops already queued work');

$trigger = static function (string $name,array $settings) use ($owner,$clock): array {
    MarketingCampaignTriggers::save($settings+['trigger'=>$name,'enabled'=>true,'account_id'=>'11001','lookback_days'=>1,
        'minimum_observations'=>1,'threshold'=>10],$owner);
    $job = MarketingCampaignTriggers::poll($clock->modify('+25 minutes'));
    MarketingCampaignTriggers::save(['trigger'=>$name,'enabled'=>false],$owner);
    if ($job===null) {
        return [];
    }
    $result = MarketingAiJobs::detail($job,$owner)['investigation'];
    MarketingAiJobs::cancel($job,$owner);
    return $result;
};
$changed = $trigger('performance_change',['metric'=>'attributed_paid_orders']);
campaignCheck(($changed['type'] ?? null)==='unexpected_change' && $changed['metric']==='attributed_paid_orders',
    'significant performance changes use compatible local KPI comparisons and configured samples');
AppSettings::set(MetaAdsSettings::KEY_DATASET_ID,'123456789');
$queue = $pdo->prepare("INSERT INTO meta_capi_events(event_id,order_id,order_number,payload_json,status,tracking_mode,tracking_environment,dataset_id,created_at)
    VALUES (?,?,?,JSON_OBJECT(),?,'production','production','123456789',?)");
$queue->execute(['vtpo_current',981,'CAM-981','failed',$day.' 12:00:00']);
$queue->execute(['vtpo_prior',986,'CAM-986','sent',$prior.' 12:00:00']);
campaignCheck(($trigger('tracking_deterioration',[])['type'] ?? null)==='discrepancy',
    'tracking deterioration compares terminal CAPI acceptance on the same configured dataset');

$complete = static function (int $id) use ($pdo): void {
    $pdo->prepare("INSERT INTO order_items(id,order_id,variant_id,product_name,variant_name,quantity,unit_price,line_total)
        SELECT id,id,981,'Fixture salad','Single',1,subtotal,subtotal FROM orders WHERE id=?")->execute([$id]);
    $pdo->prepare("INSERT INTO order_item_cost_snapshots(order_id,order_item_id,product_id,variant_id,quantity,cost_status,
        raw_material_cost_per_pack,processing_cost_per_pack,packaging_cost_per_pack,prep_cost_per_pack,other_cost_per_pack,
        total_cost_per_pack,total_cost,calculated_at) VALUES (?,?,981,981,1,'available',40,5,3,2,0,50,50,UTC_TIMESTAMP())")->execute([$id,$id]);
    $pdo->prepare("INSERT INTO marketing_order_expense_evidence(order_id,expense_kind,amount_inr,source_reference,recorded_at_utc)
        VALUES (?,'delivery',20,'fixture-coverage',UTC_TIMESTAMP()),(?,'gateway',5,'fixture-coverage',UTC_TIMESTAMP())")->execute([$id,$id]);
};
$complete(986);
campaignCheck(($trigger('financial_deterioration',[])['type'] ?? null)==='profitability',
    'financial completeness deterioration uses Phase 5 covered versus expected observations');
$complete(983);
$pdo->prepare("UPDATE meta_marketing_insights SET metrics=JSON_SET(metrics,'$.spend','2400') WHERE report_date=? AND reporting_level='account'")->execute([$day]);
campaignCheck(($trigger('negative_contribution',[])['type'] ?? null)==='negative_contribution',
    'negative contribution automation requires compatible known costs and a configured loss threshold');
$weekday = (int) $now->format('N');
campaignCheck(($trigger('evening_review',['local_time'=>'00:00'])['type'] ?? null)==='period_comparison' &&
    ($trigger('weekly_review',['local_time'=>'00:00','weekday'=>$weekday])['type'] ?? null)==='expert_review',
    'evening and weekly schedules select distinct investigations in configured local time');
echo "PASS $checks Phase 7 checks\n";
