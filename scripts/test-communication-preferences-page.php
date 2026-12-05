<?php

declare(strict_types=1);

/**
 * Customer communication preferences page: saves, unsubscribe, markup copy.
 * php8.3 scripts/run-in-disposable-db.php scripts/test-communication-preferences-page.php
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
CustomerMarketingPreferences::resetTableReadyCache();

$mobile = '9811188801';
$pdo->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
$pdo->prepare('INSERT INTO customers (mobile, name, email) VALUES (?, ?, ?)')->execute([$mobile, 'Pref Test', 'pref-test@example.com']);
$custId = (int) $pdo->lastInsertId();
CustomerMarketingPreferences::ensureRow($custId);

$saveWaOnly = CustomerMarketingPreferences::saveFromCustomerAccount($custId, ['whatsapp_recovery_opt_in' => '1']);
$ok(!empty($saveWaOnly['ok']), 'save whatsapp on only');
$row = CustomerMarketingPreferences::forCustomer($custId);
$ok($row['email_status'] === CustomerMarketingPreferences::STATUS_OPTED_OUT, 'email off when absent from post');
$ok($row['whatsapp_status'] === CustomerMarketingPreferences::STATUS_OPTED_IN, 'whatsapp on');

$saveEmailOnly = CustomerMarketingPreferences::saveFromCustomerAccount($custId, ['email_recovery_opt_in' => '1']);
$ok(!empty($saveEmailOnly['ok']), 'save email on only');
$row = CustomerMarketingPreferences::forCustomer($custId);
$ok($row['email_status'] === CustomerMarketingPreferences::STATUS_OPTED_IN, 'email on');
$ok($row['whatsapp_status'] === CustomerMarketingPreferences::STATUS_OPTED_OUT, 'whatsapp off when absent from post');

$token = (string) ($row['unsubscribe_token'] ?? '');
$ok($token !== '', 'unsubscribe token exists');
$unsub = CustomerMarketingPreferences::processUnsubscribeToken($token, 'email');
$ok(!empty($unsub['ok']), 'unsubscribe email via token');
$row = CustomerMarketingPreferences::forCustomer($custId);
$ok($row['email_status'] === CustomerMarketingPreferences::STATUS_OPTED_OUT, 'email opted out after unsubscribe');

$page = file_get_contents($root . '/my-marketing-preferences.php');
$ok(is_string($page), 'preferences page readable');
$mustHave = [
    'Communication preferences',
    'hear from Veggie Tokri.',
    'Email updates',
    'Receive exclusive offers, product updates and cart reminders.',
    'WhatsApp updates',
    'Receive special offers and helpful shopping reminders.',
    'Your preferences, your choice',
    'Essential order, payment and account updates are managed separately.',
    'Save preferences',
    'at-switch',
    'email_recovery_opt_in',
    'whatsapp_recovery_opt_in',
    'CmsPageService::publicPageUrl(\'privacy-policy\')',
];
foreach ($mustHave as $needle) {
    $ok(str_contains($page, $needle), 'page contains: ' . $needle);
}
$mustNot = [
    'store owner',
    'delivery is not automatic',
    'marketing recovery',
    'Marketing preferences —',
];
foreach ($mustNot as $bad) {
    $ok(!str_contains(strtolower($page), strtolower($bad)), 'page avoids: ' . $bad);
}

$shell = file_get_contents($root . '/includes/partials/account-shell-start.php');
$ok(is_string($shell) && str_contains($shell, "'Communication', 'mail'"), 'account nav label Communication');

$pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$custId]);
echo "All communication preferences page checks passed.\n";