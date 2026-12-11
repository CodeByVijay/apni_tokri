<?php

declare(strict_types=1);

/**
 * Server-side label payloads and print audit logging for admin order detail.
 */
final class AdminLabelPrintService
{
    /** @var array<string, int> Days until “best before” from pack date by product_type code. */
    private const SHELF_DAYS_BY_TYPE = [
        'fresh' => 3,
        'cut' => 2,
        'packaged' => 7,
    ];

    private const DEFAULT_SHELF_DAYS = 3;

    public static function denyUnlessCanPrint(): void
    {
        AdminDemoPerms::denyIfCannot('orders');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function labelJobsForOrder(int $orderId, ?int $orderItemId = null): array
    {
        if ($orderId <= 0 || !Install::isSchemaReady()) {
            return [];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();

        $sql = 'SELECT o.id AS order_id, o.order_number,
                       oi.id AS order_item_id, oi.variant_id, oi.product_name, oi.variant_name, oi.sku,
                       oi.quantity, oi.unit_price,
                       pv.product_id, pv.weight_kg, pv.price AS variant_list_price,
                       p.product_type,
                       cust.name AS customer_name
                FROM orders o
                INNER JOIN order_items oi ON oi.order_id = o.id
                LEFT JOIN product_variants pv ON pv.id = oi.variant_id
                LEFT JOIN products p ON p.id = pv.product_id
                LEFT JOIN customers cust ON cust.id = o.customer_id
                WHERE o.id = ?';
        $params = [$orderId];
        if ($orderItemId !== null && $orderItemId > 0) {
            $sql .= ' AND oi.id = ?';
            $params[] = $orderItemId;
        }
        $sql .= ' ORDER BY oi.id ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return [];
        }

        $packDate = DeliveryConfig::now()->format('Y-m-d');
        $jobs = [];
        foreach ($rows as $row) {
            $qty = max(0, (int) ($row['quantity'] ?? 0));
            if ($qty === 0) {
                continue;
            }
            $base = self::buildLabelFields($row, $packDate);
            for ($copy = 1; $copy <= $qty; $copy++) {
                $label = $base;
                $label['copy_index'] = $copy;
                $label['copy_total'] = $qty;
                $label['batch_number'] = self::batchNumber(
                    (string) ($row['order_number'] ?? ''),
                    (int) ($row['order_item_id'] ?? 0),
                    $copy
                );
                $jobs[] = $label;
            }
        }

        return $jobs;
    }

    /**
     * Re-expand collapsed label jobs with admin-chosen print counts (PDF / print sheet).
     *
     * @param list<array<string, mixed>> $expandedFromOrder
     * @param array<int, int> $printQtyByOrderItemId
     * @return list<array<string, mixed>>
     */
    public static function relabelJobsWithCustomQuantities(array $expandedFromOrder, array $printQtyByOrderItemId): array
    {
        if ($printQtyByOrderItemId === []) {
            return $expandedFromOrder;
        }
        $bases = [];
        foreach ($expandedFromOrder as $lb) {
            $id = (int) ($lb['order_item_id'] ?? 0);
            if ($id > 0 && !isset($bases[$id])) {
                $bases[$id] = $lb;
            }
        }
        $jobs = [];
        foreach ($bases as $id => $base) {
            $ordered = max(1, (int) ($base['copy_total'] ?? $base['quantity'] ?? 1));
            $qty = isset($printQtyByOrderItemId[$id])
                ? max(1, (int) $printQtyByOrderItemId[$id])
                : $ordered;
            for ($copy = 1; $copy <= $qty; $copy++) {
                $label = $base;
                $label['copy_index'] = $copy;
                $label['copy_total'] = $qty;
                $label['ordered_quantity'] = $ordered;
                $label['batch_number'] = self::batchNumber(
                    (string) ($base['order_number'] ?? ''),
                    $id,
                    $copy
                );
                $jobs[] = $label;
            }
        }

        return $jobs;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function buildLabelFields(array $row, string $packDateYmd): array
    {
        $productType = strtolower(trim((string) ($row['product_type'] ?? 'fresh')));
        $shelfDays = self::SHELF_DAYS_BY_TYPE[$productType] ?? self::DEFAULT_SHELF_DAYS;
        $pack = DeliveryConfig::now();
        try {
            $bestBefore = (clone $pack)->modify('+' . $shelfDays . ' days')->format('Y-m-d');
        } catch (Throwable $e) {
            $bestBefore = $packDateYmd;
        }

        $unitPrice = (float) ($row['unit_price'] ?? 0);
        $listPrice = (float) ($row['variant_list_price'] ?? 0);
        $mrp = $listPrice > 0 ? $listPrice : $unitPrice;

        $productName = trim((string) ($row['product_name'] ?? ''));
        $variantName = trim((string) ($row['variant_name'] ?? ''));
        $weightKg = $row['weight_kg'] ?? null;
        $weightKg = $weightKg !== null && $weightKg !== '' ? (float) $weightKg : null;
        $netWeightFromKg = self::formatNetWeightFromKg($weightKg);
        $packDescription = self::resolvePackDescription($productName, $variantName, $netWeightFromKg);
        $warnings = [];
        $netWeightMissing = false;
        $netWeight = $netWeightFromKg;
        if ($netWeightFromKg === null) {
            if ($packDescription !== '') {
                $netWeight = $packDescription;
            } elseif ($variantName !== ''
                && strcasecmp($variantName, $productName) !== 0
                && !preg_match('/\d+(\.\d+)?\s*(g|kg|gram)\b/i', $variantName)) {
                $netWeight = $variantName;
            } else {
                $netWeight = '';
                $netWeightMissing = true;
                $warnings[] = 'Net weight not configured for this product variant.';
            }
        }

        $customerName = trim((string) ($row['customer_name'] ?? ''));
        if (strcasecmp($customerName, 'Guest') === 0) {
            $customerName = '';
        }

        return [
            'order_id' => (int) ($row['order_id'] ?? 0),
            'order_number' => (string) ($row['order_number'] ?? ''),
            'customer_name' => $customerName,
            'order_item_id' => (int) ($row['order_item_id'] ?? 0),
            'product_id' => $row['product_id'] !== null ? (int) $row['product_id'] : null,
            'variant_id' => $row['variant_id'] !== null ? (int) ($row['variant_id'] ?? 0) : null,
            'product_name' => $productName,
            'variant_name' => $variantName,
            'pack_description' => $packDescription,
            'sku' => trim((string) ($row['sku'] ?? '')),
            'weight_kg' => $weightKg,
            'net_weight' => $netWeight ?? '',
            'net_weight_missing' => $netWeightMissing,
            'label_warnings' => $warnings,
            'packed_date' => $packDateYmd,
            'packed_date_display' => self::formatDateDisplay($packDateYmd),
            'best_before' => $bestBefore,
            'best_before_display' => self::formatDateDisplay($bestBefore),
            'mrp_amount' => round($mrp, 2),
            'mrp_display' => catalogue_format_price($mrp),
            'vegetarian' => true,
            'brand_name' => BrandingSettings::siteName(),
            'logo_url' => BrandingSettings::logoUrl(),
            'label_mm' => ['width' => 50, 'height' => 30],
            'cpcl_dpi_default' => 203,
        ];
    }

    /**
     * Mass-only net weight from product_variants.weight_kg (never variant title/description).
     */
    public static function formatNetWeightFromKg(?float $weightKg): ?string
    {
        if ($weightKg === null || $weightKg <= 0) {
            return null;
        }
        if ($weightKg >= 1) {
            return rtrim(rtrim(number_format($weightKg, 2, '.', ''), '0'), '.') . ' kg';
        }

        return (int) round($weightKg * 1000) . ' g';
    }

    /**
     * Variant label for Pack line or product sub-line (serving / family pack), not net weight.
     */
    public static function resolvePackDescription(string $productName, string $variantName, ?string $netWeight): string
    {
        $variantName = trim($variantName);
        if ($variantName === '') {
            return '';
        }
        if (strcasecmp($variantName, trim($productName)) === 0) {
            return '';
        }
        if ($netWeight !== null && strcasecmp($variantName, $netWeight) === 0) {
            return '';
        }
        if ($netWeight !== null && preg_match('/\d+(\.\d+)?\s*(g|kg|gram)\b/i', $variantName)) {
            return '';
        }

        return $variantName;
    }

    private static function formatDateDisplay(string $ymd): string
    {
        try {
            $dt = new DateTimeImmutable($ymd);
        } catch (Throwable $e) {
            return $ymd;
        }

        return $dt->format('d M Y');
    }

    public static function batchNumber(string $orderNumber, int $orderItemId, int $copyIndex): string
    {
        $safeOrder = preg_replace('/[^A-Za-z0-9\-]/', '', $orderNumber) ?? '';

        return 'VT-' . $safeOrder . '-' . $orderItemId . '-' . $copyIndex;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function logPrintEvent(array $payload): array
    {
        if (!Install::isSchemaReady()) {
            return ['ok' => false, 'message' => 'Database not available.'];
        }
        $orderId = (int) ($payload['order_id'] ?? 0);
        $orderItemId = (int) ($payload['order_item_id'] ?? 0);
        $copyIndex = max(1, (int) ($payload['label_copy_index'] ?? 1));
        $labelsInJob = max(1, (int) ($payload['labels_in_job'] ?? 1));
        $status = strtolower(trim((string) ($payload['job_status'] ?? 'submitted')));
        $allowed = ['submitted', 'queued', 'printing', 'submitted_ble', 'failed', 'cancelled', 'pdf'];
        if (!in_array($status, $allowed, true)) {
            $status = 'submitted';
        }
        $method = strtolower(trim((string) ($payload['connection_method'] ?? 'ble')));
        if (!in_array($method, ['ble', 'pdf', 'browser_print'], true)) {
            $method = 'ble';
        }
        $deviceName = isset($payload['device_name']) ? trim((string) $payload['device_name']) : '';
        if (strlen($deviceName) > 191) {
            $deviceName = substr($deviceName, 0, 191);
        }
        $error = isset($payload['error_message']) ? trim((string) $payload['error_message']) : '';
        if (strlen($error) > 500) {
            $error = substr($error, 0, 500);
        }

        if ($orderId <= 0 || $orderItemId <= 0) {
            return ['ok' => false, 'message' => 'Invalid order or line item.'];
        }

        if (!self::orderItemBelongsToOrder($orderId, $orderItemId)) {
            return ['ok' => false, 'message' => 'Line item does not belong to this order.'];
        }

        $adminId = AdminAuth::id();
        Install::ensureConnection();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO order_label_print_logs
             (order_id, order_item_id, label_copy_index, labels_in_job, product_id, variant_id,
              device_name, connection_method, job_status, error_message, admin_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $productId = isset($payload['product_id']) ? (int) $payload['product_id'] : null;
        $variantId = isset($payload['variant_id']) ? (int) $payload['variant_id'] : null;
        if ($productId !== null && $productId <= 0) {
            $productId = null;
        }
        if ($variantId !== null && $variantId <= 0) {
            $variantId = null;
        }

        try {
            $stmt->execute([
                $orderId,
                $orderItemId,
                $copyIndex,
                $labelsInJob,
                $productId,
                $variantId,
                $deviceName !== '' ? $deviceName : null,
                $method,
                $status,
                $error !== '' ? $error : null,
                $adminId,
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Could not save print log.'];
        }

        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
    }

    private static function orderItemBelongsToOrder(int $orderId, int $orderItemId): bool
    {
        Install::ensureConnection();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT 1 FROM order_items WHERE id = ? AND order_id = ? LIMIT 1');
        $stmt->execute([$orderItemId, $orderId]);

        return (bool) $stmt->fetchColumn();
    }
}