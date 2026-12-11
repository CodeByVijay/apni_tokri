<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

Security::sendSecurityHeaders(Security::isHttps());

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed', 405);
}

Csrf::requireValid();

if (!CustomerService::isLoggedIn()) {
    Ajax::error('Please log in.', 401);
}

$customerId = CustomerAuth::id();
if ($customerId === null) {
    Ajax::error('Please log in.', 401);
}

$subNumber = isset($_POST['subscription_number']) && is_string($_POST['subscription_number'])
    ? trim($_POST['subscription_number']) : '';
if ($subNumber === '') {
    Ajax::error('Invalid subscription.');
}

$result = SubscriptionRenewalService::renewalCheckoutUrl($customerId, $subNumber);
if (!$result['ok']) {
    Ajax::error($result['message'] ?? 'Could not start renewal.');
}
Ajax::success(['redirect' => $result['url'] ?? url_base() . '/subscriptions']);