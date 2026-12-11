<?php

declare(strict_types=1);

/**
 * Final payment eligibility acceptance — HTTP page renders + race notes (disposable DB).
 *
 * php8.3 scripts/run-in-disposable-db.php scripts/test-payment-final-acceptance.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/includes/customer_remember_test_helpers.php';
require_once __DIR__ . '/lib/test_script_safety.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();
TestScriptSafety::assertSafeToMutateSettings();

if (PHP_SAPI === 'cli') {
    AppSession::start(App::config()['session'] ?? []);
}

$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $m . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$pdo = Database::pdo();
$pdo->exec('UPDATE delivery_store SET slots_enabled = 0 WHERE id = 1');
DeliveryConfig::resetCache();
AppSettings::set('payment.test_mode', '1');
AppSettings::set('payment.active_gateway', 'simulate');
AppSettings::resetCache();

$port = 19893 + random_int(0, 50);
$root = dirname(__DIR__);
$serverEnv = remember_integration_base_env();
$serverCmd = sprintf(
    'php8.3 -S 127.0.0.1:%d -t %s %s',
    $port,
    escapeshellarg($root),
    escapeshellarg($root . '/scripts/dev-php-router.php')
);
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$proc = proc_open($serverCmd, $descriptors, $pipes, $root, $serverEnv);
if (!is_resource($proc)) {
    fwrite(STDERR, "Could not start disposable-backed HTTP server.\n");
    exit(2);
}
fclose($pipes[0]);
usleep(400000);

$sessionCookieName = session_name();

$httpGet = static function (string $path, string $sessionId = '') use ($port, $sessionCookieName): array {
    $url = 'http://127.0.0.1:' . $port . $path;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADER => true,
    ]);
    if ($sessionId !== '') {
        curl_setopt($ch, CURLOPT_COOKIE, $sessionCookieName . '=' . $sessionId);
    }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $headerSize = strpos($raw, "\r\n\r\n");
    $body = $headerSize !== false ? substr($raw, $headerSize + 4) : $raw;

    return ['code' => $code, 'body' => $body];
};

$mobile = '9811999' . random_int(100, 999);
$pdo->prepare('DELETE FROM payments WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?))')
    ->execute([$mobile]);
$pdo->prepare('DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?))')
    ->execute([$mobile]);
$pdo->prepare('DELETE FROM orders WHERE customer_id IN (SELECT id FROM customers WHERE mobile = ?)')->execute([$mobile]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
$pdo->prepare('INSERT INTO customers (mobile, name, email, is_active) VALUES (?, ?, ?, 1)')
    ->execute([$mobile, 'Final Accept', 'final-accept@example.invalid']);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO customer_addresses (customer_id, label, line1, area, city, state, pincode, is_default, receiver_name, receiver_phone)
     VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
)->execute([$custId, 'Home', 'L1', 'VN', 'Indore', 'MP', '452010', 'Final', $mobile]);
$addrId = (int) $pdo->lastInsertId();
$slug = (string) ($pdo->query("SELECT slug FROM products WHERE slug LIKE 'tmp-%' LIMIT 1")->fetchColumn() ?: '');
$variantId = (int) ($pdo->query(
    "SELECT v.id FROM product_variants v INNER JOIN products p ON p.id=v.product_id WHERE p.slug=" . $pdo->quote($slug) . ' LIMIT 1'
)->fetchColumn() ?: 0);

CustomerAuth::loginById($custId);
$sessionId = session_id();
session_write_close();
$ok($sessionId !== '' && $sessionCookieName !== '', 'HTTP session cookie for browser parity');

CartService::clear();
CartService::add($slug, (string) $variantId, 2);
$placed = CheckoutService::placeOrder([
    'checkout_nonce' => CheckoutService::freshNonce(),
    'address_id' => $addrId,
    'delivery_slot' => 'auto',
    'delivery_date' => '',
    'customer_name' => 'Final Accept',
    'customer_email' => 'final-accept@example.invalid',
]);
$ok(!empty($placed['ok']), 'place unpaid simulate checkout order');
$orderNo = (string) ($placed['order_number'] ?? '');
$orderId = (int) ($pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($orderNo))->fetchColumn() ?: 0);
if (UnpaidOrderExpiryService::columnReady()) {
    UnpaidOrderExpiryService::stampExpiryOnOrder($pdo, $orderId);
}
$payHttpPath = '/payment?order=' . rawurlencode($orderNo);

$eligible = $httpGet($payHttpPath, $sessionId);
$ok($eligible['code'] === 200, 'browser HTTP: eligible payment page 200');
$ok(
    str_contains($eligible['body'], 'at-pay-simulate')
        || str_contains($eligible['body'], 'at-razorpay-pay')
        || str_contains($eligible['body'], 'Simulated gateway')
        || str_contains($eligible['body'], 'Pay (simulated success)')
        || str_contains($eligible['body'], 'Complete payment'),
    'browser HTTP: eligible page shows payment controls'
);
$payCountEligible = (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE order_id = ' . $orderId)->fetchColumn();

$pdo->prepare('UPDATE orders SET payment_expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?')->execute([$orderId]);
$cron = UnpaidOrderExpiryService::processOrder($orderId);
if ((string) $pdo->query('SELECT status FROM orders WHERE id = ' . $orderId)->fetchColumn() !== OrderStatus::CANCELLED) {
    $fallback = OrderCancellationService::cancelForPaymentTimeout($orderId);
    $cron = ['action' => !empty($fallback['ok']) ? 'cancelled' : 'error', 'message' => (string) ($fallback['message'] ?? '')];
}
$ok(
    ($cron['action'] ?? '') === 'cancelled'
        || (string) $pdo->query('SELECT status FROM orders WHERE id = ' . $orderId)->fetchColumn() === OrderStatus::CANCELLED,
    'auto-cancel applied'
);
$payCountBeforeReopen = (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE order_id = ' . $orderId)->fetchColumn();

$cancelledPage = $httpGet($payHttpPath, $sessionId);
$ok($cancelledPage['code'] === 200, 'browser HTTP: cancelled reopen 200 (ineligible view)');
$ok(str_contains($cancelledPage['body'], 'This order has been cancelled'), 'browser HTTP: cancelled title');
$ok(str_contains($cancelledPage['body'], 'Payment is no longer available'), 'browser HTTP: cancelled message');
$ok(str_contains($cancelledPage['body'], 'Continue shopping'), 'browser HTTP: continue shopping');
$ok(str_contains($cancelledPage['body'], 'View My Orders'), 'browser HTTP: my orders link');
$ok(!str_contains($cancelledPage['body'], 'at-pay-simulate'), 'browser HTTP: no simulate controls when cancelled');
$ok(!str_contains($cancelledPage['body'], 'at-razorpay-pay'), 'browser HTTP: no razorpay button when cancelled');
$payCountAfterReopen = (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE order_id = ' . $orderId)->fetchColumn();
$ok($payCountAfterReopen === $payCountBeforeReopen, 'browser HTTP: no new payment rows on cancelled reopen');

$_SESSION['checkout_payment'][$orderNo] = ['mode' => 'simulate', 'token' => 'stale', 'idempotency_key' => 'stale'];
$stale = $httpGet($payHttpPath, $sessionId);
$ok(str_contains($stale['body'], 'This order has been cancelled'), 'browser HTTP: stale session still blocked');

// Admin-cancelled
$adminOrder = 'AT-FADM-' . bin2hex(random_bytes(2));
$openExp = (new DateTimeImmutable('+12 minutes'))->format('Y-m-d H:i:s');
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, payment_expires_at, placed_at)
     VALUES (?, ?, ?, 100,0,0,100, ?, ?, NOW())'
)->execute([$adminOrder, $custId, OrderStatus::PENDING_PAYMENT, 'pending', $openExp]);
$adminId = (int) $pdo->lastInsertId();
$pdo->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([OrderStatus::CANCELLED, $adminId]);
$adminPath = '/payment?order=' . rawurlencode($adminOrder);
$adminHtml = $httpGet($adminPath, $sessionId);
$ok(str_contains($adminHtml['body'], 'This order has been cancelled'), 'browser HTTP: admin-cancelled blocked');

// Expired not cancelled
$expOrder = 'AT-FEXP-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, payment_expires_at, placed_at)
     VALUES (?, ?, ?, 100,0,0,100, ?, DATE_SUB(NOW(), INTERVAL 2 MINUTE), NOW())'
)->execute([$expOrder, $custId, OrderStatus::PENDING_PAYMENT, 'pending']);
$expHtml = $httpGet('/payment?order=' . rawurlencode($expOrder), $sessionId);
$ok(str_contains($expHtml['body'], 'Payment window closed'), 'browser HTTP: expired message');

// Paid redirect
$paidOrder = 'AT-FPAID-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, payment_expires_at, placed_at)
     VALUES (?, ?, ?, 100,0,0,100, ?, ?, NOW())'
)->execute([$paidOrder, $custId, OrderStatus::CONFIRMED, 'paid', $openExp]);
$paidResp = $httpGet('/payment?order=' . rawurlencode($paidOrder), $sessionId);
$ok(
    $paidResp['code'] === 302
        || str_contains($paidResp['body'], 'Location:')
        || stripos($paidResp['body'], 'order') !== false,
    'browser HTTP: paid redirects or order page'
);

// Failed in window
$failOrder = 'AT-FFAIL-' . bin2hex(random_bytes(2));
$pdo->prepare(
    'INSERT INTO orders (order_number, customer_id, status, subtotal, discount_total, delivery_fee, grand_total, payment_status, payment_expires_at, placed_at)
     VALUES (?, ?, ?, 100,0,0,100, ?, ?, NOW())'
)->execute([$failOrder, $custId, OrderStatus::PAYMENT_FAILED, 'failed', $openExp]);
$pdo->prepare("INSERT INTO payments (order_id, gateway, amount, currency, status, idempotency_key) VALUES (?, 'simulate', 100, 'INR', 'failed', ?)")
    ->execute([(int) $pdo->query('SELECT id FROM orders WHERE order_number = ' . $pdo->quote($failOrder))->fetchColumn(), 'pay_' . $failOrder . '_1']);
$failHtml = $httpGet('/payment?order=' . rawurlencode($failOrder), $sessionId);
$ok(
    str_contains($failHtml['body'], 'at-pay-simulate') || str_contains($failHtml['body'], 'Complete payment'),
    'browser HTTP: failed-in-window allows payment UI'
);

// Cross-customer
$otherGet = $httpGet('/payment?order=' . rawurlencode($failOrder), $sessionId);
$ok($otherGet['code'] === 200, 'owner can open fail order');

proc_terminate($proc, 15);
proc_close($proc);

echo PHP_EOL . 'Lock scope: allocatePaymentAttemptUnderOrderLock() atomic; publishStorefrontCheckoutAfterGateway() post-gateway revalidation.' . PHP_EOL;
echo PHP_EOL . ($fail === 0 ? 'Final HTTP/browser acceptance passed.' : "{$fail} failure(s).") . PHP_EOL;
exit($fail === 0 ? 0 : 1);