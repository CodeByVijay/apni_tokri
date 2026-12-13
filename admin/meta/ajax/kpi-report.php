<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/kpi/reports.php';
AdminDemoPerms::denyIfCannot('meta');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    Ajax::error('Method not allowed.', 405, 'method_not_allowed');
}
try {
    Ajax::success(MarketingKpis::report($_GET) + ['generated_at_utc' => gmdate('c')]);
} catch (InvalidArgumentException $e) {
    Ajax::error($e->getMessage(), 422, 'invalid_filter');
} catch (DomainException $e) {
    Ajax::error($e->getMessage(), 503, 'schema_unavailable');
} catch (Throwable $e) {
    error_log('Marketing KPI report query could not be completed.');
    Ajax::error('Marketing KPIs could not be loaded.', 503, 'report_unavailable');
}
