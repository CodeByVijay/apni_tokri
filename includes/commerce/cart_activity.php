<?php

declare(strict_types=1);

/**
 * Append-only customer cart activity (Phase 2). Best-effort recording; gaps are possible.
 */
final class CartActivityService
{
    public const TYPE_PRODUCT_ADDED = 'product_added';
    public const TYPE_QUANTITY_INCREASED = 'quantity_increased';
    public const TYPE_QUANTITY_DECREASED = 'quantity_decreased';
    public const TYPE_PRODUCT_REMOVED = 'product_removed';
    public const TYPE_CART_CLEARED = 'cart_cleared';
    public const TYPE_GUEST_MERGED = 'guest_cart_merged';
    public const TYPE_COUPON_APPLIED = 'coupon_applied';
    public const TYPE_COUPON_REMOVED = 'coupon_removed';
    public const TYPE_COUPON_CLEARED_INVALID = 'coupon_cleared_invalid';
    public const TYPE_ORDER_PLACED = 'order_placed';
    public const TYPE_PURCHASED_REMOVED = 'purchased_lines_removed';

  /** Event types excluded from future customer inactivity / abandoned-cart clocks. */
    private const INACTIVITY_EXCLUDED = [
        self::TYPE_COUPON_CLEARED_INVALID,
        self::TYPE_PURCHASED_REMOVED,
    ];

    private static ?bool $tableReady = null;
    private static ?bool $cleanupColumnsReady = null;
    private static ?bool $cleanupPendingColumnReady = null;
    private static ?bool $cleanupReservationsTableReady = null;

    public static function tableReady(?PDO $pdo = null): bool
    {
        if (self::$tableReady !== null) {
            return self::$tableReady;
        }
        if (!CommerceGateway::useDatabase() || !Install::isSchemaReady()) {
            self::$tableReady = false;

            return false;
        }
        $pdo = $pdo ?? Database::pdo();
        try {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $stmt->execute(['customer_cart_events']);
            self::$tableReady = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable $e) {
            self::$tableReady = false;
        }

        return self::$tableReady;
    }

    public static function cleanupColumnsReady(?PDO $pdo = null): bool
    {
        if (self::$cleanupColumnsReady !== null) {
            return self::$cleanupColumnsReady;
        }
        if (!CommerceGateway::useDatabase() || !Install::isSchemaReady()) {
            self::$cleanupColumnsReady = false;

            return false;
        }
        $pdo = $pdo ?? Database::pdo();
        try {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $stmt->execute(['orders', 'cart_lines_removed_at']);
            self::$cleanupColumnsReady = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable $e) {
            self::$cleanupColumnsReady = false;
        }

        return self::$cleanupColumnsReady;
    }

    public static function cleanupPendingColumnReady(?PDO $pdo = null): bool
    {
        if (self::$cleanupPendingColumnReady !== null) {
            return self::$cleanupPendingColumnReady;
        }
        if (!self::cleanupColumnsReady($pdo)) {
            self::$cleanupPendingColumnReady = false;

            return false;
        }
        $pdo = $pdo ?? Database::pdo();
        try {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $stmt->execute(['orders', 'cart_lines_cleanup_pending']);
            self::$cleanupPendingColumnReady = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable $e) {
            self::$cleanupPendingColumnReady = false;
        }

        return self::$cleanupPendingColumnReady;
    }

    public static function cleanupReservationsTableReady(?PDO $pdo = null): bool
    {
        if (self::$cleanupReservationsTableReady !== null) {
            return self::$cleanupReservationsTableReady;
        }
        if (!CommerceGateway::useDatabase() || !Install::isSchemaReady()) {
            self::$cleanupReservationsTableReady = false;

            return false;
        }
        $pdo = $pdo ?? Database::pdo();
        try {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $stmt->execute(['order_cart_cleanup_reservations']);
            self::$cleanupReservationsTableReady = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable $e) {
            self::$cleanupReservationsTableReady = false;
        }

        return self::$cleanupReservationsTableReady;
    }

    public static function resetReadyCache(): void
    {
        self::$tableReady = null;
        self::$cleanupColumnsReady = null;
        self::$cleanupPendingColumnReady = null;
        self::$cleanupReservationsTableReady = null;
    }

