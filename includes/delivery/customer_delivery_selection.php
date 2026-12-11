<?php

declare(strict_types=1);

/**
 * Phase 2 — account last-selected delivery address and authenticated session restoration.
 *
 * Priority for a new authenticated session (no valid explicit session selection):
 *   1. Last explicitly selected saved address (customers.last_selected_address_id)
 *   2. Default saved address (customer_addresses.is_default)
 *   3. Remembered general guest location cookie (coarse fields only)
 *   4. No session selection → delivery modal may auto-open (DeliveryLocationUx)
 */
final class CustomerDeliverySelection
{
    public static function schemaReady(): bool
    {
        if (!Install::isSchemaReady()) {
            return false;
        }
        try {
            Install::ensureConnection();
            $n = (int) Database::pdo()->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'customers'
                   AND COLUMN_NAME = 'last_selected_address_id'"
            )->fetchColumn();

            return $n > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * After OTP / remember-me login: apply account restoration without discarding complete guest
     * addresses silently (migration may run without changing the active selection).
     */
    public static function onCustomerAuthenticated(int $customerId): void
    {
        if ($customerId <= 0 || !AppEnvironment::usePersistedStorefront()) {
            return;
        }

        $prior = DeliverySessionAddress::current();
        if ($prior !== null && ($prior['kind'] ?? '') === 'saved') {
            $ownedId = DeliverySessionAddress::selectedAddressId();
            if ($ownedId === null || CustomerService::address($ownedId, $customerId) === null) {
                DeliverySessionAddress::clear();
                $prior = null;
            }
        }

        // Explicit session selection (complete guest or owned saved) outranks account defaults.
        if ($prior !== null && ($prior['kind'] ?? '') === 'guest' && DeliverySessionAddress::guestSnapshotMigratable($prior)) {
            DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability($prior));
            DeliverySessionAddress::migrateToCustomerAccount($customerId, true);
            self::recordMigrationAsExplicitSelection($customerId);
            GuestLocationRemember::clearCookie();

            return;
        }

        if ($prior !== null && ($prior['kind'] ?? '') === 'saved') {
            $ownedId = DeliverySessionAddress::selectedAddressId();
            if ($ownedId !== null) {
                $row = CustomerService::address($ownedId, $customerId);
                if ($row !== null) {
                    DeliverySessionAddress::store(
                        DeliverySessionAddress::refreshServiceability(
                            DeliverySessionAddress::snapshotFromSavedRow($row)
                        )
                    );
                    GuestLocationRemember::clearCookie();

                    return;
                }
            }
        }

        $guestGeneral = ($prior !== null && ($prior['kind'] ?? '') === 'guest' && self::hasValidPinSelection($prior))
            ? $prior
            : null;

        $accountSnap = self::restoreSavedPriority($customerId);
        if ($accountSnap !== null) {
            DeliverySessionAddress::store($accountSnap);
        } elseif ($guestGeneral !== null) {
            DeliverySessionAddress::store(DeliverySessionAddress::refreshServiceability($guestGeneral));
        }

        GuestLocationRemember::clearCookie();
    }

    /**
     * Logged-in shoppers with a complete guest snapshot that has not been persisted yet
     * (e.g. migration skipped on an earlier request) — idempotent with migrateToCustomerAccount.
     */
    public static function maybeMigrateCompleteGuestSnapshot(int $customerId): void
    {
        if ($customerId <= 0 || !AppEnvironment::usePersistedStorefront()) {
            return;
        }
        $snap = DeliverySessionAddress::current();
        if ($snap === null || ($snap['kind'] ?? '') !== 'guest' || !DeliverySessionAddress::guestSnapshotMigratable($snap)) {
            return;
        }
        DeliverySessionAddress::migrateToCustomerAccount($customerId, true);
        self::recordMigrationAsExplicitSelection($customerId);
    }

    private static function recordMigrationAsExplicitSelection(int $customerId): void
    {
        $migratedId = DeliverySessionAddress::selectedAddressId();
        if ($migratedId !== null && $migratedId > 0) {
            self::recordExplicitSavedSelection($customerId, $migratedId);
        }
    }

    /**
     * Hydrate delivery session for a logged-in customer when the PHP session has no selection.
     */
    public static function maybeHydrateSessionForLoggedInCustomer(): void
    {
        if (!CustomerService::isLoggedIn() || !AppEnvironment::usePersistedStorefront()) {
            return;
        }
        if (DeliveryLocationUx::hasActiveSessionSelection()) {
            return;
        }

        $customerId = CustomerAuth::id();
        if ($customerId === null || $customerId <= 0) {
            return;
        }

        $snap = self::restoreSavedPriority($customerId);
        if ($snap !== null) {
            DeliverySessionAddress::store($snap);

            return;
        }

        GuestLocationRemember::maybeRestoreGeneralForLoggedInCustomer();
    }

