<?php

declare(strict_types=1);

/** Paths to schema installers; optional config may point outside the web document root. */
final class InstallSchemaPaths
{
    public static function productionConsolidatedSql(): string
    {
        try {
            $custom = App::config()['install']['production_sql_path'] ?? '';
        } catch (Throwable $e) {
            $custom = '';
        }
        if (is_string($custom) && $custom !== '' && is_file($custom)) {
            return $custom;
        }

        return APNI_TOKRI_ROOT . '/database/production/apni_tokri_production.sql';
    }

    /** Baseline schema for admin messaging (not for public download). */
    public static function baselineSql(): string
    {
        return APNI_TOKRI_ROOT . '/database/database.sql';
    }
}