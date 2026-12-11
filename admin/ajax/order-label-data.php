<?php

declare(strict_types=1);

/**
 * Fetch server-validated label payloads for an order (one line item or all).
 */
require_once dirname(__DIR__) . '/_init.php';

AdminLabelPrintService::denyUnlessCanPrint();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Ajax::error('Method not allowed.', 405);
}
if (!Install::isSchemaReady()) {
    Ajax::error('Database not available.', 503);
}

$orderId = isset($_GET['order_id']) ? (int) $_GET['order_id'] : 0;
$orderItemId = isset($_GET['order_item_id']) ? (int) $_GET['order_item_id'] : 0;
if ($orderId <= 0) {
    Ajax::error('Invalid order.');
}

$order = AdminOrderService::findById($orderId);
if ($order === null) {
    Ajax::error('Order not found.', 404);
}

$itemFilter = $orderItemId > 0 ? $orderItemId : null;
$labels = AdminLabelPrintService::labelJobsForOrder($orderId, $itemFilter);
if ($labels === [] && $itemFilter !== null) {
    Ajax::error('No labels for this line item.', 404);
}

Ajax::success([
    'order_id' => $orderId,
    'order_number' => (string) ($order['order_number'] ?? ''),
    'labels' => $labels,
    'label_count' => count($labels),
]);