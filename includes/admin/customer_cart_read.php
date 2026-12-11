<?php

declare(strict_types=1);

/**
 * Read-only current-cart snapshot for Admin Customer Detail (never uses session cart).
 */
final class AdminCustomerCartReadService
{
    private static int $lastQueryCount = 0;

    public static function lastQueryCount(): int
    {
        return self::$lastQueryCount;
    }

    /**
     * @return array<string, mixed>
     */
    public static function snapshotForCustomer(int $customerId): array
    {
        self::$lastQueryCount = 0;
        $empty = self::baseSnapshot($customerId);

        if ($customerId <= 0) {
            return array_merge($empty, ['state' => 'invalid_customer']);
        }

        if (!AppEnvironment::usePersistedStorefront() || !CommerceGateway::useDatabase()) {
            return array_merge($empty, [
                'state' => 'storefront_unavailable',
                'unavailable_message' => 'Customer cart data is available only when the database storefront is enabled.',
            ]);
        }

        if (!Install::isSchemaReady()) {
            return array_merge($empty, [
                'state' => 'storefront_unavailable',
                'unavailable_message' => 'Database schema is not ready.',
            ]);
        }

        Install::ensureConnection();
        $pdo = Database::pdo();

        $cartStmt = $pdo->prepare(
            'SELECT c.id, c.coupon_code, c.created_at, c.updated_at,
                (SELECT COUNT(*) FROM cart_items ci WHERE ci.cart_id = c.id) AS line_count
             FROM carts c
             WHERE c.customer_id = ?
             ORDER BY c.id ASC'
        );
        $cartStmt->execute([$customerId]);
        $cartRows = $cartStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        self::$lastQueryCount++;

        if ($cartRows === []) {
            return array_merge($empty, ['state' => 'no_cart']);
        }

        $cartIds = array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $cartRows);
        $duplicateCarts = count($cartRows) > 1;

        $storefrontCartStmt = $pdo->prepare('SELECT id, coupon_code FROM carts WHERE customer_id = ? LIMIT 1');
        $storefrontCartStmt->execute([$customerId]);
        $storefrontCartRow = $storefrontCartStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        self::$lastQueryCount++;

        $primaryCartId = (int) ($storefrontCartRow['id'] ?? 0);
        if ($primaryCartId <= 0) {
            return array_merge($empty, ['state' => 'no_cart']);
        }
        $primaryCart = null;
        foreach ($cartRows as $cartRow) {
            if ((int) ($cartRow['id'] ?? 0) === $primaryCartId) {
                $primaryCart = $cartRow;
                break;
            }
        }
        if ($primaryCart === null) {
            $primaryCart = ['id' => $primaryCartId, 'coupon_code' => $storefrontCartRow['coupon_code'] ?? null, 'line_count' => 0];
        }
        $savedCoupon = trim((string) ($primaryCart['coupon_code'] ?? ''));
        if ($savedCoupon !== '') {
            $savedCoupon = strtoupper($savedCoupon);
        }

        $linesStmt = $pdo->prepare(
            'SELECT ci.id AS cart_item_id, ci.variant_id, ci.quantity, ci.created_at AS line_created_at,
                    v.name AS variant_name, v.price AS variant_price, v.sale_price AS variant_sale_price,
                    v.is_active AS variant_active, v.stock_qty,
                    p.id AS product_id, p.name AS product_name, p.slug AS product_slug,
                    p.status AS product_status, p.grants_free_delivery, p.category_id,
                    (SELECT pi.file_path FROM product_images pi WHERE pi.product_id = p.id
                     ORDER BY pi.is_primary DESC, pi.sort_order, pi.id LIMIT 1) AS image_path
             FROM cart_items ci
             LEFT JOIN product_variants v ON v.id = ci.variant_id
             LEFT JOIN products p ON p.id = v.product_id
             WHERE ci.cart_id = ?
             ORDER BY ci.created_at DESC, ci.id ASC'
        );
        $linesStmt->execute([$primaryCartId]);
        $rawLines = $linesStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        self::$lastQueryCount++;

