<?php

declare(strict_types=1);

/**
 * Cart / checkout free-delivery progress + delivery preview copy.
 *
 * Every number comes from server totals (the same threshold and eligible amount the delivery
 * quote uses). Nothing is recalculated on the client; the cart AJAX endpoints return this
 * component pre-rendered so every surface shows the same state.
 */
final class CartDeliveryBanner
{
    public const MSG_SELECT_ADDRESS = 'Select your delivery address to see your delivery charge.';
    public const MSG_UPDATE_ADDRESS = 'Update your saved delivery address to see your delivery charge.';
    public const MSG_SUMMARY_NO_ADDRESS = 'Select an address to calculate delivery charge.';
    public const MSG_UNLOCKED = 'Congratulations! You\'ve unlocked FREE delivery.';
    public const CAPTION_PREVIEW = 'Your final delivery charge is confirmed once you choose your address.';
    private const CTA_HREF = '/checkout';
    private const CTA_LABEL = 'Select delivery address';
    private const CTA_LOCATION_LABEL = 'Select Location';
    private const CTA_CHANGE_LABEL = 'Change address';
    private const MSG_PENDING_LOCATION_TITLE = 'Select your delivery location';
    private const MSG_PENDING_LOCATION_BODY = 'Check delivery charges, minimum order and free delivery benefits in your area.';
    /** Within this share of the threshold the copy switches to "almost there". */
    private const ALMOST_RATIO = 0.25;

    /**
     * @param array<string, mixed> $totals
     * @return array<string, mixed> message, heading?, tone, show_progress, progress, state, threshold, current, remaining, caption?, cta_href?, cta_label?
     */
    public static function fromTotals(array $totals): array
    {
        $quoteMsg = trim((string) ($totals['delivery_quote_message'] ?? ''));
        $failureCode = isset($totals['delivery_quote_failure_code']) ? (string) $totals['delivery_quote_failure_code'] : '';

        if ($quoteMsg !== '') {
            if (self::isSelectAddressMessage($quoteMsg)) {
                return self::pendingAddress($totals);
            }
            if (self::isSelectSlotMessage($quoteMsg)) {
                return self::neutral('Address saved — choose your delivery slot at checkout to see your delivery charge.');
            }
            if (DeliveryCustomerMessages::isCoverageFailureCode($failureCode) || DeliveryCustomerMessages::isExpansionCoverageMessage($quoteMsg)) {
                return self::withCta(self::expansion(DeliveryCustomerMessages::cartCoverageBanner()), self::CTA_CHANGE_LABEL);
            }

            return self::withCta(self::neutral($quoteMsg), self::CTA_CHANGE_LABEL);
        }

        if (empty($totals['delivery_quote_accurate'])) {
            return self::pendingAddress($totals);
        }

        if (empty($totals['delivery_serviceable'])) {
            return self::withCta(self::expansion(DeliveryCustomerMessages::cartCoverageBanner()), self::CTA_CHANGE_LABEL);
        }

        $fee = (float) ($totals['delivery_fee'] ?? 0);
        $threshold = (float) ($totals['free_delivery_threshold'] ?? 0);
        $toFree = (float) ($totals['amount_to_free_delivery'] ?? 0);
        $eligible = !empty($totals['free_delivery_eligible']);
        $current = isset($totals['delivery_eligible_subtotal'])
            ? (float) $totals['delivery_eligible_subtotal']
            : max(0.0, $threshold - $toFree);

        if ($fee <= 0) {
            $unlocked = $eligible && $threshold > 0 && $current >= $threshold;
            return self::progressBanner(
                $unlocked ? self::MSG_UNLOCKED : 'You get FREE delivery on this order.',
                'success',
                'unlocked',
                $threshold,
                $threshold > 0 ? max($current, $unlocked ? $threshold : 0.0) : 0.0,
                0.0,
                $threshold > 0 && $unlocked,
                null
            );
        }

        if ($eligible && $toFree > 0) {
            return self::progressBanner(
                self::remainingMessage($toFree, $threshold),
                'progress',
                $threshold > 0 && $toFree <= $threshold * self::ALMOST_RATIO ? 'almost' : 'progress',
                $threshold,
                $current,
                $toFree,
                $threshold > 0,
                'Delivery charge: ' . catalogue_format_price($fee) . ' until you unlock free delivery.'
            );
        }

        return self::neutral('Delivery charge: ' . catalogue_format_price($fee));
    }

    /**
     * Order-summary helper line when delivery quote is not yet resolved.
     *
     * @param array<string, mixed> $totals
     */
    public static function summaryPendingMessage(array $totals): string
    {
        $quoteMsg = trim((string) ($totals['delivery_quote_message'] ?? ''));
        if ($quoteMsg !== '') {
            if (self::isSelectAddressMessage($quoteMsg)) {
                return self::MSG_SUMMARY_NO_ADDRESS;
            }
            if (self::isSelectSlotMessage($quoteMsg)) {
                return 'Choose a delivery slot at checkout to calculate delivery charge.';
            }

            return $quoteMsg;
        }
        if (empty($totals['delivery_quote_accurate'])) {
            return self::MSG_SUMMARY_NO_ADDRESS;
        }
        if (empty($totals['delivery_serviceable'])) {
            return DeliveryCustomerMessages::cartUnavailableMessage();
        }

        return '';
    }

