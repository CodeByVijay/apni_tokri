<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Ajax::error('Method not allowed.', 405);
}
Csrf::requireValid();

$marketing = $_POST['marketing'] ?? null;
if (!in_array($marketing, ['0', '1'], true)) {
    Ajax::error('Invalid marketing preference.', 422);
}

$customerId = CustomerAuth::id();
$accountAccepted = false;
if ($customerId !== null) {
    // Do not hold the shopper's PHP session lock while the worker finishes
    // a delivery already in flight for this account.
    session_write_close();
    try {
        $grant = MetaConsent::saveMarketingDecision($customerId, $marketing === '1');
        session_start();
        if (CustomerAuth::id() === $customerId) {
            $_SESSION['meta_marketing_grant'] = $grant;
            $accountAccepted = $grant !== null;
            if ($grant === null) {
                unset($_SESSION['meta_browser_checkout'], $_SESSION['meta_checkout_view']);
            }
        }
    } catch (Throwable $e) {
        error_log('Meta tracking consent could not be saved.');
        Ajax::error('Could not save account tracking preferences. Please try again.', 503);
    }
}

Ajax::success(['essential' => true, 'account_accepted' => $accountAccepted]);