        if ($rawLines === []) {
            return array_merge($empty, [
                'state' => 'empty',
                'primary_cart_id' => $primaryCartId,
                'duplicate_carts' => $duplicateCarts,
                'duplicate_cart_ids' => $duplicateCarts ? $cartIds : [],
                'other_cart_summaries' => $duplicateCarts ? self::summarizeOtherCarts($cartRows, $primaryCartId) : [],
                'saved_coupon_code' => $savedCoupon !== '' ? $savedCoupon : null,
                'coupon' => self::couponBlock($pdo, $savedCoupon, [], $customerId, 0.0, false),
                'offer' => self::emptyOfferBlock(),
                'query_count' => self::$lastQueryCount,
            ]);
        }

        $decorated = [];
        $pricingLines = [];
        $latestAdded = null;

        foreach ($rawLines as $row) {
            $line = self::decorateLine($row);
            $decorated[] = $line;
            if ($line['included_in_purchasable_totals']) {
                $pricingLines[] = [
                    'qty' => (int) $line['quantity'],
                    'unit_price' => (float) $line['sale_price'],
                    'regular_price' => (float) $line['regular_price'],
                    'on_sale' => !empty($line['on_sale']),
                    'grants_free_delivery' => !empty($line['grants_free_delivery']),
                    'product_id' => (int) ($line['product_id'] ?? 0),
                    'category_id' => (int) ($line['category_id'] ?? 0),
                    'variant_id' => (int) ($line['variant_id'] ?? 0),
                ];
            }
            $addedAt = (string) ($line['line_created_at'] ?? '');
            if ($addedAt !== '' && ($latestAdded === null || strcmp($addedAt, $latestAdded) > 0)) {
                $latestAdded = $addedAt;
            }
        }

        $deliveryCtx = self::readOnlyAccountDeliveryContext($pdo, $customerId);
        self::$lastQueryCount += (int) ($deliveryCtx['extra_queries'] ?? 0);
        $deliveryPin = (string) ($deliveryCtx['pin'] ?? '');
        $promotionsVerified = ($deliveryCtx['source'] ?? 'unresolved') !== 'unresolved';

        $couponForPricing = $savedCoupon !== '' ? $savedCoupon : null;
        $totals = PricingService::totalsFromLines($pricingLines, $couponForPricing, $deliveryPin, $customerId);

        $offerUi = CartAutomaticOfferService::forCart($pricingLines, $customerId, $totals);
        $offerBlock = self::buildOfferBlock($pdo, $totals, $offerUi, $customerId, $promotionsVerified);
        self::$lastQueryCount += $offerBlock['extra_queries'] ?? 0;

        $couponBlock = self::couponBlock(
            $pdo,
            $savedCoupon,
            $pricingLines,
            $customerId,
            (float) ($totals['offer_discount'] ?? 0),
            !empty($totals['offer_stack_with_coupons']),
            $promotionsVerified
        );
        self::$lastQueryCount += $couponBlock['extra_queries'] ?? 0;

        $regularTotal = 0.0;
        $merchSubtotal = 0.0;
        $productSavings = 0.0;
        $distinctProducts = [];
        $distinctVariants = [];
        $totalQty = 0;
        $storedTotalQty = 0;
        $checkoutEligibleQty = 0;

        foreach ($decorated as $dl) {
            $storedTotalQty += (int) ($dl['quantity'] ?? 0);
            if (!empty($dl['checkout_eligible'])) {
                $checkoutEligibleQty += (int) ($dl['quantity'] ?? 0);
            }
        }

        foreach ($pricingLines as $pl) {
            $qty = (int) ($pl['qty'] ?? 0);
            $unit = (float) ($pl['unit_price'] ?? 0);
            $regular = (float) ($pl['regular_price'] ?? $unit);
            $merchSubtotal += $unit * $qty;
            $regularTotal += $regular * $qty;
            $pid = (int) ($pl['product_id'] ?? 0);
            $vid = (int) ($pl['variant_id'] ?? 0);
            if ($pid > 0) {
                $distinctProducts[$pid] = true;
            }
            if ($vid > 0) {
                $distinctVariants[$vid] = true;
            }
            $totalQty += $qty;
        }

        $productSavings = round(max(0, $regularTotal - $merchSubtotal), 2);
        $offerDiscount = (float) ($totals['offer_discount'] ?? 0);
        $couponDiscount = (float) ($totals['coupon_discount'] ?? 0);
        $afterDiscounts = round(max(0, $merchSubtotal - $offerDiscount - $couponDiscount), 2);
        $totalCustomerSavings = round($productSavings + $offerDiscount + $couponDiscount, 2);

