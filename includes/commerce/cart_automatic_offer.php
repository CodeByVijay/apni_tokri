<?php

declare(strict_types=1);

/**
 * Cart and checkout UI for automatic offers — read-only; pricing remains PromotionService.
 */
final class CartAutomaticOfferService
{
    /**
     * @param list<array<string, mixed>> $lines pricing lines
     * @param array<string, mixed> $totals server totals (offer_discount, offer_label, …)
     * @return array{
     *   render: bool,
     *   applied: ?array{name: string, amount: float, stack_with_coupons: bool, countdown_end_unix: ?int},
     *   unlock: ?array<string, mixed>,
     *   notice: ?string,
     * }
     */
    public static function forCart(array $lines, ?int $customerId, array $totals): array
    {
        $empty = ['render' => false, 'applied' => null, 'unlock' => null, 'notice' => null];
        if ($lines === [] || !CommerceGateway::useDatabase() || !Install::isSchemaReady()) {
            return $empty;
        }

        $merch = 0.0;
        foreach ($lines as $line) {
            $merch += (float) ($line['unit_price'] ?? 0) * (int) ($line['qty'] ?? 0);
        }

        $offerDisc = (float) ($totals['offer_discount'] ?? 0);
        $offerLabel = trim((string) ($totals['offer_label'] ?? ''));
        $stacks = !empty($totals['offer_stack_with_coupons']);
        $couponError = trim((string) ($totals['coupon_error'] ?? ''));

        $applied = null;
        $unlock = null;
        $notice = null;

        if ($offerDisc > 0 && $offerLabel !== '') {
            $countdownUnix = null;
            $rawUnix = (int) ($totals['offer_countdown_end_unix'] ?? 0);
            if ($rawUnix > time()) {
                $countdownUnix = $rawUnix;
            }
            $offerId = isset($totals['offer_id']) ? (int) $totals['offer_id'] : 0;
            $applied = [
                'name' => $offerLabel,
                'amount' => $offerDisc,
                'stack_with_coupons' => $stacks,
                'countdown_end_unix' => $countdownUnix,
                'offer_id' => $offerId > 0 ? $offerId : null,
            ];
            if (!$stacks && $couponError !== '') {
                $notice = $couponError;
            }
        } else {
            $unlock = self::pickUnlockHint($lines, $customerId, $merch);
        }

        $render = $applied !== null || $unlock !== null || ($notice !== null && $notice !== '');

        return ['render' => $render, 'applied' => $applied, 'unlock' => $unlock, 'notice' => $notice];
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return array<string, mixed>|null
     */
    private static function pickUnlockHint(array $lines, ?int $customerId, float $merch): ?array
    {
        $bestHint = null;
        $bestScore = PHP_FLOAT_MAX;

        foreach (OfferStorefront::visibleRows($customerId) as $row) {
            $scope = (string) ($row['scope'] ?? 'store');
            if ($scope === 'first_order') {
                if ($customerId !== null && !PromotionService::isFirstPaidOrderCustomer($customerId)) {
                    continue;
                }
            }

            $min = $row['min_cart_value'] !== null && $row['min_cart_value'] !== ''
                ? (float) $row['min_cart_value'] : 0.0;

            $eligible = PromotionService::eligibleMerchandiseSubtotal($row, $lines, $customerId);
            if ($eligible <= 0) {
                continue;
            }

            if ($scope === 'first_order' && $customerId === null && $min > 0 && $merch >= $min) {
                $card = OfferStorefront::cardFromRow($row, $customerId);
                if ($card === null) {
                    continue;
                }

                return self::loginUnlockCard($card, $row, $merch, $min);
            }

            if ($min <= 0 || $merch >= $min) {
                continue;
            }

            $shortfall = $min - $merch;
            $potential = PromotionService::discountFromRow($row, $eligible);
            $score = $shortfall - ($potential * 0.001);
            if ($score < $bestScore) {
                $bestScore = $score;
                $card = OfferStorefront::cardFromRow($row, $customerId);
                if ($card === null) {
                    continue;
                }
                $bestHint = [
                    'headline' => (string) ($card['headline'] ?? ''),
                    'name' => (string) ($card['name'] ?? ''),
                    'shortfall' => $shortfall,
                    'shortfall_display' => catalogue_format_price(max(1, (float) ceil($shortfall))),
                    'min' => $min,
                    'merch' => $merch,
                    'merch_display' => catalogue_format_price($merch),
                    'min_display' => catalogue_format_price($min),
                    'progress_pct' => min(99.9, max(0, ($merch / $min) * 100)),
                    'scope_line' => self::eligibleScopeLine($row),
                    'needs_login' => !empty($card['needs_login']),
                ];
            }
        }

        if ($bestHint !== null) {
            return $bestHint;
        }

        foreach (OfferStorefront::visibleRows($customerId) as $row) {
            if ((string) ($row['scope'] ?? '') !== 'first_order' || $customerId !== null) {
                continue;
            }
            $min = $row['min_cart_value'] !== null && $row['min_cart_value'] !== ''
                ? (float) $row['min_cart_value'] : 0.0;
            if ($min > 0 && $merch < $min) {
                continue;
            }
            $eligible = PromotionService::eligibleMerchandiseSubtotal($row, $lines, $customerId);
            if ($eligible <= 0) {
                continue;
            }
            $card = OfferStorefront::cardFromRow($row, $customerId);
            if ($card === null) {
                continue;
            }

            return self::loginUnlockCard($card, $row, $merch, $min);
        }

        return null;
    }

    /** @param array<string, mixed> $card @param array<string, mixed> $row */
    private static function loginUnlockCard(array $card, array $row, float $merch, float $min): array
    {
        return [
            'headline' => (string) ($card['headline'] ?? ''),
            'name' => (string) ($card['name'] ?? ''),
            'shortfall' => 0.0,
            'shortfall_display' => '',
            'min' => $min,
            'merch' => $merch,
            'merch_display' => catalogue_format_price($merch),
            'min_display' => $min > 0 ? catalogue_format_price($min) : '',
            'progress_pct' => 0,
            'scope_line' => self::eligibleScopeLine($row),
            'needs_login' => true,
            'login_only' => true,
        ];
    }

    /** @param array<string, mixed> $row */
    private static function eligibleScopeLine(array $row): string
    {
        $scope = (string) ($row['scope'] ?? 'store');
        $target = OfferAdminService::targetSummary($row);
        $label = trim((string) ($target['label'] ?? ''));

        return match ($scope) {
            'variant' => $label !== '' ? 'Eligible pack: ' . $label : '',
            'product' => $label !== '' ? 'Eligible: ' . $label . ' (all pack sizes)' : '',
            'category' => $label !== '' ? 'Eligible: ' . $label . ' items in your cart' : '',
            'first_order' => 'First paid order — eligible items in your cart',
            default => '',
        };
    }
}