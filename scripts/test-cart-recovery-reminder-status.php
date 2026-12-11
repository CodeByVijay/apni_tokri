<?php

declare(strict_types=1);

/**
 * Cart recovery reminder status, cooldown, queue worker, and retry (mocked / isolated).
 * php8.3 scripts/run-in-disposable-db.php scripts/test-cart-recovery-reminder-status.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/install/sql_importer.php';

$root = dirname(__DIR__);
$pdo = Database::pdo();
foreach (['1.54.0_customer_cart_events.sql', '1.54.1_order_cart_cleanup_reservations.sql', '1.55.0_cart_recovery_phase3.sql'] as $m) {
    InstallSqlImporter::importFile($pdo, $root . '/database/migrations/' . $m);
}
CartRecoverySchema::resetCache();
$ok = static function (bool $cond, string $label): void {
    echo ($cond ? 'OK' : 'FAIL') . ' ' . $label . "\n";
    if (!$cond) {
        exit(1);
    }
};

AppSettings::set('commerce.cart_recovery.enabled', '1');
CartRecoveryTemplateSeeder::ensureDefaults();
AppSettings::set('commerce.cart_recovery.inactivity_minutes', '1');
AppSettings::set('business.website_url', 'https://example.invalid');

$custId = (int) $pdo->query('SELECT id FROM customers WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
$pdo->prepare('UPDATE customers SET email = ? WHERE id = ?')->execute(['rc-status-' . $custId . '@example.invalid', $custId]);
$pdo->prepare(
    'INSERT INTO customer_marketing_preferences (customer_id, email_status, whatsapp_status, unsubscribe_token)
     VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE email_status=VALUES(email_status), whatsapp_status=VALUES(whatsapp_status)'
)->execute([$custId, 'opted_in', 'opted_in', bin2hex(random_bytes(16))]);
$pdo->prepare('DELETE c FROM carts c WHERE c.customer_id = ?')->execute([$custId]);
$pdo->prepare('INSERT INTO carts (customer_id, created_at, updated_at) VALUES (?, "2020-01-01", "2020-01-01")')->execute([$custId]);
$cartId = (int) $pdo->lastInsertId();
$variantId = (int) $pdo->query(
    'SELECT v.id FROM product_variants v INNER JOIN products p ON p.id=v.product_id WHERE p.status="published" AND v.is_active=1 LIMIT 1'
)->fetchColumn();
$price = (float) $pdo->query('SELECT COALESCE(NULLIF(sale_price,0), price) FROM product_variants WHERE id=' . (int) $variantId)->fetchColumn();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price, created_at) VALUES (?,?,?,?,NOW())')
    ->execute([$cartId, $variantId, 2, $price]);

$prevCd = AppSettings::get('commerce.cart_recovery.cooldown_email_hours', '24');
$prevCombined = AppSettings::get('commerce.cart_recovery.combined_frequency_hours', '0');
AppSettings::set('commerce.cart_recovery.cooldown_email_hours', '24');
AppSettings::set('commerce.cart_recovery.combined_frequency_hours', '0');

$token = 'status-' . time();
$send = CartRecoverySendService::send($custId, [
    'channel' => 'email',
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => $cartId,
], 1, $token);
$ok(!empty($send['ok']), 'first email queued');
$reminderId = (int) ($send['reminder_id'] ?? 0);
$ok($reminderId > 0, 'reminder id');

$ok(CartRecoveryReminderPolicy::successfulCount($custId) === 0, 'queued does not count as successful');

$gate = CartRecoveryReminderPolicy::sendGate($custId, 'email');
$ok(empty($gate['ok']) && ($gate['code'] ?? '') === 'pending_email', 'duplicate blocked while pending');

$token2 = 'status2-' . time();
$blocked = CartRecoverySendService::send($custId, [
    'channel' => 'email',
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => $cartId,
], 1, $token2);
$ok(empty($blocked['ok']) && str_contains((string) ($blocked['message'] ?? ''), 'queued'), 'send returns pending message not generic cooldown');

$idempKey = 'cart.recovery:email:' . $custId . ':' . $token;
$jobId = (int) $pdo->query(
    'SELECT id FROM notification_queue WHERE idempotency_key = ' . $pdo->quote($idempKey)
)->fetchColumn();
$ok($jobId > 0, 'queue job exists');

$pdo->prepare(
    "UPDATE notification_queue SET status = 'processing', lease_token = 'test-lease',
     lease_expires_at = DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id = ?"
)->execute([$jobId]);

$check = AbandonedCartEligibilityService::validateAtQueueSend($custId, 'merchandise_cart', null);
$ok(!empty($check['ok']), 'queue send-time validation does not self-block on pending reminder');

$pdo->prepare("UPDATE notification_queue SET status = 'failed', error_message = 'smtp_failed', processed_at = NOW() WHERE id = ?")
    ->execute([$jobId]);
CartRecoveryReminderPolicy::syncReminderAfterQueueFailure($reminderId, 'Delivery failed.', true);
$st = (string) $pdo->query('SELECT status FROM cart_recovery_reminders WHERE id = ' . $reminderId)->fetchColumn();
$ok($st === 'failed', 'reminder marked failed after permanent queue failure');

$ok(CartRecoveryReminderPolicy::successfulCount($custId) === 0, 'failed does not count toward successful sends');

$retry = CartRecoverySendService::retryFailedEmail($reminderId, 1);
$ok(!empty($retry['ok']), 'retry failed email reuses queue job');
$pdo->prepare("UPDATE cart_recovery_reminders SET status = 'sent', sent_at = NOW() WHERE id = ?")
    ->execute([$reminderId]);
$ok(CartRecoveryReminderPolicy::successfulCount($custId) === 1, 'sent counts toward successful');

$gateCd = CartRecoveryReminderPolicy::sendGate($custId, 'email');
$ok(empty($gateCd['ok']) && ($gateCd['code'] ?? '') === 'channel_cooldown', 'cooldown after successful send');

AppSettings::set('commerce.cart_recovery.cooldown_email_hours', $prevCd);
AppSettings::set('commerce.cart_recovery.combined_frequency_hours', $prevCombined);
AppSettings::set('commerce.cart_recovery.enabled', '0');

// smtp_accepted is pending for cooldown, promoted to sent when queue is sent
$beforeSmtpAcc = CartRecoveryReminderPolicy::successfulCount($custId);
$pdo->prepare(
    "INSERT INTO notification_queue (event_type, channel, recipient, recipient_ref, template_key, payload_json, status, idempotency_key, max_attempts)
     VALUES ('cart.recovery','email','t@example.invalid',?,'cart.recovery.email','{}','sent', ?, 5)"
)->execute(['customer:' . $custId, 'nq-smtp-' . time()]);
$nqId = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO cart_recovery_reminders (customer_id, episode_key, channel, status, idempotency_key, notification_queue_id)
     VALUES (?, 'cart:smtp-test', 'email', 'smtp_accepted', ?, ?)"
)->execute([$custId, 'smtp-acc-' . time(), $nqId]);
$ok(CartRecoveryReminderPolicy::successfulCount($custId) === $beforeSmtpAcc, 'smtp_accepted alone does not count as successful');
$pdo->prepare(
    "INSERT INTO notification_queue (event_type, channel, recipient, recipient_ref, template_key, payload_json, status, idempotency_key, max_attempts)
     VALUES ('cart.recovery','email','t2@example.invalid',?,'cart.recovery.email','{}','processing', ?, 5)"
)->execute(['customer:' . $custId, 'nq-proc-' . time()]);
$procNq = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO cart_recovery_reminders (customer_id, episode_key, channel, status, idempotency_key, notification_queue_id)
     VALUES (?, 'cart:proc', 'email', 'queued', ?, ?)"
)->execute([$custId, 'proc-' . time(), $procNq]);
AppSettings::set('commerce.cart_recovery.cooldown_email_hours', '0');
$procGate = CartRecoveryReminderPolicy::sendGate($custId, 'email');
$ok(empty($procGate['ok']) && ($procGate['code'] ?? '') === 'pending_email', 'queued/processing blocks duplicate until terminal');
AppSettings::set('commerce.cart_recovery.cooldown_email_hours', '24');
CartRecoveryReminderPolicy::reconcileCustomer($custId);
$ok(
    CartRecoveryReminderPolicy::successfulCount($custId) === $beforeSmtpAcc + 1,
    'smtp_accepted reconciled to sent counts once'
);
$ok(empty(CartRecoveryReminderPolicy::sendGate($custId, 'email')['ok']), 'cooldown still applies after reconcile sent');

$unsub = CustomerMarketingPreferences::requireMarketingUnsubscribeUrl($custId, 'email');
$ok(!empty($unsub['ok']) && str_contains((string) ($unsub['url'] ?? ''), 'marketing-unsubscribe'), 'unsubscribe URL generated');
$prevSite = AppSettings::get('business.website_url', '');
$prevInv = AppSettings::get('invoice.website_url', '');
AppSettings::set('business.website_url', '');
AppSettings::set('invoice.website_url', '');
$bad = CustomerMarketingPreferences::requireMarketingUnsubscribeUrl($custId, 'email');
$ok(empty($bad['ok']) && ($bad['code'] ?? '') === 'store_url_not_configured', 'missing store URL blocks marketing send');
AppSettings::set('business.website_url', $prevSite !== '' ? $prevSite : 'https://example.invalid');
AppSettings::set('invoice.website_url', $prevInv);

echo "All cart recovery reminder status tests passed.\n";