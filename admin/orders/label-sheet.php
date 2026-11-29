<?php

declare(strict_types=1);

/**
 * Printable 50×30 mm label sheet (PDF via browser print). Auth required.
 */
require_once dirname(__DIR__) . '/_init.php';

AdminLabelPrintService::denyUnlessCanPrint();

$orderId = isset($_GET['order_id']) ? (int) $_GET['order_id'] : 0;
$orderItemId = isset($_GET['order_item_id']) ? (int) $_GET['order_item_id'] : 0;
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
if ($labels === []) {
    http_response_code(404);
    echo 'No labels.';
    exit;
}

$brand = Security::escape(BrandingSettings::siteName());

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
        .label {
            width: 50mm; height: 30mm; padding: 0.8mm 1mm 0.6mm;
            background: #fff; border: 0.25mm solid #1a2e1f; border-radius: 0.6mm;
            display: flex; flex-direction: column; gap: 0.4mm;
            font-size: 5.25pt; line-height: 1.12; color: #1a2e1f;
            page-break-after: always; break-after: page;
            overflow: hidden;
        }
        .label__brand {
            font-weight: 700; font-size: 4.75pt; text-align: center;
            letter-spacing: 0.06em; text-transform: uppercase;
            color: #2d7048; border-bottom: 0.15mm solid #1a2e1f; padding-bottom: 0.35mm;
        }
        .label__table { width: 100%; border-collapse: collapse; table-layout: fixed; flex: 1 1 auto; }
        .label__table tr { border-top: 0.12mm solid #1a2e1f; }
        .label__table tr:first-child { border-top: 0; }
        .label__table th, .label__table td {
            vertical-align: middle; padding: 0.35mm 0.6mm;
            border-left: 0.12mm solid #1a2e1f; font-weight: 500;
        }
        .label__table th {
            width: 38%; font-weight: 600; text-align: left; border-left: 0;
        }
        .label__batch {
            display: grid; grid-template-columns: 38% 1fr; font-size: 4.75pt;
            border-top: 0.12mm solid #1a2e1f; padding-top: 0.3mm; margin-top: auto;
        }
        .label__batch dt { font-weight: 600; margin: 0; padding-right: 0.6mm; }
        .label__batch dd { margin: 0; padding-left: 0.6mm; border-left: 0.12mm solid #1a2e1f; }
        @media print {
            body { background: #fff; }
            .sheet { padding: 0; gap: 0; }
            .no-print { display: none !important; }
            .label { border: 0.2mm solid #1a2e1f; }
        }
    </style>
</head>
<body>
<p class="no-print sheet" style="text-align:center;">
    <button type="button" onclick="window.print()">Print / Save as PDF</button>
    Each page is one 50×30&nbsp;mm label. Use 100% scale and disable headers/footers.
</p>
<div class="sheet">
<?php foreach ($labels as $lb): ?>
    <article class="label">
        <div class="label__brand"><?= $brand ?></div>
        <table class="label__table">
            <tbody>
            <tr>
                <th scope="row">Product Name</th>
                <td><?= Security::escape((string) ($lb['product_name'] ?? '')) ?></td>
            </tr>
            <tr>
                <th scope="row">Net Weight</th>
                <td><?= Security::escape((string) ($lb['net_weight'] ?? '')) ?></td>
            </tr>
            <tr>
                <th scope="row">MRP (₹)</th>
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
            </tbody>
        </table>
        <?php if (trim((string) ($lb['batch_number'] ?? '')) !== ''): ?>
        <dl class="label__batch">
            <dt>Batch</dt>
            <dd><?= Security::escape((string) $lb['batch_number']) ?></dd>
        </dl>
        <?php endif; ?>
    </article>
<?php endforeach; ?>
</div>
</body>
</html>