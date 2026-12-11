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

        $savedRef = $snapshot !== null && ($snapshot['kind'] ?? '') === 'saved'
            ? ($snapshot['source_address_ref'] ?? $snapshot['source_address_id'] ?? null)
            : null;
        $checkoutAddress = null;
        $savedId = is_numeric($savedRef) ? (int) $savedRef : 0;
        $customerId = CustomerAuth::id();
        if ($savedId > 0 && $customerId !== null && $customerId > 0) {
            $row = CustomerService::address($savedId, (int) $customerId);
            if ($row !== null) {
                $checkoutAddress = self::checkoutAddressCard($row);
            }
        }

        return [
            'selected_kind' => (string) ($snapshot['kind'] ?? 'guest'),
            'selected_saved_id' => $savedRef,
            'checkout_address' => $checkoutAddress,
            'cart' => $cartPayload,
            'cart_error' => $cartError,
            'header' => [
                'title' => $snapshot !== null ? DeliverySessionAddress::title($snapshot) : 'Indore',
                'subtitle' => $snapshot !== null ? DeliverySessionAddress::subtitle($snapshot) : '',
            ],
            'address_line' => $snapshot !== null ? DeliverySessionAddress::readableLine($snapshot) : '',
            'serviceable' => $serviceable,
            'service_checked' => $serviceable !== null,
            'service_zone' => is_array($snapshot) ? ($snapshot['service_zone'] ?? null) : null,
            'service_message' => is_array($snapshot) ? ($snapshot['service_message'] ?? null) : null,
            'service_heading' => is_array($snapshot) ? ($snapshot['service_heading'] ?? null) : null,
            'has_coordinates' => $snapshot !== null
                && $snapshot['latitude'] !== null && $snapshot['longitude'] !== null,
            'selection_epoch' => DeliverySessionAddress::selectionEpoch(),
            'sync' => self::selectionIdTrace(),
        ];
    }

    /**
     * Checkout card for an address the logged-in customer just selected.
     * HTML is escaped for injection into the existing checkout address list.
     *
     * @param array<string, mixed> $row
     * @return array{id: string, label: string, is_default: bool, summary_html: string}
     */
    public static function checkoutAddressCard(array $row): array
    {
        if (!function_exists('at_address_summary_html')) {
            require_once APNI_TOKRI_ROOT . '/includes/partials/address-summary.php';
        }

        return [
            'id' => (string) ($row['id'] ?? ''),
            'label' => (string) ($row['label'] ?? ''),
            'is_default' => (int) ($row['is_default'] ?? 0) === 1,
            'summary_html' => at_address_summary_html($row),
        ];
    }

    /**
     * Numeric selection ids only — no phone numbers or address text.
     *
     * @return array{customer_id: int, session_address_id: int, last_selected_address_id: int, default_address_id: int, selection_epoch: int}
     */
    public static function selectionIdTrace(): array
    {
        $customerId = CustomerAuth::id();
        $trace = [
            'customer_id' => $customerId !== null ? (int) $customerId : 0,
            'session_address_id' => (int) (DeliverySessionAddress::selectedAddressId() ?? 0),
            'last_selected_address_id' => 0,
            'default_address_id' => 0,
            'selection_epoch' => DeliverySessionAddress::selectionEpoch(),
        ];
        if ($customerId === null || $customerId <= 0 || !AppEnvironment::usePersistedStorefront()) {
            return $trace;
        }
        try {
            Install::ensureConnection();
            $pdo = Database::pdo();
            if (CustomerDeliverySelection::schemaReady()) {
                $stmt = $pdo->prepare('SELECT last_selected_address_id FROM customers WHERE id = ? LIMIT 1');
                $stmt->execute([(int) $customerId]);
                $trace['last_selected_address_id'] = (int) ($stmt->fetchColumn() ?: 0);
            }
            $stmt = $pdo->prepare(
                'SELECT id FROM customer_addresses
                 WHERE customer_id = ? AND archived_at IS NULL AND is_default = 1
                 ORDER BY id LIMIT 1'
            );
            $stmt->execute([(int) $customerId]);
            $trace['default_address_id'] = (int) ($stmt->fetchColumn() ?: 0);
        } catch (Throwable $e) {
            error_log('DeliveryAddressSync::selectionIdTrace: ' . $e->getMessage());
        }

        return $trace;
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