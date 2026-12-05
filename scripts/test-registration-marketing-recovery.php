<?php

declare(strict_types=1);

/**
 * Registration marketing opt-in, preview without consent, send channel consent, admin prefs.
 * php8.3 scripts/run-in-disposable-db.php scripts/test-registration-marketing-recovery.php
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
CustomerMarketingPreferences::resetTableReadyCache();
CartRecoveryTemplateSeeder::ensureDefaults();

AppSettings::set('commerce.cart_recovery.enabled', '1');
AppSettings::set('commerce.cart_recovery.inactivity_minutes', '1');
AppSettings::set('commerce.cart_recovery.cooldown_email_hours', '0');
AppSettings::set('commerce.cart_recovery.cooldown_whatsapp_hours', '0');
AppSettings::set('commerce.cart_recovery.combined_frequency_hours', '0');
AppSettings::set('commerce.cart_recovery.max_reminders_per_episode', '5');

$mobile = '9811199901';
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
$pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([$mobile, 'Mkt Test', 'mkt-test@example.com']);
$custId = (int) $pdo->lastInsertId();

CustomerMarketingPreferences::applyNewCustomerRegistrationDefaults($custId);
$row = CustomerMarketingPreferences::forCustomer($custId);
$ok($row !== null && $row['email_status'] === CustomerMarketingPreferences::STATUS_OPTED_IN, 'new customer default email opted in');
$ok($row['whatsapp_status'] === CustomerMarketingPreferences::STATUS_OPTED_IN, 'new customer default whatsapp opted in');
$ok(($row['email_status_source'] ?? '') === CustomerMarketingPreferences::SOURCE_REGISTRATION_DEFAULT, 'source registration_default');

// Full OTP registration: new customer defaults; legacy completion does not apply defaults.
$mobileReg = '9811199902';
$pdo->prepare('DELETE FROM customer_registration_consents WHERE customer_id IN (SELECT id FROM customers WHERE mobile=?)')->execute([$mobileReg]);
$pdo->prepare('DELETE FROM customer_marketing_preferences WHERE customer_id IN (SELECT id FROM customers WHERE mobile=?)')->execute([$mobileReg]);
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobileReg]);
$pdo->prepare(
    'INSERT INTO customer_otp_attempts (mobile, otp_hash, expires_at, ip_address)
     VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE), ?)'
)->execute([$mobileReg, password_hash('246810', PASSWORD_DEFAULT), '127.0.0.1']);
$resTermsOnly = CustomerAuth::verifyOtpWithRegistration($mobileReg, '246810', [
    'name' => 'Terms Only',
    'email' => 'terms-only@example.test',
    'consent' => '1',
]);
$ok(!empty($resTermsOnly['ok']), 'OTP register new customer');
$cidTerms = (int) ($resTermsOnly['customer_id'] ?? 0);
$rowTerms = CustomerMarketingPreferences::forCustomer($cidTerms);
$ok($rowTerms !== null && $rowTerms['email_status'] === CustomerMarketingPreferences::STATUS_OPTED_IN, 'OTP new customer email opted in');
$ok($rowTerms['whatsapp_status'] === CustomerMarketingPreferences::STATUS_OPTED_IN, 'OTP new customer whatsapp opted in');
$ok(($rowTerms['email_status_source'] ?? '') === CustomerMarketingPreferences::SOURCE_REGISTRATION_DEFAULT, 'OTP registration_default source');
$ok(CustomerMarketingPreferences::channelAllowed($cidTerms, 'email'), 'registration default allows email recovery send gate');

$disableEmail = CustomerMarketingPreferences::saveFromCustomerAccount($cidTerms, [
    'whatsapp_recovery_opt_in' => '1',
]);
$ok(!empty($disableEmail['ok']), 'customer disables email channel');
$rowPartial = CustomerMarketingPreferences::forCustomer($cidTerms);
$ok($rowPartial['email_status'] === CustomerMarketingPreferences::STATUS_OPTED_OUT, 'email opted out');
$ok($rowPartial['whatsapp_status'] === CustomerMarketingPreferences::STATUS_OPTED_IN, 'whatsapp still opted in');
$ok(($rowPartial['email_status_source'] ?? '') === 'customer_account', 'email source customer_account after change');

$pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile=?')->execute([$mobileReg]);
$pdo->prepare(
    'INSERT INTO customer_otp_attempts (mobile, otp_hash, expires_at, ip_address)
     VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE), ?)'
)->execute([$mobileReg, password_hash('112233', PASSWORD_DEFAULT), '127.0.0.1']);
$resReLogin = CustomerAuth::verifyOtpWithRegistration($mobileReg, '112233', []);
$ok(!empty($resReLogin['ok']), 'returning OTP login after partial opt-out');
$rowAfterLogin = CustomerMarketingPreferences::forCustomer($cidTerms);
$ok($rowAfterLogin['email_status'] === CustomerMarketingPreferences::STATUS_OPTED_OUT, 'login preserves email opt-out');
$ok($rowAfterLogin['whatsapp_status'] === CustomerMarketingPreferences::STATUS_OPTED_IN, 'login preserves whatsapp opt-in');

$pdo->prepare("UPDATE customer_marketing_preferences SET email_status='opted_out', whatsapp_status='opted_out', email_status_source='customer_account', whatsapp_status_source='customer_account' WHERE customer_id=?")->execute([$custId]);
$login = CustomerOtpRegistration::completeAfterOtp($mobile, []);
$ok(!empty($login['ok']), 'returning login');
$row2 = CustomerMarketingPreferences::forCustomer($custId);
$ok($row2 !== null && $row2['email_status'] === CustomerMarketingPreferences::STATUS_OPTED_OUT, 'login does not reset email pref');

$pdo->prepare('DELETE c FROM carts c WHERE c.customer_id = ?')->execute([$custId]);
$pdo->prepare('INSERT INTO carts (customer_id, created_at, updated_at) VALUES (?, NOW(), NOW())')->execute([$custId]);
$cartId = (int) $pdo->lastInsertId();
$variantId = (int) $pdo->query(
    'SELECT v.id FROM product_variants v INNER JOIN products p ON p.id=v.product_id WHERE p.status="published" AND v.is_active=1 LIMIT 1'
)->fetchColumn();
$ok($variantId > 0, 'variant exists');
$price = (float) $pdo->query('SELECT COALESCE(NULLIF(sale_price,0), price) FROM product_variants WHERE id=' . (int) $variantId)->fetchColumn();
$pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price, created_at) VALUES (?,?,?,?,NOW())
    ON DUPLICATE KEY UPDATE quantity=GREATEST(quantity,1)')->execute([$cartId, $variantId, 2, $price]);
$pdo->prepare('UPDATE carts SET created_at = ?, updated_at = ? WHERE id = ?')->execute(['2020-06-01 10:00:00', '2020-06-01 10:00:00', $cartId]);

$pdo->prepare('UPDATE customers SET email = ? WHERE id = ?')->execute(['mkt-wa-' . $custId . '@example.invalid', $custId]);
$pdo->prepare("UPDATE customer_marketing_preferences SET email_status='opted_out', whatsapp_status='opted_in' WHERE customer_id=?")->execute([$custId]);

$preview = CartRecoverySendService::preview($custId, [
    'recovery_kind' => 'merchandise_cart',
    'cart_id' => $cartId,
    'locale' => 'en',
]);
$ok(!empty($preview['ok']), 'preview when email opted out' . (empty($preview['message']) ? '' : ' — ' . $preview['message']));
$ok(strlen((string) ($preview['whatsapp_message'] ?? '')) > 10, 'whatsapp preview rendered');
$ok(!AbandonedCartEligibilityService::validateBeforeSend($custId, 'email', 'merchandise_cart', null, null)['ok'], 'email send blocked when opted out');
$ok(AbandonedCartEligibilityService::validateBeforeSend($custId, 'whatsapp', 'merchandise_cart', null, null)['ok'], 'whatsapp send allowed when opted in');

$pdo->prepare("UPDATE customer_marketing_preferences SET email_status='opted_in' WHERE customer_id=?")->execute([$custId]);
$adminRes = CustomerMarketingPreferences::saveFromAdmin($custId, ['email_recovery_opt_in' => '1', 'whatsapp_recovery_opt_in' => ''], 1);
$ok(!empty($adminRes['ok']), 'admin save prefs');
$row3 = CustomerMarketingPreferences::forCustomer($custId);
$ok($row3 !== null && $row3['whatsapp_status'] === CustomerMarketingPreferences::STATUS_OPTED_OUT, 'admin opted out whatsapp');
$ok(str_starts_with((string) ($row3['whatsapp_status_source'] ?? ''), 'admin_assisted:'), 'admin source recorded');

$acct = CustomerMarketingPreferences::saveFromCustomerAccount($custId, ['email_recovery_opt_in' => '1', 'whatsapp_recovery_opt_in' => '1']);
$ok(!empty($acct['ok']), 'customer account save prefs');
$row4 = CustomerMarketingPreferences::forCustomer($custId);
$ok($row4['whatsapp_status'] === CustomerMarketingPreferences::STATUS_OPTED_IN, 'customer can opt in whatsapp');

$otpFile = file_get_contents($root . '/verify-otp.php');
$ok(
    is_string($otpFile) && str_contains($otpFile, 'Get order updates, invoices and offers.')
        && !str_contains($otpFile, 'marketing_recovery_opt_in'),
    'verify-otp email helper copy; no marketing checkbox'
);

$js = file_get_contents($root . '/assets/js/admin-cart-recovery.js');
$ok(is_string($js) && !str_contains($js, 'alert(') && str_contains($js, 'showInlineStatus'), 'admin recovery uses inline status');

AppSettings::set('commerce.cart_recovery.enabled', '0');
foreach ([$custId, $cidTerms] as $cleanupId) {
    if ($cleanupId > 0) {
        $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$cleanupId]);
    }
}
$pdo->prepare('DELETE FROM customers WHERE mobile IN (?)')->execute([$mobileReg]);
echo "All registration/marketing/recovery checks passed.\n";