<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

if ($argc < 3) {
    echo json_encode(['ok' => false, 'message' => 'args']) . PHP_EOL;
    exit(1);
}

$subNumber = (string) $argv[1];
$idem = (string) $argv[2];
$token = substr(hash('sha256', $subNumber . $idem . getmypid() . microtime(true)), 0, 12);

$pdo = Database::pdo();
$priceStmt = $pdo->prepare('SELECT price_paid FROM customer_subscriptions WHERE subscription_number = ? LIMIT 1');
$priceStmt->execute([$subNumber]);
$price = (float) ($priceStmt->fetchColumn() ?: 0);

$result = SubscriptionActivationService::activateFromPayment(
    $subNumber,
    $price,
    'simulate',
    'sim_' . $token,
    'ord_' . $token,
    $idem,
    'evt_' . $token
);

echo json_encode($result, JSON_UNESCAPED_UNICODE) . PHP_EOL;
exit(!empty($result['ok']) ? 0 : 1);