    /**
     * Persist last-selected reference after an explicit saved-address pick (AJAX select-address).
     */
    public static function recordExplicitSavedSelection(int $customerId, int $addressId): void
    {
        if ($customerId <= 0 || $addressId <= 0 || !self::schemaReady()) {
            return;
        }
        if (CustomerService::address($addressId, $customerId) === null) {
            return;
        }
        try {
            Install::ensureConnection();
            Database::pdo()->prepare(
                'UPDATE customers SET last_selected_address_id = ?, updated_at = NOW() WHERE id = ? LIMIT 1'
            )->execute([$addressId, $customerId]);
        } catch (Throwable $e) {
            error_log('CustomerDeliverySelection::recordExplicitSavedSelection: ' . $e->getMessage());
        }
    }

    public static function remapLastSelectedAddress(int $customerId, int $fromAddressId, int $toAddressId): void
    {
        if ($customerId <= 0 || $fromAddressId <= 0 || $toAddressId <= 0 || !self::schemaReady()) {
            return;
        }
        if (CustomerService::address($toAddressId, $customerId) === null) {
            return;
        }
        try {
            Install::ensureConnection();
            Database::pdo()->prepare(
                'UPDATE customers SET last_selected_address_id = ?, updated_at = NOW()
                 WHERE id = ? AND last_selected_address_id = ? LIMIT 1'
            )->execute([$toAddressId, $customerId, $fromAddressId]);
        } catch (Throwable $e) {
            error_log('CustomerDeliverySelection::remapLastSelectedAddress: ' . $e->getMessage());
        }
    }

    public static function clearLastSelectedIfMatches(int $customerId, int $addressId): void
    {
        if ($customerId <= 0 || $addressId <= 0 || !self::schemaReady()) {
            return;
        }
        try {
            Install::ensureConnection();
            Database::pdo()->prepare(
                'UPDATE customers SET last_selected_address_id = NULL, updated_at = NOW()
                 WHERE id = ? AND last_selected_address_id = ? LIMIT 1'
            )->execute([$customerId, $addressId]);
        } catch (Throwable $e) {
            error_log('CustomerDeliverySelection::clearLastSelectedIfMatches: ' . $e->getMessage());
        }
    }

    public static function clearLastSelectedForCustomer(int $customerId): void
    {
        if ($customerId <= 0 || !self::schemaReady()) {
            return;
        }
        try {
            Install::ensureConnection();
            Database::pdo()->prepare(
                'UPDATE customers SET last_selected_address_id = NULL, updated_at = NOW() WHERE id = ? LIMIT 1'
            )->execute([$customerId]);
        } catch (Throwable $e) {
            error_log('CustomerDeliverySelection::clearLastSelectedForCustomer: ' . $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>|null refreshed session snapshot
     */
    public static function restoreSavedPriority(int $customerId): ?array
    {
        if ($customerId <= 0) {
            return null;
        }

        if (self::schemaReady()) {
            try {
                Install::ensureConnection();
                $pdo = Database::pdo();
                $stmt = $pdo->prepare('SELECT last_selected_address_id FROM customers WHERE id = ? LIMIT 1');
                $stmt->execute([$customerId]);
                $lastId = (int) ($stmt->fetchColumn() ?: 0);
                if ($lastId > 0) {
                    $snap = self::snapshotFromOwnedAddress($customerId, $lastId);
                    if ($snap !== null) {
                        return $snap;
                    }
                    self::clearLastSelectedForCustomer($customerId);
                }
            } catch (Throwable $e) {
                error_log('CustomerDeliverySelection::restoreSavedPriority last: ' . $e->getMessage());
            }
        }

        $defaultRow = self::fetchDefaultAddressRow($customerId);
        if ($defaultRow !== null) {
            return DeliverySessionAddress::refreshServiceability(
                DeliverySessionAddress::snapshotFromSavedRow($defaultRow)
            );
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private static function fetchDefaultAddressRow(int $customerId): ?array
    {
        try {
            Install::ensureConnection();
            $stmt = Database::pdo()->prepare(
                'SELECT * FROM customer_addresses
                 WHERE customer_id = ? AND archived_at IS NULL AND is_default = 1
                 ORDER BY id LIMIT 1'
            );
            $stmt->execute([$customerId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private static function snapshotFromOwnedAddress(int $customerId, int $addressId): ?array
    {
        $row = CustomerService::address($addressId, $customerId);
        if ($row === null) {
            return null;
        }
        if (!self::hasValidPinSelection(DeliverySessionAddress::snapshotFromSavedRow($row))) {
            return null;
        }

        return DeliverySessionAddress::refreshServiceability(
            DeliverySessionAddress::snapshotFromSavedRow($row)
        );
    }

    /** @param array<string, mixed> $snap */
    public static function hasValidPinSelection(array $snap): bool
    {
        $pin = preg_replace('/\D+/', '', (string) ($snap['pincode'] ?? '')) ?? '';

        return preg_match('/^\d{6}$/', $pin) === 1;
    }

}