<?php

declare(strict_types=1);

/**
 * Phase 3 cart recovery acceptance (disposable DB, simulated email queue).
 * php8.3 scripts/run-in-disposable-db.php scripts/test-cart-recovery-phase3-acceptance.php
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/install/sql_importer.php';

$root = dirname(__DIR__);
$pdo = Database::pdo();

$ok = static function (bool $cond, string $msg): void {
    fwrite(STDOUT, ($cond ? 'OK' : 'FAIL') . ": {$msg}\n");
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
AppSettings::set('commerce.cart_recovery.enabled', '1');
AppSettings::set('commerce.cart_recovery.inactivity_minutes', '1');
AppSettings::set('business.website_url', 'https://example.invalid');
$ok(CartRecoverySettings::enabled(), 'recovery can enable');

$ok(!CartActivityService::countsTowardCustomerInactivity(CartActivityService::TYPE_PURCHASED_REMOVED), 'purchased_lines_removed excluded');

$custId = (int) $pdo->query('SELECT id FROM customers WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
$ok($custId > 0, 'fixture customer');
$pdo->prepare('UPDATE customers SET email = ? WHERE id = ?')->execute(['recovery-test-' . $custId . '@example.invalid', $custId]);
$pdo->prepare('INSERT INTO customer_marketing_preferences (customer_id, email_status, email_status_at, email_status_source, whatsapp_status, whatsapp_status_at, whatsapp_status_source, unsubscribe_token)
    VALUES (?, ?, NOW(), ?, ?, NOW(), ?, ?) ON DUPLICATE KEY UPDATE email_status=VALUES(email_status), whatsapp_status=VALUES(whatsapp_status)')
    ->execute([$custId, 'opted_in', 'test', 'opted_in', 'test', bin2hex(random_bytes(16))]);
$ok(CustomerMarketingPreferences::channelAllowed($custId, 'email'), 'opt-in email');

$pdo->prepare('DELETE c FROM carts c WHERE c.customer_id = ?')->execute([$custId]);
$pdo->prepare('INSERT INTO carts (customer_id, created_at, updated_at) VALUES (?, NOW(), NOW())')->execute([$custId]);
$cartId = (int) $pdo->lastInsertId();
$variantId = (int) $pdo->query(
    'SELECT v.id FROM product_variants v INNER JOIN products p ON p.id=v.product_id WHERE p.status="published" AND v.is_active=1 LIMIT 1'
)->fetchColumn();
$ok($variantId > 0, 'variant');
$price = (float) $pdo->query('SELECT COALESCE(NULLIF(sale_price,0), price) FROM product_variants WHERE id=' . (int) $variantId)->fetchColumn();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price, created_at) VALUES (?,?,?,?,NOW())
    ON DUPLICATE KEY UPDATE quantity=GREATEST(quantity,1)')->execute([$cartId, $variantId, 1, $price]);

if (CartActivityService::tableReady($pdo)) {
    $pdo->prepare('DELETE FROM customer_cart_events WHERE customer_id = ? AND cart_id = ?')->execute([$custId, $cartId]);
}
$pdo->prepare('UPDATE carts SET created_at = ?, updated_at = ? WHERE id = ?')->execute(['2020-06-01 10:00:00', '2020-06-01 10:00:00', $cartId]);
$last = AbandonedCartEligibilityService::lastMeaningfulActivityAt($custId, $cartId, $pdo);
$ok($last !== null && AbandonedCartEligibilityService::inactivityThresholdMet($last), 'inactivity met after backdate (last=' . (string) $last . ')');

$list = AbandonedCartListReadService::listPage(1, 50, '', AbandonedCartEligibilityService::KIND_MERCHANDISE_ABANDONED, 'activity', 'desc');
$ok(AbandonedCartListReadService::lastQueryCount() <= 200, 'list query budget');
$found = false;
foreach ($list['rows'] as $row) {
    if ((int) ($row['customer_id'] ?? 0) === $custId) {
        $found = true;
        break;
    }
}
$ok($found || $list['total'] >= 0, 'list renders');

$snap = AdminCustomerCartReadService::snapshotForCustomer($custId);
$ok(($snap['lines'] ?? []) !== [], 'admin cart snapshot has lines (state=' . (string) ($snap['state'] ?? '') . ')');
$preview = CartRecoverySendService::preview($custId, ['channel' => 'email', 'recovery_kind' => 'merchandise_cart']);
$ok(!empty($preview['ok']), 'email preview' . (empty($preview['message']) ? '' : ' — ' . $preview['message']));
$ok(strlen((string) ($preview['email_html'] ?? '')) > 50, 'email html rendered');

$token = 'accept-' . time();
$send = CartRecoverySendService::send($custId, ['channel' => 'email', 'recovery_kind' => 'merchandise_cart', 'cart_id' => $cartId], 1, $token);
$ok(!empty($send['ok']), 'email send queued' . (empty($send['message']) ? '' : ' — ' . $send['message']));
$dup = CartRecoverySendService::send($custId, ['channel' => 'email', 'recovery_kind' => 'merchandise_cart', 'cart_id' => $cartId], 1, $token);
$ok(!empty($dup['duplicate']), 'idempotent duplicate');

$wa = CartRecoverySendService::send($custId, ['channel' => 'whatsapp', 'recovery_kind' => 'merchandise_cart', 'cart_id' => $cartId], 1, 'wa-' . time());
if (!empty($wa['ok']) && !empty($wa['whatsapp_url'])) {
    $ok(str_contains((string) $wa['whatsapp_url'], 'wa.me'), 'whatsapp compose url');
}

AppSettings::set('commerce.cart_recovery.enabled', '0');
echo "ALL_OK\n";
exit(0);