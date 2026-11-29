<?php

declare(strict_types=1);

/**
 * Persist admin label print audit events (BLE / PDF).
 */
require_once dirname(__DIR__) . '/_init.php';

AdminLabelPrintService::denyUnlessCanPrint();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed.', 405);
}
if (!Install::isSchemaReady()) {
    Ajax::error('Database not available.', 503);
}

Csrf::requireValid();

$payload = [
    'order_id' => isset($_POST['order_id']) ? (int) $_POST['order_id'] : 0,
    'order_item_id' => isset($_POST['order_item_id']) ? (int) $_POST['order_item_id'] : 0,
    'label_copy_index' => isset($_POST['label_copy_index']) ? (int) $_POST['label_copy_index'] : 1,
    'labels_in_job' => isset($_POST['labels_in_job']) ? (int) $_POST['labels_in_job'] : 1,
    'product_id' => isset($_POST['product_id']) ? (int) $_POST['product_id'] : 0,
    'variant_id' => isset($_POST['variant_id']) ? (int) $_POST['variant_id'] : 0,
    'device_name' => isset($_POST['device_name']) && is_string($_POST['device_name']) ? $_POST['device_name'] : '',
    'connection_method' => isset($_POST['connection_method']) && is_string($_POST['connection_method'])
        ? $_POST['connection_method'] : 'ble',
    'job_status' => isset($_POST['job_status']) && is_string($_POST['job_status']) ? $_POST['job_status'] : 'submitted',
    'error_message' => isset($_POST['error_message']) && is_string($_POST['error_message']) ? $_POST['error_message'] : '',
    'ordered_quantity' => isset($_POST['ordered_quantity']) ? (int) $_POST['ordered_quantity'] : 0,
    'print_quantity' => isset($_POST['print_quantity']) ? (int) $_POST['print_quantity'] : 0,
];

$result = AdminLabelPrintService::logPrintEvent($payload);
if (empty($result['ok'])) {
    Ajax::error((string) ($result['message'] ?? 'Could not log print event.'));
}

Ajax::success(['log_id' => (int) ($result['id'] ?? 0)]);