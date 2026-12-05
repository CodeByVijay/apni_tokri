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
    if (preview) {
        preview.innerHTML = '<article class="at-label-preview__card at-label-v2">'
            + '<header class="at-label-v2__header"><p class="at-label-v2__header-tag">FRESHLY PACKED FOR</p>'
            + '<p class="at-label-v2__header-main is-emphasis">Priya Sharma</p></header>'
            + '<div class="at-label-v2__product"><span class="at-label-v2__product-line">Chole Preparation Kit</span></div>'
            + '<div class="at-label-v2__metrics"><div class="at-label-v2__metric-box">'
            + '<span class="at-label-v2__metric-label">NET WEIGHT</span><span class="at-label-v2__metric-value">500 g</span></div>'
            + '<div class="at-label-v2__metric-box"><span class="at-label-v2__metric-label">MRP (Incl. taxes)</span>'
            + '<span class="at-label-v2__metric-value">Rs. 79.00</span></div></div>'
            + '<div class="at-label-v2__packed"><span class="at-label-v2__date-label">Packed On</span>'
            + '<span class="at-label-v2__date-value">29/11/2026</span></div>'
            + '<div class="at-label-v2__useby"><span class="at-label-v2__date-label">USE BY</span>'
            + '<span class="at-label-v2__date-value">01/12/2026</span></div></article>';
    }
    var note = root.querySelector('[data-at-label-preview-note]');
    if (note) note.textContent = 'Premium layout fixture (customer header sample).';
    var packed = root.querySelector('[data-at-label-packed-on]');
    var useBy = root.querySelector('[data-at-label-use-by]');
    if (packed) packed.value = '2026-11-29';
    if (useBy) useBy.value = '2026-12-01';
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