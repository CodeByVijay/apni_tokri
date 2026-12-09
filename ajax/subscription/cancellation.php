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
$reason = isset($_POST['reason']) && is_string($_POST['reason']) ? trim($_POST['reason']) : '';
$action = isset($_POST['action']) && is_string($_POST['action']) ? trim($_POST['action']) : 'request';

if ($subNumber === '') {
    Ajax::error('Invalid subscription.');
}

if ($action === 'estimate') {
    $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subNumber, $customerId);
    if ($sub === null) {
        Ajax::error('Subscription not found.', 404);
    }
    $snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
    $delivered = SubscriptionCreditScheduleService::deliveredCount($sub);
    $st = Database::pdo()->prepare(
        "SELECT id FROM subscription_payments WHERE customer_subscription_id = ? AND status = 'captured' ORDER BY id DESC LIMIT 1"
    );
    $st->execute([(int) $sub['id']]);
    $payId = (int) ($st->fetchColumn() ?: 0);
    $prior = SubscriptionTerminationRefundCalculator::priorRefundsOnSubscriptionPayment($payId);
    $estimate = SubscriptionTerminationRefundCalculator::estimate($sub, $snapshot, $delivered, $prior);
    Ajax::success(['estimate' => $estimate]);
}

$result = SubscriptionCancellationService::requestByCustomer($customerId, $subNumber, $reason);
if (!$result['ok']) {
    Ajax::error($result['message'] ?? 'Could not submit request.');
}
Ajax::success([
    'request_id' => $result['request_id'] ?? null,
    'estimate' => $result['estimate'] ?? null,
    'message' => 'Cancellation requested. An admin will review it before any refund.',
]);