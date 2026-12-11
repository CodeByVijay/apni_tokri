<?php

declare(strict_types=1);

/**
 * Static regression: quick purchase rate edit on product Cost & pricing.
 *
 * CLI: php scripts/test-material-purchase-rate-ajax.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

$panel = file_get_contents(dirname(__DIR__) . '/includes/partials/admin/product-pricing-panel.php') ?: '';
$js = file_get_contents(dirname(__DIR__) . '/assets/js/admin.js') ?: '';
$ajax = file_get_contents(dirname(__DIR__) . '/admin/ajax/material-purchase-rate.php') ?: '';

$ok(str_contains($panel, 'data-at-edit-material-rate'), 'pricing panel exposes edit rate control');
$ok(str_contains($panel, 'at-material-rate-modal'), 'pricing panel includes rate modal');
$ok(str_contains($panel, 'data-at-ajax-material-rate'), 'pricing panel declares ajax endpoint url');
$ok(str_contains($js, 'initAdminMaterialRateModal'), 'admin.js initializes rate modal');
$ok(str_contains($ajax, 'PricingRateUpdates::bulkSave'), 'ajax endpoint uses central bulkSave');
$ok(str_contains($ajax, 'expected_rate'), 'ajax endpoint requires expected rate for stale protection');
$ok(str_contains($js, 'atPricingReviewMarkStaleAfterRateUpdate'), 'admin.js marks stale review rows after rate update');
$ok(str_contains($js, 'Purchase rate updated. Please calculate prices again.'), 'admin.js shows recalculate toast');
$ok(is_file(dirname(__DIR__) . '/admin/ajax/material-purchase-rate.php'), 'ajax endpoint file exists');

exit($fail === 0 ? 0 : 1);