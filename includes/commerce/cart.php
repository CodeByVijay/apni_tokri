<?php

declare(strict_types=1);

final class CartService
{
    /** @return array{ok: bool, message?: string, count?: int, totals?: array<string, mixed>} */
    public static function add(string $productSlug, string $variantId, int $qty): array
    {
        if (AppEnvironment::usePersistedStorefront()) {
            $result = self::dbAdd($productSlug, $variantId, $qty);
            WebsiteAnalytics::cartMutation($result);
            unset($result['website_event']);
            return $result;
        }

        return SessionCartBackend::add($productSlug, $variantId, $qty);
    }

    /** @return array{ok: bool, message?: string, totals?: array<string, mixed>, count?: int} */
    public static function updateQty(string $lineKey, int $qty): array
    {
        if (AppEnvironment::usePersistedStorefront()) {
            $result = self::dbUpdateQty($lineKey, $qty);
            WebsiteAnalytics::cartMutation($result);
            unset($result['website_event']);
            return $result;
        }

        return SessionCartBackend::updateQty($lineKey, $qty);
    }

    /** @return array{ok: bool, message?: string, totals?: array<string, mixed>, count?: int} */
    public static function remove(string $lineKey): array
    {
        if (AppEnvironment::usePersistedStorefront()) {
            $result = self::dbRemove($lineKey);
            WebsiteAnalytics::cartMutation($result);
            unset($result['website_event']);
            return $result;
        }

        return SessionCartBackend::remove($lineKey);
    }

    /** @return array{ok: bool, message?: string, totals?: array<string, mixed>} */
    public static function removeCoupon(): array
    {
        if (AppEnvironment::usePersistedStorefront()) {
            $cartId = self::resolveCartId(true);
            if ($cartId === 0) {
                return ['ok' => false, 'message' => 'Cart is empty.'];
            }
            Install::ensureConnection();
            $pdo = Database::pdo();
            $prev = self::cartSavedCoupon($pdo, $cartId);
            if ($prev !== '') {
                $pdo->prepare('UPDATE carts SET coupon_code = NULL, updated_at = NOW() WHERE id = ?')
                    ->execute([$cartId]);
                CartActivityService::recordAfterMutation([
                    'customer_id' => self::activityCustomerId($pdo, $cartId),
                    'cart_id' => $cartId,
                    'coupon_code' => strtoupper($prev),
                    'event_type' => CartActivityService::TYPE_COUPON_REMOVED,
                ]);
            }

            return ['ok' => true, 'message' => 'Coupon removed.', 'totals' => self::totals()];
        }

        return SessionCartBackend::removeCoupon();
    }

    /** @return array{ok: bool, message?: string, totals?: array<string, mixed>} */
    public static function applyCoupon(?string $code): array
    {
        $normalized = $code !== null ? strtoupper(trim($code)) : '';
        if ($normalized === '') {
            return ['ok' => false, 'message' => 'Please enter a coupon code.'];
        }
        if (AppEnvironment::usePersistedStorefront()) {
            return self::applyCouponDb($normalized);
        }

        return SessionCartBackend::applyCoupon($normalized);
    }

