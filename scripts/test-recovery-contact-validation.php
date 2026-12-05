<?php

declare(strict_types=1);

/**
 * Recovery contact resolution — profile email/mobile vs send/preview (disposable DB).
 * php8.3 scripts/run-in-disposable-db.php scripts/test-recovery-contact-validation.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/install/sql_importer.php';

$ok = static function (bool $pass, string $label): void {
    echo ($pass ? 'OK  ' : 'FAIL') . ' ' . $label . PHP_EOL;
    if (!$pass) {
        exit(1);
    }
};

$root = dirname(__DIR__);
$pdo = Database::pdo();
foreach (['1.54.0_customer_cart_events.sql', '1.54.1_order_cart_cleanup_reservations.sql', '1.55.0_cart_recovery_phase3.sql'] as $m) {
    InstallSqlImporter::importFile($pdo, $root . '/database/migrations/' . $m);
}
CartRecoverySchema::resetCache();
CartRecoveryTemplateSeeder::ensureDefaults();
AppSettings::set('commerce.cart_recovery.enabled', '1');
AppSettings::set('commerce.cart_recovery.inactivity_minutes', '1');
AppSettings::set('commerce.cart_recovery.cooldown_email_hours', '0');
AppSettings::set('commerce.cart_recovery.cooldown_whatsapp_hours', '0');
AppSettings::set('commerce.cart_recovery.combined_frequency_hours', '0');
AppSettings::set('commerce.cart_recovery.max_reminders_per_episode', '10');

$variantId = (int) $pdo->query(
    'SELECT v.id FROM product_variants v INNER JOIN products p ON p.id=v.product_id WHERE p.status="published" AND v.is_active=1 LIMIT 1'
)->fetchColumn();
$ok($variantId > 0, 'variant fixture');
$price = (float) $pdo->query('SELECT COALESCE(NULLIF(sale_price,0), price) FROM product_variants WHERE id=' . $variantId)->fetchColumn();

$seedCustomer = static function (string $mobile, ?string $email) use ($pdo, $variantId, $price): int {
    $pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
    $pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([$mobile, 'Contact Test', $email]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO customer_marketing_preferences (customer_id, email_status, email_status_at, email_status_source, whatsapp_status, whatsapp_status_at, whatsapp_status_source, unsubscribe_token)
         VALUES (?,?,NOW(),?,?,NOW(),?,?)
         ON DUPLICATE KEY UPDATE email_status=VALUES(email_status), whatsapp_status=VALUES(whatsapp_status)'
    )->execute([$id, 'opted_in', 'test', 'opted_in', 'test', bin2hex(random_bytes(16))]);
    $pdo->prepare('DELETE c FROM carts c WHERE c.customer_id = ?')->execute([$id]);
    $pdo->prepare('INSERT INTO carts (customer_id, created_at, updated_at) VALUES (?, ?, ?)')->execute([$id, '2020-01-01', '2020-01-01']);
    $cartId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price, created_at) VALUES (?,?,?,?,NOW())')
        ->execute([$cartId, $variantId, 1, $price]);

    return $id;
};

$parsed = CartRecoveryAdminService::parseSendInput([
    'locale' => 'en',
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => '1',
    'template_mode' => 'smart',
]);
$ok(!array_key_exists('email', $parsed) && !array_key_exists('mobile', $parsed), 'parseSendInput omits empty contact overrides');

$custBoth = $seedCustomer('9811200001', '  both@EXAMPLE.com  ');
$contacts = CartRecoverySendService::customerContacts($custBoth);
$ok($contacts['email'] === 'both@example.com' && $contacts['email_ready'], 'email normalized from profile');
$ok($contacts['mobile'] === '9811200001' && $contacts['mobile_ready'], 'mobile from profile');
$ok(str_contains((string) $contacts['mobile_masked'], '+91 98'), 'mobile masked');

$input = CartRecoveryAdminService::parseSendInput(['locale' => 'en', 'recovery_kind' => 'merchandise_cart', 'cart_id' => '1']);
$ok(CartRecoverySendService::resolveEmailForSend($custBoth, $input) === 'both@example.com', 'send resolves profile email when post omits email');
$ok(CartRecoverySendService::resolveMobileForSend($custBoth, $input) === '9811200001', 'send resolves profile mobile');

$preview = CartRecoverySendService::preview($custBoth, array_merge($input, ['recovery_kind' => 'merchandise_cart']));
$ok(!empty($preview['ok']) && !empty($preview['contacts']['email_ready']), 'preview succeeds with contacts');

$emailSend = CartRecoverySendService::send($custBoth, array_merge($input, [
    'channel' => 'email',
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => (int) $pdo->query('SELECT id FROM carts WHERE customer_id=' . $custBoth . ' LIMIT 1')->fetchColumn(),
]), 1, 'contact-email-' . time());
$ok(!empty($emailSend['ok']), 'email queue with profile email' . (empty($emailSend['message']) ? '' : ' — ' . $emailSend['message']));

$waSend = CartRecoverySendService::send($custBoth, array_merge($input, [
    'channel' => 'whatsapp',
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => (int) $pdo->query('SELECT id FROM carts WHERE customer_id=' . $custBoth . ' LIMIT 1')->fetchColumn(),
]), 1, 'contact-wa-' . time());
$ok(!empty($waSend['ok']) && str_contains((string) ($waSend['whatsapp_url'] ?? ''), 'wa.me/919811200001'), 'whatsapp url uses 91 prefix');

$custEmailOnly = $seedCustomer('9811200002', 'only@example.invalid');
$pdo->prepare('UPDATE customers SET mobile = ? WHERE id = ?')->execute(['', $custEmailOnly]);
$contactsEo = CartRecoverySendService::customerContacts($custEmailOnly);
$ok($contactsEo['email_ready'] && !$contactsEo['mobile_ready'], 'email-only customer');
$waFail = CartRecoverySendService::send($custEmailOnly, array_merge($input, [
    'channel' => 'whatsapp',
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => (int) $pdo->query('SELECT id FROM carts WHERE customer_id=' . $custEmailOnly . ' LIMIT 1')->fetchColumn(),
]), 1, 'contact-wa-fail-' . time());
$ok(empty($waFail['ok']), 'whatsapp blocked without mobile');
$previewEo = CartRecoverySendService::preview($custEmailOnly, array_merge($input, ['recovery_kind' => 'merchandise_cart']));
$ok(!empty($previewEo['ok']), 'preview still works email-only');

$custMobileOnly = $seedCustomer('9811200003', null);
$pdo->prepare('UPDATE customers SET email = ? WHERE id = ?')->execute(['not-an-email', $custMobileOnly]);
$contactsMo = CartRecoverySendService::customerContacts($custMobileOnly);
$ok(!$contactsMo['email_ready'] && $contactsMo['mobile_ready'], 'mobile-only customer');
$emailFail = CartRecoverySendService::send($custMobileOnly, array_merge($input, [
    'channel' => 'email',
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => (int) $pdo->query('SELECT id FROM carts WHERE customer_id=' . $custMobileOnly . ' LIMIT 1')->fetchColumn(),
]), 1, 'contact-email-fail-' . time());
$ok(empty($emailFail['ok']), 'email blocked without valid email');
$waMo = CartRecoverySendService::send($custMobileOnly, array_merge($input, [
    'channel' => 'whatsapp',
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => (int) $pdo->query('SELECT id FROM carts WHERE customer_id=' . $custMobileOnly . ' LIMIT 1')->fetchColumn(),
]), 1, 'contact-wa-mo-' . time());
$ok(!empty($waMo['ok']), 'whatsapp works mobile-only');

$custNone = $seedCustomer('9811200004', '');
$pdo->prepare('UPDATE customers SET email = NULL, mobile = ? WHERE id = ?')->execute(['invalid', $custNone]);
$contactsNone = CartRecoverySendService::customerContacts($custNone);
$ok(!$contactsNone['email_ready'] && !$contactsNone['mobile_ready'], 'invalid/missing contacts');
$previewNone = CartRecoverySendService::preview($custNone, array_merge($input, ['recovery_kind' => 'merchandise_cart']));
$ok(!empty($previewNone['ok']), 'preview without contact info');

AppSettings::set('commerce.cart_recovery.enabled', '0');
foreach (['9811200001', '9811200002', '9811200003', '9811200004'] as $m) {
    $pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$m]);
}
echo "All recovery contact validation checks passed.\n";