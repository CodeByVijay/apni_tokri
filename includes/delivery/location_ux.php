<?php

declare(strict_types=1);

/**
 * Storefront delivery-location UX (Phase 1–2): eligible pages and auto-open hints.
 */
final class DeliveryLocationUx
{
    /** @var list<string> */
    private const ELIGIBLE_BASENAMES = [
        'index.php',
        'category.php',
        'product.php',
        'search.php',
    ];

    public static function isEligibleShoppingPage(): bool
    {
        if (PHP_SAPI === 'cli') {
            return false;
        }
        $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
        if (!is_string($script) || $script === '') {
            return false;
        }
        $base = basename(str_replace('\\', '/', $script));

        return in_array($base, self::ELIGIBLE_BASENAMES, true);
    }

    /**
     * True when the visitor has a session delivery selection with a valid pincode.
     * Unserviceable selections still count as "having chosen" (no forced re-prompt).
     */
    public static function hasActiveSessionSelection(): bool
    {
        $snap = DeliverySessionAddress::current();
        if ($snap === null) {
            return false;
        }
        $pin = preg_replace('/\D+/', '', (string) ($snap['pincode'] ?? '')) ?? '';

        return preg_match('/^\d{6}$/', $pin) === 1;
    }

    /**
     * Expose to the delivery modal script: auto-open once per browser tab session
     * when there is no restorable delivery selection on a shopping page (guest or logged-in).
     */
    public static function shouldOfferAutoOpen(): bool
    {
        if (!self::isEligibleShoppingPage()) {
            return false;
        }
        $script = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? '')));
        if ($script === 'login.php') {
            return false;
        }

        return !self::hasActiveSessionSelection();
    }
}