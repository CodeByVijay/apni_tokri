<?php

declare(strict_types=1);

/**
 * Phase 1 — subscription production blockers (Menu Planner unattended + Cashfree activation).
 *
 * php scripts/run-in-disposable-db.php scripts/test-subscription-phase1-blockers.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/subscription_test_fulfilment_fixture.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
TestScriptSafety::assertDisposableDatabaseOrAbort();

$passed = 0;
$failed = 0;
$skipped = 0;
$fail = static function (string $label, string $detail = '') use (&$failed): void {
    echo 'FAIL ' . $label . ($detail !== '' ? ': ' . $detail : '') . PHP_EOL;
    ++$failed;
};
$ok = static function (string $label) use (&$passed): void {
    echo 'OK   ' . $label . PHP_EOL;
    ++$passed;
};
$skip = static function (string $label, string $reason) use (&$skipped): void {
    echo 'SKIP ' . $label . ': ' . $reason . PHP_EOL;
    ++$skipped;
};

$pdo = Database::pdo();
$tz = new DateTimeZone(SubscriptionScheduleGenerator::TZ);
$token = strtoupper(bin2hex(random_bytes(4)));
$prefix = 'SUB-P1-' . $token . '-';

SubscriptionTestFulfilmentFixture::purgeTestSubscriptionsByNumberPrefix($pdo, 'SUB-P1-');

/** @return list<array{id: int, price: float}> */
function p1Variants(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT v.id, v.price, v.sale_price, v.stock_qty, v.is_active, p.status AS product_status
         FROM product_variants v INNER JOIN products p ON p.id = v.product_id
         WHERE v.stock_qty > 10 AND v.is_active = 1 AND p.status = 'published' LIMIT 5"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['id' => (int) $r['id'], 'price' => SubscriptionMenuPlanService::currentPrice($r)];
    }

    return $out;
}

function p1Cleanup(PDO $pdo, string $prefix): void
{
    SubscriptionTestFulfilmentFixture::purgeTestSubscriptionsByNumberPrefix($pdo, $prefix);
    $like = $pdo->quote($prefix . '%');
    $pdo->exec('DELETE FROM subscription_menu_template_items WHERE menu_template_id IN (
        SELECT id FROM subscription_menu_templates WHERE name LIKE ' . $like . ')');
    $pdo->exec('DELETE FROM subscription_menu_templates WHERE name LIKE ' . $like);
    $pdo->exec('DELETE FROM subscription_menu_plans WHERE name LIKE ' . $like);
}

