<?php

declare(strict_types=1);

/**
 * Admin offer form lookups: products, customers, variants by product.
 */
require_once dirname(__DIR__) . '/_init.php';

if (!Permission::canModule('offers')) {
    Ajax::error('Forbidden.', 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Ajax::error('Method not allowed.', 405);
}
if (!Install::isSchemaReady()) {
    Ajax::error('Database not available.', 503);
}

$type = isset($_GET['type']) && is_string($_GET['type']) ? $_GET['type'] : '';
$q = isset($_GET['q']) && is_string($_GET['q']) ? mb_substr(trim($_GET['q']), 0, 100) : '';

if ($type === 'products') {
    Ajax::success(['items' => CouponAdminService::searchProducts($q, 20)]);
}
if ($type === 'customers') {
    Ajax::success(['items' => CouponAdminService::searchCustomers($q, 20)]);
}
if ($type === 'variants') {
    $productId = isset($_GET['product_id']) ? (int) $_GET['product_id'] : 0;
  if ($productId <= 0) {
        Ajax::error('Product required.', 400);
    }
    $items = OfferAdminService::variantsForProduct($productId, $q);
    Ajax::success(['items' => $items]);
}

Ajax::error('Invalid request.');