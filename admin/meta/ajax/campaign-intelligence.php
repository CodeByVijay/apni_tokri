<?php

declare(strict_types=1);

require_once dirname(__DIR__,2) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/ai/load.php';

AdminDemoPerms::denyIfCannot('meta');
AdminDemoPerms::denyIfCannot('reports');
$owner = AdminAuth::id();
if ($owner === null) {
    Ajax::error('Authentication required.',401,'unauthenticated');
}

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method,['GET','POST'],true)) {
        Ajax::error('Method not allowed.',405,'method_not_allowed');
    }
    if ($method === 'POST') {
        Csrf::requireValid();
    }
    if (!MarketingAiStore::ready() || !MetaMarketingSettings::ready()) {
        Ajax::error('The marketing reporting and AI tables are unavailable.',503,'schema_unavailable');
    }
    if ($method === 'GET') {
        $report = $_GET['report'] ?? 'workflows';
        if ($report === 'configuration') {
            AdminDemoPerms::denyIfCannot('settings');
            Ajax::success(['decisions'=>MarketingCampaignIntelligence::policy(),'triggers'=>MarketingCampaignTriggers::configuration()]);
        }
        if ($report === 'workflows') {
            Ajax::success(['workflows'=>MarketingCampaignIntelligence::catalogue(),'recommendation_types'=>MarketingCampaignIntelligence::ACTIONS]);
        }
        if ($report === 'trigger_history') {
            Ajax::success(MarketingCampaignTriggers::history($_GET,$owner,MarketingAiStore::int($_GET['page'] ?? 1,1,100)));
        }
        throw new InvalidArgumentException('Choose a supported campaign intelligence report.');
    }
    $raw = file_get_contents('php://input',false,null,0,65537);
    if (!is_string($raw) || strlen($raw)>65536) {
        Ajax::error('Campaign investigation request exceeds the input limit.',413,'input_too_large');
    }
    $input = MarketingAiStore::object(json_decode($raw,true,24,JSON_THROW_ON_ERROR));
    $action = $input['action'] ?? null;
    $data = MarketingAiStore::object($input['data'] ?? []);
    if (in_array($action,['save_trigger','save_decision_policy'],true)) {
        AdminDemoPerms::denyIfCannot('settings');
    }
    $response = match ($action) {
        'investigate'=>['job_id'=>MarketingCampaignIntelligence::queue($data,$owner)],
        'save_trigger'=>['trigger'=>MarketingCampaignTriggers::save($data,$owner)],
        'save_decision_policy'=>['decisions'=>MarketingCampaignIntelligence::savePolicy($data,$owner)],
        default=>throw new InvalidArgumentException('Choose a supported campaign investigation action.'),
    };
    Ajax::success($response,'',isset($response['job_id']) ? 202 : 200);
} catch (InvalidArgumentException | JsonException $error) {
    Ajax::error($error instanceof JsonException ? 'Invalid JSON request.' : $error->getMessage(),422,'invalid_input');
} catch (MarketingAiFailure $error) {
    Ajax::error($error->getMessage(),$error->reason === 'permission_denied' ? 403 : 409,$error->reason);
} catch (DomainException $error) {
    Ajax::error($error->getMessage(),409,'operation_unavailable');
} catch (Throwable) {
    error_log('Campaign investigation operation failed.');
    Ajax::error('The campaign investigation could not be completed.',503,'operation_failed');
}
