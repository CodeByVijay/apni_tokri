<?php

declare(strict_types=1);

/** Schema readiness for Phase 3 cart recovery tables. */
final class CartRecoverySchema
{
    private static ?bool $ready = null;

    public static function ready(?PDO $pdo = null): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }
        if (!CommerceGateway::useDatabase() || !Install::isSchemaReady()) {
            self::$ready = false;

            return false;
        }
        $pdo = $pdo ?? Database::pdo();
        try {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $stmt->execute(['cart_recovery_reminders']);
            self::$ready = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable $e) {
            self::$ready = false;
        }

        return self::$ready;
    }

    public static function resetCache(): void
    {
        self::$ready = null;
    }
}