<?php

declare(strict_types=1);

/**
 * Storefront copy for delivery coverage, serviceability and expansion messaging.
 * Admin and technical errors stay outside this class.
 */
final class DeliveryCustomerMessages
{
    /** @var list<string> */
    private const COVERAGE_FAILURE_CODES = [
        'outside_zone',
    ];

    // —— Standard library (A–K) ——————————————————————————————————————————————

    public static function generalUnavailableHeading(): string
    {
        return 'We’re coming to your neighbourhood soon!';
    }

    public static function generalUnavailableMessage(): string
    {
        return 'We’re not delivering to this location just yet. We’re working hard to bring fresh Veggie Tokri goodness to your area. Your address has been saved.';
    }

    public static function savedUnavailableHeading(): string
    {
        return 'Not delivering here yet';
    }

    public static function savedUnavailableMessage(): string
    {
        return 'We hope to serve your neighbourhood soon!';
    }

    public static function cartUnavailableHeading(): string
    {
        return 'Your area is not serviceable just yet';
    }

    public static function cartUnavailableMessage(): string
    {
        return 'We’re working to bring Veggie Tokri to your neighbourhood. Your cart is saved, so you can continue shopping and place your order when delivery becomes available.';
    }

    public static function checkoutUnavailableHeading(): string
    {
        return 'We’re not in your neighbourhood just yet';
    }

    public static function checkoutUnavailableMessage(): string
    {
        return 'We’d love to deliver your favourites to your doorstep. We’re working to expand our delivery network. Please choose another delivery location to continue.';
    }

    public static function productExpansionTeaser(): string
    {
        return 'Fresh Veggie Tokri goodness is coming to more neighbourhoods soon!';
    }

    public static function searchEmpty(): string
    {
        return 'We couldn’t find that location. Try searching with a nearby area, street or landmark.';
    }

    public static function gpsOutsideCoverage(): string
    {
        return 'This location is not covered yet. We’re working to reach more neighbourhoods soon!';
    }

    public static function manualSavedOutside(): string
    {
        return 'Your address has been saved! We’re not serving this area yet, but we hope to deliver fresh groceries to your doorstep soon.';
    }

    public static function locationUpdatedSuccess(): string
    {
        return 'Your delivery location has been updated successfully.';
    }

    public static function generalExpansionInfo(): string
    {
        return 'We’re expanding our delivery network to reach more neighbourhoods. Stay tuned!';
    }

    public static function slotUnavailable(): string
    {
        return 'No delivery slots are available for this location right now. Please try another delivery location or check again later.';
    }

    public static function deliveryAvailableStatus(): string
    {
        return 'Delivery available';
    }

    // —— Map / area code (not coverage expansion) ———————————————————————————

    public static function mapPinRequiredHeadline(): string
    {
        return 'We need your exact delivery location on the map to check whether we can deliver to your address.';
    }

    public static function mapPinRequiredDetail(): string
    {
        return 'Delivery availability and charges depend on how far you are from our store, so your area alone is not enough.';
    }

    /** @return array{message: string, message_detail: string} */
    public static function mapPinRequired(): array
    {
        return [
            'message' => self::mapPinRequiredHeadline(),
            'message_detail' => self::mapPinRequiredDetail(),
        ];
    }

    public static function missingAreaCode(): string
    {
        return 'We could not check delivery without your area code. Please add it to your address.';
    }

    public static function invalidAreaCodeEmpty(): string
    {
        return 'Enter your 6-digit area code.';
    }

    public static function invalidAreaCodeFormat(): string
    {
        return 'Enter a valid 6-digit area code.';
    }

    public static function addressValidationOutsideCoverage(): string
    {
        return 'We’re not delivering to this area just yet. We’re working hard to reach more neighbourhoods soon.';
    }

    // —— Legacy entry points —————————————————————————————————————————————————

    /** Single-line coverage denial (pin check, zone resolver default body). */
    public static function pinCheckUnavailable(): string
    {
        return self::generalUnavailableMessage();
    }

    public static function serviceAvailableLine(): string
    {
        return 'Good news — we deliver to your area.';
    }

    public static function serviceAvailableWithDistance(float $km): string
    {
        return 'We deliver to your area (about ' . round($km, 1) . ' km from our store).';
    }

    // —— Classification ————————————————————————————————————————————————————

