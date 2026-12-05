<?php

declare(strict_types=1);

/**
 * Phase 3 — keep DeliverySessionAddress, header/cart/checkout quotes and last_selected
 * in sync when saved addresses are edited, deleted or re-defaulted.
 */
final class DeliveryAddressSync
{
    /**
     * Revalidate the active session snapshot for the logged-in customer (ownership + serviceability).
     */
    public static function reconcileActiveSessionForLoggedInCustomer(): void
    {
        if (!CustomerService::isLoggedIn() || !AppEnvironment::usePersistedStorefront()) {
            return;
        }
        $customerId = CustomerAuth::id();
        if ($customerId === null || $customerId <= 0) {
            return;
        }

        CustomerDeliverySelection::maybeMigrateCompleteGuestSnapshot($customerId);

        $snap = DeliverySessionAddress::current();
        if ($snap === null) {
            return;
        }

        if (($snap['kind'] ?? '') === 'saved') {
            $id = DeliverySessionAddress::selectedAddressId();
            if ($id === null) {
                self::applyFallbackAfterLostSelection($customerId);

                return;
            }
            $row = CustomerService::address($id, $customerId);
            if ($row === null) {
                self::applyFallbackAfterLostSelection($customerId);

                return;
            }
            DeliverySessionAddress::store(
                DeliverySessionAddress::refreshServiceability(
                    DeliverySessionAddress::snapshotFromSavedRow($row)
                )
            );

            return;
        }

        DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability($snap));
    }

    public static function afterSavedAddressUpdated(int $customerId, int $previousAddressId, int $newAddressId): void
    {
        if ($customerId <= 0 || $newAddressId <= 0) {
            return;
        }

        if ($previousAddressId > 0 && $previousAddressId !== $newAddressId) {
            CustomerDeliverySelection::remapLastSelectedAddress($customerId, $previousAddressId, $newAddressId);
        }

        if (!self::sessionReferencesAddress($previousAddressId) && !self::sessionReferencesAddress($newAddressId)) {
            return;
        }

        $row = CustomerService::address($newAddressId, $customerId);
        if ($row === null) {
            self::applyFallbackAfterLostSelection($customerId);

            return;
        }

        $snapshot = DeliverySessionAddress::refreshServiceability(
            DeliverySessionAddress::snapshotFromSavedRow($row)
        );
        DeliverySessionAddress::store($snapshot);
        if (CustomerDeliverySelection::schemaReady()) {
            CustomerDeliverySelection::recordExplicitSavedSelection($customerId, $newAddressId);
        }
    }

    public static function afterSavedAddressDeleted(int $customerId, int $deletedAddressId): void
    {
        if ($customerId <= 0 || $deletedAddressId <= 0) {
            return;
        }

        CustomerDeliverySelection::clearLastSelectedIfMatches($customerId, $deletedAddressId);

        if (!self::sessionReferencesAddress($deletedAddressId)) {
            return;
        }

        self::applyFallbackAfterLostSelection($customerId);
    }

    /**
     * Default changed in account settings — never override an explicit session selection.
     */
    public static function afterDefaultChanged(int $customerId): void
    {
        if ($customerId <= 0) {
            return;
        }
        if (DeliveryLocationUx::hasActiveSessionSelection()) {
            return;
        }
        CustomerDeliverySelection::maybeHydrateSessionForLoggedInCustomer();
    }

    public static function applyFallbackAfterLostSelection(int $customerId): void
    {
        DeliverySessionAddress::clear();
        $snap = CustomerDeliverySelection::restoreSavedPriority($customerId);
        if ($snap !== null) {
            DeliverySessionAddress::store($snap);

            return;
        }
        GuestLocationRemember::maybeRestoreGeneralForLoggedInCustomer();
    }

    /** @return array<string, mixed> */
    public static function storefrontSelectionPayload(): array
    {
        $snapshot = DeliverySessionAddress::current();
        $serviceable = $snapshot['serviceable'] ?? null;
        $cartPayload = null;
        $cartError = null;
        try {
            if ($snapshot !== null && CartService::itemCount() > 0) {
                $cartPayload = CouponOfferService::cartAjaxPayload(CartService::totals(), CouponOfferService::cartPageAjaxOptions());
                $cartPayload['count'] = CartService::itemCount();
            }
        } catch (Throwable $e) {
            error_log('DeliveryAddressSync::storefrontSelectionPayload cart: ' . $e->getMessage());
            $cartError = 'Could not refresh the delivery quote. Please try again.';
        }

        return [
            'selected_kind' => (string) ($snapshot['kind'] ?? 'guest'),
            'selected_saved_id' => $snapshot !== null && ($snapshot['kind'] ?? '') === 'saved'
                ? ($snapshot['source_address_ref'] ?? $snapshot['source_address_id'] ?? null)
                : null,
            'cart' => $cartPayload,
            'cart_error' => $cartError,
            'header' => [
                'title' => $snapshot !== null ? DeliverySessionAddress::title($snapshot) : 'Indore',
                'subtitle' => $snapshot !== null ? DeliverySessionAddress::subtitle($snapshot) : '',
            ],
            'address_line' => $snapshot !== null ? DeliverySessionAddress::readableLine($snapshot) : '',
            'serviceable' => $serviceable,
            'service_checked' => $serviceable !== null,
            'service_zone' => $snapshot['service_zone'] ?? null,
            'service_message' => $snapshot['service_message'] ?? null,
            'service_heading' => $snapshot['service_heading'] ?? null,
            'has_coordinates' => $snapshot !== null
                && $snapshot['latitude'] !== null && $snapshot['longitude'] !== null,
            'selection_epoch' => DeliverySessionAddress::selectionEpoch(),
        ];
    }

    private static function sessionReferencesAddress(int $addressId): bool
    {
        if ($addressId <= 0) {
            return false;
        }
        $ref = DeliverySessionAddress::selectedAddressRef();

        return $ref !== null && ctype_digit($ref) && (int) $ref === $addressId;
    }

}