<?php

declare(strict_types=1);

/**
 * Smart Pricing — Immutable Historical Production Cost Snapshot Service.
 *
 * Captures configured production costing from PricingCalculator at order
 * creation time into `order_item_cost_snapshots`.
 *
 * Rules:
 * - Never blocks customer checkout if costing is missing or table is absent.
 * - Never assumes zero cost when costing is missing/incomplete (records NULL + unavailable).
 * - Never updates or recalculates historical snapshots after creation.
 * - Admin-only read helpers; never expose to customer invoices, customer APIs, or Partner Portal.
 */
final class OrderCostSnapshotService
{
    private static ?bool $tableReady = null;

    public static function tableReady(?PDO $pdo = null): bool
    {
        if (self::$tableReady !== null) {
            return self::$tableReady;
        }
        if (!Install::isSchemaReady()) {
            self::$tableReady = false;

            return false;
        }
        $pdo = $pdo ?? Database::pdo();
        try {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $stmt->execute(['order_item_cost_snapshots']);
            self::$tableReady = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable $e) {
            self::$tableReady = false;
        }

        return self::$tableReady;
    }

    public static function resetTableReadyCache(): void
    {
        self::$tableReady = null;
    }

    /**
     * Capture immutable cost snapshots for all order items of an order that
     * do not already have a snapshot. Safe to call inside an order transaction;
     * never throws or blocks order placement.
     */
    public static function captureForOrder(PDO $pdo, int $orderId): void
    {
        if ($orderId <= 0 || !self::tableReady($pdo)) {
            return;
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT oi.id AS order_item_id, oi.variant_id, oi.quantity
                 FROM order_items oi
                 LEFT JOIN order_item_cost_snapshots s ON s.order_item_id = oi.id
                 WHERE oi.order_id = ? AND s.id IS NULL
                 ORDER BY oi.id ASC'
            );
            $stmt->execute([$orderId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if ($rows === []) {
                return;
            }

            $insertStmt = $pdo->prepare(
                'INSERT IGNORE INTO order_item_cost_snapshots (
                    order_id, order_item_id, product_id, variant_id, quantity,
                    cost_status, unavailable_reason,
                    raw_material_cost_per_pack, processing_cost_per_pack, packaging_cost_per_pack,
                    prep_cost_per_pack, other_cost_per_pack, total_cost_per_pack, total_cost,
                    calculated_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );

            $calcCache = [];
            $now = date('Y-m-d H:i:s');

            foreach ($rows as $row) {
                $orderItemId = (int) ($row['order_item_id'] ?? 0);
                $variantId = isset($row['variant_id']) ? (int) $row['variant_id'] : 0;
                $qty = max(0, (int) ($row['quantity'] ?? 0));
                if ($orderItemId <= 0) {
                    continue;
                }

                $snap = self::buildSnapshotPayload($orderId, $variantId, $qty, $now, $calcCache);
                $insertStmt->execute([
                    $orderId,
                    $orderItemId,
                    $snap['product_id'],
                    $snap['variant_id'],
                    $qty,
                    $snap['cost_status'],
                    $snap['unavailable_reason'],
                    $snap['raw_material_cost_per_pack'],
                    $snap['processing_cost_per_pack'],
                    $snap['packaging_cost_per_pack'],
                    $snap['prep_cost_per_pack'],
                    $snap['other_cost_per_pack'],
                    $snap['total_cost_per_pack'],
                    $snap['total_cost'],
                    $now,
                ]);
            }
        } catch (Throwable $e) {
            error_log('OrderCostSnapshotService::captureForOrder failed for order #' . $orderId . ': ' . $e->getMessage());
        }
    }

    /**
     * @param array<int, array<string, mixed>> $calcCache
     * @return array<string, mixed>
     */
    private static function buildSnapshotPayload(int $orderId, int $variantId, int $qty, string $now, array &$calcCache): array
    {
        if ($variantId <= 0) {
            return self::unavailablePayload(null, null, 'Variant reference missing.');
        }

        try {
            if (!array_key_exists($variantId, $calcCache)) {
                $calcCache[$variantId] = PricingCalculator::forVariant($variantId);
            }
            $calc = $calcCache[$variantId];
        } catch (Throwable $e) {
            error_log('OrderCostSnapshotService::buildSnapshotPayload failed for order #' . $orderId . ' variant #' . $variantId . ': ' . $e->getMessage());

            return self::unavailablePayload(null, $variantId, 'Cost calculation error: ' . self::truncateReason($e->getMessage()));
        }

        $productId = isset($calc['product_id']) && (int) $calc['product_id'] > 0
            ? (int) $calc['product_id']
            : null;

        if (($calc['status'] ?? 'error') !== 'ok' || $calc['total_cost'] === null) {
            $errors = is_array($calc['errors'] ?? null) ? $calc['errors'] : [];
            $reason = $errors !== []
                ? (string) reset($errors)
                : 'Production costing incomplete or not configured.';

            return self::unavailablePayload($productId, $variantId, $reason);
        }

        $raw = round((float) ($calc['raw_material_cost'] ?? 0.0), 4);
        $proc = round((float) ($calc['processing_cost'] ?? 0.0), 4);
        $packVal = is_array($calc['packaging_charge'] ?? null)
            ? (float) ($calc['packaging_charge']['value'] ?? 0.0)
            : (float) ($calc['packaging_charge'] ?? 0.0);
        $pack = round($packVal, 4);
        $prep = round((float) ($calc['prep_charge'] ?? 0.0), 4);
        $other = round((float) ($calc['other_charge'] ?? 0.0), 4);
        $totalPerPack = round((float) $calc['total_cost'], 4);
        $totalForQty = round($totalPerPack * $qty, 4);

        return [
            'product_id' => $productId,
            'variant_id' => $variantId,
            'cost_status' => 'available',
            'unavailable_reason' => null,
            'raw_material_cost_per_pack' => $raw,
            'processing_cost_per_pack' => $proc,
            'packaging_cost_per_pack' => $pack,
            'prep_cost_per_pack' => $prep,
            'other_cost_per_pack' => $other,
            'total_cost_per_pack' => $totalPerPack,
            'total_cost' => $totalForQty,
            'calculated_at' => $now,
        ];
    }

    /** @return array<string, mixed> */
    private static function unavailablePayload(?int $productId, ?int $variantId, string $reason): array
    {
        return [
            'product_id' => $productId,
            'variant_id' => $variantId,
            'cost_status' => 'unavailable',
            'unavailable_reason' => self::truncateReason($reason),
            'raw_material_cost_per_pack' => null,
            'processing_cost_per_pack' => null,
            'packaging_cost_per_pack' => null,
            'prep_cost_per_pack' => null,
            'other_cost_per_pack' => null,
            'total_cost_per_pack' => null,
            'total_cost' => null,
        ];
    }

    private static function truncateReason(string $reason): string
    {
        $reason = trim(preg_replace('/\s+/', ' ', $reason) ?? '');
        if ($reason === '') {
            return 'Production costing unavailable.';
        }

        return strlen($reason) > 250 ? substr($reason, 0, 247) . '...' : $reason;
    }

    /**
     * Admin-only read model for Order Details "Product Cost & Profitability".
     *
     * @param array<string, mixed> $orderRow Raw or enriched order array
     * @param array<int, array<string, mixed>> $items Enriched order items (order_item_id, qty, line_total, ...)
     * @param array<string, mixed> $pricing CustomerOrderDetailService::priceBreakdown output
     * @return array<string, mixed>
     */
    public static function adminOrderSummary(int $orderId, array $orderRow, array $items, array $pricing): array
    {
        $snapshotsByItemId = [];
        $tableReady = self::tableReady();
        if ($tableReady && $orderId > 0) {
            $stmt = Database::pdo()->prepare(
                'SELECT * FROM order_item_cost_snapshots WHERE order_id = ? ORDER BY id ASC'
            );
            $stmt->execute([$orderId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $snapshotsByItemId[(int) $row['order_item_id']] = $row;
            }
        }

        $totalItems = count($items);
        $availableItems = 0;
        $unavailableItems = 0;
        $missingItems = 0;
        $recordedCostSum = 0.0;
        $itemBreakdown = [];

        $productSales = 0.0;
        foreach ($items as $it) {
            $itemId = (int) ($it['order_item_id'] ?? 0);
            $lineTotal = (float) ($it['line_total'] ?? 0.0);
            $productSales += $lineTotal;

            $snap = $itemId > 0 ? ($snapshotsByItemId[$itemId] ?? null) : null;
            if ($snap === null) {
                $missingItems++;
                $itemBreakdown[] = [
                    'order_item_id' => $itemId,
                    'name' => (string) ($it['name'] ?? ''),
                    'variant' => (string) ($it['variant'] ?? ''),
                    'qty' => (int) ($it['qty'] ?? 0),
                    'line_total' => round($lineTotal, 2),
                    'cost_status' => 'not_recorded',
                    'unavailable_reason' => 'No snapshot recorded for this order item.',
                    'snapshot' => null,
                ];
                continue;
            }

            if ((string) ($snap['cost_status'] ?? '') === 'available' && $snap['total_cost'] !== null) {
                $availableItems++;
                $recordedCostSum += (float) $snap['total_cost'];
            } else {
                $unavailableItems++;
            }

            $itemBreakdown[] = [
                'order_item_id' => $itemId,
                'name' => (string) ($it['name'] ?? ''),
                'variant' => (string) ($it['variant'] ?? ''),
                'qty' => (int) ($it['qty'] ?? 0),
                'line_total' => round($lineTotal, 2),
                'cost_status' => (string) ($snap['cost_status'] ?? 'unavailable'),
                'unavailable_reason' => $snap['unavailable_reason'] ?? null,
                'snapshot' => $snap,
            ];
        }

        if ($totalItems === 0) {
            $productSales = (float) ($pricing['subtotal'] ?? $orderRow['subtotal'] ?? 0.0);
        }
        $productSales = round($productSales, 2);

        $rawDiscount = (float) ($pricing['discount'] ?? $orderRow['discount_total'] ?? 0.0);
        $applicableDiscounts = round(min($productSales, max(0.0, $rawDiscount)), 2);

        $itemRefunded = self::confirmedItemRefundTotal($orderId);
        $amountRefunded = round(max(0.0, (float) ($pricing['amount_refunded'] ?? 0.0)), 2);
        $netProductSalesBeforeRefund = round(max(0.0, $productSales - $applicableDiscounts), 2);
        $appliedItemRefund = round(min($netProductSalesBeforeRefund, $itemRefunded), 2);
        $netProductSales = round(max(0.0, $netProductSalesBeforeRefund - $appliedItemRefund), 2);

        if ($totalItems > 0 && $availableItems === $totalItems) {
            $availability = 'complete';
            $availabilityLabel = 'Available (' . $availableItems . '/' . $totalItems . ' items)';
        } elseif ($availableItems > 0) {
            $availability = 'partial';
            $availabilityLabel = 'Partial (' . $availableItems . '/' . $totalItems . ' items)';
        } elseif ($totalItems > 0 && $missingItems === $totalItems) {
            $availability = 'legacy';
            $availabilityLabel = 'Not recorded (legacy order)';
        } else {
            $availability = 'unavailable';
            $availabilityLabel = 'Unavailable';
        }

        $recordedCost = $availableItems > 0 ? round($recordedCostSum, 2) : null;
        $grossProfit = $availability === 'complete' && $recordedCost !== null
            ? round($netProductSales - $recordedCost, 2)
            : null;
        $grossMarginPct = ($grossProfit !== null && $netProductSales > 0.0)
            ? round(($grossProfit / $netProductSales) * 100.0, 2)
            : null;

        $isCancelled = strtolower(trim((string) ($orderRow['status'] ?? ''))) === 'cancelled';

        $limitations = [];
        if ($availability === 'partial') {
            $uncovered = $totalItems - $availableItems;
            $limitations[] = 'Cost snapshot is unavailable for ' . $uncovered . ' of ' . $totalItems
                . ' item(s). Gross profit and margin are omitted so missing costs are never assumed to be zero.';
        } elseif ($availability === 'unavailable') {
            $limitations[] = 'Configured production cost was unavailable at order placement. Gross profit and margin cannot be calculated.';
        } elseif ($availability === 'legacy') {
            $limitations[] = 'No cost snapshot was recorded for this order (placed before cost snapshots were enabled). Historical costs are not fabricated.';
        }
        if ($itemRefunded > 0.0) {
            $unallocatedDiff = round($amountRefunded - $itemRefunded, 2);
            if ($unallocatedDiff > 0.01) {
                $limitations[] = 'Item-allocated refunds of ' . catalogue_format_price($appliedItemRefund)
                    . ' are deducted from net product sales; an additional ' . catalogue_format_price($unallocatedDiff)
                    . ' payment refund has no item-level allocation (may include delivery fee or unallocated adjustment).';
            }
        } elseif ($amountRefunded > 0.0) {
            $limitations[] = 'Order-level refund of ' . catalogue_format_price($amountRefunded)
                . ' is recorded without item-level allocation in refund_request_items; net product sales and gross profit are shown before refund adjustment.';
        }
        if ($isCancelled) {
            $limitations[] = 'Order is cancelled; recorded historical cost snapshots remain preserved for audit.';
        }

        return [
            'table_ready' => $tableReady,
            'availability' => $availability,
            'availability_label' => $availabilityLabel,
            'total_items' => $totalItems,
            'available_items' => $availableItems,
            'unavailable_items' => $unavailableItems,
            'missing_items' => $missingItems,
            'recorded_production_cost' => $recordedCost,
            'product_sales_amount' => $productSales,
            'applicable_product_discounts' => $applicableDiscounts,
            'product_refunds_allocated' => $appliedItemRefund,
            'net_product_sales' => $netProductSales,
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $grossMarginPct,
            'amount_refunded' => $amountRefunded,
            'is_cancelled' => $isCancelled,
            'limitations' => $limitations,
            'items' => $itemBreakdown,
        ];
    }

    private static function confirmedItemRefundTotal(int $orderId): float
    {
        if ($orderId <= 0 || !Install::isSchemaReady()) {
            return 0.0;
        }
        try {
            $pdo = Database::pdo();
            $stmt = $pdo->prepare(
                "SELECT COALESCE(SUM(rri.amount_inr), 0)
                 FROM refund_request_items rri
                 INNER JOIN refund_requests rr ON rr.id = rri.refund_request_id
                 WHERE rr.order_id = ? AND LOWER(rr.status) = 'refunded'"
            );
            $stmt->execute([$orderId]);

            return round(max(0.0, (float) ($stmt->fetchColumn() ?: 0.0)), 2);
        } catch (Throwable $e) {
            return 0.0;
        }
    }
}
