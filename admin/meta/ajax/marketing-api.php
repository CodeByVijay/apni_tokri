<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/marketing/load.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/marketing/reports.php';
AdminDemoPerms::denyIfCannot('meta');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$returnToSettings = $method === 'POST' && ($_POST['return_to'] ?? null) === 'settings';
$respond = static function (int $status, string $code, string $message, array $data = []) use ($returnToSettings): void {
    if ($returnToSettings) {
        admin_flash_set($message, $status < 400 ? 'success' : 'error');
        header('Location: ' . url_base() . '/admin/meta/marketing-settings.php', true, 303);
        exit;
    }
    if ($status >= 400) {
        Ajax::error($message, $status, $code);
    }
    Ajax::success($data, $message, $status);
};

if (!in_array($method, ['GET','POST'], true)) {
    $respond(405, 'method_not_allowed', 'Method not allowed.');
}
if ($method === 'POST') {
    Csrf::requireValid();
}
if (!MetaMarketingSettings::ready()) {
    $respond(503, 'schema_unavailable', 'Apply the Marketing API synchronization migration.');
}

try {
    if ($method === 'POST') {
        $action = $_POST['action'] ?? '';
        if ($action === 'save') {
            MetaMarketingSettings::save($_POST);
            $respond(200, 'saved', 'Marketing API configuration saved.');
        } elseif ($action === 'remove_token') {
            MetaMarketingSettings::removeToken();
            $respond(200, 'removed', 'Marketing API token removed. History remains available.');
        } elseif (in_array($action, ['verify','sync'], true)) {
            MetaMarketingSettings::queue($action);
            $respond(202, 'queued', 'Request queued for the Marketing API worker.', ['status' => 'queued']);
        } else {
            throw new InvalidArgumentException('Unknown Marketing API action.');
        }
    }

    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
    $size = filter_var($_GET['page_size'] ?? 25, FILTER_VALIDATE_INT);
    if ($page === false || $size === false) {
        throw new InvalidArgumentException('Invalid report pagination.');
    }
    $account = $_GET['account_id'] ?? null;
    $data = match ($_GET['report'] ?? 'connections') {
        'connections' => MetaMarketingReports::connections(),
        'diagnostics' => MetaMarketingReports::diagnostics($account),
        'series' => MetaMarketingReports::series($account),
        'entities' => MetaMarketingReports::entities($_GET, $page, $size),
        'insights' => MetaMarketingReports::insights($_GET, $page, $size),
        'attribution' => MetaMarketingReports::attribution($_GET, $page, $size),
        default => throw new InvalidArgumentException('Unknown Marketing API report.'),
    };
    $respond(200, 'ok', '', $data + ['generated_at_utc' => gmdate('c')]);
} catch (InvalidArgumentException $e) {
    $respond(422, 'invalid_input', $e->getMessage());
} catch (DomainException $e) {
    $respond(409, 'operation_unavailable', $e->getMessage());
} catch (Throwable $e) {
    error_log('Meta Marketing admin request could not complete.');
    $respond(503, 'operation_failed', 'Marketing API data could not be accessed.');
}
