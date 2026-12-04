<?php

declare(strict_types=1);

/** Read-only cart activity timeline for Admin Customer Detail. */
final class AdminCustomerCartActivityReadService
{
    /**
     * @return array{
     *   events: list<array<string, mixed>>,
     *   latest_at: ?string,
     *   has_more: bool,
     *   next_before_id: ?int,
     *   next_before_created_at: ?string,
     *   state: string
     * }
     */
    public static function timelineForCustomer(
        int $customerId,
        int $limit = 25,
        ?string $beforeCreatedAt = null,
        int $beforeId = 0
    ): array {
        $empty = [
            'events' => [],
            'latest_at' => null,
            'has_more' => false,
            'next_before_id' => null,
            'next_before_created_at' => null,
            'state' => 'no_table',
        ];
        if ($customerId <= 0) {
            return array_merge($empty, ['state' => 'invalid_customer']);
        }
        if (!CartActivityService::tableReady()) {
            return $empty;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $limit = max(1, min(50, $limit));

        $latestStmt = $pdo->prepare(
            'SELECT created_at FROM customer_cart_events WHERE customer_id = ? ORDER BY created_at DESC, id DESC LIMIT 1'
        );
        $latestStmt->execute([$customerId]);
        $latestAt = $latestStmt->fetchColumn();
        $latestAt = is_string($latestAt) && $latestAt !== '' ? $latestAt : null;

        $sql = 'SELECT e.*, o.order_number,
                (SELECT pi.file_path FROM product_images pi
                 WHERE pi.product_id = e.product_id
                 ORDER BY pi.is_primary DESC, pi.sort_order, pi.id LIMIT 1) AS image_path
                FROM customer_cart_events e
                LEFT JOIN orders o ON o.id = e.order_id
                WHERE e.customer_id = ?';
        $params = [$customerId];
        $useCursor = $beforeCreatedAt !== null && $beforeCreatedAt !== '' && $beforeId > 0;
        if ($useCursor) {
            $sql .= ' AND (e.created_at < ? OR (e.created_at = ? AND e.id < ?))';
            $params[] = $beforeCreatedAt;
            $params[] = $beforeCreatedAt;
            $params[] = $beforeId;
        }
        $sql .= ' ORDER BY e.created_at DESC, e.id DESC LIMIT ' . ($limit + 1);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        $events = [];
        foreach ($rows as $row) {
            $img = (string) ($row['image_path'] ?? '');
            $events[] = [
                'id' => (int) ($row['id'] ?? 0),
                'label' => CartActivityService::adminLabel((string) ($row['event_type'] ?? '')),
                'event_type' => (string) ($row['event_type'] ?? ''),
                'product_name' => (string) ($row['product_name'] ?? ''),
                'variant_name' => (string) ($row['variant_name'] ?? ''),
                'qty_before' => $row['qty_before'] !== null ? (int) $row['qty_before'] : null,
                'qty_after' => $row['qty_after'] !== null ? (int) $row['qty_after'] : null,
                'regular_price' => $row['regular_price'] !== null ? (float) $row['regular_price'] : null,
                'selling_price' => $row['selling_price'] !== null ? (float) $row['selling_price'] : null,
                'coupon_code' => $row['coupon_code'] !== null ? (string) $row['coupon_code'] : null,
                'order_id' => $row['order_id'] !== null ? (int) $row['order_id'] : null,
                'order_number' => $row['order_number'] !== null ? (string) $row['order_number'] : null,
                'created_at' => (string) ($row['created_at'] ?? ''),
                'image_url' => $img !== '' ? asset_url($img) : '',
            ];
        }
        $last = $events !== [] ? $events[count($events) - 1] : null;
        $nextId = $last !== null ? (int) $last['id'] : null;
        $nextAt = $last !== null ? (string) $last['created_at'] : null;
        $hadCursor = $useCursor;

        return [
            'events' => $events,
            'latest_at' => $latestAt,
            'has_more' => $hasMore,
            'next_before_id' => $hasMore ? $nextId : null,
            'next_before_created_at' => $hasMore ? $nextAt : null,
            'state' => $events === [] && !$hadCursor ? 'empty' : 'ok',
        ];
    }
}