        $pricingNote = 'Merchandise totals use catalogue prices for published, active variants only. '
            . 'Delivery charges are not included. Not all stored cart lines may be checkout-eligible.';
        if (!empty($deliveryCtx['session_selection_unknown'])) {
            $pricingNote .= ' The customer\'s live session delivery address is not visible in admin;'
                . ' account last-selected or default address pin is used when available.';
        }
        if ($deliveryPin === '') {
            $pricingNote .= ' No account delivery pin could be resolved — offer/coupon amounts follow catalogue rules without a delivery pin.';
        } elseif (!$promotionsVerified) {
            $pricingNote .= ' Offer and coupon amounts may differ from the customer\'s live session until a delivery pin is known.';
        }

        return array_merge($empty, [
            'state' => 'has_items',
            'primary_cart_id' => $primaryCartId,
            'duplicate_carts' => $duplicateCarts,
            'duplicate_cart_ids' => $duplicateCarts ? $cartIds : [],
            'other_cart_summaries' => $duplicateCarts ? self::summarizeOtherCarts($cartRows, $primaryCartId) : [],
            'saved_coupon_code' => $savedCoupon !== '' ? $savedCoupon : null,
            'lines' => $decorated,
            'coupon' => $couponBlock,
            'offer' => $offerBlock,
            'delivery_context' => $deliveryCtx,
            'summary' => [
                'distinct_products' => count($distinctProducts),
                'distinct_variants' => count($distinctVariants),
                'total_quantity' => $totalQty,
                'stored_total_quantity' => $storedTotalQty,
                'checkout_eligible_quantity' => $checkoutEligibleQty,
                'regular_total' => round($regularTotal, 2),
                'product_sale_discount' => $productSavings,
                'merchandise_subtotal' => round($merchSubtotal, 2),
                'offer_discount' => round($offerDiscount, 2),
                'coupon_discount' => round($couponDiscount, 2),
                'after_discounts' => $afterDiscounts,
                'total_customer_savings' => $totalCustomerSavings,
                'latest_line_added_at' => $latestAdded,
                'delivery_pin_used' => $deliveryPin !== '' ? $deliveryPin : null,
                'pricing_verified' => $promotionsVerified,
                'pricing_note' => $pricingNote,
                'excluded_line_count' => count($decorated) - count($pricingLines),
            ],
            'query_count' => self::$lastQueryCount,
        ]);
    }

    /** @return array<string, mixed> */
    private static function baseSnapshot(int $customerId): array
    {
        return [
            'customer_id' => $customerId,
            'state' => 'no_cart',
            'unavailable_message' => null,
            'primary_cart_id' => null,
            'duplicate_carts' => false,
            'duplicate_cart_ids' => [],
            'other_cart_summaries' => [],
            'saved_coupon_code' => null,
            'lines' => [],
            'coupon' => self::emptyCouponBlock(),
            'offer' => self::emptyOfferBlock(),
            'summary' => [
                'distinct_products' => 0,
                'distinct_variants' => 0,
                'total_quantity' => 0,
                'regular_total' => 0.0,
                'product_sale_discount' => 0.0,
                'merchandise_subtotal' => 0.0,
                'offer_discount' => 0.0,
                'coupon_discount' => 0.0,
                'after_discounts' => 0.0,
                'total_customer_savings' => 0.0,
                'latest_line_added_at' => null,
                'delivery_pin_used' => null,
                'pricing_verified' => false,
                'pricing_note' => null,
                'excluded_line_count' => 0,
            ],
            'query_count' => 0,
        ];
    }

    /**
     * @param list<array<string, mixed>> $cartRows
     * @return list<array<string, mixed>>
     */
    private static function summarizeOtherCarts(array $cartRows, int $primaryCartId): array
    {
        $out = [];
        foreach ($cartRows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id === $primaryCartId) {
                continue;
            }
            $out[] = [
                'cart_id' => $id,
                'line_count' => (int) ($row['line_count'] ?? 0),
                'coupon_code' => (string) ($row['coupon_code'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Account-level delivery pin for read-only admin pricing (no session, no mutations).
     * Priority matches CustomerDeliverySelection::restoreSavedPriority (last selected → default).
     *
     * @return array<string, mixed>
     */
    private static function readOnlyAccountDeliveryContext(PDO $pdo, int $customerId): array
    {
        $ctx = [
            'pin' => '',
            'source' => 'unresolved',
            'address_id' => null,
            'address_label' => null,
            'session_selection_unknown' => true,
            'promotions_pin_independent' => true,
            'extra_queries' => 0,
        ];

        if (CustomerDeliverySelection::schemaReady()) {
            $stmt = $pdo->prepare('SELECT last_selected_address_id FROM customers WHERE id = ? LIMIT 1');
            $stmt->execute([$customerId]);
            $ctx['extra_queries']++;
            $lastId = (int) ($stmt->fetchColumn() ?: 0);
            if ($lastId > 0) {
                $row = CustomerService::address($lastId, $customerId);
                if (is_array($row) && self::pinFromAddressRow($row) !== '') {
                    $ctx['pin'] = self::pinFromAddressRow($row);
                    $ctx['source'] = 'last_selected_address';
                    $ctx['address_id'] = $lastId;
                    $ctx['address_label'] = (string) ($row['label'] ?? 'Address');

                    return $ctx;
                }
            }
        }

        $def = $pdo->prepare(
            'SELECT id, label, pincode FROM customer_addresses
             WHERE customer_id = ? AND archived_at IS NULL AND is_default = 1
             ORDER BY id ASC LIMIT 1'
        );
        $def->execute([$customerId]);
        $ctx['extra_queries']++;
        $row = $def->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $pin = self::pinFromAddressRow($row);
            if ($pin !== '') {
                $ctx['pin'] = $pin;
                $ctx['source'] = 'default_address';
                $ctx['address_id'] = (int) ($row['id'] ?? 0);
                $ctx['address_label'] = (string) ($row['label'] ?? 'Default');

                return $ctx;
            }
        }

        return $ctx;
    }

    /** @param array<string, mixed> $row */
    private static function pinFromAddressRow(array $row): string
    {
        $snap = DeliverySessionAddress::snapshotFromSavedRow($row);
        if (!CustomerDeliverySelection::hasValidPinSelection($snap)) {
            return '';
        }

        return trim((string) ($snap['pincode'] ?? ''));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decorateLine(array $row): array
    {
        $variantId = (int) ($row['variant_id'] ?? 0);
        $qty = (int) ($row['quantity'] ?? 0);
        $productId = (int) ($row['product_id'] ?? 0);
        $hasCatalogue = $variantId > 0 && $productId > 0
            && (string) ($row['variant_name'] ?? '') !== '';

        $prices = $hasCatalogue
            ? catalogue_variant_prices([
                'price' => $row['variant_price'],
                'sale_price' => $row['variant_sale_price'],
            ])
            : ['display' => 0.0, 'regular' => 0.0, 'on_sale' => false];

        $regular = round((float) ($prices['regular'] ?? 0), 2);
        $display = round((float) ($prices['display'] ?? 0), 2);
        $onSale = !empty($prices['on_sale']);
        $pctOff = null;
        if ($onSale && $regular > 0 && $display < $regular) {
            $pctOff = (int) round((($regular - $display) / $regular) * 100);
        }

        $published = (string) ($row['product_status'] ?? '') === 'published';
        $variantActive = !empty($row['variant_active']);
        $imagePath = trim((string) ($row['image_path'] ?? ''));
        $imageUrl = $imagePath !== '' ? asset_url($imagePath) : asset_url('assets/images/logo-placeholder.svg');

        $availableStock = $hasCatalogue && $published && $variantActive
            ? InventoryService::availableQty($variantId)
            : 0;
        $availability = self::availabilityForLine($hasCatalogue, $published, $variantActive, $qty, $availableStock);
        $lineSubtotal = round($display * $qty, 2);
        $lineSavings = $onSale ? round(max(0, ($regular - $display) * $qty), 2) : 0.0;
        $catalogueVisible = $hasCatalogue && $published && $variantActive && $display > 0;
        $checkoutEligible = $catalogueVisible && ($availability['code'] ?? '') === 'available';

        return [
            'cart_item_id' => (int) ($row['cart_item_id'] ?? 0),
            'variant_id' => $variantId,
            'product_id' => $productId,
            'product_name' => $hasCatalogue ? (string) ($row['product_name'] ?? 'Product') : 'Unknown product',
            'product_slug' => $hasCatalogue ? (string) ($row['product_slug'] ?? '') : '',
            'variant_name' => $hasCatalogue ? (string) ($row['variant_name'] ?? '') : '—',
            'image_url' => $imageUrl,
            'regular_price' => $regular,
            'sale_price' => $display,
            'on_sale' => $onSale,
            'discount_percent' => $pctOff,
            'quantity' => $qty,
            'stored_quantity' => $qty,
            'available_stock' => $availableStock,
            'line_subtotal' => $lineSubtotal,
            'line_savings' => $lineSavings,
            'line_created_at' => (string) ($row['line_created_at'] ?? ''),
            'grants_free_delivery' => !empty($row['grants_free_delivery']),
            'category_id' => (int) ($row['category_id'] ?? 0),
            'availability_label' => $availability['label'],
            'availability_code' => $availability['code'],
            'checkout_eligible' => $checkoutEligible,
            'included_in_purchasable_totals' => $catalogueVisible,
        ];
    }

    /**
     * @return array{label: string, code: string}
     */
    private static function availabilityForLine(
        bool $hasCatalogue,
        bool $published,
        bool $variantActive,
        int $qty,
        int $available
    ): array {
        if (!$hasCatalogue) {
            return ['label' => 'Catalogue unavailable', 'code' => 'missing'];
        }
        if (!$published) {
            return ['label' => 'Unpublished', 'code' => 'unpublished'];
        }
        if (!$variantActive) {
            return ['label' => 'Inactive variant', 'code' => 'inactive'];
        }
        if ($available <= 0) {
            return ['label' => 'Out of stock', 'code' => 'out_of_stock'];
        }
        if ($qty > $available) {
            return [
                'label' => 'Qty exceeds available stock (' . $available . ' available)',
                'code' => 'qty_exceeds_stock',
            ];
        }

        return ['label' => 'Available', 'code' => 'available'];
    }

    /**
     * @param list<array<string, mixed>> $pricingLines
     * @return array<string, mixed>
     */
    private static function couponBlock(
        PDO $pdo,
        string $savedCoupon,
        array $pricingLines,
        int $customerId,
        float $offerDiscount,
        bool $offerStacks,
        bool $contextVerified = true
    ): array {
        $block = self::emptyCouponBlock();
        if ($savedCoupon === '') {
            $block['message'] = 'No coupon applied';

            return $block;
        }

        $block['code'] = $savedCoupon;
        $block['has_saved_code'] = true;
        $block['extra_queries'] = 0;

        $metaStmt = $pdo->prepare('SELECT * FROM coupons WHERE code = ? LIMIT 1');
        $metaStmt->execute([$savedCoupon]);
        $meta = $metaStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $block['extra_queries'] = 1;

        if (is_array($meta)) {
            $block['name'] = trim((string) ($meta['internal_name'] ?? '')) ?: (string) ($meta['code'] ?? $savedCoupon);
            $block['discount_type'] = (string) ($meta['discount_type'] ?? 'percent');
            $block['discount_value'] = (float) ($meta['discount_value'] ?? 0);
            $block['discount_value_display'] = self::formatCouponValueDisplay($block['discount_type'], $block['discount_value']);
        }

        if ($pricingLines === []) {
            $block['status'] = 'Saved — eligibility not verified';
            $block['status_code'] = 'unverified';
            $block['calculated_discount'] = 0.0;
            $block['message'] = 'Coupon is saved on the cart but purchasable items are empty.';

            return $block;
        }

        $validation = CouponService::validateForCart(
            $savedCoupon,
            $pricingLines,
            $customerId,
            $offerDiscount,
            $offerStacks
        );
        $block['validation_message'] = (string) ($validation['message'] ?? '');
        $block['calculated_discount'] = !empty($validation['ok'])
            ? (float) ($validation['discount'] ?? 0)
            : 0.0;
        $block['status'] = self::couponStatusLabel($validation, $meta);
        $block['status_code'] = !empty($validation['ok']) ? 'applied' : (string) ($validation['reason'] ?? 'ineligible');
        $block['context_verified'] = $contextVerified;
        if (!$contextVerified && ($block['status_code'] ?? '') === 'applied') {
            $block['status'] = 'Applied (account delivery context only — unverified vs live session)';
        }

        return $block;
    }

    /**
     * @param array{ok?: bool, reason?: string, message?: string} $validation
     * @param array<string, mixed>|null $meta
     */
    private static function couponStatusLabel(array $validation, ?array $meta): string
    {
        if (!empty($validation['ok'])) {
            return 'Applied';
        }
        $reason = (string) ($validation['reason'] ?? '');
        if ($reason === 'min_cart') {
            return 'Minimum requirement not met';
        }
        if ($reason === 'invalid') {
            if (is_array($meta)) {
                $active = !empty($meta['is_active']);
                $now = time();
                $starts = isset($meta['starts_at']) && $meta['starts_at'] !== null ? strtotime((string) $meta['starts_at']) : null;
                $ends = isset($meta['ends_at']) && $meta['ends_at'] !== null ? strtotime((string) $meta['ends_at']) : null;
                if (!$active || ($starts !== false && $starts !== null && $starts > $now)
                    || ($ends !== false && $ends !== null && $ends < $now)) {
                    return 'Expired';
                }
            }

            return 'Not eligible';
        }

        return 'Not eligible';
    }

    private static function formatCouponValueDisplay(string $type, float $value): string
    {
        if ($type === 'fixed') {
            return catalogue_format_price($value);
        }

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') . '%';
    }

    /** @return array<string, mixed> */
    private static function emptyCouponBlock(): array
    {
        return [
            'has_saved_code' => false,
            'code' => null,
            'name' => null,
            'discount_type' => null,
            'discount_value' => null,
            'discount_value_display' => null,
            'status' => null,
            'status_code' => null,
            'calculated_discount' => 0.0,
            'validation_message' => null,
            'message' => 'No coupon applied',
            'extra_queries' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $totals
     * @param array<string, mixed> $offerUi
     * @return array<string, mixed>
     */
    private static function buildOfferBlock(
        PDO $pdo,
        array $totals,
        array $offerUi,
        int $customerId,
        bool $contextVerified = true
    ): array {
        $block = self::emptyOfferBlock();
        $applied = is_array($offerUi['applied'] ?? null) ? $offerUi['applied'] : null;
        $discount = (float) ($totals['offer_discount'] ?? 0);
        if ($applied === null || $discount <= 0) {
            $block['message'] = 'No automatic offer applied';

            return $block;
        }

        $block['applicable'] = true;
        $block['name'] = (string) ($applied['name'] ?? '');
        $block['amount'] = round($discount, 2);
        $block['status'] = 'Applied';
        $block['stacks_with_coupons'] = !empty($applied['stack_with_coupons']);
        $block['context_verified'] = $contextVerified;
        $block['extra_queries'] = 0;
        if (!$contextVerified) {
            $block['status'] = 'Applied (account delivery context only — unverified vs live session)';
        }

        $offerId = isset($applied['offer_id']) ? (int) $applied['offer_id'] : (int) ($totals['offer_id'] ?? 0);
        if ($offerId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM offers WHERE id = ? LIMIT 1');
            $stmt->execute([$offerId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $block['extra_queries'] = 1;
            if (is_array($row)) {
                $card = OfferStorefront::cardFromRow($row, $customerId);
                $block['description'] = is_array($card)
                    ? trim((string) ($card['description'] ?? $card['apply_line'] ?? ''))
                    : '';
                $block['discount_type'] = (string) ($row['discount_type'] ?? 'percent');
                $block['discount_value'] = (float) ($row['discount_value'] ?? 0);
            }
        }

        return $block;
    }

    /** @return array<string, mixed> */
    private static function emptyOfferBlock(): array
    {
        return [
            'applicable' => false,
            'name' => null,
            'description' => null,
            'amount' => 0.0,
            'status' => null,
            'discount_type' => null,
            'discount_value' => null,
            'stacks_with_coupons' => false,
            'message' => 'No automatic offer applied',
            'extra_queries' => 0,
        ];
    }
}