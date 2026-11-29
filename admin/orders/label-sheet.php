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
$logo = Security::escape(BrandingSettings::logoUrl());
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
            width: 50mm; height: 30mm; padding: 2mm 2.5mm;
            background: #fff; border: 0.2mm solid #2d7048;
            display: grid; grid-template-columns: 9mm 1fr auto; grid-template-rows: auto auto 1fr auto;
            gap: 0.5mm 1.5mm; font-size: 7pt; line-height: 1.15; color: #1a2e1f;
            page-break-after: always; break-after: page;
        }
        .label__logo { grid-row: 1 / 3; width: 8mm; height: 8mm; object-fit: contain; }
        .label__brand { font-weight: 800; font-size: 7.5pt; color: #2d7048; grid-column: 2 / 4; }
        .label__veg {
            width: 5.5mm; height: 5.5mm; border: 0.35mm solid #2d7048; border-radius: 0.5mm;
            display: grid; place-items: center; font-size: 4.5pt; font-weight: 800; color: #2d7048;
        }
        .label__product { grid-column: 1 / 4; font-weight: 700; font-size: 7.5pt; overflow: hidden; max-height: 2.6em; }
        .label__meta { grid-column: 1 / 4; font-size: 6pt; display: grid; grid-template-columns: 1fr 1fr; gap: 0.5mm 2mm; }
        .label__meta dt { font-weight: 600; color: #4a6352; }
        .label__meta dd { margin: 0; }
        .label__batch { grid-column: 1 / 3; font-size: 5.5pt; color: #4a6352; align-self: end; }
        .label__mrp { grid-column: 3; font-weight: 800; font-size: 8pt; align-self: end; text-align: right; }
        @media print {
            body { background: #fff; }
            .sheet { padding: 0; gap: 0; }
            .no-print { display: none !important; }
            .label { border: none; }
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
        <img class="label__logo" src="<?= $logo ?>" alt="">
        <div class="label__brand"><?= $brand ?></div>
        <span class="label__veg" title="Vegetarian">VEG</span>
        <h1 class="label__product"><?= Security::escape((string) ($lb['product_name'] ?? '')) ?></h1>
        <dl class="label__meta">
            <div><dt>Net wt</dt><dd><?= Security::escape((string) ($lb['net_weight'] ?? '')) ?></dd></div>
            <div><dt>MRP</dt><dd><?= Security::escape((string) ($lb['mrp_display'] ?? '')) ?></dd></div>
            <div><dt>Packed</dt><dd><?= Security::escape((string) ($lb['packed_date_display'] ?? '')) ?></dd></div>
            <div><dt>Best before</dt><dd><?= Security::escape((string) ($lb['best_before_display'] ?? '')) ?></dd></div>
        </dl>
        <span class="label__batch"><?= Security::escape((string) ($lb['batch_number'] ?? '')) ?></span>
        <span class="label__mrp"><?= Security::escape((string) ($lb['mrp_display'] ?? '')) ?></span>
    </article>
<?php endforeach; ?>
</div>
</body>
</html>