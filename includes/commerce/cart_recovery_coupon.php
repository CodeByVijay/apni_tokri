<?php

declare(strict_types=1);

/** Exclusive recovery coupons — reuse CouponRepository, no public visibility. */
final class CartRecoveryCouponService
{
    /**
     * Assign existing coupon to customer or return existing episode coupon id.
     *
     * @param array<string, mixed>|null $createSpec optional new coupon fields from admin
     * @return array{ok: bool, coupon_id?: int, code?: string, message?: string, margin?: array<string, mixed>}
     */
    public static function resolveCouponForEpisode(
        int $customerId,
        string $episodeKey,
        ?int $existingCouponId,
        ?array $createSpec,
        array $snapshot
    ): array {
        if ($existingCouponId !== null && $existingCouponId > 0) {
            $check = PushCouponNotificationService::validateForPromotionalPush($existingCouponId, $customerId);
            if (empty($check['ok'])) {
                return ['ok' => false, 'message' => (string) ($check['message'] ?? 'Coupon invalid.')];
            }
            $row = $check['coupon'];
            self::ensureAssignment($existingCouponId, $customerId);

            return [
                'ok' => true,
                'coupon_id' => $existingCouponId,
                'code' => (string) ($row['code'] ?? ''),
                'margin' => self::marginPreview($snapshot, $row),
            ];
        }
        $reuse = self::findEpisodeCoupon($episodeKey);
        if ($reuse !== null) {
            return $reuse;
        }
        if ($createSpec === null || empty($createSpec['create'])) {
            return ['ok' => true, 'coupon_id' => 0, 'code' => ''];
        }
        if (!Permission::can('coupons.manage')) {
            return ['ok' => false, 'message' => 'You do not have permission to create coupons.'];
        }

        return self::createExclusive($customerId, $episodeKey, $createSpec, $snapshot);
    }

