<?php

declare(strict_types=1);

/**
 * Persisted automatic-offer vs coupon attribution on orders (Phase 4).
 * Does not change pricing — only records server totals at placement time.
 */
final class OrderDiscountAttribution
{
    private static ?bool $columnsReady = null;

    public static function columnsReady(?PDO $pdo = null): bool
    {
        if (self::$columnsReady !== null) {
            return self::$columnsReady;
        }
        if (!CommerceGateway::useDatabase() || !Install::isSchemaReady()) {
            self::$columnsReady = false;

            return false;
        }
        $pdo = $pdo ?? Database::pdo();
        try {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $stmt->execute(['orders', 'offer_discount']);
            self::$columnsReady = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable $e) {
            self::$columnsReady = false;
        }

        return self::$columnsReady;
    }

    /**
     * Authoritative snapshot from checkout totals (never from browser).
     *
     * @param array<string, mixed> $totals PricingService / CartService::totals shape
     * @return array{
     *   offer_id: ?int,
     *   offer_name: ?string,
     *   offer_discount: float,
     *   coupon_discount: float,
     * }
     */
    public static function snapshotFromCheckoutTotals(array $totals): array
    {
        $offerDiscount = round(max(0.0, (float) ($totals['offer_discount'] ?? 0)), 2);
        $couponDiscount = round(max(0.0, (float) ($totals['coupon_discount'] ?? 0)), 2);
        $offerId = isset($totals['offer_id']) && (int) $totals['offer_id'] > 0
            ? (int) $totals['offer_id'] : null;
        $offerName = trim((string) ($totals['offer_label'] ?? ''));
        if ($offerDiscount <= 0.0) {
            $offerId = null;
            $offerName = '';
        }

        return [
            'offer_id' => $offerId,
            'offer_name' => $offerName !== '' ? $offerName : null,
            'offer_discount' => $offerDiscount,
            'coupon_discount' => $couponDiscount,
        ];
    }

    /** SQL column list fragment for INSERT (trailing comma after coupon_code). */
    public static function insertColumnSql(): string
    {
        return 'offer_id, offer_name, offer_discount, coupon_discount,';
    }

    /**
     * @param array<string, mixed> $totals
     * @return list<int|string|float|null>
     */
    public static function insertBindings(array $totals): array
    {
        $s = self::snapshotFromCheckoutTotals($totals);

        return [
            $s['offer_id'],
            $s['offer_name'],
            $s['offer_discount'],
            $s['coupon_discount'],
        ];
    }

    /**
     * @param array<string, mixed> $orderRow orders.* row
     * @return array{
     *   lines: list<array{key: string, label: string, amount: float}>,
     *   combined: float,
     *   offer_discount: float,
     *   coupon_discount: float,
     *   offer_id: ?int,
     *   offer_name: ?string,
     *   coupon_code: ?string,
     *   legacy_combined_only: bool,
     * }
     */
    public static function presentation(array $orderRow): array
    {
        $combined = round((float) ($orderRow['discount_total'] ?? 0), 2);
        $couponCode = isset($orderRow['coupon_code']) && trim((string) $orderRow['coupon_code']) !== ''
            ? trim((string) $orderRow['coupon_code']) : null;

        $offerDisc = 0.0;
        $couponDisc = 0.0;
        $offerId = null;
        $offerName = null;
        $legacy = true;

        if (self::columnsReady() && array_key_exists('offer_discount', $orderRow)) {
            $offerDisc = round(max(0.0, (float) ($orderRow['offer_discount'] ?? 0)), 2);
            $couponDisc = round(max(0.0, (float) ($orderRow['coupon_discount'] ?? 0)), 2);
            $offerName = trim((string) ($orderRow['offer_name'] ?? ''));
            $offerName = $offerName !== '' ? $offerName : null;
            $offerId = isset($orderRow['offer_id']) && (int) $orderRow['offer_id'] > 0
                ? (int) $orderRow['offer_id'] : null;
            if ($offerDisc > 0 || $couponDisc > 0 || $offerName !== null) {
                $legacy = false;
            }
        }

        $lines = [];
        if (!$legacy) {
            if ($offerDisc > 0) {
                $label = 'Automatic offer';
                if ($offerName !== null) {
                    $label .= ' — ' . $offerName;
                }
                $lines[] = ['key' => 'offer', 'label' => $label, 'amount' => $offerDisc];
            }
            if ($couponDisc > 0) {
                $label = 'Coupon discount';
                if ($couponCode !== null) {
                    $label .= ' — ' . $couponCode;
                }
                $lines[] = ['key' => 'coupon', 'label' => $label, 'amount' => $couponDisc];
            }
        } elseif ($combined > 0) {
            $label = 'Discount';
            if ($couponCode !== null) {
                $label .= ' (' . $couponCode . ')';
            }
            $lines[] = ['key' => 'combined', 'label' => $label, 'amount' => $combined];
        }

        return [
            'lines' => $lines,
            'combined' => $combined,
            'offer_discount' => $offerDisc,
            'coupon_discount' => $couponDisc,
            'offer_id' => $offerId,
            'offer_name' => $offerName,
            'coupon_code' => $couponCode,
            'legacy_combined_only' => $legacy && $combined > 0,
        ];
    }
}