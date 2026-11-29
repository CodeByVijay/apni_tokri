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
        preview.innerHTML = '<article class="at-label-preview__card"><table class="at-label-preview__table" role="presentation"><tbody>'
            + '<tr class="at-label-preview__row"><th scope="row" class="at-label-preview__cell at-label-preview__cell--label">Product</th>'
            + '<td class="at-label-preview__cell at-label-preview__cell--value">Fresh Tomato — Premium</td></tr>'
            + '<tr class="at-label-preview__row"><th scope="row" class="at-label-preview__cell at-label-preview__cell--label">Net Wt.</th>'
            + '<td class="at-label-preview__cell at-label-preview__cell--value">500 g</td></tr>'
            + '<tr class="at-label-preview__row"><th scope="row" class="at-label-preview__cell at-label-preview__cell--label">Packed On</th>'
            + '<td class="at-label-preview__cell at-label-preview__cell--value">29 Nov 2026</td></tr>'
            + '<tr class="at-label-preview__row"><th scope="row" class="at-label-preview__cell at-label-preview__cell--label">Use By</th>'
            + '<td class="at-label-preview__cell at-label-preview__cell--value">01 Dec 2026</td></tr>'
            + '<tr class="at-label-preview__row"><th scope="row" class="at-label-preview__cell at-label-preview__cell--label">Order #</th>'
            + '<td class="at-label-preview__cell at-label-preview__cell--value at-label-preview__cell--compact">VT-20481</td></tr>'
            + '</tbody></table></article>';
    }
    var note = root.querySelector('[data-at-label-preview-note]');
    if (note) note.textContent = 'Five-row layout (order number hidden).';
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