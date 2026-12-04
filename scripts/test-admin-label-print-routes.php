<?php

declare(strict_types=1);

/**
 * CLI: verify label-printer UI is gated to order/invoice detail pages only.
 * php scripts/test-admin-label-print-routes.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/admin/label_print_assets.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
$cases = [
    ['/admin/orders/index.php', false],
    ['/admin/orders/view.php', true],
    ['/admin/orders/view', true],
    ['/admin/invoices/index.php', false],
    ['/admin/invoices/view.php', true],
    ['/admin/invoices/view', true],
    ['/admin/dashboard.php', false],
    ['/admin/products/index.php', false],
    ['/veggie_tokri/admin/orders/view', true],
    ['/veggie_tokri/admin/invoices/view.php', true],
    ['/xampp/htdocs/Apni_Tokri/admin/orders/view.php', true],
    ['/xampp/htdocs/Apni_Tokri/admin/orders/index.php', false],
];

foreach ($cases as [$script, $expectAllowed]) {
    $_SERVER['SCRIPT_NAME'] = $script;
    $_SERVER['REQUEST_URI'] = $script;
    $route = admin_label_print_resolve_admin_script_route();
    $onPage = admin_label_print_on_allowed_page();
    $ok = $onPage === $expectAllowed;
    echo ($ok ? 'OK' : 'FAIL') . ': SCRIPT_NAME=' . $script . ' → route=' . $route . ' allowed=' . ($onPage ? 'yes' : 'no') . PHP_EOL;
    if (!$ok) {
        ++$fail;
    }
}

echo ($fail === 0 ? 'ALL OK' : "FAILURES: $fail") . PHP_EOL;
exit($fail === 0 ? 0 : 1);