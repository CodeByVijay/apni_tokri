<?php

declare(strict_types=1);

/**
 * Local UI fixture for label print modal (responsive checks). Not linked from admin nav.
 * Allowed only from loopback.
 */
$remote = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($remote, ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit('Not found');
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$orderId = 1;
$cssV = (int) (@filemtime(APNI_TOKRI_ROOT . '/assets/css/apni-tokri.css') ?: 0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Label print modal UI fixture</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(asset_url('assets/css/apni-tokri.css') . (strpos(asset_url('assets/css/apni-tokri.css'), '?') === false ? '?' : '&') . 't=' . time(), ENT_QUOTES, 'UTF-8') ?>">
    <style>
        body { margin: 0; min-height: 100vh; background: #e8efe9; }
        .at-label-print-ui-fixture-banner {
            font: 600 0.8rem/1.4 system-ui, sans-serif;
            text-align: center;
            padding: 0.5rem;
            background: #fef9c3;
            color: #713f12;
            border-bottom: 1px solid #fde68a;
        }
    </style>
</head>
<body class="at-label-print-open">
<p class="at-label-print-ui-fixture-banner">Local UI fixture — printing logic not exercised</p>
<?php
require APNI_TOKRI_ROOT . '/includes/partials/admin/order-label-print-modal.php';
?>
<script src="<?= htmlspecialchars(asset_url('assets/js/admin-label-print-cpcl.js'), ENT_QUOTES, 'UTF-8') ?>" <?= Security::cspNonceAttr() ?>></script>
<script <?= Security::cspNonceAttr() ?>>
(function () {
    var root = document.getElementById('at-label-print-root');
    if (!root) return;
    root.hidden = false;
    var state = root.querySelector('[data-at-label-state]');
    if (state) {
        state.textContent = 'Connected';
        state.setAttribute('data-at-ble-phase', 'connected');
    }
    var dev = root.querySelector('[data-at-label-device-name]');
    if (dev) dev.textContent = 'Connected: Seznik 2in1 Printer-1';
    var qty = root.querySelector('[data-at-label-queue-summary]');
    if (qty) qty.textContent = '1 label';
    var preview = root.querySelector('[data-at-label-preview]');
    var note = root.querySelector('[data-at-label-preview-note]');
    var showOrder = root.querySelector('[data-at-label-show-order-number]');
    var showCustomer = root.querySelector('[data-at-label-show-customer-name]');
    var names = {
        short: 'Bhindi Masala Kit',
        long: 'Chole Preparation Kit with Fresh Chopped Vegetables'
    };
    var productName = names.short;
    function paint() {
        if (!preview || !window.AtLabelCpcl) return;
        var label = {
            product_name: productName,
            net_weight: '4-serving pack',
            mrp_display: 'Rs 61.00/-',
            packed_date: '2026-12-05',
            best_before: '2026-12-07',
            customer_name: 'Vijay Amule',
            order_number: 'VT-261128-FCC519',
            order_id: 99999
        };
        var opts = {
            dpi: 203,
            showOrderNumber: !!(showOrder && showOrder.checked),
            showCustomerName: !!(showCustomer && showCustomer.checked)
        };
        preview.innerHTML = window.AtLabelCpcl.renderPreviewHtml(label, opts);
        if (note) {
            note.textContent = 'Printer-safe preview. Product: ' + productName
                + (opts.showCustomerName ? ' · customer on' : ' · customer off')
                + (opts.showOrderNumber ? ' · order on' : ' · order off');
        }
    }
    if (showOrder) showOrder.addEventListener('change', paint);
    if (showCustomer) showCustomer.addEventListener('change', paint);
    var banner = document.querySelector('.at-label-print-ui-fixture-banner');
    if (banner) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = 'Toggle long product name';
        btn.style.marginLeft = '0.75rem';
        btn.addEventListener('click', function () {
            productName = productName === names.short ? names.long : names.short;
            paint();
        });
        banner.appendChild(btn);
    }
    paint();
    var packed = root.querySelector('[data-at-label-packed-on]');
    var useBy = root.querySelector('[data-at-label-use-by]');
    if (packed) packed.value = '2026-12-05';
    if (useBy) useBy.value = '2026-12-07';
    var start = root.querySelector('[data-at-label-start]');
    if (start) start.disabled = false;
    var connectWrap = root.querySelector('.at-label-print__connect-wrap');
    if (connectWrap) {
        connectWrap.hidden = true;
        connectWrap.setAttribute('data-at-bar-managed', '1');
    }
})();
</script>
</body>
</html>