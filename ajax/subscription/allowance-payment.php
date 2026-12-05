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

$dayId = isset($_POST['day_id']) ? (int) $_POST['day_id'] : 0;
if ($dayId <= 0) {
    Ajax::error('Invalid delivery day.');
}

$result = SubscriptionAllowancePaymentService::initiateForDay($dayId, $customerId);
if (!$result['ok']) {
    Ajax::error($result['error'] ?? 'Could not start payment.');
}
Ajax::success([
    'payment_id' => $result['payment_id'] ?? null,
    'checkout' => $result['checkout'] ?? null,
]);