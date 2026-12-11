<?php

declare(strict_types=1);

/**
 * Printable 50×30 mm label sheet (PDF via browser print). Auth required.
 */
require_once dirname(__DIR__) . '/_init.php';

AdminLabelPrintService::denyUnlessCanPrint();

$orderId = isset($_GET['order_id']) ? (int) $_GET['order_id'] : 0;
$orderItemId = isset($_GET['order_item_id']) ? (int) $_GET['order_item_id'] : 0;
$showOrderNumber = isset($_GET['show_order_number']) && (string) $_GET['show_order_number'] === '1';
$showCustomerName = isset($_GET['show_customer_name']) && (string) $_GET['show_customer_name'] === '1';
$packedOverride = trim((string) ($_GET['packed_on'] ?? ''));
$useByOverride = trim((string) ($_GET['use_by'] ?? ''));

if ($orderId <= 0) {
    http_response_code(400);
    echo 'Invalid order.';
    exit;
}
if (!Install::isSchemaReady() || AdminOrderService::findById($orderId) === null) {
    http_response_code(404);
    echo 'Order not found.';
    exit;
}

$itemFilter = $orderItemId > 0 ? $orderItemId : null;
$labels = AdminLabelPrintService::labelJobsForOrder($orderId, $itemFilter);
$printQtyMap = [];
if ($orderItemId > 0 && isset($_GET['print_qty'])) {
    $printQtyMap[$orderItemId] = max(1, (int) $_GET['print_qty']);
}
foreach ($_GET as $gKey => $gVal) {
    if (is_string($gKey) && preg_match('/^qty_(\d+)$/', $gKey, $m)) {
        $printQtyMap[(int) $m[1]] = max(1, (int) $gVal);
    }
}
if ($printQtyMap !== []) {
    $labels = AdminLabelPrintService::relabelJobsWithCustomQuantities($labels, $printQtyMap);
}
if ($labels === []) {
    http_response_code(404);
    echo 'No labels.';
    exit;
}

/**
 * @param array<string, mixed> $lb
 */
function vt_label_public_order_number(array $lb): ?string
{
    $pub = trim((string) ($lb['order_number'] ?? ''));
    $oid = (string) ($lb['order_id'] ?? '');
    if ($pub === '') {
        return null;
    }
    if ($oid !== '' && $pub === $oid) {
        return null;
    }
    if (preg_match('/^\d{1,8}$/', $pub)) {
        return null;
    }

    return $pub;
}

/**
 * @param array<string, mixed> $lb
 * @return array<string, mixed>
 */
function vt_label_apply_session_dates(array $lb, string $packedYmd, string $useByYmd): array
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $packedYmd)) {
        $lb['packed_date'] = $packedYmd;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $useByYmd)) {
        $lb['best_before'] = $useByYmd;
    }

    return $lb;
}

