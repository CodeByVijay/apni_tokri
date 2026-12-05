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

/**
 * @return array{line1: string, line2: string, emphasis: bool}
 */
function vt_label_header_copy(array $lb, bool $showCustomerName): array
{
    $name = trim((string) ($lb['customer_name'] ?? ''));
    if (strcasecmp($name, 'Guest') === 0) {
        $name = '';
    }
    if ($showCustomerName && $name !== '') {
        return [
            'line1' => 'FRESHLY PACKED FOR',
            'line2' => $name,
            'emphasis' => true,
        ];
    }

    return [
        'line1' => 'FRESHLY PACKED',
        'line2' => 'Especially For You',
        'emphasis' => true,
    ];
}

function vt_label_mrp_formatted(array $lb): string
{
    $raw = trim((string) ($lb['mrp_display'] ?? ''));
    $ascii = preg_replace('/[^\x20-\x7E]/', '', str_replace(['₹', '–', '—'], ['Rs', '-', '-'], $raw)) ?? $raw;
    $stripped = preg_replace('/^Rs\.?\s*/i', '', $ascii) ?? $ascii;
    $stripped = preg_replace('/\/-\s*$/', '', $stripped) ?? $stripped;
    $stripped = str_replace(',', '', $stripped);
    if (is_numeric($stripped)) {
        return 'Rs. ' . number_format((float) $stripped, 2, '.', '');
    }

    return $ascii !== '' ? $ascii : 'Rs. 0.00';
}

function vt_label_net_cell(array $lb): string
{
    $netCell = trim((string) ($lb['net_weight'] ?? ''));

    return $netCell !== '' ? $netCell : (!empty($lb['net_weight_missing']) ? 'Not set' : '');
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
            width: 50mm; height: 30mm; padding: 0;
            background: #fff; border: 0.2mm solid #1a2e1f;
            font-size: 4pt; line-height: 1.1; color: #1a2e1f;
            page-break-after: always; break-after: page;
            overflow: hidden; display: flex; flex-direction: column;
        }
        .label__header {
            background: #1a2e1f; color: #fff; text-align: center;
            padding: 0.55mm 3.5mm 0.5mm; position: relative;
        }
        .label__leaf { position: absolute; top: 0.85mm; width: 2mm; height: 2mm;
            border-radius: 0 50% 50% 50%; background: #fff; opacity: 0.9; transform: rotate(-35deg); }
        .label__leaf--l { left: 0.9mm; }
        .label__leaf--r { right: 0.9mm; transform: rotate(135deg); }
        .label__header-tag { margin: 0; font-size: 3.2pt; font-weight: 600; letter-spacing: 0.04em; }
        .label__header-main { margin: 0.15mm 0 0; font-size: 5pt; font-weight: 700; }
        .label__product {
            flex: 1 1 auto; display: flex; flex-direction: column;
            align-items: center; justify-content: center; text-align: center;
            padding: 0.35mm 1mm; border-bottom: 0.12mm solid #1a2e1f;
            font-weight: 700; font-size: 4.2pt; overflow-wrap: anywhere;
        }
        .label__metrics { display: grid; grid-template-columns: 1fr 1fr; border-bottom: 0.12mm solid #1a2e1f; }
        .label__metric { padding: 0.35mm 0.5mm 0.45mm; text-align: center; }
        .label__metric + .label__metric { border-left: 0.12mm solid #1a2e1f; }
        .label__metric-lbl { display: block; font-size: 2.85pt; font-weight: 600; text-transform: uppercase; }
        .label__metric-val { display: block; margin-top: 0.2mm; font-size: 5.4pt; font-weight: 800; }
        .label__packed, .label__useby {
            display: grid; grid-template-columns: 1fr auto; align-items: center;
            padding: 0.3mm 0.7mm; gap: 0.4mm;
        }
        .label__packed { border-bottom: 0.12mm solid #1a2e1f; }
        .label__useby { background: #1a2e1f; color: #fff; font-weight: 700; }
        .label__date-lbl { font-size: 3.4pt; }
        .label__useby .label__date-lbl { text-transform: uppercase; }
        .label__date-val { font-size: 3.5pt; font-weight: 600; text-align: right; }
        .label__order {
            display: flex; justify-content: space-between; padding: 0.25mm 0.7mm 0.35mm;
            border-top: 0.12mm solid #1a2e1f; font-size: 3.2pt; font-weight: 600;
        }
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
<div class="sheet">
<?php foreach ($labels as $lb): ?>
    <?php $lb = vt_label_apply_session_dates($lb, $packedOverride, $useByOverride); ?>
    <?php $hdr = vt_label_header_copy($lb, $showCustomerName); ?>
    <article class="label">
        <header class="label__header">
            <span class="label__leaf label__leaf--l" aria-hidden="true"></span>
            <span class="label__leaf label__leaf--r" aria-hidden="true"></span>
            <p class="label__header-tag"><?= Security::escape($hdr['line1']) ?></p>
            <p class="label__header-main"><?= Security::escape($hdr['line2']) ?></p>
        </header>
        <div class="label__product"><?= Security::escape((string) ($lb['product_name'] ?? '')) ?></div>
        <div class="label__metrics">
            <div class="label__metric">
                <span class="label__metric-lbl">NET WEIGHT</span>
                <span class="label__metric-val"><?= Security::escape(vt_label_net_cell($lb)) ?></span>
            </div>
            <div class="label__metric">
                <span class="label__metric-lbl">MRP (Incl. taxes)</span>
                <span class="label__metric-val"><?= Security::escape(vt_label_mrp_formatted($lb)) ?></span>
            </div>
        </div>
        <div class="label__packed">
            <span class="label__date-lbl">Packed On</span>
            <span class="label__date-val"><?= Security::escape(vt_label_compact_date((string) ($lb['packed_date'] ?? ''), (string) ($lb['packed_date_display'] ?? ''))) ?></span>
        </div>
        <div class="label__useby">
            <span class="label__date-lbl">USE BY</span>
            <span class="label__date-val"><?= Security::escape(vt_label_compact_date((string) ($lb['best_before'] ?? ''), (string) ($lb['best_before_display'] ?? ''))) ?></span>
        </div>
        <?php if ($showOrderNumber && $orderNumberError === ''): ?>
        <?php $ordNo = vt_label_public_order_number($lb); ?>
        <?php if ($ordNo !== null): ?>
        <div class="label__order">
            <span>Order No.</span>
            <span><?= Security::escape($ordNo) ?></span>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </article>
<?php endforeach; ?>
</div>
</body>
</html>