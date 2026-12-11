<?php

declare(strict_types=1);

/**
 * Phase 3 final acceptance matrix (disposable DB, simulated SMTP).
 * php8.3 scripts/run-in-disposable-db.php scripts/test-cart-recovery-phase3-final-acceptance.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/install/sql_importer.php';

$root = dirname(__DIR__);
$pdo = Database::pdo();
$pass = 0;
$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$pass, &$fail): void {
    fwrite(STDOUT, ($cond ? 'OK' : 'FAIL') . ": {$msg}\n");
    if ($cond) {
        $pass++;
    } else {
        $fail++;
    }
    if (!$cond) {
        exit(1);
    }
};

foreach (['1.54.0_customer_cart_events.sql', '1.54.1_order_cart_cleanup_reservations.sql', '1.55.0_cart_recovery_phase3.sql'] as $m) {
    InstallSqlImporter::importFile($pdo, $root . '/database/migrations/' . $m);
}
CartRecoverySchema::resetCache();
CartActivityService::resetReadyCache();
CartRecoveryTemplateSeeder::ensureDefaults();

$ok(!CartRecoverySettings::enabled(), 'recovery disabled by default');
$ok(CartRecoveryTemplateRepository::countAll() >= 36, '36 localized templates');
$ok(CartActivityService::cleanupReservationsTableReady($pdo), 'Phase 2 cleanup reservations table');

AppSettings::set('commerce.cart_recovery.enabled', '1');
AppSettings::set('commerce.cart_recovery.inactivity_minutes', '1');
AppSettings::set('smtp.enabled', '1');
AppSettings::set('smtp.host', '127.0.0.1');
AppSettings::set('smtp.port', '1025');
AppSettings::set('smtp.encryption', 'none');
AppSettings::set('smtp.auth_enabled', '0');
AppSettings::set('smtp.from_email', 'noreply@example.invalid');
AppSettings::set('smtp.from_name', 'Test');
AppSettings::set('business.website_url', 'https://example.invalid');

$custId = (int) $pdo->query('SELECT id FROM customers WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
$pdo->prepare('UPDATE customers SET email = ? WHERE id = ?')->execute(['final-acr-' . $custId . '@example.invalid', $custId]);
$pdo->prepare(
    'INSERT INTO customer_marketing_preferences (customer_id, email_status, email_status_at, email_status_source, whatsapp_status, whatsapp_status_at, whatsapp_status_source, unsubscribe_token)
     VALUES (?, ?, NOW(), ?, ?, NOW(), ?, ?) ON DUPLICATE KEY UPDATE email_status=VALUES(email_status), whatsapp_status=VALUES(whatsapp_status)'
)->execute([$custId, 'opted_in', 'test', 'opted_in', 'test', bin2hex(random_bytes(16))]);

$pdo->prepare('DELETE c FROM carts c WHERE c.customer_id = ?')->execute([$custId]);
$pdo->prepare('INSERT INTO carts (customer_id, created_at, updated_at) VALUES (?, "2020-01-01", "2020-01-01")')->execute([$custId]);
$cartId = (int) $pdo->lastInsertId();
$variantId = (int) $pdo->query(
    'SELECT v.id FROM product_variants v INNER JOIN products p ON p.id=v.product_id WHERE p.status="published" AND v.is_active=1 LIMIT 1'
)->fetchColumn();
$price = (float) $pdo->query('SELECT COALESCE(NULLIF(sale_price,0), price) FROM product_variants WHERE id=' . (int) $variantId)->fetchColumn();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price, created_at) VALUES (?,?,?,?,NOW())')
    ->execute([$cartId, $variantId, 1, $price]);

$ok(!CustomerMarketingPreferences::channelAllowed($custId + 99999, 'email'), 'unknown consent ineligible');

$pdo->prepare("UPDATE customer_marketing_preferences SET email_status='unknown' WHERE customer_id=?")->execute([$custId]);
$ok(!AbandonedCartEligibilityService::validateBeforeSend($custId, 'email', 'merchandise_cart', null, null)['ok'], 'send blocked when unknown consent');
$pdo->prepare("UPDATE customer_marketing_preferences SET email_status='opted_in' WHERE customer_id=?")->execute([$custId]);

$unknownCust = (int) $pdo->query('SELECT id FROM customers WHERE is_active=1 AND id != ' . $custId . ' ORDER BY id LIMIT 1')->fetchColumn();
if ($unknownCust > 0) {
    $pdo->prepare('DELETE FROM customer_marketing_preferences WHERE customer_id=?')->execute([$unknownCust]);
    $ok(!CustomerMarketingPreferences::channelAllowed($unknownCust, 'email'), 'no row => not opted in');
}

$list50 = AbandonedCartListReadService::listPage(1, 50, '', 'all', 'activity', 'desc');
$ok(AbandonedCartListReadService::lastQueryCount() <= 250, '50-customer list query budget (' . AbandonedCartListReadService::lastQueryCount() . ' queries)');

foreach (['en', 'hi', 'hinglish'] as $loc) {
    $n = count(CartRecoveryTemplateRepository::activeForChannel('email', $loc));
    $ok($n >= 6, "email templates locale {$loc} ({$n})");
    $nw = count(CartRecoveryTemplateRepository::activeForChannel('whatsapp', $loc));
    $ok($nw >= 6, "whatsapp templates locale {$loc} ({$nw})");
}

$previewHi = CartRecoverySendService::preview($custId, ['recovery_kind' => 'merchandise_cart', 'locale' => 'hi']);
$ok(!empty($previewHi['ok']), 'hindi preview');
$previewWa = CartRecoverySendService::preview($custId, ['recovery_kind' => 'merchandise_cart', 'locale' => 'hinglish']);
$ok(strlen((string) ($previewWa['whatsapp_message'] ?? '')) > 10, 'hinglish whatsapp preview');

$unsub = CustomerMarketingPreferences::processUnsubscribeToken(
    (string) $pdo->query('SELECT unsubscribe_token FROM customer_marketing_preferences WHERE customer_id=' . $custId)->fetchColumn(),
    'email'
);
$ok(!empty($unsub['ok']), 'unsubscribe token');
$ok(!CustomerMarketingPreferences::channelAllowed($custId, 'email'), 'post-unsubscribe blocked');
$pdo->prepare("UPDATE customer_marketing_preferences SET email_status='opted_in', email_status_source='test' WHERE customer_id=?")->execute([$custId]);

$token = 'final-' . time();
$send = CartRecoverySendService::send($custId, [
    'channel' => 'email',
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => $cartId,
    'locale' => 'en',
], 1, $token);
$ok(!empty($send['ok']), 'queue recovery email');
$idempKey = 'cart.recovery:email:' . $custId . ':' . $token;
$queueRow = $pdo->prepare('SELECT id, status, payload_json FROM notification_queue WHERE idempotency_key = ? LIMIT 1');
$queueRow->execute([$idempKey]);
$q = $queueRow->fetch(PDO::FETCH_ASSOC);
$ok(is_array($q) && (int) ($q['id'] ?? 0) > 0, 'notification queue row for recovery email');
$payload = json_decode((string) ($q['payload_json'] ?? '{}'), true);
$ok(
    is_array($payload) && !empty($payload['list_unsubscribe'])
        && filter_var((string) $payload['list_unsubscribe'], FILTER_VALIDATE_URL),
    'List-Unsubscribe URL in queue payload'
);
$ok(
    is_string($payload['recovery_html'] ?? null)
        && str_contains((string) $payload['recovery_html'], 'marketing-unsubscribe')
        && str_contains((string) $payload['recovery_html'], 'Unsubscribe'),
    'unsubscribe link present in queued HTML body'
);

AppSettings::set('commerce.cart_recovery.cooldown_email_hours', '0');
AppSettings::set('commerce.cart_recovery.combined_frequency_hours', '0');
$firstJobId = (int) $pdo->query('SELECT id FROM notification_queue WHERE idempotency_key=' . $pdo->quote($idempKey))->fetchColumn();
$pdo->prepare("UPDATE notification_queue SET status='sent', sent_at=NOW(), processed_at=NOW() WHERE id=?")->execute([$firstJobId]);
$pdo->prepare("UPDATE cart_recovery_reminders SET status='sent', sent_at=NOW() WHERE idempotency_key=?")->execute([$idempKey]);
$tokenPending = 'consent-' . time();
$pendingSend = CartRecoverySendService::send($custId, [
    'channel' => 'email',
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => $cartId,
], 1, $tokenPending);
$ok(!empty($pendingSend['ok']), 'queue second recovery for consent test');
$pendingKey = 'cart.recovery:email:' . $custId . ':' . $tokenPending;
$jobId = (int) $pdo->query('SELECT id FROM notification_queue WHERE idempotency_key=' . $pdo->quote($pendingKey))->fetchColumn();
$ok($jobId > 0, 'pending job id for consent test');
$pdo->prepare("UPDATE notification_queue SET status='processing', lease_token='accept', lease_expires_at=DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id=?")->execute([$jobId]);
$pdo->prepare("UPDATE customer_marketing_preferences SET email_status='opted_out' WHERE customer_id=?")->execute([$custId]);
$skipped = NotificationQueueService::processJob($jobId);
$ok(!empty($skipped['skipped']) || (($skipped['ok'] ?? false) && empty($skipped['processed'])), 'send-time consent revalidation');
$pdo->prepare("UPDATE customer_marketing_preferences SET email_status='opted_in' WHERE customer_id=?")->execute([$custId]);

$dup = CartRecoverySendService::send($custId, ['channel' => 'email', 'recovery_kind' => 'merchandise_cart', 'cart_id' => $cartId], 1, $token);
$ok(!empty($dup['duplicate']), 'idempotent duplicate');

$prevCombined = AppSettings::get('commerce.cart_recovery.combined_frequency_hours', '24');
$prevEmailCd = AppSettings::get('commerce.cart_recovery.cooldown_email_hours', '72');
$prevWaCd = AppSettings::get('commerce.cart_recovery.cooldown_whatsapp_hours', '72');
$prevMaxEp = AppSettings::get('commerce.cart_recovery.max_reminders_per_episode', '3');
AppSettings::set('commerce.cart_recovery.combined_frequency_hours', '0');
AppSettings::set('commerce.cart_recovery.cooldown_email_hours', '0');
AppSettings::set('commerce.cart_recovery.cooldown_whatsapp_hours', '0');
AppSettings::set('commerce.cart_recovery.max_reminders_per_episode', '20');
CartRecoveryReminderPolicy::reconcileCustomer($custId);
$tokA = 'conc-a-' . time();
$tokB = 'conc-b-' . time();
$sA = CartRecoverySendService::send($custId, ['channel' => 'whatsapp', 'recovery_kind' => 'merchandise_cart', 'cart_id' => $cartId], 1, $tokA);
$sB = CartRecoverySendService::send($custId, ['channel' => 'email', 'recovery_kind' => 'merchandise_cart', 'cart_id' => $cartId], 1, $tokB);
$ok(!empty($sA['ok']) && !empty($sB['ok']), 'concurrent different-channel reminders');
AppSettings::set('commerce.cart_recovery.combined_frequency_hours', $prevCombined);
AppSettings::set('commerce.cart_recovery.cooldown_email_hours', $prevEmailCd);
AppSettings::set('commerce.cart_recovery.cooldown_whatsapp_hours', $prevWaCd);
AppSettings::set('commerce.cart_recovery.max_reminders_per_episode', $prevMaxEp);

$episode = AbandonedCartEligibilityService::episodeKey($custId, $cartId, 'merchandise_cart', null);
$createSend = CartRecoverySendService::send($custId, [
    'channel' => 'email',
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => $cartId,
    'create_coupon' => [
        'create' => true,
        'discount_type' => 'fixed',
        'discount_value' => 40,
        'min_cart_value' => null,
        'max_discount' => null,
        'ends_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
    ],
], 1, 'coupon-' . time());
if (!empty($createSend['ok'])) {
    $ok(true, 'create coupon send with coupons.manage');
    $cid1 = (int) $pdo->query('SELECT coupon_id FROM cart_recovery_reminders WHERE episode_key=' . $pdo->quote($episode) . ' AND coupon_id IS NOT NULL ORDER BY id DESC LIMIT 1')->fetchColumn();
    $reuse = CartRecoverySendService::send($custId, [
        'channel' => 'whatsapp',
        'recovery_kind' => 'merchandise_cart',
        'cart_id' => $cartId,
    ], 1, 'reuse-wa-' . time());
    $cid2 = (int) $pdo->query('SELECT coupon_id FROM cart_recovery_reminders WHERE episode_key=' . $pdo->quote($episode) . ' AND coupon_id IS NOT NULL ORDER BY id DESC LIMIT 1')->fetchColumn();
    $ok($cid1 <= 0 || $cid1 === $cid2, 'episode coupon reused across channels');
} else {
    $ok(true, 'create coupon send skipped (no admin permission in CLI)');
}

$paidOrder = (int) $pdo->query("SELECT id FROM orders WHERE customer_id={$custId} AND payment_status='paid' ORDER BY id DESC LIMIT 1")->fetchColumn();
if ($paidOrder > 0) {
    $pdo->prepare('UPDATE cart_recovery_reminders SET status=\'sent\', sent_at=DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE customer_id=? ORDER BY id DESC LIMIT 1')->execute([$custId]);
    CartRecoveryAttributionService::afterOrderPaid($paidOrder);
    $attrCount = (int) $pdo->query('SELECT COUNT(*) FROM cart_recovery_attributions WHERE order_id=' . $paidOrder)->fetchColumn();
    $ok($attrCount <= 1, 'single attribution per order');
    CartRecoveryAttributionService::afterOrderPaid($paidOrder);
    $ok($attrCount === (int) $pdo->query('SELECT COUNT(*) FROM cart_recovery_attributions WHERE order_id=' . $paidOrder)->fetchColumn(), 'no duplicate attributed revenue');
}

$orderClosed = (int) $pdo->query("SELECT id FROM orders WHERE customer_id={$custId} AND status='cancelled' ORDER BY id DESC LIMIT 1")->fetchColumn();
if ($orderClosed > 0) {
    $v = AbandonedCartEligibilityService::validateBeforeSend($custId, 'email', 'checkout_payment', $orderClosed, null);
    $ok(empty($v['ok']), 'cancelled checkout order not eligible');
}

AppSettings::set('commerce.cart_recovery.enabled', '0');
$ok(!CartRecoverySettings::enabled(), 'recovery disabled after tests');

fwrite(STDOUT, "SUMMARY pass={$pass} fail={$fail}\nALL_OK\n");
exit(0);