    public static function isCoverageFailureCode(?string $code): bool
    {
        if ($code === null || $code === '') {
            return false;
        }

        return in_array($code, self::COVERAGE_FAILURE_CODES, true);
    }

    /**
     * True when a quote message is our standard expansion / unserviceable copy (not a technical or slot error).
     */
    public static function isExpansionCoverageMessage(string $message): bool
    {
        $message = trim($message);
        if ($message === '') {
            return false;
        }
        $needles = [
            self::generalUnavailableMessage(),
            self::cartUnavailableMessage(),
            self::checkoutUnavailableMessage(),
            self::manualSavedOutside(),
            self::gpsOutsideCoverage(),
            self::addressValidationOutsideCoverage(),
            self::pinCheckUnavailable(),
        ];
        foreach ($needles as $n) {
            if ($message === $n) {
                return true;
            }
        }

        return str_contains($message, 'not delivering to this location just yet')
            || str_contains($message, 'not in your neighbourhood just yet')
            || str_contains($message, 'not serviceable just yet')
            || str_contains($message, 'not serving this area yet')
            || str_contains($message, 'not covered yet');
    }

    /**
     * Map a failed checkout quote to customer-facing copy for cart / checkout surfaces.
     */
    public static function quoteFailureMessage(?string $failureCode, ?string $fallback, string $surface): string
    {
        $fallback = trim((string) $fallback);
        if (self::isCoverageFailureCode($failureCode) || self::isExpansionCoverageMessage($fallback)) {
            return match ($surface) {
                'checkout' => self::checkoutUnavailableMessage(),
                'cart' => self::cartUnavailableMessage(),
                default => self::generalUnavailableMessage(),
            };
        }

        return $fallback !== '' ? $fallback : self::generalUnavailableMessage();
    }

    /** @return array{heading: string, message: string, tone: string} */
    public static function cartCoverageBanner(): array
    {
        return [
            'heading' => self::cartUnavailableHeading(),
            'message' => self::cartUnavailableMessage(),
            'tone' => 'expansion',
        ];
    }

    /** @return array{heading: string, message: string, tone: string} */
    public static function checkoutCoverageBanner(): array
    {
        return [
            'heading' => self::checkoutUnavailableHeading(),
            'message' => self::checkoutUnavailableMessage(),
            'tone' => 'expansion',
        ];
    }

    /** Snapshot fields after refreshServiceability when not serviceable. */
    /** @return array{service_heading: string, service_message: string} */
    public static function sessionUnserviceableCopy(bool $fromSavedPick = false): array
    {
        if ($fromSavedPick) {
            return [
                'service_heading' => self::savedUnavailableHeading(),
                'service_message' => self::savedUnavailableMessage(),
            ];
        }

        return [
            'service_heading' => self::generalUnavailableHeading(),
            'service_message' => self::generalUnavailableMessage(),
        ];
    }

    /** Ajax select-address success toast when address stored. */
    public static function selectAddressSuccessToast(bool $serviceable): string
    {
        return $serviceable ? self::locationUpdatedSuccess() : self::manualSavedOutside();
    }

    /**
     * JSON payload embedded once per public page for JS fallbacks.
     *
     * @return array<string, string>
     */
    public static function clientPayload(): array
    {
        return [
            'generalHeading' => self::generalUnavailableHeading(),
            'generalMessage' => self::generalUnavailableMessage(),
            'savedHeading' => self::savedUnavailableHeading(),
            'savedMessage' => self::savedUnavailableMessage(),
            'cartHeading' => self::cartUnavailableHeading(),
            'cartMessage' => self::cartUnavailableMessage(),
            'checkoutHeading' => self::checkoutUnavailableHeading(),
            'checkoutMessage' => self::checkoutUnavailableMessage(),
            'productTeaser' => self::productExpansionTeaser(),
            'searchEmpty' => self::searchEmpty(),
            'gpsOutside' => self::gpsOutsideCoverage(),
            'manualSavedOutside' => self::manualSavedOutside(),
            'locationUpdated' => self::locationUpdatedSuccess(),
            'expansionInfo' => self::generalExpansionInfo(),
            'slotUnavailable' => self::slotUnavailable(),
            'deliveryAvailable' => self::deliveryAvailableStatus(),
            'invalidAreaEmpty' => self::invalidAreaCodeEmpty(),
            'invalidAreaFormat' => self::invalidAreaCodeFormat(),
        ];
    }
}