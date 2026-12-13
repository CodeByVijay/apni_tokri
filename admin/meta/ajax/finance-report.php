<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/finance/reports.php';
AdminDemoPerms::denyIfCannot('meta');
AdminDemoPerms::denyIfCannot('reports');

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        if (($_GET['report'] ?? null) === 'partner_acquisition') {
            AdminDemoPerms::denyIfCannot('partners_applications');
            AdminDemoPerms::denyIfCannot('partners_orders');
            require_once APNI_TOKRI_ROOT . '/includes/meta/finance/partner-acquisition.php';
            Ajax::success(MarketingPartnerAcquisition::report($_GET,AdminDemoPerms::can('partners_commissions')));
        }
        Ajax::success(MarketingFinanceReports::report($_GET) + ['generated_at_utc'=>gmdate('c')]);
    }
    if ($method !== 'POST' || ($_GET['report'] ?? null) !== 'simulate') {
        Ajax::error('Method not allowed.',405,'method_not_allowed');
    }
    Csrf::requireValid();
    $raw = file_get_contents('php://input',false,null,0,65537);
    if (!is_string($raw) || strlen($raw)>65536) {
        Ajax::error('Simulation input exceeds the request limit.',413,'input_too_large');
    }
    $input = json_decode($raw,true,12,JSON_THROW_ON_ERROR);
    if (!is_array($input['scenarios'] ?? null)) {
        throw new InvalidArgumentException('Provide a scenarios object.');
    }
    Ajax::success(MarketingFinanceCalculations::simulate($input['scenarios']));
} catch (InvalidArgumentException | JsonException $e) {
    Ajax::error($e instanceof JsonException ? 'Invalid JSON input.' : $e->getMessage(),422,'invalid_filter');
} catch (DomainException $e) {
    Ajax::error($e->getMessage(),503,'schema_unavailable');
} catch (Throwable $e) {
    error_log('Marketing financial reporting query failed.');
    Ajax::error('The financial report could not be loaded.',503,'report_unavailable');
}
