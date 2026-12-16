<?php

namespace ClockworkCompanion\AbuseDetector;

/**
 * Owns the wp_clockwork_abuse_counters table — install + idempotent upgrades.
 *
 * Single-site only, unlike Gatekeeper's lockouts table: a user's REST
 * activity on one site has no bearing on any other site in a network, so
 * there is nothing here to fold into a shared table.
 */
class Schema
{
    public const SCHEMA_VERSION = 2;

    public const VERSION_OPTION = 'clockwork_companion_abuse_detector_schema_version';

    public const TABLE_SUFFIX = 'clockwork_abuse_counters';

    public static function tableName(): string
    {
        global $wpdb;

        return $wpdb->prefix.self::TABLE_SUFFIX;
    }

    public static function ensureInstalled(): void
    {
        $stored = (int) get_option(self::VERSION_OPTION, 0);
        if ($stored >= self::SCHEMA_VERSION) {
            return;
        }

        self::install();

        update_option(self::VERSION_OPTION, self::SCHEMA_VERSION, false);
    }

    private static function install(): void
    {
        global $wpdb;

        $table = self::tableName();
        $charsetCollate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            error_count INT UNSIGNED NOT NULL DEFAULT 0,
            routes_seen TEXT NULL,
            error_paths MEDIUMTEXT NULL,
            window_start DATETIME NULL,
            flagged_at DATETIME NULL,
            flagged_reason TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_user_id (user_id),
            KEY idx_flagged_at (flagged_at)
        ) {$charsetCollate};";

        if (file_exists(ABSPATH.'wp-admin/includes/upgrade.php')) {
            require_once ABSPATH.'wp-admin/includes/upgrade.php';
        }
        if (function_exists('dbDelta')) {
            dbDelta($sql);
        }
    }
}
