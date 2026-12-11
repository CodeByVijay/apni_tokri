<?php

declare(strict_types=1);

/**
 * Local fixture for subscription payment page layout / simulate flows.
 * php8.3 scripts/seed-subscription-payment-layout-fixture.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (!CommerceGateway::useDatabase()) {
    fwrite(STDERR, "Database required.\n");
    exit(1);
}

AppSettings::set('sms.operation_mode', OtpSmsService::MODE_TEST);
AppSettings::set('sms.test.fixed_otp', '112233');

$pdo = Database::pdo();
$token = bin2hex(random_bytes(3));
$mobile = '98111' . str_pad((string) (hexdec(substr($token, 0, 4)) % 100000), 5, '0', STR_PAD_LEFT);
$subNumber = 'SUB-LAYFIX-' . strtoupper($token);
$publicBase = rtrim((string) (getenv('VT_HTTP_BASE') ?: 'http://localhost/veggie_tokri'), '/');

$pdo->prepare('DELETE FROM subscription_payments WHERE idempotency_key LIKE ?')->execute(['subpay_layfix_%']);
$pdo->prepare(
    'DELETE sp FROM subscription_payments sp
     INNER JOIN customer_subscriptions cs ON cs.id = sp.customer_subscription_id
     WHERE cs.subscription_number LIKE ?'
)->execute(['SUB-LAYFIX-%']);
$pdo->prepare('DELETE FROM customer_subscriptions WHERE subscription_number LIKE ?')->execute(['SUB-LAYFIX-%']);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);

$pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
    $mobile,
    'Layout Fixture Customer',
    'layout-fix-' . $token . '@example.invalid',
]);
$customerId = (int) $pdo->lastInsertId();

$plan = SubscriptionPlanRepository::findByTemplateKey('veg_7');
if ($plan === null) {
    $plan = $pdo->query('SELECT * FROM subscription_plans WHERE is_active = 1 ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
}
if ($plan === null || $plan === false) {
    fwrite(STDERR, "No subscription plan in DB.\n");
    exit(1);
}

$longName = 'Family greens & seasonal basket — premium weekly plan (' . $token . ')';
$snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, (float) $plan['price']);
$snapshot['name'] = $longName;
$snapshot['delivery_count'] = (int) ($snapshot['delivery_count'] ?? $plan['delivery_count'] ?? 7);
$snapshot['price_paid'] = (float) $plan['price'];

$pdo->prepare(
    'INSERT INTO customer_subscriptions
     (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status,
      deliveries_remaining, start_date, calendar_end_date)
     VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE(), CURDATE() + INTERVAL 14 DAY)'
)->execute([
    $subNumber,
    $customerId,
    (int) $plan['id'],
    json_encode($snapshot, JSON_UNESCAPED_UNICODE),
    (float) $plan['price'],
    'pending_payment',
    (int) $snapshot['delivery_count'],
]);

$out = [
    'base' => $publicBase,
    'mobile' => $mobile,
    'otp' => '112233',
    'subscription_number' => $subNumber,
    'payment_url' => $publicBase . '/subscription-payment?sub=' . rawurlencode($subNumber),
];
$pathOut = sys_get_temp_dir() . '/at-subscription-payment-layout-fixture.json';
file_put_contents($pathOut, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "Fixture written: {$pathOut}\n";
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";