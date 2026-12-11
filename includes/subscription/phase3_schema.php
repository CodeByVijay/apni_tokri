<?php

declare(strict_types=1);

/** Runtime detection for schema 1.57.0 subscription Phase 3. */
final class SubscriptionPhase3Schema
{
    private static ?bool $allowancePayments = null;
    private static ?bool $cancellationRequests = null;
    private static ?bool $basketFunding = null;

    public static function allowancePaymentsReady(): bool
    {
        if (self::$allowancePayments !== null) {
            return self::$allowancePayments;
        }
        if (!Install::isSchemaReady()) {
            return self::$allowancePayments = false;
        }
        $db = Database::pdo()->query('SELECT DATABASE()')->fetchColumn();
        $st = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $st->execute([$db, 'subscription_allowance_payments']);
        self::$allowancePayments = (int) $st->fetchColumn() > 0;

        return self::$allowancePayments;
    }

    public static function cancellationRequestsReady(): bool
    {
        if (self::$cancellationRequests !== null) {
            return self::$cancellationRequests;
        }
        if (!Install::isSchemaReady()) {
            return self::$cancellationRequests = false;
        }
        $db = Database::pdo()->query('SELECT DATABASE()')->fetchColumn();
        $st = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $st->execute([$db, 'subscription_cancellation_requests']);
        self::$cancellationRequests = (int) $st->fetchColumn() > 0;

        return self::$cancellationRequests;
    }

    public static function basketFundingReady(): bool
    {
        if (self::$basketFunding !== null) {
            return self::$basketFunding;
        }
        if (!Install::isSchemaReady()) {
            return self::$basketFunding = false;
        }
        $db = Database::pdo()->query('SELECT DATABASE()')->fetchColumn();
        $st = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $st->execute([$db, 'subscription_delivery_basket_items', 'funding_source']);
        self::$basketFunding = (int) $st->fetchColumn() > 0;

        return self::$basketFunding;
    }

    public static function phase3Ready(): bool
    {
        return self::allowancePaymentsReady()
            && self::cancellationRequestsReady()
            && self::basketFundingReady();
    }

    /** @internal Test / migration runners */
    public static function resetDetectionCache(): void
    {
        self::$allowancePayments = null;
        self::$cancellationRequests = null;
        self::$basketFunding = null;
    }
}