function p1LinkedMenuPlan(PDO $pdo, string $labelPrefix, int $subscriptionPlanId, int $dayIndex, array $variants): void
{
    $activatedAt = (new DateTimeImmutable('now', new DateTimeZone(SubscriptionScheduleGenerator::TZ)))
        ->modify('-2 days')->format('Y-m-d H:i:s');
    $pdo->prepare(
        'INSERT INTO subscription_menu_plans (name, subscription_plan_id, duration_days, repeat_mode, repeat_every, is_active, activated_at)
         VALUES (?, ?, 7, \'none\', 1, 1, ?)'
    )->execute([$labelPrefix . 'menu-plan', $subscriptionPlanId, $activatedAt]);
    $mpId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO subscription_menu_templates (name, planner_type, template_date, weekday, day_index, notes, is_active, menu_plan_id)
         VALUES (?, \'day_index\', NULL, NULL, ?, \'\', 1, ?)'
    )->execute([$labelPrefix . 'day-' . $dayIndex, $dayIndex, $mpId]);
    $tplId = (int) $pdo->lastInsertId();
    $sort = 0;
    foreach ($variants as $v) {
        $pdo->prepare(
            'INSERT INTO subscription_menu_template_items
             (menu_template_id, variant_id, default_qty, unit_label, unit_price_inr, include_in_rotation, max_qty, sort_order)
             VALUES (?, ?, 1, \'kg\', ?, 1, 2, ?)'
        )->execute([$tplId, (int) $v['id'], (float) $v['price'], $sort++]);
    }
}

function p1StandaloneWeekdayMenu(PDO $pdo, string $labelPrefix, int $weekday, array $variants): void
{
    $pdo->prepare(
        'INSERT INTO subscription_menu_templates (name, planner_type, template_date, weekday, day_index, is_active, menu_plan_id)
         VALUES (?, \'weekly\', NULL, ?, NULL, 1, NULL)'
    )->execute([$labelPrefix . 'weekday-' . $weekday, $weekday]);
    $tplId = (int) $pdo->lastInsertId();
    $sort = 0;
    foreach ($variants as $v) {
        $pdo->prepare(
            'INSERT INTO subscription_menu_template_items
             (menu_template_id, variant_id, default_qty, unit_label, unit_price_inr, include_in_rotation, max_qty, sort_order)
             VALUES (?, ?, 1, \'kg\', ?, 1, 2, ?)'
        )->execute([$tplId, (int) $v['id'], (float) $v['price'], $sort++]);
    }
}

/**
 * @return array{sub_id: int, sub_number: string, customer_id: int, day_id: int, credits: int}
 */
function p1ActivateSubscription(PDO $pdo, array $plan, string $subNumber, int $customerId): array
{
    $snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, (float) $plan['price']);
    $pdo->prepare(
        'INSERT INTO customer_subscriptions
         (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
         VALUES (?, ?, ?, ?, ?, \'pending_payment\', ?)'
    )->execute([
        $subNumber,
        $customerId,
        (int) $plan['id'],
        json_encode($snapshot, JSON_UNESCAPED_UNICODE),
        (float) $plan['price'],
        (int) $plan['delivery_count'],
    ]);
    $subId = (int) $pdo->lastInsertId();
    $idem = 'p1_' . md5($subNumber);
    $pdo->prepare(
        'INSERT INTO subscription_payments (customer_subscription_id, gateway, amount, currency, status, idempotency_key)
         VALUES (?, \'simulate\', ?, \'INR\', \'created\', ?)'
    )->execute([$subId, round((float) $plan['price'], 2), $idem]);
    $act = SubscriptionActivationService::activateFromPayment(
        $subNumber,
        (float) $plan['price'],
        'simulate',
        'sim_pay_' . $subNumber,
        'sim_ord_' . $subNumber,
        $idem
    );
    if (empty($act['ok'])) {
        throw new RuntimeException('Activation failed: ' . ($act['message'] ?? ''));
    }
    $day = $pdo->query('SELECT id FROM subscription_delivery_days WHERE customer_subscription_id = ' . $subId . ' ORDER BY day_index ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $dayId = (int) ($day['id'] ?? 0);
    SubscriptionTestFulfilmentFixture::prepareDeliveryDay($pdo, $dayId);
    $pdo->prepare(
        'UPDATE subscription_delivery_days SET delivery_date = CURDATE(), selection_cutoff_at = NOW() - INTERVAL 1 HOUR WHERE id = ?'
    )->execute([$dayId]);

    return [
        'sub_id' => $subId,
        'sub_number' => $subNumber,
        'customer_id' => $customerId,
        'day_id' => $dayId,
        'credits' => (int) $plan['delivery_count'],
    ];
}

function p1RunCrons(DateTimeImmutable $now): void
{
    SubscriptionAutoConfirmService::run($now, 'p1_confirm_' . $now->format('YmdHis'));
    SubscriptionFulfilmentService::run($now, 'p1_fulfil_' . $now->format('YmdHis'));
}

try {
    $variants = p1Variants($pdo);
    if (count($variants) < 3) {
        throw new RuntimeException('Need at least 3 published variants in disposable seed.');
    }
    $plan = SubscriptionPlanRepository::findByTemplateKey('veg_7')
        ?? $pdo->query('SELECT * FROM subscription_plans WHERE is_active = 1 ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if (!$plan) {
        throw new RuntimeException('No subscription plan.');
    }

    $mobile = '98911' . str_pad((string) (random_int(0, 99999)), 5, '0', STR_PAD_LEFT);
    $pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
    $pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([
        $mobile,
        'P1 Fixture',
        'p1-' . strtolower($token) . '@example.invalid',
    ]);
    $customerId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO customer_addresses (customer_id, label, line1, city, state, pincode, is_default) VALUES (?, ?, ?, ?, ?, ?, 1)'
    )->execute([$customerId, 'Home', 'P1 test address', 'Indore', 'MP', '452001']);
    SubscriptionTestFulfilmentFixture::ensureServiceableAddress($pdo, $customerId);

    // --- Menu Planner unattended ---
    $label = $prefix . 'MP-';
    p1LinkedMenuPlan($pdo, $label, (int) $plan['id'], 1, array_slice($variants, 0, 3));
    $subNumber = $prefix . 'MP';
    $ctx = p1ActivateSubscription($pdo, $plan, $subNumber, $customerId);
    $subRow = CustomerSubscriptionRepository::findById($ctx['sub_id']);
    $dayRow = SubscriptionBasketRepository::dayByIdForSubscription($ctx['day_id'], $ctx['sub_id']);
    $cronLikeDay = array_merge($dayRow, [
        'sub_id' => $ctx['sub_id'],
        'subscription_number' => $subRow['subscription_number'] ?? '',
        'customer_id' => $ctx['customer_id'],
        'subscription_plan_id' => $subRow['subscription_plan_id'] ?? null,
        'created_at' => $subRow['created_at'] ?? null,
        'plan_snapshot_json' => $subRow['plan_snapshot_json'] ?? '',
    ]);
    $cronCtx = CustomerSubscriptionRepository::rowForMenuResolution($cronLikeDay);
    $dashTpl = SubscriptionMenuRepository::resolveTemplateIdForDay(
        (string) $dayRow['delivery_date'],
        (int) $dayRow['day_index'],
        (int) $subRow['subscription_plan_id'],
        (string) $subRow['created_at']
    );
    $cronTpl = SubscriptionMenuRepository::resolveTemplateIdForDay(
        (string) $dayRow['delivery_date'],
        (int) $dayRow['day_index'],
        (int) ($cronCtx['subscription_plan_id'] ?? 0),
        (string) ($cronCtx['created_at'] ?? '')
    );
    if ($dashTpl !== null && $cronTpl === $dashTpl) {
        $ok('menu resolution: dashboard and cron context resolve same template');
    } else {
        $fail('menu resolution parity', 'dash=' . (string) $dashTpl . ' cron=' . (string) $cronTpl);
    }

    $now = new DateTimeImmutable('now', $tz);
    $confirmRun = SubscriptionAutoConfirmService::run($now, 'p1_confirm_detail');
    $fulfilRun = SubscriptionFulfilmentService::run($now, 'p1_fulfil_detail');
    $basket = SubscriptionBasketRepository::basketByDayId($ctx['day_id']);
    if ($basket && (string) $basket['status'] === 'confirmed') {
        $ok('Menu Planner unattended: auto-confirm produced confirmed basket');
    } else {
        $fail('Menu Planner unattended auto-confirm', (string) ($basket['status'] ?? 'no basket'));
    }
    $orderCt = (int) $pdo->query(
        'SELECT COUNT(*) FROM orders WHERE subscription_delivery_day_id = ' . (int) $ctx['day_id']
    )->fetchColumn();
    if ($orderCt === 1) {
        $ok('Menu Planner unattended: fulfilment created exactly one order');
    } else {
        $errDetail = implode('; ', $fulfilRun['errors'] ?? []);
        $fail('Menu Planner unattended order count', $orderCt . ' errors=' . $errDetail);
    }
    p1RunCrons($now);
    $orderCt2 = (int) $pdo->query(
        'SELECT COUNT(*) FROM orders WHERE subscription_delivery_day_id = ' . (int) $ctx['day_id']
    )->fetchColumn();
    if ($orderCt2 === 1) {
        $ok('repeated cron: no duplicate order');
    } else {
        $fail('repeated cron duplicate order', (string) $orderCt2);
    }

    // Dashboard visit must not change confirmed outcome
    $subFull = CustomerSubscriptionRepository::findById($ctx['sub_id']);
    $snap = CustomerSubscriptionRepository::decodeSnapshot($subFull);
    SubscriptionBasketService::ensureSuggestedBasket($subFull, $dayRow, $snap);
    $basketAfter = SubscriptionBasketRepository::basketByDayId($ctx['day_id']);
    if ($basketAfter && (int) $basketAfter['id'] === (int) $basket['id'] && (string) $basketAfter['status'] === 'confirmed') {
        $ok('dashboard visit does not replace confirmed unattended basket');
    } else {
        $fail('dashboard visit altered basket');
    }

    // --- Standalone weekday menu (deactivate linked planner so weekly template applies) ---
    $subNumber2 = $prefix . 'ST';
    $label2 = $prefix . 'ST-';
    $pdo->prepare('UPDATE subscription_menu_plans SET is_active = 0 WHERE subscription_plan_id = ?')->execute([(int) $plan['id']]);
    $weekday = (int) (new DateTimeImmutable('now', $tz))->format('N');
    p1StandaloneWeekdayMenu($pdo, $label2, $weekday, array_slice($variants, 0, 3));
    $ctx2 = p1ActivateSubscription($pdo, $plan, $subNumber2, $customerId);
    $c2 = SubscriptionAutoConfirmService::confirmDay($ctx2['day_id'], 'p1_standalone', $now);
    $b2 = SubscriptionBasketRepository::basketByDayId($ctx2['day_id']);
    if ($b2 && (string) $b2['status'] === 'confirmed') {
        $ok('standalone weekday menu unattended auto-confirm');
    } else {
        $fail('standalone menu auto-confirm', ($c2['message'] ?? '') . ' status=' . (string) ($b2['status'] ?? 'none'));
    }

    // --- Confirmed custom basket protected ---
    $subNumber3 = $prefix . 'CF';
    $ctx3 = p1ActivateSubscription($pdo, $plan, $subNumber3, $customerId);
    $pdo->prepare(
        'INSERT INTO subscription_delivery_baskets (subscription_delivery_day_id, source_type, status, allowance_inr, total_inr, confirmed_at)
         VALUES (?, \'custom\', \'confirmed\', 499, 120, NOW())'
    )->execute([$ctx3['day_id']]);
    $customId = (int) $pdo->query(
        'SELECT id FROM subscription_delivery_baskets WHERE subscription_delivery_day_id = ' . (int) $ctx3['day_id'] . ' LIMIT 1'
    )->fetchColumn();
    $pdo->prepare('UPDATE subscription_delivery_days SET basket_status = \'confirmed\' WHERE id = ?')->execute([$ctx3['day_id']]);
    $pdo->prepare(
        'INSERT INTO subscription_delivery_basket_items (basket_id, variant_id, product_name, variant_name, unit_label, qty, unit_price_inr, line_total_inr, sort_order)
         SELECT ?, v.id, p.name, v.name, \'kg\', 1, 120, 120, 0 FROM product_variants v INNER JOIN products p ON p.id = v.product_id WHERE v.id = ?'
    )->execute([$customId, $variants[0]['id']]);
    p1RunCrons($now);
    $stillCustom = (int) $pdo->query('SELECT COUNT(*) FROM subscription_delivery_baskets WHERE subscription_delivery_day_id = ' . $ctx3['day_id'])->fetchColumn();
    $statusCustom = (string) $pdo->query('SELECT status FROM subscription_delivery_baskets WHERE id = ' . $customId)->fetchColumn();
    if ($stillCustom === 1 && $statusCustom === 'confirmed') {
        $ok('pre-confirmed custom basket not replaced by cron');
    } else {
        $fail('custom basket protection');
    }

    // --- Empty menu fails ---
    $subNumber4 = $prefix . 'EM';
    $likeAll = $pdo->quote($prefix . '%');
    $pdo->exec('UPDATE subscription_menu_templates SET is_active = 0 WHERE name LIKE ' . $likeAll);
    $pdo->exec('UPDATE subscription_menu_plans SET is_active = 0 WHERE name LIKE ' . $likeAll);
    $ctx4 = p1ActivateSubscription($pdo, $plan, $subNumber4, $customerId);
    $confirm = SubscriptionAutoConfirmService::confirmDay($ctx4['day_id'], 'p1_empty_test', $now);
    if (empty($confirm['ok'])) {
        $ok('empty/missing menu: auto-confirm rejects');
    } else {
        $fail('empty menu should not auto-confirm');
    }

    // --- Credit on delivery ---
    $remainBefore = (int) $pdo->query('SELECT deliveries_remaining FROM customer_subscriptions WHERE id = ' . $ctx['sub_id'])->fetchColumn();
    $orderId = (int) $pdo->query('SELECT id FROM orders WHERE subscription_delivery_day_id = ' . $ctx['day_id'] . ' LIMIT 1')->fetchColumn();
    $deliveryId = (int) $pdo->query('SELECT id FROM deliveries WHERE order_id = ' . $orderId . ' LIMIT 1')->fetchColumn();
    if ($deliveryId <= 0) {
        $pdo->prepare('INSERT INTO deliveries (order_id, status, delivered_at) VALUES (?, \'delivered\', NOW())')->execute([$orderId]);
        $deliveryId = (int) $pdo->lastInsertId();
    } else {
        $pdo->prepare('UPDATE deliveries SET status = \'delivered\', delivered_at = NOW() WHERE id = ?')->execute([$deliveryId]);
    }
    SubscriptionEntitlementService::onDeliveryMarkedDelivered($deliveryId);
    $remainAfter = (int) $pdo->query('SELECT deliveries_remaining FROM customer_subscriptions WHERE id = ' . $ctx['sub_id'])->fetchColumn();
    if ($remainBefore - $remainAfter === 1) {
        $ok('exactly one credit consumed on delivery');
    } else {
        $fail('credit consumption', $remainBefore . ' -> ' . $remainAfter);
    }
    SubscriptionEntitlementService::onDeliveryMarkedDelivered($deliveryId);
    $remainDup = (int) $pdo->query('SELECT deliveries_remaining FROM customer_subscriptions WHERE id = ' . $ctx['sub_id'])->fetchColumn();
    if ($remainDup === $remainAfter) {
        $ok('duplicate delivery mark does not deduct credit again');
    } else {
        $fail('duplicate credit deduction');
    }

    // --- Cashfree subscription activation (mocked PG) ---
    TestScriptSafety::assertSafeToMutateSettings();
    $paySnap = TestScriptSafety::snapshotPaymentGatewaySettings();
    $cfSecretSnap = TestScriptSafety::stashCashfreeSecret();
    AppSettings::set('payment.active_gateway', 'cashfree');
    AppSettings::set('payment.test_mode', '0');
    AppSettings::set('cashfree.enabled', '1');
    AppSettings::set('cashfree.app_id', 'cf_p1_app_test');
    AppSettings::set('cashfree.secret_key', 'cf_p1_secret', true);
    AppSettings::set('cashfree.webhook_secret', 'cf_p1_wh_secret', true);

    $cfSub = $prefix . 'CFPAY';
    $price = round((float) $plan['price'], 2);
    $snapshot = SubscriptionPlanRepository::toSnapshotArray($plan, $price);
    $pdo->prepare(
        'INSERT INTO customer_subscriptions
         (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
         VALUES (?, ?, ?, ?, ?, \'pending_payment\', ?)'
    )->execute([
        $cfSub, $customerId, (int) $plan['id'], json_encode($snapshot, JSON_UNESCAPED_UNICODE), $price, (int) $plan['delivery_count'],
    ]);
    $cfSubId = (int) $pdo->lastInsertId();
    $cfIdem = 'subpay_' . $cfSub . '_1';
    $pdo->prepare(
        'INSERT INTO subscription_payments (customer_subscription_id, gateway, gateway_order_id, amount, currency, status, idempotency_key)
         VALUES (?, \'cashfree\', ?, ?, \'INR\', \'pending\', ?)'
    )->execute([$cfSubId, 'cf_order_p1_ok', $price, $cfIdem]);

    PaymentHttp::$testHandler = static function (string $method, string $url) use ($cfSub, $price): array {
        if (!str_contains($url, 'cashfree.com') && !str_contains($url, 'sandbox.cashfree.com')) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null];
        }
        if ($method === 'GET' && str_ends_with($url, '/orders/' . $cfSub)) {
            return [
                'ok' => true,
                'status' => 200,
                'body' => '{}',
                'json' => ['cf_order_id' => 'cf_order_p1_ok', 'order_amount' => $price, 'order_currency' => 'INR'],
            ];
        }
        if ($method === 'GET' && str_contains($url, '/orders/' . $cfSub . '/payments')) {
            return [
                'ok' => true,
                'status' => 200,
                'body' => '{}',
                'json' => [
                    [
                        'payment_status' => 'SUCCESS',
                        'is_captured' => true,
                        'cf_payment_id' => 'cf_pay_p1_ok',
                        'payment_amount' => $price,
                        'payment_currency' => 'INR',
                    ],
                ],
            ];
        }

        return ['ok' => false, 'status' => 404, 'body' => '', 'json' => null];
    };

    $cfResult = SubscriptionPaymentService::reconcileCashfreeSubscriptionFromGateway($cfSub, $customerId, 'test_mock');
    $cfStatus = (string) $pdo->query('SELECT status FROM customer_subscriptions WHERE id = ' . $cfSubId)->fetchColumn();
    if (!empty($cfResult['ok']) && ($cfResult['state'] ?? '') === 'confirmed' && $cfStatus === 'active') {
        $ok('Cashfree mocked: server reconcile activates subscription');
    } else {
        $fail('Cashfree success activation', json_encode($cfResult, JSON_UNESCAPED_UNICODE));
    }

    $dup = SubscriptionPaymentService::reconcileCashfreeSubscriptionFromGateway($cfSub, $customerId, 'test_mock_dup');
    if (!empty($dup['ok']) && !empty($dup['idempotent'])) {
        $ok('Cashfree duplicate reconcile is idempotent');
    } else {
        $fail('Cashfree idempotent reconcile');
    }

    $webhookPayload = [
        'data' => [
            'order' => ['order_id' => $cfSub, 'cf_order_id' => 'cf_order_p1_ok', 'order_amount' => $price],
            'payment' => ['cf_payment_id' => 'cf_pay_p1_ok', 'payment_amount' => $price, 'payment_currency' => 'INR'],
        ],
    ];
    $wh = SubscriptionPaymentService::completeCashfreeSubscriptionFromWebhookPayload(
        $webhookPayload['data']['order'],
        $webhookPayload['data']['payment'],
        'evt_p1_dup'
    );
    if (!empty($wh['ok'])) {
        $ok('Cashfree webhook payload on active subscription is idempotent');
    } else {
        $fail('Cashfree webhook on active sub');
    }

  // Wrong amount
    $cfBad = $prefix . 'CFBAMT';
    $pdo->prepare(
        'INSERT INTO customer_subscriptions (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
         VALUES (?, ?, ?, ?, ?, \'pending_payment\', ?)'
    )->execute([$cfBad, $customerId, (int) $plan['id'], json_encode($snapshot, JSON_UNESCAPED_UNICODE), $price, (int) $plan['delivery_count']]);
    $badId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO subscription_payments (customer_subscription_id, gateway, gateway_order_id, amount, currency, status, idempotency_key)
         VALUES (?, \'cashfree\', ?, ?, \'INR\', \'pending\', ?)'
    )->execute([$badId, 'cf_order_bad', $price, 'subpay_' . $cfBad . '_1']);
    $badWh = SubscriptionPaymentService::completeCashfreeSubscriptionFromWebhookPayload(
        ['order_id' => $cfBad, 'cf_order_id' => 'cf_order_bad', 'order_amount' => $price - 50],
        ['cf_payment_id' => 'cf_pay_bad', 'payment_currency' => 'INR'],
        'evt_bad_amt'
    );
    if (empty($badWh['ok'])) {
        $ok('Cashfree wrong amount rejected');
    } else {
        $fail('Cashfree wrong amount should fail');
    }

    $badCur = SubscriptionPaymentService::completeCashfreeSubscriptionFromWebhookPayload(
        ['order_id' => $cfBad, 'cf_order_id' => 'cf_order_bad', 'order_amount' => $price],
        ['cf_payment_id' => 'cf_pay_bad2', 'payment_currency' => 'USD'],
        'evt_bad_cur'
    );
    if (empty($badCur['ok'])) {
        $ok('Cashfree non-INR rejected');
    } else {
        $fail('Cashfree currency check');
    }

    if (!CashfreeGateway::verifyWebhookSignature('{"x":1}', 'bad', '123')) {
        $ok('Cashfree invalid webhook signature rejected');
    } else {
        $fail('invalid signature should fail');
    }

    // Pending / failed mock
    $cfPending = $prefix . 'CFPEND';
    $pdo->prepare(
        'INSERT INTO customer_subscriptions (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
         VALUES (?, ?, ?, ?, ?, \'pending_payment\', ?)'
    )->execute([$cfPending, $customerId, (int) $plan['id'], json_encode($snapshot, JSON_UNESCAPED_UNICODE), $price, (int) $plan['delivery_count']]);
    $pendId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO subscription_payments (customer_subscription_id, gateway, gateway_order_id, amount, currency, status, idempotency_key)
         VALUES (?, \'cashfree\', ?, ?, \'INR\', \'pending\', ?)'
    )->execute([$pendId, 'cf_order_pend', $price, 'subpay_' . $cfPending . '_1']);
    PaymentHttp::$testHandler = static function (string $method, string $url) use ($cfPending, $price): array {
        if ($method === 'GET' && str_ends_with($url, '/orders/' . $cfPending)) {
            return ['ok' => true, 'status' => 200, 'json' => ['cf_order_id' => 'cf_order_pend', 'order_amount' => $price]];
        }
        if ($method === 'GET' && str_contains($url, '/payments')) {
            return ['ok' => true, 'status' => 200, 'json' => [['payment_status' => 'PENDING']]];
        }

        return ['ok' => false, 'status' => 404, 'json' => null];
    };
    $pendRes = SubscriptionPaymentService::reconcileCashfreeSubscriptionFromGateway($cfPending, $customerId, 'test');
    if (($pendRes['state'] ?? '') === 'pending') {
        $ok('Cashfree pending leaves subscription awaiting payment');
    } else {
        $fail('Cashfree pending handling', json_encode($pendRes));
    }

    PaymentHttp::$testHandler = static function (string $method, string $url) use ($cfPending, $price): array {
        if ($method === 'GET' && str_ends_with($url, '/orders/' . $cfPending)) {
            return ['ok' => true, 'status' => 200, 'json' => ['cf_order_id' => 'cf_order_pend', 'order_amount' => $price]];
        }
        if ($method === 'GET' && str_contains($url, '/payments')) {
            return ['ok' => true, 'status' => 200, 'json' => [['payment_status' => 'FAILED']]];
        }

        return ['ok' => false, 'status' => 404, 'json' => null];
    };
    $failRes = SubscriptionPaymentService::reconcileCashfreeSubscriptionFromGateway($cfPending, $customerId, 'test');
    $pendStatus = (string) $pdo->query('SELECT status FROM customer_subscriptions WHERE id = ' . $pendId)->fetchColumn();
    if (($failRes['state'] ?? '') === 'failed' && $pendStatus === 'payment_failed') {
        $ok('Cashfree failed payment marks subscription payment_failed');
    } else {
        $fail('Cashfree failed handling', $pendStatus . ' ' . json_encode($failRes));
    }

    PaymentHttp::$testHandler = null;
    TestScriptSafety::restorePaymentGatewaySettings($paySnap);
    TestScriptSafety::restoreCashfreeSecret($cfSecretSnap);

    // Storefront orders are not routed through subscription Cashfree activation
    $storeOrder = 'AT-P1-' . strtoupper(bin2hex(random_bytes(3)));
    $storeMisroute = SubscriptionPaymentService::completeCashfreeSubscriptionFromWebhookPayload(
        ['order_id' => $storeOrder, 'cf_order_id' => 'cf_store_ord', 'order_amount' => 100],
        ['cf_payment_id' => 'cf_store_pay', 'payment_currency' => 'INR', 'payment_amount' => 100],
        'evt_store'
    );
    if (empty($storeMisroute['ok']) && str_contains((string) ($storeMisroute['message'] ?? ''), 'Subscription not found')) {
        $ok('storefront order number is not treated as subscription payment');
    } else {
        $fail('storefront payment regression', json_encode($storeMisroute));
    }
    $addrId = (int) $pdo->query('SELECT id FROM customer_addresses WHERE customer_id = ' . $customerId . ' LIMIT 1')->fetchColumn();
    $pdo->prepare(
        'INSERT INTO orders (order_number, customer_id, customer_address_id, status, subtotal, grand_total, payment_status, placed_at)
         VALUES (?, ?, ?, \'pending_payment\', 100, 100, \'pending\', NOW())'
    )->execute([$storeOrder, $customerId, $addrId > 0 ? $addrId : null]);
    $storeOrderId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
         VALUES (?, ?, \'Tomato\', \'500 g\', 1, 100, 100)'
    )->execute([$storeOrderId, $variants[0]['id']]);
    $storeIdem = 'pay_' . $storeOrder . '_1';
    $pdo->prepare(
        'INSERT INTO payments (order_id, gateway, amount, currency, status, idempotency_key) VALUES (?, \'simulate\', 100, \'INR\', \'created\', ?)'
    )->execute([$storeOrderId, $storeIdem]);
    AppSettings::set('payment.test_mode', '1');
    $storeComplete = PaymentService::completePayment($storeOrder, 'simulate', 'sim_p', 'sim_o', 100, 'INR', $storeIdem, 'evt_store2');
    $storePaid = (string) $pdo->query('SELECT payment_status FROM orders WHERE id = ' . $storeOrderId)->fetchColumn();
    if ($storePaid === 'paid' && (CustomerSubscriptionRepository::findByNumber($storeOrder) === null)) {
        $ok('storefront simulate completePayment regression');
    } else {
        $fail('storefront simulate completePayment', (string) ($storeComplete['message'] ?? '') . ' status=' . $storePaid);
    }

    // Razorpay subscription simulate regression
    $rzSub = $prefix . 'RZ';
    $pdo->prepare(
        'INSERT INTO customer_subscriptions (subscription_number, customer_id, subscription_plan_id, plan_snapshot_json, price_paid, status, deliveries_remaining)
         VALUES (?, ?, ?, ?, ?, \'pending_payment\', ?)'
    )->execute([$rzSub, $customerId, (int) $plan['id'], json_encode($snapshot, JSON_UNESCAPED_UNICODE), $price, (int) $plan['delivery_count']]);
    $rzId = (int) $pdo->lastInsertId();
    $rzIdem = 'subpay_' . $rzSub . '_1';
    $pdo->prepare(
        'INSERT INTO subscription_payments (customer_subscription_id, gateway, gateway_order_id, amount, currency, status, idempotency_key)
         VALUES (?, \'razorpay\', ?, ?, \'INR\', \'created\', ?)'
    )->execute([$rzId, 'rz_ord_p1', $price, $rzIdem]);
    $rzAct = SubscriptionActivationService::activateFromPayment($rzSub, $price, 'razorpay', 'rz_pay_p1', 'rz_ord_p1', $rzIdem);
    if (!empty($rzAct['ok']) && (string) $pdo->query('SELECT status FROM customer_subscriptions WHERE id = ' . $rzId)->fetchColumn() === 'active') {
        $ok('Razorpay simulate activation regression');
    } else {
        $fail('Razorpay activation regression');
    }

    // Skip / restore mini regression
    $skipSub = $prefix . 'SK';
    $skipCtx = p1ActivateSubscription($pdo, $plan, $skipSub, $customerId);
    $days = CustomerSubscriptionRepository::deliveryDays($skipCtx['sub_id']);
    $openDay = null;
    foreach ($days as $d) {
        if ((string) $d['status'] === 'scheduled' && (int) $d['id'] !== $skipCtx['day_id']) {
            $openDay = $d;
            break;
        }
    }
    if ($openDay !== null) {
        $credits = (int) $pdo->query('SELECT deliveries_remaining FROM customer_subscriptions WHERE id = ' . $skipCtx['sub_id'])->fetchColumn();
        $sk = SubscriptionLifecycleService::skipDeliveryDay($customerId, $skipSub, (int) $openDay['id']);
        $creditsAfter = (int) $pdo->query('SELECT deliveries_remaining FROM customer_subscriptions WHERE id = ' . $skipCtx['sub_id'])->fetchColumn();
        if (!empty($sk['ok']) && $creditsAfter === $credits) {
            $ok('skip/restore regression: skip preserves credits');
        } else {
            $fail('skip credit preservation');
        }
        $rs = SubscriptionLifecycleService::restoreDeliveryDay($customerId, $skipSub, (int) $openDay['id']);
        if (!empty($rs['ok'])) {
            $ok('skip/restore regression: restore succeeds');
        } else {
            $fail('restore regression');
        }
    } else {
        $skip('skip/restore regression', 'no second scheduled day in fixture window');
    }
} catch (Throwable $e) {
    $fail('exception', $e->getMessage());
} finally {
    p1Cleanup($pdo, $prefix);
    PaymentHttp::$testHandler = null;
}

echo PHP_EOL . "Phase1 summary: passed={$passed} failed={$failed} skipped={$skipped}" . PHP_EOL;
exit($failed > 0 ? 1 : 0);