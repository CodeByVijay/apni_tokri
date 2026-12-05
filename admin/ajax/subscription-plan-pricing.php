<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

if (!Permission::canModule('subscriptions')) {
    Ajax::error('Forbidden.', 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed.', 405);
}
if (!Install::isSchemaReady()) {
    Ajax::error('Database not available.', 503);
}

Csrf::requireValid();

$planId = isset($_POST['id']) && $_POST['id'] !== '' ? (int) $_POST['id'] : null;
$result = SubscriptionSmartPricingService::adminPreviewFromForm($_POST, $planId);
if (empty($result['ok'])) {
    Ajax::error('Could not calculate pricing.', 400);
}

Ajax::success(['summary' => $result['summary'] ?? []]);