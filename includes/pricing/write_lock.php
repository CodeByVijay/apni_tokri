<?php

declare(strict_types=1);

/**
 * Advisory write lock for the Smart Pricing Engine.
 *
 * Every write path that either (a) changes calculation inputs (raw material
 * rates, cost/margin settings, recipes, variant cost config) or (b) writes
 * live selling prices (publish, restore) acquires the same named MySQL lock
 * before touching any rows. Because all writers serialize on this one lock,
 * a publishing transaction's final input revalidation cannot race with a
 * concurrent input change: the input writer has not even started writing.
 *
 * Why an advisory lock rather than row locks alone: calculation inputs span
 * many tables (raw_materials, product_ingredients, settings, cost settings),
 * some writers delete+insert rows (phantoms cannot be row-locked) and the
 * recipe/settings writers do not otherwise touch a common row. A single
 * named lock is the simplest correct serialization for a small admin team.
 *
 * The lock is re-entrant within the process (services call each other, e.g.
 * bulkSave → RawMaterialRepository::save) and is released automatically by
 * MySQL if the connection dies, so a crashed request can never deadlock the
 * store. It is not transactional — always release in a finally block after
 * commit/rollback.
 */
final class PricingWriteLock
{
    private const NAME = 'vt_pricing_write';
    private const TIMEOUT_SECONDS = 10;

    private static int $depth = 0;

    /**
     * Acquire the lock (re-entrant). Throws RuntimeException when the lock
     * cannot be acquired within the timeout — callers treat this as a
     * concurrency failure and abort without writing anything.
     */
    public static function acquire(PDO $pdo): void
    {
        if (self::$depth > 0) {
            self::$depth++;

            return;
        }
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $stmt->execute([self::NAME, self::TIMEOUT_SECONDS]);
        $got = $stmt->fetchColumn();
        if ((int) $got !== 1) {
            throw new RuntimeException('Another pricing update is in progress — please try again in a few seconds.');
        }
        self::$depth = 1;
    }

    /** Release one level of the lock; the MySQL lock is released at depth zero. */
    public static function release(PDO $pdo): void
    {
        if (self::$depth === 0) {
            return;
        }
        self::$depth--;
        if (self::$depth > 0) {
            return;
        }
        try {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([self::NAME]);
        } catch (Throwable $e) {
            error_log('PricingWriteLock::release: ' . $e->getMessage());
        }
    }

    /** Test helper: true when this process currently holds the lock. */
    public static function held(): bool
    {
        return self::$depth > 0;
    }
}
