<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/_init.php';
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
    if (!MarketingAiStore::ready()) {
        Ajax::error('Apply the Phase 6 marketing AI migration.',503,'schema_unavailable');
    }
    if ($method === 'GET') {
        $report = $_GET['report'] ?? 'jobs';
        $page = MarketingAiStore::int($_GET['page'] ?? 1,1,100);
        if (in_array($report,['configuration','usage'],true)) {
            AdminDemoPerms::denyIfCannot('settings');
        }
        $conversation = isset($_GET['conversation_id']) ? MarketingAiStore::id($_GET['conversation_id']) : null;
        $data = match ($report) {
            'configuration'=>MarketingAiStore::inventory(),
            'workspace'=>MarketingAiWorkspace::overview($_GET,$owner),
            'recommendations'=>MarketingAiReviews::listing($_GET,$owner,$page),
            'tools'=>['tools'=>MarketingAiTools::specifications(MarketingAiStore::perms($owner),[])],
            'jobs'=>['rows'=>MarketingAiJobs::list($owner,$page,$conversation),'page'=>$page,'page_size'=>25],
            'job'=>MarketingAiJobs::detail(MarketingAiStore::id($_GET['id'] ?? null),$owner),
            'conversations'=>['rows'=>MarketingAiJobs::conversations($owner,$page),'page'=>$page,'page_size'=>25],
            'conversation'=>['conversation'=>MarketingAiJobs::conversation(MarketingAiStore::id($_GET['id'] ?? null),$owner),
                'messages'=>MarketingAiJobs::list($owner,$page,(int) $_GET['id']),'page'=>$page,'page_size'=>25],
            'usage'=>MarketingAiWorkspace::usage($_GET,$owner,$page),
            default=>throw new InvalidArgumentException('Choose a supported AI report.'),
        };
        Ajax::success($data);
    }
    $raw = file_get_contents('php://input',false,null,0,65537);
    if (!is_string($raw) || strlen($raw) > 65536) {
        Ajax::error('AI request exceeds the input limit.',413,'input_too_large');
    }
    $input = MarketingAiStore::object(json_decode($raw,true,24,JSON_THROW_ON_ERROR));
    $action = $input['action'] ?? null;
    if (in_array($action,['save_provider','save_model','remove_provider','remove_model','remove_key','save_settings','verify','discover'],true)) {
        AdminDemoPerms::denyIfCannot('settings');
    }
    $payload = MarketingAiStore::object($input['data'] ?? []);
    $response = match ($action) {
        'save_provider'=>['id'=>MarketingAiStore::saveProvider($payload,$owner)],
        'save_model'=>['id'=>MarketingAiStore::saveModel($payload,$owner)],
        'save_settings'=>['setting'=>MarketingAiStore::saveSettings((string) ($payload['kind'] ?? ''),$payload,$owner)],
        'remove_provider','remove_model','remove_key'=>(static function () use ($action,$payload,$owner): array {
            MarketingAiStore::remove(substr($action,7),MarketingAiStore::id($payload['id'] ?? null),$owner);
            return [];
        })(),
        'create_conversation'=>['id'=>MarketingAiJobs::createConversation(MarketingAiStore::text($payload['title'] ?? '',160,true),$owner)],
        'set_recommendation_status'=>MarketingAiReviews::transition($payload,$owner),
        'cancel'=>(static function () use ($payload,$owner): array {
            MarketingAiJobs::cancel(MarketingAiStore::id($payload['id'] ?? null),$owner);
            return [];
        })(),
        'analyse','verify','discover'=>['job_id'=>MarketingAiJobs::queue($action === 'analyse' ? 'analysis' : $action,$payload,$owner)],
        default=>throw new InvalidArgumentException('Choose a supported AI action.'),
    };
    Ajax::success($response,'',in_array($action,['analyse','verify','discover'],true) ? 202 : 200);
} catch (InvalidArgumentException | JsonException $e) {
    Ajax::error($e instanceof JsonException ? 'Invalid JSON request.' : $e->getMessage(),422,'invalid_input');
} catch (DomainException $e) {
    Ajax::error($e->getMessage(),409,'operation_unavailable');
} catch (MarketingAiFailure $e) {
    Ajax::error($e->getMessage(),$e->reason === 'permission_denied' ? 403 : 409,$e->reason);
} catch (Throwable) {
    error_log('Marketing AI admin operation failed.');
    Ajax::error('The AI operation could not be completed.',503,'operation_failed');
}
