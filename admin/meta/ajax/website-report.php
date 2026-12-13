<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/_init.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/website_reports.php';
AdminDemoPerms::denyIfCannot('meta');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    Ajax::error('Method not allowed.', 405);
}
if (!WebsiteAnalytics::ready()) {
    Ajax::error('Website measurement storage is unavailable.', 503, 'schema_unavailable');
}

try {
    $report = $_GET['report'] ?? 'funnel';
    $from = $_GET['from'] ?? '';
    $to = $_GET['to'] ?? '';
    if (!is_string($from) || !is_string($to)) {
        throw new InvalidArgumentException('Choose a date range.');
    }
    $range = WebsiteReports::range($from, $to);
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    $limit = filter_var($_GET['page_size'] ?? 25, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    if ($page === false || $limit === false) {
        throw new InvalidArgumentException('Invalid report pagination.');
    }
    $data = match ($report) {
        'funnel' => WebsiteReports::funnel($range) + ['previous' => WebsiteReports::funnel(
            WebsiteReports::range($range['previous_from'], $range['previous_to'])
        )],
        'orders' => WebsiteReports::paidOrders($range, $_GET, $page, $limit),
        'products' => WebsiteReports::products($range, $_GET, $page, $limit),
        'acquisition' => WebsiteReports::acquisition($range, $_GET),
        'delivery', 'checkout', 'payment' => WebsiteReports::diagnostics($range, $report),
        'landings' => WebsiteReports::landingPages($range, $page, $limit),
        default => throw new InvalidArgumentException('Unknown website report.'),
    };
    Ajax::success($data + [
        'range' => $range, 'generated_at_utc' => gmdate('c'), 'currency' => 'INR',
        'analytics_enabled' => WebsiteAnalyticsSettings::enabled('analytics_enabled'),
        'attribution_enabled' => WebsiteAnalyticsSettings::enabled('attribution_enabled'),
        'diagnostics_enabled' => WebsiteAnalyticsSettings::enabled('diagnostics_enabled'),
    ]);
} catch (InvalidArgumentException $e) {
    Ajax::error($e->getMessage(), 422, 'invalid_filter');
} catch (Throwable $e) {
    error_log('Website reporting query could not be completed.');
    Ajax::error('Website report could not be loaded.', 503, 'report_unavailable');
}