    /** @return array<string, string> */
    public static function adminLabelMap(): array
    {
        return [
            self::TYPE_PRODUCT_ADDED => 'Product added',
            self::TYPE_QUANTITY_INCREASED => 'Quantity increased',
            self::TYPE_QUANTITY_DECREASED => 'Quantity decreased',
            self::TYPE_PRODUCT_REMOVED => 'Product removed',
            self::TYPE_CART_CLEARED => 'Cart cleared',
            self::TYPE_GUEST_MERGED => 'Cart combined at login',
            self::TYPE_COUPON_APPLIED => 'Coupon applied',
            self::TYPE_COUPON_REMOVED => 'Coupon removed',
            self::TYPE_COUPON_CLEARED_INVALID => 'Coupon no longer valid',
            self::TYPE_ORDER_PLACED => 'Order placed',
            self::TYPE_PURCHASED_REMOVED => 'Removed after purchase',
        ];
    }

    public static function adminLabel(string $eventType): string
    {
        return self::adminLabelMap()[$eventType] ?? 'Cart updated';
    }

    /** Whether this event type advances a future inactivity / abandoned-cart clock. */
    public static function countsTowardCustomerInactivity(string $eventType): bool
    {
        return !in_array($eventType, self::INACTIVITY_EXCLUDED, true);
    }