    /** @return array{ok: bool, message?: string, totals?: array<string, mixed>} */
    private static function applyCouponDb(string $normalized): array
    {
        Install::ensureConnection();
        $cartId = self::resolveCartId(true);
        if ($cartId === 0) {
            return ['ok' => false, 'message' => 'Cart is empty.'];
        }
        $lockKey = 'at_cart_coupon_' . $cartId;

        return Database::transaction(static function () use ($normalized, $cartId, $lockKey): array {
            $pdo = Database::pdo();
            $lockStmt = $pdo->query('SELECT GET_LOCK(' . $pdo->quote($lockKey) . ', 10)');
            if ((int) ($lockStmt ? $lockStmt->fetchColumn() : 0) !== 1) {
                return ['ok' => false, 'message' => 'Cart is busy. Please try again.'];
            }
            try {
                $pdo->prepare('SELECT id FROM carts WHERE id = ? FOR UPDATE')->execute([$cartId]);
                $lines = self::pricingLines($cartId);
                if ($lines === []) {
                    return ['ok' => false, 'message' => 'Cart is empty.'];
                }
                $offer = PromotionService::bestAutomaticOffer($lines, CustomerAuth::id());
                $check = CouponService::validateForCart(
                    $normalized,
                    $lines,
                    CustomerAuth::id(),
                    (float) ($offer['discount'] ?? 0),
                    !empty($offer['stack_with_coupons'])
                );
                if (!$check['ok']) {
                    return ['ok' => false, 'message' => $check['message'] ?? 'Invalid coupon.'];
                }
                $prevCoupon = self::cartSavedCoupon($pdo, $cartId);
                $pdo->prepare('UPDATE carts SET coupon_code = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$normalized, $cartId]);
                if ($prevCoupon !== $normalized) {
                    CartActivityService::insertInOpenTransaction($pdo, [
                        'customer_id' => self::activityCustomerId($pdo, $cartId),
                        'cart_id' => $cartId,
                        'coupon_code' => $normalized,
                        'event_type' => CartActivityService::TYPE_COUPON_APPLIED,
                    ]);
                }

                return ['ok' => true, 'message' => 'Coupon applied.', 'totals' => self::totals()];
            } finally {
                $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lockKey) . ')');
            }
        });
    }

    /** @return list<array<string, mixed>> */
    public static function items(): array
    {
        if (AppEnvironment::usePersistedStorefront()) {
            return self::dbLines(self::resolveCartId(false));
        }

        return SessionCartBackend::items();
    }

    /** @return list<string> */
    public static function variantIdsForProduct(string $productSlug): array
    {
        $productSlug = trim($productSlug);
        if ($productSlug === '') {
            return [];
        }
        $ids = [];
        foreach (self::items() as $item) {
            if ((string) ($item['product_slug'] ?? '') !== $productSlug) {
                continue;
            }
            $vid = (string) ($item['variant_id'] ?? '');
            if ($vid !== '') {
                $ids[$vid] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Pricing lines for the current cart (same shape used by PricingService / CouponService).
     *
     * @return list<array<string, mixed>>
     */
    public static function currentPricingLines(): array
    {
        if (AppEnvironment::usePersistedStorefront()) {
            $cartId = self::resolveCartId(false);

            return $cartId > 0 ? self::pricingLines($cartId) : [];
        }

        return SessionCartBackend::pricingLines();
    }

    public static function itemCount(): int
    {
        $n = 0;
        foreach (self::items() as $item) {
            $n += (int) ($item['qty'] ?? 0);
        }

        return $n;
    }

    /** @return array<string, mixed> */
    public static function totals(?int $checkoutAddressId = null, ?string $deliverySlotSlug = null, ?string $deliverySlotDate = null): array
    {
        if (AppEnvironment::usePersistedStorefront()) {
            $cartId = self::resolveCartId(false);
            if ($cartId === 0) {
                return PricingService::totalsFromLines([], null);
            }
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare('SELECT coupon_code FROM carts WHERE id = ?');
            $stmt->execute([$cartId]);
            $coupon = $stmt->fetchColumn();
            $coupon = is_string($coupon) && $coupon !== '' ? $coupon : null;
            $lines = self::pricingLines($cartId);
            $base = PricingService::totalsFromLines($lines, $coupon, self::resolveDeliveryPin());
            if (!empty($base['coupon_error']) && $coupon !== null && $coupon !== '') {
                Database::pdo()->prepare('UPDATE carts SET coupon_code = NULL, updated_at = NOW() WHERE id = ?')
                    ->execute([$cartId]);
                self::recordCouponClearedInvalid($cartId, $coupon);
                $base = PricingService::totalsFromLines($lines, null, self::resolveDeliveryPin());
            }
            $address = self::resolveCheckoutAddress($checkoutAddressId);

            return PricingService::applyDeliveryQuotePreview($base, $lines, $address, $deliverySlotSlug, $deliverySlotDate);
        }

        return SessionCartBackend::totals();
    }

    /** Saved customer address used for cart delivery preview (if any). */
    public static function cartDeliveryAddress(): ?array
    {
        return self::resolveCheckoutAddress(null);
    }

    /** @return array<string, mixed>|null */
    private static function resolveCheckoutAddress(?int $addressId): ?array
    {
        if ($addressId !== null && $addressId > 0 && CustomerAuth::check()) {
            return CustomerService::address($addressId, CustomerAuth::id());
        }
        if (CustomerAuth::check()) {
            // A deliberately selected address outranks the customer's default address.
            $sessionAddr = DeliverySessionAddress::current();
            if ($sessionAddr !== null && ($sessionAddr['kind'] ?? '') === 'saved') {
                $selRef = DeliverySessionAddress::selectedAddressRef();
                if ($selRef !== null && ctype_digit($selRef)) {
                    $sel = CustomerService::address((int) $selRef, CustomerAuth::id());
                    if ($sel !== null) {
                        return $sel;
                    }
                }
                // Session-demo backend (string ids) or an address row that can no
                // longer be loaded: the snapshot itself carries pincode/coordinates
                // and is what the header shows — quote against it so all UIs agree.
                return $sessionAddr;
            }
            // A guest-style session selection (manual entry or a guest pick that could not
            // migrate yet) is the customer's current explicit choice — same precedence the
            // header label and resolveDeliveryPin already give it.
            if ($sessionAddr !== null && ($sessionAddr['kind'] ?? '') === 'guest') {
                return $sessionAddr;
            }
        }

        // Guests quote against the selected session address — it carries
        // pincode/latitude/longitude for both guest and saved selections.
        $sessionAddr = DeliverySessionAddress::current();
        if ($sessionAddr !== null) {
            return $sessionAddr;
        }

        return null;
    }

    private static function resolveDeliveryPin(): ?string
    {
        if (CustomerAuth::check()) {
            $sel = DeliverySessionAddress::current();
            $selPin = $sel !== null ? trim((string) ($sel['pincode'] ?? '')) : '';
            if ($selPin !== '') {
                return $selPin;
            }
            $addrs = CustomerService::addresses();
            if ($addrs !== []) {
                return (string) ($addrs[0]['pincode'] ?? '');
            }
        }

        return DeliveryContext::sessionPin();
    }

    public static function clear(): void
    {
        if (AppEnvironment::usePersistedStorefront()) {
            $cartId = self::resolveCartId(false);
            if ($cartId > 0) {
                Install::ensureConnection();
                $pdo = Database::pdo();
                $hadCoupon = self::cartSavedCoupon($pdo, $cartId);
                $countStmt = $pdo->prepare('SELECT COUNT(*) FROM cart_items WHERE cart_id = ?');
                $countStmt->execute([$cartId]);
                $hadLines = (int) $countStmt->fetchColumn();
                if ($hadLines > 0 || $hadCoupon !== '') {
                    $pdo->prepare('DELETE FROM cart_items WHERE cart_id = ?')->execute([$cartId]);
                    $pdo->prepare('UPDATE carts SET coupon_code = NULL WHERE id = ?')->execute([$cartId]);
                    CartActivityService::recordAfterMutation([
                        'customer_id' => self::activityCustomerId($pdo, $cartId),
                        'cart_id' => $cartId,
                        'event_type' => CartActivityService::TYPE_CART_CLEARED,
                    ]);
                }
            }

            return;
        }
        SessionCartBackend::clear();
    }

    /**
     * Remove quantities matching a paid order from the customer's cart (session or DB).
     * Persisted storefront uses exactly-once cleanup when schema 1.54+ is installed.
     */
    public static function removeLinesForPaidOrder(int $orderId, int $customerId): void
    {
        if ($orderId <= 0 || $customerId <= 0) {
            return;
        }
        if (!self::cartCleanupProcessingEnabled()) {
            return;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();

        if (AppEnvironment::usePersistedStorefront()) {
            if (CartActivityService::cleanupColumnsReady($pdo)) {
                self::removePaidOrderLinesExactlyOnce($orderId, $customerId);

                return;
            }
            $owner = $pdo->prepare('SELECT customer_id FROM orders WHERE id = ? LIMIT 1');
            $owner->execute([$orderId]);
            if ((int) ($owner->fetchColumn() ?: 0) !== $customerId) {
                return;
            }
            $lines = self::fetchOrderLinesForCartCleanup($pdo, $orderId);
            if ($lines === []) {
                return;
            }
            self::removeOrderLinesFromCustomerCartLegacy($pdo, $customerId, $lines);

            return;
        }

        $owner = $pdo->prepare('SELECT customer_id FROM orders WHERE id = ? LIMIT 1');
        $owner->execute([$orderId]);
        if ((int) ($owner->fetchColumn() ?: 0) !== $customerId) {
            return;
        }
        $lines = self::fetchOrderLinesForCartCleanup($pdo, $orderId);
        if ($lines !== []) {
            SessionCartBackend::removeOrderLines($lines);
        }
    }

    /**
     * When schema 1.54+ is present, cart cleanup can be paused during migration/deploy (setting
     * commerce.cart_cleanup_active=0). Payment callbacks still succeed; run reconcilePendingCartCleanups()
     * after re-enabling cleanup.
     */
    public static function cartCleanupProcessingEnabled(): bool
    {
        Install::ensureConnection();
        $pdo = Database::pdo();
        if (!CartActivityService::cleanupColumnsReady($pdo)) {
            return true;
        }
        $flag = AppSettings::get('commerce.cart_cleanup_active');

        return $flag === null || $flag === '' || $flag === '1' || $flag === 1 || $flag === true;
    }

    /**
     * Mark order for deferred exactly-once cleanup (payment succeeded, cart not yet cleaned).
     * Does not fabricate cart_lines_removed_at.
     */
    public static function markCartCleanupDeferred(int $orderId): void
    {
        if ($orderId <= 0 || !CartActivityService::cleanupPendingColumnReady()) {
            return;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        self::markCartCleanupDeferredOnConnection($pdo, $orderId);
    }

    /** Queue deferred cleanup in the same DB transaction as payment capture when possible. */
    public static function markCartCleanupDeferredOnConnection(PDO $pdo, int $orderId): void
    {
        if ($orderId <= 0 || !CartActivityService::cleanupPendingColumnReady($pdo)) {
            return;
        }
        $pdo->prepare(
            'UPDATE orders SET cart_lines_cleanup_pending = 1, updated_at = NOW()
             WHERE id = ?
               AND payment_status = \'paid\'
               AND cart_lines_cleanup_exempt = 0
               AND cart_lines_removed_at IS NULL'
        )->execute([$orderId]);
    }

    /**
     * Record which cart_items rows owned the order quantities at payment capture (same DB txn).
     */
    public static function captureCartCleanupReservationsOnConnection(PDO $pdo, int $orderId, int $customerId): void
    {
        if ($orderId <= 0 || $customerId <= 0 || !CartActivityService::cleanupReservationsTableReady($pdo)) {
            return;
        }
        $lines = self::fetchOrderLinesForCartCleanup($pdo, $orderId);
        if ($lines === []) {
            $pdo->prepare(
                'INSERT IGNORE INTO order_cart_cleanup_reservations (order_id, cart_item_id, variant_id, quantity_reserved)
                 VALUES (?, 0, 0, 0)'
            )->execute([$orderId]);

            return;
        }
        $needByVariant = [];
        foreach ($lines as $line) {
            $vid = (int) ($line['variant_id'] ?? 0);
            if ($vid <= 0) {
                continue;
            }
            $needByVariant[$vid] = ($needByVariant[$vid] ?? 0) + (int) ($line['quantity'] ?? 0);
        }
        if ($needByVariant === []) {
            $pdo->prepare(
                'INSERT IGNORE INTO order_cart_cleanup_reservations (order_id, cart_item_id, variant_id, quantity_reserved)
                 VALUES (?, 0, 0, 0)'
            )->execute([$orderId]);

            return;
        }
        $cartStmt = $pdo->prepare('SELECT id FROM carts WHERE customer_id = ? LIMIT 1 FOR UPDATE');
        $cartStmt->execute([$customerId]);
        $cartId = (int) ($cartStmt->fetchColumn() ?: 0);
        $insert = $pdo->prepare(
            'INSERT IGNORE INTO order_cart_cleanup_reservations (order_id, cart_item_id, variant_id, quantity_reserved)
             VALUES (?, ?, ?, ?)'
        );
        if ($cartId > 0) {
            foreach ($needByVariant as $vid => $orderQty) {
                $rowStmt = $pdo->prepare(
                    'SELECT id, quantity FROM cart_items WHERE cart_id = ? AND variant_id = ? FOR UPDATE'
                );
                $rowStmt->execute([$cartId, $vid]);
                $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    continue;
                }
                $reserved = min($orderQty, (int) ($row['quantity'] ?? 0));
                if ($reserved <= 0) {
                    continue;
                }
                $insert->execute([$orderId, (int) $row['id'], (int) $vid, $reserved]);
            }
        }
        $pdo->prepare(
            'INSERT IGNORE INTO order_cart_cleanup_reservations (order_id, cart_item_id, variant_id, quantity_reserved)
             VALUES (?, 0, 0, 0)'
        )->execute([$orderId]);
    }

    /**
     * After payment commit: queue deferred cleanup only when cart_lines_removed_at is still unset.
     */
    public static function ensureDeferredCleanupQueued(int $orderId): void
    {
        if ($orderId <= 0 || !CartActivityService::cleanupColumnsReady()) {
            return;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT payment_status, cart_lines_cleanup_exempt, cart_lines_removed_at
             FROM orders WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (string) ($row['payment_status'] ?? '') !== 'paid') {
            return;
        }
        if (!empty($row['cart_lines_cleanup_exempt'])) {
            return;
        }
        if ($row['cart_lines_removed_at'] !== null && (string) $row['cart_lines_removed_at'] !== '') {
            return;
        }
        self::markCartCleanupDeferred($orderId);
    }

    /**
     * @return array{processed: int, skipped: int, failed: int, preview_ids: list<int>}
     */
    public static function reconcilePendingCartCleanupsBatch(
        int $limit = 100,
        bool $dryRun = false,
        int $afterOrderId = 0
    ): array {
        $result = [
            'processed' => 0,
            'skipped' => 0,
            'failed' => 0,
            'preview_ids' => [],
            'failed_order_ids' => [],
            'last_order_id' => max(0, $afterOrderId),
        ];
        if (!$dryRun && !self::cartCleanupProcessingEnabled()) {
            return $result;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        if (!CartActivityService::cleanupColumnsReady($pdo)) {
            return $result;
        }
        $limit = max(1, min(500, $limit));
        $usePending = CartActivityService::cleanupPendingColumnReady($pdo);
        $sql = 'SELECT id, customer_id FROM orders
                WHERE payment_status = \'paid\'
                  AND cart_lines_cleanup_exempt = 0
                  AND cart_lines_removed_at IS NULL
                  AND customer_id IS NOT NULL
                  AND id > ' . max(0, $afterOrderId);
        if ($usePending) {
            $sql .= ' AND cart_lines_cleanup_pending = 1';
        }
        $sql .= ' ORDER BY id ASC LIMIT ' . $limit;
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $row) {
            $oid = (int) ($row['id'] ?? 0);
            $cid = (int) ($row['customer_id'] ?? 0);
            $result['last_order_id'] = max($result['last_order_id'], $oid);
            if ($oid <= 0 || $cid <= 0) {
                ++$result['skipped'];
                continue;
            }
            if ($dryRun) {
                $result['preview_ids'][] = $oid;
                ++$result['processed'];
                continue;
            }
            try {
                self::removePaidOrderLinesExactlyOnce($oid, $cid);
                ++$result['processed'];
            } catch (Throwable $e) {
                ++$result['failed'];
                $result['failed_order_ids'][] = $oid;
                $kind = $e instanceof CartCleanupAmbiguousException ? 'ambiguous' : 'error';
                error_log('Cart cleanup reconcile ' . $kind . ' order_id=' . $oid . ' ' . $e->getMessage());
            }
        }

        return $result;
    }

    /** @return int Orders reconciled in one batch (legacy helper) */
    public static function reconcilePendingCartCleanups(int $limit = 200): int
    {
        $batch = self::reconcilePendingCartCleanupsBatch($limit, false);

        return (int) $batch['processed'];
    }

    /**
     * Release acceptance only: simulates pre-1.54 PHP after migration (legacy subtract, no marker).
     */
    public static function testSimulateLegacyCartCleanupWithoutMarker(int $orderId, int $customerId): void
    {
        if ($orderId <= 0 || $customerId <= 0 || !AppEnvironment::usePersistedStorefront()) {
            return;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $owner = $pdo->prepare('SELECT customer_id, payment_status FROM orders WHERE id = ? LIMIT 1');
        $owner->execute([$orderId]);
        $order = $owner->fetch(PDO::FETCH_ASSOC);
        if (!$order || (int) ($order['customer_id'] ?? 0) !== $customerId) {
            return;
        }
        if ((string) ($order['payment_status'] ?? '') !== 'paid') {
            return;
        }
        $lines = self::fetchOrderLinesForCartCleanup($pdo, $orderId);
        if ($lines === []) {
            return;
        }
        self::removeOrderLinesFromCustomerCartLegacy($pdo, $customerId, $lines);
    }

    /** @throws Throwable Deadlock / serialization failures propagate for caller logging only. */
    public static function removePaidOrderLinesExactlyOnce(int $orderId, int $customerId): void
    {
        Database::transaction(static function () use ($orderId, $customerId): void {
            $pdo = Database::pdo();
            $orderStmt = $pdo->prepare(
                'SELECT id, customer_id, payment_status, cart_lines_removed_at, cart_lines_cleanup_exempt
                 FROM orders WHERE id = ? FOR UPDATE'
            );
            $orderStmt->execute([$orderId]);
            $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
            if (!$order || (int) ($order['customer_id'] ?? 0) !== $customerId) {
                return;
            }
            if ((string) ($order['payment_status'] ?? '') !== 'paid') {
                return;
            }
            if (!empty($order['cart_lines_cleanup_exempt'])) {
                return;
            }
            if ($order['cart_lines_removed_at'] !== null && (string) $order['cart_lines_removed_at'] !== '') {
                return;
            }

            $cartStmt = $pdo->prepare('SELECT id FROM carts WHERE customer_id = ? LIMIT 1 FOR UPDATE');
            $cartStmt->execute([$customerId]);
            $cartId = (int) ($cartStmt->fetchColumn() ?: 0);

            if ($cartId > 0) {
                if (CartActivityService::cleanupReservationsTableReady($pdo)) {
                    self::applyReservedCartCleanupForOrder($pdo, $orderId, $customerId, $cartId);
                } else {
                    self::applyVariantCartCleanupForOrder($pdo, $orderId, $customerId, $cartId);
                }
            } elseif (CartActivityService::cleanupReservationsTableReady($pdo)) {
                $captureCount = self::orderCleanupReservationCaptureCount($pdo, $orderId);
                if ($captureCount === 0) {
                    throw new CartCleanupAmbiguousException(
                        'No cleanup reservation snapshot for order_id=' . $orderId
                    );
                }
            }

            if (CartActivityService::cleanupPendingColumnReady($pdo)) {
                $pdo->prepare(
                    'UPDATE orders SET cart_lines_removed_at = NOW(), cart_lines_cleanup_pending = 0, updated_at = NOW() WHERE id = ?'
                )->execute([$orderId]);
            } else {
                $pdo->prepare('UPDATE orders SET cart_lines_removed_at = NOW(), updated_at = NOW() WHERE id = ?')
                    ->execute([$orderId]);
            }
        });
    }

    /** @return list<array{variant_id: int, quantity: int}> */
    private static function fetchOrderLinesForCartCleanup(PDO $pdo, int $orderId): array
    {
        $linesStmt = $pdo->prepare(
            'SELECT variant_id, quantity FROM order_items WHERE order_id = ? AND variant_id IS NOT NULL AND variant_id > 0'
        );
        $linesStmt->execute([$orderId]);
        $out = [];
        foreach ($linesStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'variant_id' => (int) ($row['variant_id'] ?? 0),
                'quantity' => (int) ($row['quantity'] ?? 0),
            ];
        }

        return $out;
    }

    private static function orderCleanupReservationCaptureCount(PDO $pdo, int $orderId): int
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM order_cart_cleanup_reservations WHERE order_id = ?');
        $stmt->execute([$orderId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return list<array{cart_item_id: int, variant_id: int, quantity_reserved: int}>
     */
    private static function fetchOrderCleanupReservations(PDO $pdo, int $orderId): array
    {
        $stmt = $pdo->prepare(
            'SELECT cart_item_id, variant_id, quantity_reserved
             FROM order_cart_cleanup_reservations
             WHERE order_id = ? AND cart_item_id > 0'
        );
        $stmt->execute([$orderId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'cart_item_id' => (int) ($row['cart_item_id'] ?? 0),
                'variant_id' => (int) ($row['variant_id'] ?? 0),
                'quantity_reserved' => (int) ($row['quantity_reserved'] ?? 0),
            ];
        }

        return $out;
    }

    private static function orderCleanupWouldBlindSubtractVariants(PDO $pdo, int $orderId, int $cartId): bool
    {
        $lines = self::fetchOrderLinesForCartCleanup($pdo, $orderId);
        foreach ($lines as $line) {
            $vid = (int) ($line['variant_id'] ?? 0);
            $orderQty = (int) ($line['quantity'] ?? 0);
            if ($vid <= 0 || $orderQty <= 0) {
                continue;
            }
            $rowStmt = $pdo->prepare(
                'SELECT quantity FROM cart_items WHERE cart_id = ? AND variant_id = ? LIMIT 1'
            );
            $rowStmt->execute([$cartId, $vid]);
            $qty = $rowStmt->fetchColumn();
            if ($qty !== false && (int) $qty > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws CartCleanupAmbiguousException
     */
    private static function applyReservedCartCleanupForOrder(
        PDO $pdo,
        int $orderId,
        int $customerId,
        int $cartId
    ): void {
        $captureCount = self::orderCleanupReservationCaptureCount($pdo, $orderId);
        if ($captureCount === 0) {
            if (self::orderCleanupWouldBlindSubtractVariants($pdo, $orderId, $cartId)) {
                throw new CartCleanupAmbiguousException(
                    'Paid order cart cleanup has no reservation snapshot; cart still has matching variants order_id='
                    . $orderId
                );
            }

            return;
        }

        $reservations = self::fetchOrderCleanupReservations($pdo, $orderId);
        foreach ($reservations as $res) {
            $cartItemId = (int) ($res['cart_item_id'] ?? 0);
            $vid = (int) ($res['variant_id'] ?? 0);
            $reserved = (int) ($res['quantity_reserved'] ?? 0);
            if ($cartItemId <= 0 || $vid <= 0 || $reserved <= 0) {
                continue;
            }
            $rowStmt = $pdo->prepare(
                'SELECT id, variant_id, quantity FROM cart_items WHERE id = ? AND cart_id = ? FOR UPDATE'
            );
            $rowStmt->execute([$cartItemId, $cartId]);
            $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                continue;
            }
            if ((int) ($row['variant_id'] ?? 0) !== $vid) {
                error_log(
                    'Cart cleanup reservation variant mismatch order_id=' . $orderId
                    . ' cart_item_id=' . $cartItemId
                );
                continue;
            }
            $before = (int) ($row['quantity'] ?? 0);
            $remove = min($reserved, $before);
            if ($remove <= 0) {
                continue;
            }
            $after = $before - $remove;
            if ($after <= 0) {
                $pdo->prepare('DELETE FROM cart_items WHERE id = ?')->execute([(int) $row['id']]);
                $after = 0;
            } else {
                $pdo->prepare('UPDATE cart_items SET quantity = ? WHERE id = ?')->execute([$after, (int) $row['id']]);
            }
            $snap = CartActivityService::variantSnapshot($pdo, $vid);
            CartActivityService::insertInOpenTransaction($pdo, [
                'customer_id' => $customerId,
                'cart_id' => $cartId,
                'product_id' => $snap['product_id'] ?? null,
                'variant_id' => $vid,
                'product_name' => $snap['product_name'] ?? null,
                'variant_name' => $snap['variant_name'] ?? null,
                'qty_before' => $before,
                'qty_after' => $after,
                'regular_price' => $snap['regular'] ?? null,
                'selling_price' => $snap['selling'] ?? null,
                'order_id' => $orderId,
                'event_type' => CartActivityService::TYPE_PURCHASED_REMOVED,
                'dedupe_key' => 'purchased:' . $orderId . ':' . $cartItemId,
            ]);
        }
    }

    private static function applyVariantCartCleanupForOrder(
        PDO $pdo,
        int $orderId,
        int $customerId,
        int $cartId
    ): void {
        $lines = self::fetchOrderLinesForCartCleanup($pdo, $orderId);
        foreach ($lines as $line) {
            $vid = (int) ($line['variant_id'] ?? 0);
            $orderQty = (int) ($line['quantity'] ?? 0);
            if ($vid <= 0 || $orderQty <= 0) {
                continue;
            }
            $rowStmt = $pdo->prepare(
                'SELECT id, quantity FROM cart_items WHERE cart_id = ? AND variant_id = ? FOR UPDATE'
            );
            $rowStmt->execute([$cartId, $vid]);
            $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                continue;
            }
            $before = (int) ($row['quantity'] ?? 0);
            $after = $before - $orderQty;
            if ($after <= 0) {
                $pdo->prepare('DELETE FROM cart_items WHERE id = ?')->execute([(int) $row['id']]);
                $after = 0;
            } else {
                $pdo->prepare('UPDATE cart_items SET quantity = ? WHERE id = ?')->execute([$after, (int) $row['id']]);
            }
            if ($before !== $after) {
                $snap = CartActivityService::variantSnapshot($pdo, $vid);
                CartActivityService::insertInOpenTransaction($pdo, [
                    'customer_id' => $customerId,
                    'cart_id' => $cartId,
                    'product_id' => $snap['product_id'] ?? null,
                    'variant_id' => $vid,
                    'product_name' => $snap['product_name'] ?? null,
                    'variant_name' => $snap['variant_name'] ?? null,
                    'qty_before' => $before,
                    'qty_after' => $after,
                    'regular_price' => $snap['regular'] ?? null,
                    'selling_price' => $snap['selling'] ?? null,
                    'order_id' => $orderId,
                    'event_type' => CartActivityService::TYPE_PURCHASED_REMOVED,
                    'dedupe_key' => 'purchased:' . $orderId . ':' . $vid,
                ]);
            }
        }
    }

    /**
     * Pre-1.54 cleanup path (unsafe on duplicate callbacks). Used only when cleanup columns are missing.
     *
     * @param list<array{variant_id: int, quantity: int}> $orderLines
     */
    private static function removeOrderLinesFromCustomerCartLegacy(PDO $pdo, int $customerId, array $orderLines): void
    {
        $cartStmt = $pdo->prepare('SELECT id FROM carts WHERE customer_id = ? LIMIT 1');
        $cartStmt->execute([$customerId]);
        $cartId = (int) ($cartStmt->fetchColumn() ?: 0);
        if ($cartId === 0) {
            return;
        }

        foreach ($orderLines as $line) {
            $vid = (int) ($line['variant_id'] ?? 0);
            $orderQty = (int) ($line['quantity'] ?? 0);
            if ($vid <= 0 || $orderQty <= 0) {
                continue;
            }
            $rowStmt = $pdo->prepare('SELECT id, quantity FROM cart_items WHERE cart_id = ? AND variant_id = ? LIMIT 1');
            $rowStmt->execute([$cartId, $vid]);
            $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                continue;
            }
            $cartQty = (int) ($row['quantity'] ?? 0);
            $newQty = $cartQty - $orderQty;
            if ($newQty <= 0) {
                $pdo->prepare('DELETE FROM cart_items WHERE id = ?')->execute([(int) $row['id']]);
            } else {
                $pdo->prepare('UPDATE cart_items SET quantity = ? WHERE id = ?')->execute([$newQty, (int) $row['id']]);
            }
        }
    }

    public static function mergeGuestIntoCustomer(int $customerId): void
    {
        if (!AppEnvironment::usePersistedStorefront() || $customerId <= 0) {
            return;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $guestSid = self::guestSessionId();
        $lockKey = 'at_cart_merge_' . $customerId;
        $lockStmt = $pdo->query('SELECT GET_LOCK(' . $pdo->quote($lockKey) . ', 10)');
        if ((int) ($lockStmt ? $lockStmt->fetchColumn() : 0) !== 1) {
            return;
        }

        try {
            Database::transaction(static function () use ($customerId, $guestSid): void {
                $pdo = Database::pdo();
                $guestStmt = $pdo->prepare(
                    'SELECT id FROM carts WHERE session_id = ? AND customer_id IS NULL LIMIT 1 FOR UPDATE'
                );
                $guestStmt->execute([$guestSid]);
                $guestId = (int) ($guestStmt->fetchColumn() ?: 0);

                $custStmt = $pdo->prepare('SELECT id FROM carts WHERE customer_id = ? LIMIT 1 FOR UPDATE');
                $custStmt->execute([$customerId]);
                $custId = (int) ($custStmt->fetchColumn() ?: 0);

                if ($guestId === 0) {
                    if ($custId === 0) {
                        $pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$customerId]);
                    }

                    return;
                }

                $guestLineCountStmt = $pdo->prepare('SELECT COUNT(*) FROM cart_items WHERE cart_id = ?');
                $guestLineCountStmt->execute([$guestId]);
                $guestHadLines = (int) $guestLineCountStmt->fetchColumn() > 0;

                if ($custId === 0) {
                    $pdo->prepare('UPDATE carts SET customer_id = ?, session_id = NULL WHERE id = ?')
                        ->execute([$customerId, $guestId]);
                    if ($guestHadLines) {
                        CartActivityService::attributeGuestCartEvents($pdo, $guestId, $customerId);
                        CartActivityService::insertInOpenTransaction($pdo, [
                            'customer_id' => $customerId,
                            'cart_id' => $guestId,
                            'event_type' => CartActivityService::TYPE_GUEST_MERGED,
                        ]);
                    }

                    return;
                }

                $firstCart = min($guestId, $custId);
                $secondCart = max($guestId, $custId);
                $pdo->prepare('SELECT id FROM carts WHERE id = ? FOR UPDATE')->execute([$firstCart]);
                $pdo->prepare('SELECT id FROM carts WHERE id = ? FOR UPDATE')->execute([$secondCart]);

                $guestItems = $pdo->prepare('SELECT variant_id, quantity FROM cart_items WHERE cart_id = ?');
                $guestItems->execute([$guestId]);
                foreach ($guestItems->fetchAll(PDO::FETCH_ASSOC) as $gi) {
                    $vid = (int) $gi['variant_id'];
                    $qty = (int) $gi['quantity'];
                    $exist = $pdo->prepare(
                        'SELECT id, quantity FROM cart_items WHERE cart_id = ? AND variant_id = ? FOR UPDATE'
                    );
                    $exist->execute([$custId, $vid]);
                    $row = $exist->fetch(PDO::FETCH_ASSOC);
                    $prices = self::variantUnitPrice($vid);
                    $caps = CartQuantityRules::lockedSellableCaps($pdo, $vid);
                    if ($caps === null) {
                        continue;
                    }
                    $cap = $caps['cap'];
                    $before = $row ? (int) $row['quantity'] : 0;
                    if ($row) {
                        $merged = min($cap, $before + $qty);
                        $pdo->prepare('UPDATE cart_items SET quantity = ?, unit_price = ? WHERE id = ?')
                            ->execute([$merged, $prices['display'], (int) $row['id']]);
                        CartActivityService::recordQuantityChange($pdo, $custId, $customerId, $vid, $before, $merged, true);
                    } else {
                        $insertQty = min($cap, $qty);
                        $pdo->prepare(
                            'INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?, ?, ?, ?)'
                        )->execute([$custId, $vid, $insertQty, $prices['display']]);
                        CartActivityService::recordQuantityChange($pdo, $custId, $customerId, $vid, 0, $insertQty, true);
                    }
                }
                $pdo->prepare('DELETE FROM carts WHERE id = ?')->execute([$guestId]);
                if ($guestHadLines) {
                    CartActivityService::attributeGuestCartEvents($pdo, $guestId, $customerId);
                    CartActivityService::insertInOpenTransaction($pdo, [
                        'customer_id' => $customerId,
                        'cart_id' => $custId,
                        'event_type' => CartActivityService::TYPE_GUEST_MERGED,
                    ]);
                }
            });
        } catch (Throwable $e) {
            error_log('Cart guest merge: ' . $e->getMessage());
        } finally {
            $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lockKey) . ')');
        }
    }

    private static function cartSavedCoupon(PDO $pdo, int $cartId): string
    {
        $stmt = $pdo->prepare('SELECT coupon_code FROM carts WHERE id = ? LIMIT 1');
        $stmt->execute([$cartId]);
        $code = $stmt->fetchColumn();

        return is_string($code) ? trim($code) : '';
    }

    private static function activityCustomerId(PDO $pdo, int $cartId): ?int
    {
        $stmt = $pdo->prepare('SELECT customer_id FROM carts WHERE id = ? LIMIT 1');
        $stmt->execute([$cartId]);
        $id = $stmt->fetchColumn();

        return $id !== false && $id !== null ? (int) $id : null;
    }

    private static function recordCouponClearedInvalid(int $cartId, string $couponCode): void
    {
        $code = strtoupper(trim($couponCode));
        if ($code === '') {
            return;
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        CartActivityService::recordAfterMutation([
            'customer_id' => self::activityCustomerId($pdo, $cartId),
            'cart_id' => $cartId,
            'coupon_code' => $code,
            'event_type' => CartActivityService::TYPE_COUPON_CLEARED_INVALID,
        ]);
    }

    /** @return array{ok: bool, message?: string, count?: int} */
    private static function dbAdd(string $productSlug, string $variantId, int $qty): array
    {
        if ($qty < 1) {
            return ['ok' => false, 'message' => 'Quantity must be at least 1.'];
        }
        $product = ProductRepository::findBySlug($productSlug, true);
        if ($product === null) {
            return ['ok' => false, 'message' => 'Product not found.'];
        }
        $vid = (int) $variantId;
        $productId = (int) $product['id'];
        $variant = null;
        foreach (ProductRepository::variants((int) $product['id']) as $v) {
            if ((int) $v['id'] === $vid && (int) $v['is_active']) {
                $variant = $v;
                break;
            }
        }
        if ($variant === null) {
            return ['ok' => false, 'message' => 'Please select a valid variant.',
                'website_event' => ['product_unavailable', ['product_id' => $productId], true]];
        }

        $prices = catalogue_variant_prices([
            'price' => $variant['price'],
            'sale_price' => $variant['sale_price'],
        ]);
        if ($prices['display'] <= 0) {
            return ['ok' => false, 'message' => 'Please select a valid variant.'];
        }
        $cartId = self::resolveCartId(true);
        Install::ensureConnection();

        try {
            return Database::transaction(static function () use ($cartId, $vid, $qty, $prices, $productId): array {
                $pdo = Database::pdo();
                $caps = CartQuantityRules::lockedSellableCaps($pdo, $vid);
                if ($caps === null) {
                    return ['ok' => false, 'message' => 'Please select a valid variant.',
                        'website_event' => ['product_unavailable', ['product_id' => $productId, 'variant_id' => $vid], true]];
                }
                $exist = $pdo->prepare('SELECT id, quantity FROM cart_items WHERE cart_id = ? AND variant_id = ? FOR UPDATE');
                $exist->execute([$cartId, $vid]);
                $row = $exist->fetch(PDO::FETCH_ASSOC);
                $targetQty = $row ? (int) $row['quantity'] + $qty : $qty;
                $check = CartQuantityRules::validateQuantityPublic(
                    $targetQty,
                    $caps['stock'],
                    $caps['limit'],
                    $caps['min'],
                    $caps['cap']
                );
                if (!$check['ok']) {
                    $result = ['ok' => false, 'message' => $check['message'] ?? 'Quantity not allowed.'];
                    if ($targetQty > $caps['stock']) {
                        $result['website_event'] = ['insufficient_stock', ['product_id' => $productId, 'variant_id' => $vid], true];
                    }
                    return $result;
                }
                $targetQty = (int) $targetQty;
                $qtyBefore = $row ? (int) $row['quantity'] : 0;
                if ($row) {
                    $pdo->prepare('UPDATE cart_items SET quantity = ?, unit_price = ? WHERE id = ?')
                        ->execute([$targetQty, $prices['display'], (int) $row['id']]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO cart_items (cart_id, variant_id, quantity, unit_price) VALUES (?, ?, ?, ?)'
                    )->execute([$cartId, $vid, $targetQty, $prices['display']]);
                }
                if ($qtyBefore !== $targetQty) {
                    CartActivityService::recordQuantityChange(
                        $pdo,
                        $cartId,
                        self::activityCustomerId($pdo, $cartId),
                        $vid,
                        $qtyBefore,
                        $targetQty,
                        true
                    );
                }

                return [
                    'ok' => true, 'message' => 'Added to cart.', 'count' => self::itemCount(),
                    'variant_id' => $vid, 'added_qty' => $targetQty - $qtyBefore,
                    'unit_price' => $prices['display'],
                    'website_event' => ['add_to_cart', ['product_id' => $productId, 'variant_id' => $vid,
                        'quantity' => $targetQty - $qtyBefore, 'amount_paise' => WebsiteAnalytics::paise($prices['display'] * ($targetQty - $qtyBefore))], false],
                ];
            });
        } catch (Throwable $e) {
            error_log('Cart add: ' . $e->getMessage());

            return ['ok' => false, 'message' => 'Could not update cart. Please try again.'];
        }
    }

    /** @return array{ok: bool, message?: string, totals?: array<string, mixed>} */
    private static function dbUpdateQty(string $lineKey, int $qty): array
    {
        $vid = (int) $lineKey;
        $cartId = self::resolveCartId(false);
        if ($cartId === 0) {
            return ['ok' => false, 'message' => 'Cart is empty.'];
        }
        if ($qty <= 0) {
            return self::dbRemove($lineKey);
        }
        $prices = self::variantUnitPrice($vid);
        Install::ensureConnection();

        try {
            return Database::transaction(static function () use ($cartId, $vid, $qty, $prices): array {
                $pdo = Database::pdo();
                $line = $pdo->prepare(
                    'SELECT id, quantity FROM cart_items WHERE cart_id = ? AND variant_id = ? FOR UPDATE'
                );
                $line->execute([$cartId, $vid]);
                $lineRow = $line->fetch(PDO::FETCH_ASSOC);
                if (!$lineRow) {
                    return ['ok' => false, 'message' => 'Item not in cart.'];
                }
                $qtyBefore = (int) ($lineRow['quantity'] ?? 0);
                $caps = CartQuantityRules::lockedSellableCaps($pdo, $vid);
                if ($caps === null) {
                    return ['ok' => false, 'message' => 'This item is currently out of stock.'];
                }
                $check = CartQuantityRules::validateQuantityPublic(
                    $qty,
                    $caps['stock'],
                    $caps['limit'],
                    $caps['min'],
                    $caps['cap']
                );
                if (!$check['ok']) {
                    return ['ok' => false, 'message' => $check['message'] ?? 'Quantity not allowed.'];
                }
                if ($qtyBefore === (int) $qty) {
                    $pdo->prepare(
                        'UPDATE cart_items SET unit_price = ? WHERE cart_id = ? AND variant_id = ?'
                    )->execute([$prices['display'], $cartId, $vid]);

                    return ['ok' => true, 'totals' => self::totals()];
                }
                $pdo->prepare(
                    'UPDATE cart_items SET quantity = ?, unit_price = ? WHERE cart_id = ? AND variant_id = ?'
                )->execute([(int) $qty, $prices['display'], $cartId, $vid]);
                CartActivityService::recordQuantityChange(
                    $pdo,
                    $cartId,
                    self::activityCustomerId($pdo, $cartId),
                    $vid,
                    $qtyBefore,
                    (int) $qty,
                    true
                );

                return ['ok' => true, 'totals' => self::totals(),
                    'website_event' => ['cart_quantity_update', ['variant_id' => $vid, 'quantity' => $qty], false]];
            });
        } catch (Throwable $e) {
            error_log('Cart update qty: ' . $e->getMessage());

            return ['ok' => false, 'message' => 'Could not update cart. Please try again.'];
        }
    }

    /** @return array{ok: bool, message?: string, count?: int, totals?: array<string, mixed>} */
    private static function dbRemove(string $lineKey): array
    {
        $vid = (int) $lineKey;
        $cartId = self::resolveCartId(false);
        if ($cartId === 0) {
            return ['ok' => true, 'count' => 0, 'totals' => self::totals()];
        }
        try {
            return Database::transaction(static function () use ($cartId, $vid): array {
                $pdo = Database::pdo();
                $rowStmt = $pdo->prepare(
                    'SELECT id, quantity FROM cart_items WHERE cart_id = ? AND variant_id = ? FOR UPDATE'
                );
                $rowStmt->execute([$cartId, $vid]);
                $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $before = (int) ($row['quantity'] ?? 0);
                    $pdo->prepare('DELETE FROM cart_items WHERE id = ?')->execute([(int) $row['id']]);
                    CartActivityService::recordQuantityChange(
                        $pdo,
                        $cartId,
                        self::activityCustomerId($pdo, $cartId),
                        $vid,
                        $before,
                        0,
                        true
                    );
                }

                $result = ['ok' => true, 'count' => self::itemCount(), 'totals' => self::totals()];
                if ($row) {
                    $result['website_event'] = ['remove_from_cart', ['variant_id' => $vid, 'quantity' => $before], false];
                }
                return $result;
            });
        } catch (Throwable $e) {
            error_log('Cart remove: ' . $e->getMessage());

            return ['ok' => false, 'message' => 'Could not update cart. Please try again.'];
        }
    }

    private static function guestSessionId(): string
    {
        if (!isset($_SESSION['guest_cart_sid']) || !is_string($_SESSION['guest_cart_sid'])) {
            $_SESSION['guest_cart_sid'] = bin2hex(random_bytes(16));
        }

        return $_SESSION['guest_cart_sid'];
    }

    private static function resolveCartId(bool $create): int
    {
        Install::ensureConnection();
        $pdo = Database::pdo();
        $customerId = CustomerAuth::id();
        if ($customerId !== null) {
            $stmt = $pdo->prepare('SELECT id FROM carts WHERE customer_id = ? LIMIT 1');
            $stmt->execute([$customerId]);
            $id = (int) ($stmt->fetchColumn() ?: 0);
            if ($id > 0) {
                return $id;
            }
            if ($create) {
                $pdo->prepare('INSERT INTO carts (customer_id) VALUES (?)')->execute([$customerId]);

                return (int) $pdo->lastInsertId();
            }

            return 0;
        }
        $sid = self::guestSessionId();
        $stmt = $pdo->prepare('SELECT id FROM carts WHERE session_id = ? AND customer_id IS NULL LIMIT 1');
        $stmt->execute([$sid]);
        $id = (int) ($stmt->fetchColumn() ?: 0);
        if ($id > 0) {
            return $id;
        }
        if ($create) {
            $pdo->prepare('INSERT INTO carts (session_id) VALUES (?)')->execute([$sid]);

            return (int) $pdo->lastInsertId();
        }

        return 0;
    }

    /** @return array{display: float, regular: float, on_sale: bool} */
    private static function variantUnitPrice(int $variantId): array
    {
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare('SELECT price, sale_price FROM product_variants WHERE id = ? LIMIT 1');
        $stmt->execute([$variantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['display' => 0.0, 'regular' => 0.0, 'on_sale' => false];
        }

        return catalogue_variant_prices($row);
    }

    /** @return list<array<string, mixed>> */
    private static function dbLines(int $cartId): array
    {
        if ($cartId === 0) {
            return [];
        }
        Install::ensureConnection();
        $stmt = Database::pdo()->prepare(
            'SELECT ci.variant_id, ci.quantity, v.name AS variant_name, v.price, v.sale_price, v.sku,
                    p.id AS product_id, p.category_id, p.name AS product_name, p.slug AS product_slug, p.grants_free_delivery,
                    (SELECT file_path FROM product_images WHERE product_id = p.id ORDER BY is_primary DESC, sort_order LIMIT 1) AS image_path
             FROM cart_items ci
             INNER JOIN product_variants v ON v.id = ci.variant_id
             INNER JOIN products p ON p.id = v.product_id
             WHERE ci.cart_id = ? AND p.status = \'published\' AND v.is_active = 1'
        );
        $stmt->execute([$cartId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $prices = catalogue_variant_prices($row);
            $img = $row['image_path'] ?? '';
            $out[] = [
                'line_key' => (string) $row['variant_id'],
                'product_slug' => (string) $row['product_slug'],
                'variant_id' => (string) $row['variant_id'],
                'name' => (string) $row['product_name'],
                'label' => (string) $row['variant_name'],
                'unit_price' => $prices['display'],
                'regular_price' => $prices['regular'],
                'on_sale' => $prices['on_sale'],
                'qty' => (int) $row['quantity'],
                'image' => $img !== '' ? asset_url((string) $img) : '',
                'grants_free_delivery' => !empty($row['grants_free_delivery']),
                'product_id' => (int) ($row['product_id'] ?? 0),
                'category_id' => (int) ($row['category_id'] ?? 0),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function pricingLines(int $cartId): array
    {
        $lines = [];
        foreach (self::dbLines($cartId) as $item) {
            $lines[] = [
                'qty' => $item['qty'],
                'unit_price' => $item['unit_price'],
                'regular_price' => $item['regular_price'],
                'on_sale' => $item['on_sale'],
                'grants_free_delivery' => !empty($item['grants_free_delivery']),
                'product_id' => (int) ($item['product_id'] ?? 0),
                'category_id' => (int) ($item['category_id'] ?? 0),
                'variant_id' => (int) ($item['variant_id'] ?? 0),
            ];
        }

        return $lines;
    }

    private static function rawSubtotal(array $lines): float
    {
        $sub = 0.0;
        foreach ($lines as $line) {
            $sub += (float) $line['unit_price'] * (int) $line['qty'];
        }

        return $sub;
    }
}

/** Session-only cart (fallback when DB catalogue not seeded). */
final class SessionCartBackend
{
    private const SESSION_KEY = 'demo_cart';

    /** @return array<string, mixed> */
    private static function state(): array
    {
        if (!isset($_SESSION[self::SESSION_KEY]) || !is_array($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = ['items' => [], 'coupon_code' => null];
        }

        return $_SESSION[self::SESSION_KEY];
    }

    /** @param array<string, mixed> $state */
    private static function save(array $state): void
    {
        $_SESSION[self::SESSION_KEY] = $state;
    }

    public static function lineKey(string $productSlug, string $variantId): string
    {
        return $productSlug . '::' . $variantId;
    }

    /** @return array{ok: bool, message?: string, count?: int} */
    public static function add(string $productSlug, string $variantId, int $qty): array
    {
        if ($qty < 1) {
            return ['ok' => false, 'message' => 'Quantity must be at least 1.'];
        }
        $product = app_catalogue()->product($productSlug);
        if ($product === null) {
            return ['ok' => false, 'message' => 'Product not found.'];
        }
        $variant = null;
        foreach ($product['variants'] ?? [] as $v) {
            if ((string) ($v['id'] ?? '') === $variantId) {
                $variant = $v;
                break;
            }
        }
        if ($variant === null) {
            return ['ok' => false, 'message' => 'Please select a valid variant.'];
        }
        $prices = catalogue_variant_prices($variant);
        if ($prices['display'] <= 0) {
            return ['ok' => false, 'message' => 'Please select a valid variant.'];
        }
        $state = self::state();
        $key = self::lineKey($productSlug, $variantId);
        $existingQty = 0;
        foreach ($state['items'] as $item) {
            if (($item['line_key'] ?? '') === $key) {
                $existingQty = (int) ($item['qty'] ?? 0);
                break;
            }
        }
        $targetQty = $existingQty > 0 ? $existingQty + $qty : $qty;
        $check = CartQuantityRules::validateForCatalogueVariant($variant, $targetQty);
        if (!$check['ok']) {
            return ['ok' => false, 'message' => $check['message'] ?? 'Quantity not allowed.'];
        }
        $targetQty = (int) $targetQty;
        $found = false;
        foreach ($state['items'] as &$item) {
            if (($item['line_key'] ?? '') === $key) {
                $item['qty'] = $targetQty;
                $found = true;
                break;
            }
        }
        unset($item);
        if (!$found) {
            $state['items'][] = [
                'line_key' => $key,
                'product_slug' => $productSlug,
                'variant_id' => $variantId,
                'name' => (string) $product['name'],
                'label' => (string) ($variant['label'] ?? ''),
                'unit_price' => $prices['display'],
                'regular_price' => $prices['regular'],
                'on_sale' => $prices['on_sale'],
                'qty' => $targetQty,
                'image' => $product['images'][0] ?? '',
            ];
        }
        self::save($state);

        return [
            'ok' => true, 'message' => 'Added to cart.', 'count' => self::itemCount(),
            'variant_id' => $variantId, 'added_qty' => $targetQty - $existingQty,
            'unit_price' => $prices['display'],
        ];
    }

    /** @return array{ok: bool, message?: string, totals?: array<string, mixed>} */
    public static function updateQty(string $lineKey, int $qty): array
    {
        $state = self::state();
        if ($qty <= 0) {
            return self::remove($lineKey);
        }
        foreach ($state['items'] as &$item) {
            if (($item['line_key'] ?? '') !== $lineKey) {
                continue;
            }
            $product = app_catalogue()->product((string) $item['product_slug']);
            if ($product === null) {
                return ['ok' => false, 'message' => 'Product unavailable.'];
            }
            foreach ($product['variants'] ?? [] as $v) {
                if ((string) ($v['id'] ?? '') === (string) $item['variant_id']) {
                    $check = CartQuantityRules::validateForCatalogueVariant($v, $qty);
                    if (!$check['ok']) {
                        return ['ok' => false, 'message' => $check['message'] ?? 'Quantity not allowed.'];
                    }
                    $prices = catalogue_variant_prices($v);
                    $item['qty'] = (int) $qty;
                    $item['unit_price'] = $prices['display'];
                    $item['regular_price'] = $prices['regular'];
                    $item['on_sale'] = $prices['on_sale'];
                    self::save($state);

                    return ['ok' => true, 'totals' => self::totals()];
                }
            }
        }

        return ['ok' => false, 'message' => 'Item not in cart.'];
    }

    /** @return array{ok: bool, count?: int, totals?: array<string, mixed>} */
    public static function remove(string $lineKey): array
    {
        $state = self::state();
        $state['items'] = array_values(array_filter(
            $state['items'],
            static function (array $item) use ($lineKey): bool {
                return ($item['line_key'] ?? '') !== $lineKey;
            }
        ));
        self::save($state);

        return ['ok' => true, 'count' => self::itemCount(), 'totals' => self::totals()];
    }

    /** @return array{ok: bool, message?: string, totals?: array<string, mixed>} */
    public static function removeCoupon(): array
    {
        $state = self::state();
        $state['coupon_code'] = null;
        self::save($state);

        return ['ok' => true, 'message' => 'Coupon removed.', 'totals' => self::totals()];
    }

    /** @return array{ok: bool, message?: string, totals?: array<string, mixed>} */
    public static function applyCoupon(string $code): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            return ['ok' => false, 'message' => 'Please enter a coupon code.'];
        }
        $sid = session_id();
        if ($sid === '') {
            return self::applyCouponUnlocked($code);
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $lockKey = 'at_cart_coupon_sess_' . $sid;
        $lockStmt = $pdo->query('SELECT GET_LOCK(' . $pdo->quote($lockKey) . ', 10)');
        if ((int) ($lockStmt ? $lockStmt->fetchColumn() : 0) !== 1) {
            return ['ok' => false, 'message' => 'Cart is busy. Please try again.'];
        }
        try {
            return self::applyCouponUnlocked($code);
        } finally {
            $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lockKey) . ')');
        }
    }

    /** @return array{ok: bool, message?: string, totals?: array<string, mixed>} */
    private static function applyCouponUnlocked(string $code): array
    {
        $state = self::state();
        if ($state['items'] === []) {
            return ['ok' => false, 'message' => 'Cart is empty.'];
        }
        $subtotal = 0.0;
        foreach ($state['items'] as $item) {
            $subtotal += (float) $item['unit_price'] * (int) $item['qty'];
        }
        $sessionLines = [];
        foreach ($state['items'] as $item) {
            $sessionLines[] = [
                'qty' => $item['qty'],
                'unit_price' => $item['unit_price'],
                'product_id' => $item['product_id'] ?? 0,
                'category_id' => $item['category_id'] ?? 0,
            ];
        }
        $check = CouponService::validate($code, $subtotal, CustomerAuth::id(), $sessionLines);
        if (!$check['ok']) {
            return ['ok' => false, 'message' => $check['message'] ?? 'Invalid coupon.'];
        }
        $state['coupon_code'] = $code;
        self::save($state);

        return ['ok' => true, 'message' => 'Coupon applied.', 'totals' => self::totals()];
    }

    /** @return list<array<string, mixed>> */
    public static function items(): array
    {
        return array_values(self::state()['items']);
    }

    /** @return list<array<string, mixed>> */
    public static function pricingLines(): array
    {
        $lines = [];
        foreach (self::items() as $item) {
            $lines[] = [
                'qty' => $item['qty'],
                'unit_price' => $item['unit_price'],
                'regular_price' => $item['regular_price'] ?? $item['unit_price'],
                'on_sale' => $item['on_sale'] ?? false,
                'product_id' => (int) ($item['product_id'] ?? 0),
                'category_id' => (int) ($item['category_id'] ?? 0),
                'variant_id' => (int) ($item['variant_id'] ?? 0),
            ];
        }

        return $lines;
    }

    public static function itemCount(): int
    {
        $count = 0;
        foreach (self::items() as $item) {
            $count += (int) ($item['qty'] ?? 0);
        }

        return $count;
    }

    /** @return array<string, mixed> */
    public static function totals(): array
    {
        $lines = [];
        foreach (self::items() as $item) {
            $lines[] = [
                'qty' => $item['qty'],
                'unit_price' => $item['unit_price'],
                'regular_price' => $item['regular_price'],
                'on_sale' => $item['on_sale'],
                'product_id' => $item['product_id'] ?? 0,
                'category_id' => $item['category_id'] ?? 0,
            ];
        }

        $state = self::state();
        $coupon = $state['coupon_code'] ?? null;
        $totals = PricingService::totalsFromLines($lines, $coupon, DeliveryContext::sessionPin());
        if (!empty($totals['coupon_error']) && $coupon) {
            $state['coupon_code'] = null;
            self::save($state);
            $totals = PricingService::totalsFromLines($lines, null, DeliveryContext::sessionPin());
        }

        $previewLines = [];
        foreach (self::items() as $item) {
            $previewLines[] = [
                'qty' => $item['qty'],
                'unit_price' => $item['unit_price'],
                'regular_price' => $item['regular_price'] ?? $item['unit_price'],
                'on_sale' => $item['on_sale'] ?? false,
                'grants_free_delivery' => !empty($item['grants_free_delivery']),
                'product_id' => (int) ($item['product_id'] ?? 0),
                'category_id' => (int) ($item['category_id'] ?? 0),
                'variant_id' => (int) ($item['variant_id'] ?? 0),
            ];
        }

        return PricingService::applyDeliveryQuotePreview(
            $totals,
            $previewLines,
            CartService::cartDeliveryAddress(),
            null
        );
    }

    public static function clear(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    /**
     * @param list<array{variant_id: mixed, quantity: mixed}> $orderLines
     */
    public static function removeOrderLines(array $orderLines): void
    {
        $state = self::state();
        $byVariant = [];
        foreach ($orderLines as $line) {
            $vid = (int) ($line['variant_id'] ?? 0);
            $qty = (int) ($line['quantity'] ?? 0);
            if ($vid <= 0 || $qty <= 0) {
                continue;
            }
            $byVariant[$vid] = ($byVariant[$vid] ?? 0) + $qty;
        }
        if ($byVariant === []) {
            return;
        }

        $nextItems = [];
        foreach ($state['items'] as $item) {
            $vid = (int) ($item['variant_id'] ?? 0);
            if ($vid <= 0 || !isset($byVariant[$vid])) {
                $nextItems[] = $item;
                continue;
            }
            $remove = $byVariant[$vid];
            unset($byVariant[$vid]);
            $cartQty = (int) ($item['qty'] ?? 0);
            $newQty = $cartQty - $remove;
            if ($newQty > 0) {
                $item['qty'] = $newQty;
                $nextItems[] = $item;
            }
        }
        $state['items'] = array_values($nextItems);
        self::save($state);
    }
}