    /** @return array{ok: bool, coupon_id?: int, code?: string, message?: string, margin?: array<string, mixed>}|null */
    private static function findEpisodeCoupon(string $episodeKey): ?array
    {
        if (!CartRecoverySchema::ready()) {
            return null;
        }
        $stmt = Database::pdo()->prepare(
            'SELECT coupon_id, customer_id FROM cart_recovery_reminders
             WHERE episode_key = ? AND coupon_id IS NOT NULL AND status NOT IN (\'cancelled\',\'failed\')
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$episodeKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $couponId = (int) ($row['coupon_id'] ?? 0);
        $customerId = (int) ($row['customer_id'] ?? 0);
        if ($couponId <= 0 || $customerId <= 0) {
            return null;
        }
        $check = PushCouponNotificationService::validateForPromotionalPush($couponId, $customerId);
        if (empty($check['ok'])) {
            return null;
        }

        return [
            'ok' => true,
            'coupon_id' => $couponId,
            'code' => (string) ($check['coupon']['code'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $snapshot
     * @return array{ok: bool, coupon_id?: int, code?: string, message?: string, margin?: array<string, mixed>}
     */
    private static function createExclusive(int $customerId, string $episodeKey, array $spec, array $snapshot): array
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $code = CouponAdminService::generateUniqueCode('VTREC', 7);
            $dtype = ($spec['discount_type'] ?? '') === 'percent' ? 'percent' : 'fixed';
            $dval = (float) ($spec['discount_value'] ?? 0);
            if ($dval <= 0) {
                throw new RuntimeException('Discount value required.');
            }
            $data = [
                'code' => $code,
                'internal_name' => 'Recovery ' . substr($episodeKey, 0, 40),
                'discount_type' => $dtype,
                'discount_value' => $dval,
                'min_cart_value' => $spec['min_cart_value'] ?? null,
                'max_discount' => $spec['max_discount'] ?? null,
                'usage_limit' => 1,
                'per_customer_limit' => 1,
                'first_order_only' => 0,
                'stackable_with_offers' => 0,
                'priority' => 0,
                'starts_at' => date('Y-m-d H:i:s'),
                'ends_at' => $spec['ends_at'] ?? date('Y-m-d H:i:s', strtotime('+14 days')),
                'is_active' => 1,
                'storefront_visible' => 0,
            ];
            $couponId = CouponRepository::save(null, $data, [$customerId], [], [], []);
            $pdo->commit();

            return [
                'ok' => true,
                'coupon_id' => $couponId,
                'code' => $code,
                'margin' => self::marginPreview($snapshot, $data),
            ];
        } catch (Throwable $e) {
            $pdo->rollBack();

            return ['ok' => false, 'message' => 'Could not create coupon: ' . $e->getMessage()];
        }
    }

    private static function ensureAssignment(int $couponId, int $customerId): void
    {
        $assigned = CouponRepository::assignedCustomerIds($couponId);
        if ($assigned === [] || in_array($customerId, $assigned, true)) {
            return;
        }
        CouponRepository::save(
            $couponId,
            array_merge(CouponRepository::find($couponId) ?? [], ['code' => CouponRepository::find($couponId)['code'] ?? '']),
            [$customerId],
            CouponRepository::categoryIds($couponId),
            CouponRepository::productIds($couponId),
            CouponRepository::excludedProductIds($couponId)
        );
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $couponRow
     * @return array<string, mixed>
     */
    public static function marginPreview(array $snapshot, array $couponRow): array
    {
        $merch = (float) ($snapshot['summary']['merchandise_subtotal_inr'] ?? 0);
        $couponDisc = self::estimateCouponDiscount($merch, $couponRow);
        $cost = self::estimateCartCost($snapshot);
        if ($cost === null) {
            return [
                'available' => false,
                'merchandise_inr' => $merch,
                'coupon_discount_inr' => $couponDisc,
            ];
        }

        return [
            'available' => true,
            'merchandise_inr' => $merch,
            'coupon_discount_inr' => $couponDisc,
            'estimated_cost_inr' => $cost,
            'estimated_margin_inr' => round($merch - $couponDisc - $cost, 2),
        ];
    }

    /** @param array<string, mixed> $couponRow */
    private static function estimateCouponDiscount(float $merch, array $couponRow): float
    {
        $type = (string) ($couponRow['discount_type'] ?? '');
        $val = (float) ($couponRow['discount_value'] ?? 0);
        if ($merch <= 0 || $val <= 0) {
            return 0.0;
        }
        if ($type === 'percent') {
            $d = $merch * ($val / 100);
            $max = $couponRow['max_discount'] !== null ? (float) $couponRow['max_discount'] : null;

            return round($max !== null ? min($d, $max) : $d, 2);
        }

        return round(min($val, $merch), 2);
    }

    /**
     * Preview discount impact without persisting a coupon.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public static function previewImpact(array $snapshot, array $spec, ?array $couponRow = null): array
    {
        $row = $couponRow ?? [
            'discount_type' => ($spec['discount_type'] ?? '') === 'percent' ? 'percent' : 'fixed',
            'discount_value' => (float) ($spec['discount_value'] ?? 0),
            'max_discount' => $spec['max_discount'] ?? null,
        ];

        return self::marginPreview($snapshot, $row);
    }

    /** @param array<string, mixed> $snapshot */
    private static function estimateCartCost(array $snapshot): ?float
    {
        if (!class_exists('PriceCalculator', false) || !Install::isSchemaReady()) {
            return null;
        }
        $lines = $snapshot['lines'] ?? [];
        $total = 0.0;
        $configured = 0;
        $needed = 0;
        foreach ($lines as $line) {
            if (empty($line['included_in_purchasable_totals'])) {
                continue;
            }
            $vid = (int) ($line['variant_id'] ?? 0);
            $qty = (int) ($line['quantity'] ?? 0);
            if ($vid <= 0 || $qty <= 0) {
                continue;
            }
            $needed++;
            try {
                $calc = PriceCalculator::forVariant($vid);
                $cost = $calc['total_cost'] ?? null;
                if ($cost === null || !is_numeric($cost)) {
                    continue;
                }
                $configured++;
                $total += (float) $cost * $qty;
            } catch (Throwable $e) {
                continue;
            }
        }
        if ($needed === 0 || $configured < $needed) {
            return null;
        }

        return round($total, 2);
    }
}