    /**
     * @param array{
     *   customer_id?: ?int,
     *   cart_id: int,
     *   product_id?: ?int,
     *   variant_id?: ?int,
     *   product_name?: ?string,
     *   variant_name?: ?string,
     *   qty_before?: ?int,
     *   qty_after?: ?int,
     *   regular_price?: ?float,
     *   selling_price?: ?float,
     *   coupon_code?: ?string,
     *   order_id?: ?int,
     *   event_type: string,
     *   dedupe_key?: ?string,
     * } $event
     */
    public static function insert(PDO $pdo, array $event): bool
    {
        if (!self::tableReady($pdo)) {
            return false;
        }
        if ((int) ($event['cart_id'] ?? 0) <= 0 || ($event['event_type'] ?? '') === '') {
            return false;
        }
        try {
            $pdo->prepare(
                'INSERT INTO customer_cart_events (
                    customer_id, cart_id, product_id, variant_id, product_name, variant_name,
                    qty_before, qty_after, regular_price, selling_price, coupon_code, order_id,
                    event_type, dedupe_key
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                isset($event['customer_id']) ? (int) $event['customer_id'] : null,
                (int) $event['cart_id'],
                isset($event['product_id']) ? (int) $event['product_id'] : null,
                isset($event['variant_id']) ? (int) $event['variant_id'] : null,
                $event['product_name'] ?? null,
                $event['variant_name'] ?? null,
                $event['qty_before'] ?? null,
                $event['qty_after'] ?? null,
                $event['regular_price'] ?? null,
                $event['selling_price'] ?? null,
                $event['coupon_code'] ?? null,
                isset($event['order_id']) ? (int) $event['order_id'] : null,
                (string) $event['event_type'],
                $event['dedupe_key'] ?? null,
            ]);

            return true;
        } catch (Throwable $e) {
            if (self::isDuplicateKey($e)) {
                return false;
            }
            self::logInsertFailure($e, (string) $event['event_type'], (int) $event['cart_id']);

            return false;
        }
    }

    /**
     * Best-effort insert after a successful cart mutation (outside critical path failures).
     *
     * @param array<string, mixed> $event
     */
    public static function recordAfterMutation(array $event): void
    {
        if (!self::tableReady()) {
            return;
        }
        try {
            self::insert(Database::pdo(), $event);
        } catch (Throwable $e) {
            if (self::isSerializationFailure($e)) {
                throw $e;
            }
            self::logInsertFailure($e, (string) ($event['event_type'] ?? ''), (int) ($event['cart_id'] ?? 0));
        }
    }

    /** Fixed InnoDB savepoint name (never derived from request input). */
    private const CART_ACTIVITY_SAVEPOINT = 'cart_activity_ev';

    /**
     * Insert inside an open transaction using a savepoint; never throws for ordinary SQL errors.
     *
     * @param array<string, mixed> $event
     */
    public static function insertInOpenTransaction(PDO $pdo, array $event): void
    {
        if (!self::tableReady($pdo) || !$pdo->inTransaction()) {
            return;
        }
        $savepoint = self::CART_ACTIVITY_SAVEPOINT;
        try {
            $pdo->exec('SAVEPOINT ' . $savepoint);
        } catch (Throwable $e) {
            self::logInsertFailure($e, (string) ($event['event_type'] ?? ''), (int) ($event['cart_id'] ?? 0));

            return;
        }
        try {
            if (!self::insert($pdo, $event)) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);

                return;
            }
            $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        } catch (Throwable $e) {
            try {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            } catch (Throwable $ignored) {
            }
            if (self::isSerializationFailure($e)) {
                throw $e;
            }
            self::logInsertFailure($e, (string) ($event['event_type'] ?? ''), (int) ($event['cart_id'] ?? 0));
        }
    }

    public static function attributeGuestCartEvents(PDO $pdo, int $guestCartId, int $customerId): void
    {
        if ($guestCartId <= 0 || $customerId <= 0 || !self::tableReady($pdo)) {
            return;
        }
        $pdo->prepare(
            'UPDATE customer_cart_events SET customer_id = ? WHERE cart_id = ? AND customer_id IS NULL'
        )->execute([$customerId, $guestCartId]);
    }

    /**
     * @return array{product_id: int, product_name: string, variant_name: string, regular: float, selling: float}|null
     */
    public static function variantSnapshot(PDO $pdo, int $variantId): ?array
    {
        if ($variantId <= 0) {
            return null;
        }
        $stmt = $pdo->prepare(
            'SELECT v.id, v.name AS variant_name, v.price, v.sale_price,
                    p.id AS product_id, p.name AS product_name
             FROM product_variants v
             INNER JOIN products p ON p.id = v.product_id
             WHERE v.id = ? LIMIT 1'
        );
        $stmt->execute([$variantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $prices = catalogue_variant_prices($row);

        return [
            'product_id' => (int) $row['product_id'],
            'product_name' => (string) $row['product_name'],
            'variant_name' => (string) $row['variant_name'],
            'regular' => (float) $prices['regular'],
            'selling' => (float) $prices['display'],
        ];
    }

    public static function recordQuantityChange(
        PDO $pdo,
        int $cartId,
        ?int $customerId,
        int $variantId,
        int $qtyBefore,
        int $qtyAfter,
        bool $inTransaction = false
    ): void {
        if ($qtyBefore === $qtyAfter) {
            return;
        }
        $snap = self::variantSnapshot($pdo, $variantId);
        if ($qtyBefore === 0 && $qtyAfter > 0) {
            $type = self::TYPE_PRODUCT_ADDED;
        } elseif ($qtyAfter === 0) {
            $type = self::TYPE_PRODUCT_REMOVED;
        } elseif ($qtyAfter > $qtyBefore) {
            $type = self::TYPE_QUANTITY_INCREASED;
        } else {
            $type = self::TYPE_QUANTITY_DECREASED;
        }
        $event = [
            'customer_id' => $customerId,
            'cart_id' => $cartId,
            'variant_id' => $variantId,
            'product_id' => $snap['product_id'] ?? null,
            'product_name' => $snap['product_name'] ?? null,
            'variant_name' => $snap['variant_name'] ?? null,
            'qty_before' => $qtyBefore,
            'qty_after' => max(0, $qtyAfter),
            'regular_price' => $snap['regular'] ?? null,
            'selling_price' => $snap['selling'] ?? null,
            'event_type' => $type,
        ];
        if ($inTransaction) {
            self::insertInOpenTransaction($pdo, $event);
        } else {
            self::recordAfterMutation($event);
        }
    }

    public static function recordOrderPlaced(int $orderId, int $customerId, int $cartId): void
    {
        if ($orderId <= 0 || $cartId <= 0) {
            return;
        }
        self::recordAfterMutation([
            'customer_id' => $customerId > 0 ? $customerId : null,
            'cart_id' => $cartId,
            'order_id' => $orderId,
            'event_type' => self::TYPE_ORDER_PLACED,
            'dedupe_key' => 'placed:' . $orderId,
        ]);
    }

    private static function isDuplicateKey(Throwable $e): bool
    {
        $code = (string) $e->getCode();

        return $code === '23000' && str_contains($e->getMessage(), 'uq_customer_cart_events_dedupe');
    }

    private static function isSerializationFailure(Throwable $e): bool
    {
        $code = (string) $e->getCode();

        return $code === '40001' || str_contains($e->getMessage(), '1213');
    }

    private static function logInsertFailure(Throwable $e, string $eventType, int $cartId): void
    {
        error_log(
            'Cart activity insert failed: type=' . $eventType
            . ' cart_id=' . $cartId
            . ' sqlstate=' . $e->getCode()
        );
    }
}