$orderNumberError = '';
if ($showOrderNumber) {
    $sample = vt_label_public_order_number($labels[0]);
    if ($sample === null) {
        $orderNumberError = 'Public order number is missing or invalid for this order.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Labels — order <?= Security::escape((string) ($labels[0]['order_number'] ?? '')) ?></title>
    <style <?= Security::cspNonceAttr() ?>>
        @page { size: 50mm 30mm; margin: 0; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body { font-family: ui-monospace, "Courier New", monospace; background: #e8efe9; }
        .sheet { display: flex; flex-direction: column; align-items: center; gap: 12px; padding: 16px; }
        .toolbar { text-align: center; max-width: 28rem; }
        .toolbar label { display: inline-flex; align-items: center; gap: 0.35rem; margin: 0.35rem 0.5rem 0; font-family: system-ui, sans-serif; }
        .toolbar .error { color: #b42318; font-size: 0.85rem; margin-top: 0.35rem; }
        .at-label-sheet-label {
            width: 50mm; height: 30mm;
            container-type: size;
            page-break-after: always; break-after: page;
            overflow: hidden; background: #fff;
        }
        .at-label-sheet-label:last-child { page-break-after: auto; break-after: auto; }
        .at-label-sheet-label .at-label-v2 {
            width: 50mm; height: 30mm; margin: 0;
            border: 0.25mm solid #000; color: #000; background: #fff;
            font-weight: 700; line-height: 1; overflow: hidden;
        }
        .at-label-v2__header, .at-label-v2__product, .at-label-v2__metrics,
        .at-label-v2__packed, .at-label-v2__useby, .at-label-v2__order {
            box-sizing: border-box; overflow: hidden; min-height: 0;
        }
        .at-label-v2__header, .at-label-v2__product, .at-label-v2__metric-box {
            display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center;
        }
        .at-label-v2__header, .at-label-v2__product, .at-label-v2__metrics, .at-label-v2__packed, .at-label-v2__useby {
            border-bottom: 0.12mm solid #000;
        }
        .at-label-v2__useby:last-child, .at-label-v2__order { border-bottom: 0; }
        .at-label-v2.is-inverse .at-label-v2__header,
        .at-label-v2.is-inverse .at-label-v2__useby { background: #000; color: #fff; }
        .at-label-v2__header-tag, .at-label-v2__header-main,
        .at-label-v2__metric-label, .at-label-v2__metric-value {
            margin: 0; display: flex; flex-direction: column; align-items: center; line-height: 1;
        }
        .at-label-v2__line { display: block; white-space: nowrap; font-size: inherit; line-height: 1; flex: 0 0 auto; }
        .at-label-v2__metrics { display: grid; grid-template-columns: 1fr 1fr; }
        .at-label-v2__metric-box + .at-label-v2__metric-box { border-left: 0.12mm solid #000; }
        .at-label-v2__packed, .at-label-v2__useby, .at-label-v2__order {
            display: flex; align-items: center; justify-content: space-between; padding: 0 0.8mm; gap: 1mm;
        }
        .at-label-preview__error { color: #b42318; font-family: system-ui, sans-serif; font-size: 8pt; margin: 2mm; }
        @media print {
            body { background: #fff; }
            .sheet { padding: 0; gap: 0; display: block; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>
<div class="no-print sheet toolbar">
    <button type="button" onclick="window.print()">Print / Save as PDF</button>
    <p class="text-sm" style="margin:0.5rem 0 0">Each page is one 50×30&nbsp;mm label. Use 100% scale; disable headers/footers.</p>
    <form method="get" action="">
        <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
        <?php if ($orderItemId > 0): ?>
            <input type="hidden" name="order_item_id" value="<?= (int) $orderItemId ?>">
        <?php endif; ?>
        <label>
            <input type="checkbox" name="show_order_number" value="1" <?= $showOrderNumber ? 'checked' : '' ?>
                   onchange="this.form.submit()">
            Print Order Number
        </label>
        <label>
            <input type="checkbox" name="show_customer_name" value="1" <?= $showCustomerName ? 'checked' : '' ?>
                   onchange="this.form.submit()">
            Print Customer Name
        </label>
    </form>
    <?php if ($orderNumberError !== ''): ?>
        <p class="error"><?= Security::escape($orderNumberError) ?></p>
    <?php endif; ?>
</div>
<div class="sheet" id="at-label-sheet"></div>
<?php
$sheetLabels = [];
foreach ($labels as $lb) {
    $sheetLabels[] = vt_label_apply_session_dates($lb, $packedOverride, $useByOverride);
}
$sheetJson = json_encode(
    $sheetLabels,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
if ($sheetJson === false) {
    $sheetJson = '[]';
}
?>
<script src="<?= Security::escape(asset_url('assets/js/admin-label-print-cpcl.js')) ?>" <?= Security::cspNonceAttr() ?>></script>
<script <?= Security::cspNonceAttr() ?>>
(function () {
    var labels = <?= $sheetJson ?>;
    var opts = {
        dpi: 203,
        showOrderNumber: <?= $showOrderNumber && $orderNumberError === '' ? 'true' : 'false' ?>,
        showCustomerName: <?= $showCustomerName ? 'true' : 'false' ?>
    };
    var host = document.getElementById('at-label-sheet');
    if (!host || !window.AtLabelCpcl || !window.AtLabelCpcl.renderPreviewHtml) {
        if (host) host.textContent = 'Label layout script failed to load.';
        return;
    }
    labels.forEach(function (lb) {
        var page = document.createElement('div');
        page.className = 'at-label-sheet-label';
        page.innerHTML = window.AtLabelCpcl.renderPreviewHtml(lb, opts);
        host.appendChild(page);
    });
})();
</script>
</body>
</html>