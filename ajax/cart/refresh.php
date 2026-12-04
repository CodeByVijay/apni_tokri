<?php

declare(strict_types=1);

/**
 * Read-only cart totals refresh (offer expiry, no line mutations).
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed', 405);
}
Csrf::requireValid();

$totals = DemoCart::totals();
$data = CouponOfferService::cartAjaxPayload($totals, CouponOfferService::cartPageAjaxOptions());
$data['count'] = DemoCart::itemCount();

Ajax::success($data, 'Cart refreshed');