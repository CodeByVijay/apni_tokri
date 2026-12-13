<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/ai/load.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/finance/partner-acquisition.php';
require_once __DIR__ . '/lib/test_script_safety.php';
TestScriptSafety::assertDisposableDatabaseOrAbort();

$checks = 0;
function readinessCheck(bool $passed,string $description): void
{
    if (!$passed) {
        throw new RuntimeException('FAIL ' . $description);
    }
    $GLOBALS['checks']++;
    echo "PASS $description\n";
}
function readinessThrows(callable $operation,string $class,?string $reason=null): bool
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $class && ($reason === null || $error->reason === $reason)) {
            return true;
        }
        throw $error;
    }
    return false;
}

$pdo = Database::pdo();
$pdo->exec("INSERT INTO admin_users(id,email,name,password_hash) VALUES
    (611,'ui08-owner@example.test','Owner','fixture'),(612,'ui08-other@example.test','Other','fixture'),
    (613,'ui08-analyst@example.test','Analyst','fixture'),(614,'ui08-unauthorized@example.test','No access','fixture')");
$pdo->exec("INSERT INTO admin_roles(id,slug,name) VALUES (71,'ui08_test_analyst','UI-08 analyst');
    INSERT INTO admin_role_permissions(role_id,permission_id)
    SELECT 71,id FROM admin_permissions WHERE slug IN ('meta.manage','reports.view');
    INSERT INTO admin_user_roles(user_id,role_id) VALUES (611,1),(612,1),(613,71)");
$owner = 611;
$day = ['from'=>'2026-06-10','to'=>'2026-06-10'];
$period = ['from'=>'2026-06-10','to'=>'2026-06-11'];
$pdo->exec("INSERT INTO marketing_ai_conversations (id,owner_id,title,created_at) VALUES
    (601,611,'Workspace conversation','2026-06-10 00:00:00'),
    (602,612,'Other conversation','2026-06-10 01:00:00'),
    (603,611,'Prior conversation','2026-06-09 17:00:00')");
$investigation = ['type'=>'entity_review','trigger'=>'morning_review','trigger_source_reference'=>'2026-06-10',
    'scope'=>['account_id'=>'11001','level'=>'campaign','entity_ids'=>['21001']]];
$insert = $pdo->prepare("INSERT INTO marketing_ai_jobs (id,owner_id,conversation_id,feature,kind,payload,
    result,status,stage,available_at,created_at,started_at,finished_at,error_code)
    VALUES (?,?,?,'campaign','analysis',?,?,?,?,?,?,?,?,?)");
$result = MarketingAiStore::json(['executive_summary'=>'Fixture',
    'recommended_actions'=>[['action'=>'Wait for reviewed evidence.'],['action'=>'Test an approved creative.']]]);
$insert->execute([601,611,601,MarketingAiStore::json(['investigation'=>$investigation]),$result,'completed','completed',
    '2026-06-09 18:30:00','2026-06-09 18:30:00','2026-06-09 18:31:00','2026-06-10 04:00:00',null]);
$insert->execute([602,612,602,'{}',$result,'completed','completed',
    '2026-06-10 04:00:00','2026-06-10 04:00:00','2026-06-10 04:01:00','2026-06-10 05:00:00',null]);
$insert->execute([603,611,601,MarketingAiStore::json(['investigation'=>array_replace($investigation,['trigger'=>'meta_sync'])]),null,'failed','failed',
    '2026-06-10 06:00:00','2026-06-10 06:00:00','2026-06-10 06:01:00','2026-06-10 06:02:00','provider_unavailable']);
$insert->execute([604,611,603,'{}',null,'cancelled','cancelled',
    '2026-06-09 18:29:59','2026-06-09 18:29:59',null,'2026-06-09 18:29:59',null]);

$owned = MarketingAiWorkspace::overview($day,$owner);
$all = MarketingAiWorkspace::overview($day+['scope'=>'workspace'],$owner);
readinessCheck($owned['jobs']['total']===2 && $owned['jobs']['by_status']['failed']===1 &&
    $all['jobs']['total']===3 && $all['conversations']['total']===2 &&
    $owned['recommendations']['by_status']['pending_review']===2 && $all['recommendations']['total']===4,
    'workspace totals honor owner and named workspace scopes and include exact local-date boundary');
readinessCheck(readinessThrows(fn()=>MarketingAiWorkspace::overview($day+['scope'=>'workspace'],613),MarketingAiFailure::class,'permission_denied') &&
    MarketingAiWorkspace::overview($day,613)['usage']['state']==='restricted' &&
    readinessThrows(fn()=>MarketingAiWorkspace::overview($day,614),MarketingAiFailure::class,'permission_denied'),
    'workspace permissions preserve global privacy and expose restricted usage');

$pdo->exec("INSERT INTO marketing_ai_usage(job_id,provider_id,model_id,feature,expert,retry_no,created_at,reserved_tokens,status,
    input_tokens,output_tokens,estimated_cost,cost_currency) VALUES
    (601,91,81,'campaign','finance',0,'2026-06-10 03:00:00',180,'success',100,40,0.12,'USD'),
    (601,91,81,'campaign','finance',1,'2026-06-10 04:00:00',50,'success',0,0,0,'USD'),
    (602,92,82,'campaign','final',0,'2026-06-10 05:00:00',70,'success',40,10,5,'INR'),
    (603,91,81,'campaign','finance',0,'2026-06-10 06:01:00',77,'provider_unavailable',NULL,NULL,NULL,NULL),
    (604,91,81,'campaign','finance',0,'2026-06-09 18:29:59',77,'success',76,1,0.11,'USD')");
$ledger = MarketingAiWorkspace::usage($day+['summary'=>'1','group_by'=>'provider'],$owner,1);
$usd = array_column($ledger['summary']['cost_by_currency'],null,'currency')['USD'];
readinessCheck(count($ledger['rows'])===4 && $ledger['summary']['requests']===4 && $ledger['summary']['total_reported_tokens']===190 &&
    $ledger['summary']['complete_token_reports']===3 && $ledger['summary']['failed_requests']===1 &&
    (float) $usd['estimated_cost']===0.12 && count($ledger['summary']['cost_by_currency'])===2 &&
    count($ledger['summary']['groups'])===2,'filtered usage totals preserve observation coverage and separate currencies');
$onlyMissing = MarketingAiWorkspace::usage($day+['job_id'=>603,'summary'=>'1'],$owner,1);
$onlyZero = MarketingAiWorkspace::usage($day+['job_id'=>601,'summary'=>'1'],$owner,1);
readinessCheck($onlyMissing['summary']['input_tokens']===null && $onlyMissing['summary']['total_reported_tokens']===null &&
    $onlyMissing['summary']['cost_by_currency']===[] && $onlyZero['rows'][0]['input_tokens']===0
    && MarketingAiWorkspace::usage($day+['conversation_id'=>601,'summary'=>'1'],$owner,1)['summary']['requests']===3,
    'usage distinguishes missing from zero and scopes conversation ledger by owner');
readinessCheck(readinessThrows(fn()=>MarketingAiWorkspace::usage(['conversation_id'=>602],$owner,1),DomainException::class) &&
    count(MarketingAiWorkspace::usage([],$owner,1)['rows'])===5,
    'legacy usage still reads the undated ledger and protects foreign conversations');

$request = ['job_id'=>601,'action_index'=>0,'status'=>'accepted','expected_status'=>'pending_review','reason'=>'Reviewed fixture'];
$first = MarketingAiReviews::transition($request,$owner);
$repeat = MarketingAiReviews::transition($request,$owner);
readinessCheck($first==$repeat && count($first['review']['history'])===1 &&
    $first['review']['history'][0]['admin_id']===$owner,'recommendation acceptance is idempotent and captures acting user');
readinessCheck(readinessThrows(fn()=>MarketingAiReviews::transition($request,612),DomainException::class)
    && readinessThrows(fn()=>MarketingAiReviews::transition(array_replace($request,['status'=>'completed']),$owner),DomainException::class),
    'recommendation review rejects a foreign owner and stale expected status');
$complete = MarketingAiReviews::transition(array_replace($request,['status'=>'completed','expected_status'=>'accepted']),$owner);
$rejected = MarketingAiReviews::transition(array_replace($request,['action_index'=>1,'status'=>'rejected']),$owner);
$list = MarketingAiReviews::listing($day+['status'=>'completed'],$owner,1);
$logCount = (int) $pdo->query("SELECT COUNT(*) FROM admin_audit_logs WHERE action='marketing_ai.recommendation_reviewed'")->fetchColumn();
readinessCheck(count($complete['review']['history'])===2 && $rejected['review']['status']==='rejected' &&
    $list['total']===1 && $list['rows'][0]['review']['status']==='completed' && $logCount===3 &&
    MarketingAiJobs::detail(601,$owner)['result']['recommended_actions'][0]['action']==='Wait for reviewed evidence.',
    'review lists and audit logs reflect workflow without modifying recommendation evidence');
readinessCheck(MarketingAiWorkspace::overview($day,$owner)['recommendations']['by_status']['pending_review']===0 &&
    MarketingAiWorkspace::overview($day+['scope'=>'workspace'],$owner)['recommendations']['by_status']['pending_review']===2 &&
    readinessThrows(fn()=>MarketingAiReviews::transition(array_replace($request,['expected_status'=>'completed','status'=>'rejected']),$owner),
        DomainException::class),'terminal recommendations remain final and totals follow the stored states');

$history = MarketingCampaignTriggers::history($day+['account_id'=>'11001'],$owner,1);
$failed = MarketingCampaignTriggers::history($day+['trigger'=>'meta_sync','status'=>'failed'],$owner,1);
readinessCheck($history['total']===2 && $history['rows'][0]['status']==='failed' && $history['rows'][0]['started_at']!==null &&
    $failed['rows'][0]['job_id']===603 && $failed['rows'][0]['error_code']==='provider_unavailable'
    && $history['rows'][1]['source_reference']==='2026-06-10','history includes actual jobs, prior errors, timestamps and source references');
$pdo->exec("INSERT INTO meta_marketing_accounts(account_id,currency,timezone_name) VALUES ('11001','INR','Asia/Kolkata')");
MarketingAiStore::saveSettings('global',['enabled'=>true],$owner);
MarketingAiStore::saveSettings('feature',['feature'=>'campaign','enabled'=>true],$owner);
MarketingCampaignTriggers::save(['trigger'=>'morning_review','enabled'=>true,'account_id'=>'11001','local_time'=>'00:00'],$owner);
$today = ['period'=>'today'];
readinessCheck(MarketingCampaignTriggers::history($today,$owner,1)['total']===0,'configuration alone creates no execution history');
$runId = MarketingCampaignTriggers::poll();
$runs = MarketingCampaignTriggers::history($today+['trigger'=>'morning_review'],$owner,1);
readinessCheck($runId!==null && $runs['total']===1 && $runs['rows'][0]['job_id']===$runId &&
    $runs['rows'][0]['status']==='queued' && $runs['rows'][0]['finished_at']===null &&
    MarketingCampaignTriggers::history($today,612,1)['total']===0,
    'real scheduler history distinguishes a queued job from execution and respects owner scope');
MarketingAiJobs::cancel($runId,$owner);
MarketingCampaignTriggers::save(['trigger'=>'morning_review','enabled'=>false],$owner);
MarketingAiStore::saveSettings('global',['enabled'=>true,'max_pending_jobs_per_admin'=>1],$owner);
MarketingAiJobs::queue('analysis',['feature'=>'campaign','question'=>'Separate pending job'],$owner);
MarketingCampaignTriggers::save(['trigger'=>'evening_review','enabled'=>true,'account_id'=>'11001','local_time'=>'00:00'],$owner);
MarketingCampaignTriggers::poll();
MarketingCampaignTriggers::poll();
$attempt = MarketingCampaignTriggers::history($today+['trigger'=>'evening_review','scope'=>'workspace'],$owner,1);
readinessCheck($attempt['total']===1 && $attempt['rows'][0]['job_id']===null && $attempt['rows'][0]['audit_id']!==null &&
    $attempt['rows'][0]['status']==='failed' && $attempt['rows'][0]['error_code']==='trigger_queue_unavailable' &&
    readinessThrows(fn()=>MarketingCampaignTriggers::history($today+['scope'=>'workspace'],613,1),MarketingAiFailure::class,'permission_denied'),
    'pre-queue failure is audited once per poll and cannot be represented as a completed run');

$clock = new DateTimeImmutable('2026-07-16 00:00:00 UTC');
$missing = MarketingPartnerAcquisition::report($day,true,$clock);
readinessCheck($missing['funnel']['registrations']['value']===null &&
    $missing['generated_orders']['metrics']['verified_paid_orders']['value']===null,
    'uninstalled Partner schema reports unavailable rather than zero');
$pdo->exec("CREATE TABLE partner_creators (id BIGINT UNSIGNED PRIMARY KEY,created_at DATETIME NOT NULL,
        status VARCHAR(16) NOT NULL, approved_at DATETIME NULL);
    CREATE TABLE partner_order_attributions (order_id BIGINT UNSIGNED PRIMARY KEY,creator_id BIGINT UNSIGNED NOT NULL,
        KEY (creator_id));
    CREATE TABLE partner_commissions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,order_id BIGINT UNIQUE,
        commission_paise BIGINT NOT NULL,reversed_paise BIGINT NOT NULL,status VARCHAR(24) NOT NULL,review_required TINYINT NOT NULL);
    CREATE TABLE partner_commission_overrides (creator_id BIGINT UNSIGNED PRIMARY KEY);
    CREATE TABLE partner_commission_ledger (id BIGINT UNSIGNED PRIMARY KEY)");
PartnerCommissionService::clearCache();
$zero = MarketingPartnerAcquisition::report($day,true,$clock);
readinessCheck($zero['funnel']['registrations']['state']==='actual_zero' &&
    $zero['generated_orders']['metrics']['verified_paid_orders']['state']==='actual_zero' &&
    $zero['funnel']['registration_to_activation_rate']['value']===null,
    'installed sources show actual zero and preserve undefined zero-denominator rates');

$pdo->exec("INSERT INTO partner_creators VALUES
    (71,'2026-06-09 18:30:00','active','2026-06-10 01:00:00'),
    (72,'2026-06-10 04:00:00','suspended','2026-06-11 01:00:00'),
    (73,'2026-06-10 05:00:00','pending',NULL),
    (74,'2026-06-10 06:00:00','active',NULL),
    (75,'2026-06-09 18:29:59','active','2026-06-09 18:29:59')");
$pdo->exec("INSERT INTO customers(id,mobile,name) VALUES (971,'9999990971','Fixture buyer');
    INSERT INTO products(id,name,slug,status) VALUES (971,'Fixture product','ui08-fixture-product','published');
    INSERT INTO product_variants(id,product_id,name,price,stock_qty) VALUES (971,971,'Unit',150,12)");
function readinessCredit(PDO $pdo,int $id,?int $partner,string $at,int $amount,int $refund,string $mode,bool $costed): void
{
    $pdo->prepare("INSERT INTO orders(id,order_number,customer_id,order_source,status,subtotal,grand_total,payment_status)
        VALUES (?, ?,971,'storefront','confirmed',?,?,'paid')")->execute([$id,'UI08-'.$id,$amount,$amount]);
    $pdo->prepare("INSERT INTO payments(id,order_id,gateway,gateway_payment_id,currency,amount,status,captured_at,amount_refunded_inr,metadata_json)
        VALUES (?,?,'cashfree',?,'INR',?,?,?,?,JSON_OBJECT('payment_environment',?))")
        ->execute([$id,$id,'fixture-ui08-'.$id,$amount,$refund>0 ? 'partially_refunded' : 'captured',$at,$refund,$mode]);
    if ($partner !== null) {
        $pdo->prepare('INSERT INTO partner_order_attributions VALUES (?,?)')->execute([$id,$partner]);
    }
    if ($costed) {
        $pdo->prepare("INSERT INTO order_items(id,order_id,variant_id,product_name,variant_name,quantity,unit_price,line_total) VALUES
            (?,?,971,'Fixture product','Unit',1,?,?)")->execute([$id,$id,$amount,$amount]);
        $pdo->prepare("INSERT INTO order_item_cost_snapshots(order_id,order_item_id,product_id,variant_id,quantity,cost_status,
            total_cost_per_pack,total_cost,calculated_at) VALUES (?,?,971,971,1,'available',55,55,UTC_TIMESTAMP())")->execute([$id,$id]);
        $pdo->prepare("INSERT INTO marketing_order_expense_evidence(order_id,expense_kind,amount_inr,source_reference,recorded_at_utc)
            VALUES (?,'delivery',10,'fixture',UTC_TIMESTAMP()),(?,'gateway',5,'fixture',UTC_TIMESTAMP())")->execute([$id,$id]);
        $pdo->prepare("INSERT INTO partner_commissions(order_id,commission_paise,reversed_paise,status,review_required)
            VALUES (?,1500,500,'available',0)")->execute([$id]);
    }
}
readinessCredit($pdo,971,71,'2026-06-10 11:00:00',150,20,'production',true);
readinessCredit($pdo,972,71,'2026-06-10 15:00:00',150,0,'production',true);
readinessCredit($pdo,973,72,'2026-06-11 11:00:00',100,0,'production',false);
readinessCredit($pdo,974,73,'2026-06-10 10:00:00',100,0,'sandbox',false);
readinessCredit($pdo,975,null,'2026-06-10 10:00:00',300,0,'production',false);
readinessCredit($pdo,976,74,'2026-06-12 10:00:00',300,0,'production',false);
$pdo->exec("INSERT INTO payments(order_id,gateway,gateway_payment_id,currency,amount,status,captured_at,metadata_json)
    VALUES (971,'razorpay','fixture-ui08-duplicate','INR',150,'captured','2026-06-10 11:10:00',JSON_OBJECT('payment_environment','production'))");
$report = MarketingPartnerAcquisition::report($day,true,$clock);
$funnel = $report['funnel'];
$metrics = $report['generated_orders']['metrics'];
readinessCheck($funnel['registrations']['value']===4.0 && $funnel['approvals']['value']===2.0 && $funnel['activations']['value']===2.0 &&
    $funnel['currently_active']['value']===2.0 && $funnel['unknown_activation_count']===1 &&
    $funnel['first_credited_order']['value']===2.0 && $funnel['first_credited_order']['state']==='partial_data',
    'registration cohort follows approval and first credited order across date boundaries without double counting');
readinessCheck($metrics['verified_paid_orders']['value']===2.0 && $metrics['gross_captured_revenue']['value']===300.0 &&
    $metrics['confirmed_refunds']['value']===20.0 && $metrics['net_revenue']['value']===280.0 &&
    $metrics['partner_commissions']['value']===20.0 && $metrics['contribution_before_ads']['value']===120.0,
    'Partner order economics reuse verified captures, refunds, historical costs and commission reversals');
$wide = MarketingPartnerAcquisition::report($period,true,$clock);
$limited = MarketingPartnerAcquisition::report($day,false,$clock);
readinessCheck($wide['generated_orders']['metrics']['verified_paid_orders']['value']===3.0 &&
    $wide['generated_orders']['metrics']['contribution_before_ads']['value']===null &&
    $limited['generated_orders']['metrics']['net_revenue']['value']===280.0 &&
    $limited['generated_orders']['metrics']['contribution_before_ads']['state']==='restricted' &&
    $report['recruitment_attribution']['cost_per_registration']['value']===null,
    'Partner contribution respects missing costs and commission permissions without inventing recruitment spend');
$customer = MarketingKpis::report($day,$clock);
readinessCheck($customer['current']['metrics']['paid_orders']['value']===3.0 &&
    $report['objective']==='partner_acquisition' && $report['recruitment_attribution']['registration_started']['value']===null,
    'Partner recruitment milestones remain separate from verified customer purchases and CAC');

echo "PASS $checks UI-08 backend checks\n";