    /** "Add ₹X more to unlock FREE delivery!" / "You're almost there! Just ₹X more for free delivery." */
    private static function remainingMessage(float $toFree, float $threshold): string
    {
        $amt = catalogue_format_price($toFree);
        if ($threshold > 0 && $toFree <= $threshold * self::ALMOST_RATIO) {
            return 'You\'re almost there! Just ' . $amt . ' more for free delivery.';
        }

        return 'Add ' . $amt . ' more to unlock FREE delivery!';
    }

    /**
     * Delivery quote not confirmed yet — no free-delivery progress until zone is known.
     *
     * @param array<string, mixed> $totals
     * @return array<string, mixed>
     */
    private static function pendingAddress(array $totals): array
    {
        $quoteMsg = trim((string) ($totals['delivery_quote_message'] ?? ''));
        if ($quoteMsg !== '' && self::isUpdateAddressMessage($quoteMsg)) {
            return self::withLocationModalCta(self::neutral($quoteMsg), self::CTA_LOCATION_LABEL);
        }

        return self::withLocationModalCta(self::pendingLocationPrompt(), self::CTA_LOCATION_LABEL);
    }

    /** @return array<string, mixed> */
    private static function pendingLocationPrompt(): array
    {
        $banner = self::neutral(self::MSG_PENDING_LOCATION_TITLE);
        $banner['caption'] = self::MSG_PENDING_LOCATION_BODY;
        $banner['state'] = 'pending_location';

        return $banner;
    }

    /** @return array<string, mixed> */
    private static function progressBanner(
        string $message,
        string $tone,
        string $state,
        float $threshold,
        float $current,
        float $remaining,
        bool $showProgress,
        ?string $caption
    ): array {
        $percent = $threshold > 0 ? (int) max(0, min(100, round($current / $threshold * 100))) : ($showProgress ? 100 : 0);
        if ($state === 'unlocked' && $threshold > 0) {
            $percent = 100;
        }
        $banner = [
            'message' => $message,
            'tone' => $tone,
            'state' => $state,
            'show_progress' => $showProgress,
            'progress' => $percent,
            'threshold' => $threshold,
            'current' => $current,
            'remaining' => $remaining,
        ];
        if ($caption !== null && $caption !== '') {
            $banner['caption'] = $caption;
        }

        return $banner;
    }

    /** @return array<string, mixed> */
    private static function neutral(string $message): array
    {
        return [
            'message' => $message,
            'tone' => 'muted',
            'state' => 'neutral',
            'show_progress' => false,
            'progress' => 0,
            'threshold' => 0.0,
            'current' => 0.0,
            'remaining' => 0.0,
        ];
    }

    /**
     * @param array{heading: string, message: string, tone: string} $expansion
     * @return array<string, mixed>
     */
    private static function expansion(array $expansion): array
    {
        return [
            'heading' => $expansion['heading'],
            'message' => $expansion['message'],
            'tone' => $expansion['tone'],
            'state' => 'expansion',
            'show_progress' => false,
            'progress' => 0,
            'threshold' => 0.0,
            'current' => 0.0,
            'remaining' => 0.0,
        ];
    }

    /**
     * @param array<string, mixed> $banner
     * @return array<string, mixed>
     */
    private static function withCta(array $banner, string $label = self::CTA_LABEL): array
    {
        $banner['cta_href'] = url_base() . self::CTA_HREF;
        $banner['cta_label'] = $label;

        return $banner;
    }

    /**
     * @param array<string, mixed> $banner
     * @return array<string, mixed>
     */
    private static function withLocationModalCta(array $banner, string $label = self::CTA_LOCATION_LABEL): array
    {
        $banner['cta_opens_location_modal'] = true;
        $banner['cta_label'] = $label;

        return $banner;
    }

    public static function isUpdateAddressMessage(string $quoteMsg): bool
    {
        $lower = strtolower($quoteMsg);

        return str_contains($lower, 'update your saved delivery address')
            || str_contains($lower, 'update your delivery address')
            || str_contains($lower, 'delivery address with a confirmed location');
    }

    public static function isSelectAddressMessage(string $quoteMsg): bool
    {
        $lower = strtolower($quoteMsg);

        return str_contains($lower, 'select a delivery address')
            || str_contains($lower, 'select delivery address')
            || str_contains($lower, 'select your delivery address')
            || str_contains($lower, 'select an address')
            || str_contains($lower, 'delivery address for an accurate')
            || str_contains($lower, 'update your saved delivery address')
            || str_contains($lower, 'update your delivery address')
            || str_contains($lower, 'delivery address with a confirmed location');
    }

    public static function isSelectSlotMessage(string $quoteMsg): bool
    {
        return str_contains(strtolower($quoteMsg), 'delivery slot');
    }
}
