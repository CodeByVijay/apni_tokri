<?php

declare(strict_types=1);

/**
 * Update a single raw material purchase rate from the product edit pricing panel (AJAX).
 */
require_once dirname(__DIR__) . '/_init.php';

AdminDemoPerms::denyIfCannot('pricing');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed.', 405);
}
if (!Install::isSchemaReady()) {
    Ajax::error('Database not available.', 503);
}
Csrf::requireValid();

$materialId = (int) ($_POST['material_id'] ?? 0);
$rawRate = (string) ($_POST['purchase_rate'] ?? '');
$rawExpected = (string) ($_POST['expected_rate'] ?? '');

if ($materialId <= 0) {
    Ajax::error('Choose a valid raw material.');
}

$validated = PricingRateUpdates::validateRateValue($rawRate);
if ($validated['rate'] === null) {
    Ajax::error((string) $validated['error'], 400, 'validation', ['purchase_rate' => (string) $validated['error']]);
}

$expected = null;
if ($rawExpected !== '' && is_numeric($rawExpected)) {
    $expected = round((float) $rawExpected, 2);
}
if ($expected === null) {
    Ajax::error('Current rate is required for a safe update. Refresh the page and try again.');
}

$adminId = (int) (AdminAuth::id() ?? 0);
$res = PricingRateUpdates::bulkSave(
    [$materialId => $validated['rate']],
    [$materialId => $expected],
    $adminId,
    'manual',
    null,
    'Quick update from product edit'
);

if (!empty($res['conflicts'])) {
    Ajax::error(implode(' ', $res['conflicts']), 409, 'conflict');
}
if (!empty($res['errors']) && empty($res['ok'])) {
    Ajax::error(implode(' ', $res['errors']));
}
if (empty($res['ok'])) {
    Ajax::error('Rate update failed.');
}

$material = RawMaterialRepository::find($materialId);
if ($material === null) {
    Ajax::error('Raw material not found.', 404);
}

$rate = round((float) $material['purchase_rate'], 2);
$unit = (string) $material['purchase_unit'];
$name = (string) $material['name'];

$updated = (int) ($res['updated'] ?? 0);
$message = $updated > 0
    ? 'Purchase rate updated. Please calculate prices again.'
    : 'No change — the rate is already ₹' . number_format($rate, 2) . '/' . $unit . '.';

$suggestionsStale = 0;
if ($updated > 0) {
    $productId = (int) ($_POST['product_id'] ?? 0);
    if ($productId > 0) {
        $stmt = Database::pdo()->prepare(
            "SELECT COUNT(*) FROM price_suggestions WHERE product_id = ? AND status = 'needs_recalculation'"
        );
        $stmt->execute([$productId]);
        $suggestionsStale = (int) $stmt->fetchColumn();
    }
}

Ajax::success([
    'material_id' => $materialId,
    'name' => $name,
    'purchase_rate' => $rate,
    'purchase_rate_raw' => number_format($rate, 4, '.', ''),
    'purchase_unit' => $unit,
    'updated' => $updated,
    'suggestions_stale' => $suggestionsStale,
], $message);