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

function vt_label_compact_date(string $ymd, string $display = ''): string
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
        try {
            $dt = new DateTimeImmutable($ymd);
            return $dt->format('d/m/Y');
        } catch (Throwable $e) {
        }
    }

    return $display !== '' ? $display : $ymd;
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
        body { margin: 0; font-family: system-ui, sans-serif; background: #e8efe9; }
        .sheet { display: flex; flex-direction: column; align-items: center; gap: 12px; padding: 16px; }
        .toolbar { text-align: center; max-width: 28rem; }
        .toolbar label { display: inline-flex; align-items: center; gap: 0.35rem; margin-top: 0.5rem; }
        .toolbar .error { color: #b42318; font-size: 0.85rem; margin-top: 0.35rem; }
        .label {
            width: 50mm; height: 30mm; padding: 0.6mm 0.85mm 0.75mm;
            background: #fff; border: 0.18mm solid #1a2e1f; border-radius: 0.4mm;
            font-size: 4.6pt; line-height: 1.08; color: #1a2e1f;
            page-break-after: always; break-after: page;
            overflow: hidden;
        }
        .label__table { width: 100%; height: 100%; border-collapse: collapse; table-layout: fixed; }
        .label__table tr { border-top: 0.12mm solid #1a2e1f; }
        .label__table tr:first-child { border-top: 0; }
        .label__table th, .label__table td {
            vertical-align: middle;
            padding: 0.28mm 0.45mm;
            border-left: 0.12mm solid #1a2e1f; font-weight: 500;
        }
        .label__table th {
            width: 34%; font-weight: 600; text-align: left; border-left: 0;
            font-size: 4.05pt; padding-right: 0.85mm;
        }
        .label__table td { font-size: 4.05pt; padding-left: 0.7mm; }
        @media print {
            body { background: #fff; }
            .sheet { padding: 0; gap: 0; }
            .no-print { display: none !important; }
            .label { border: 0.2mm solid #1a2e1f; }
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
    </form>
    <?php if ($orderNumberError !== ''): ?>
        <p class="error"><?= Security::escape($orderNumberError) ?></p>
    <?php endif; ?>
</div>
<div class="sheet">
<?php foreach ($labels as $lb): ?>
    <?php $lb = vt_label_apply_session_dates($lb, $packedOverride, $useByOverride); ?>
    <article class="label">
        <table class="label__table">
            <tbody>
            <tr>
                <th scope="row">Product</th>
                <td><?= Security::escape((string) ($lb['product_name'] ?? '')) ?></td>
            </tr>
            <tr>
                <th scope="row">Net Wt.</th>
                <td><?php
                    $netCell = trim((string) ($lb['net_weight'] ?? ''));
                    echo Security::escape($netCell !== '' ? $netCell : (!empty($lb['net_weight_missing']) ? 'Not set' : ''));
                ?></td>
            </tr>
            <tr>
                <th scope="row">MRP</th>
                <td><?= Security::escape((string) ($lb['mrp_display'] ?? '')) ?></td>
            </tr>
            <tr>
                <th scope="row">Packed On</th>
                <td><?= Security::escape(vt_label_compact_date((string) ($lb['packed_date'] ?? ''), (string) ($lb['packed_date_display'] ?? ''))) ?></td>
            </tr>
            <tr>
                <th scope="row">Use By</th>
                <td><?= Security::escape(vt_label_compact_date((string) ($lb['best_before'] ?? ''), (string) ($lb['best_before_display'] ?? ''))) ?></td>
            </tr>
            <?php if ($showOrderNumber && $orderNumberError === ''): ?>
            <?php $ordNo = vt_label_public_order_number($lb); ?>
            <?php if ($ordNo !== null): ?>
            <tr>
                <th scope="row">Order No.</th>
                <td><?= Security::escape($ordNo) ?></td>
            </tr>
            <?php endif; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </article>
<?php endforeach; ?>
</div>
</body>
</html>