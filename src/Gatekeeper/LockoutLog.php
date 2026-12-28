<?php

namespace ClockworkCompanion\Gatekeeper;

/**
 * Persistent history of Gatekeeper lockouts (similar to LLAR's Lockout Log).
 *
 * Stores one row per lockout transition in wp_clockwork_lockout_log (network-wide
 * on multisite), plus a `blocked_attempts` counter incremented whenever a locked
 * address keeps retrying before `unlock_at`. That gives operators full visibility
 * into what is being blocked (IP, username tried, gateway, lockout duration, and
 * retry volume) without letting a high-rate bot flood fill the table.
 *
 * Best-effort: every database call suppresses errors and swallows failures so a
 * logging issue can never interfere with authentication or lockouts.
 */
class LockoutLog
{
    public const CAP_ROWS = 1000;

    public const RETENTION_DAYS = 30;

    private const PRUNE_EVERY_N = 50;

    public const GATEWAY_WP_LOGIN = 'wp-login';

    public const GATEWAY_XMLRPC = 'xmlrpc';

    public const GATEWAY_REST = 'rest';

    public const GATEWAY_AJAX = 'ajax';

    public const GATEWAY_2FA = '2fa';

    public const GATEWAY_CLI = 'cli';

    /**
     * Identify which WordPress entry point triggered the authentication attempt.
     */
    public static function detectGateway(?string $override = null): string
    {
        if ($override !== null && $override !== '') {
            return substr(strtolower(trim($override)), 0, 32);
        }

        if (defined('XMLRPC_REQUEST') && constant('XMLRPC_REQUEST')) {
            return self::GATEWAY_XMLRPC;
        }

        if (defined('REST_REQUEST') && constant('REST_REQUEST')) {
            return self::GATEWAY_REST;
        }

        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            return self::GATEWAY_AJAX;
        }

        if (defined('WP_CLI') && constant('WP_CLI')) {
            return self::GATEWAY_CLI;
        }

        return self::GATEWAY_WP_LOGIN;
    }

    /**
     * Record a new lockout event.
     */
    public static function recordLockout(
        string $ip,
        string $username,
        ?string $gateway,
        int $lockoutsCount,
        int $durationSeconds,
        string $unlockAtUtc,
        ?int $lockedAtTs = null
    ): void {
        try {
            global $wpdb;
            $table = Schema::logTableName();
            $nowTs = $lockedAtTs ?? time();
            $lockedAtUtc = gmdate('Y-m-d H:i:s', $nowTs);
            $cleanUser = substr(trim($username), 0, 191);
            $cleanGateway = self::detectGateway($gateway);
            $bucket = Store::bucket($ip);

            $wpdb->suppress_errors(true);
            $wpdb->insert(
                $table,
                [
                    'ip' => substr(trim($ip), 0, 45),
                    'bucket' => substr($bucket, 0, 45),
                    'username' => $cleanUser,
                    'gateway' => $cleanGateway,
                    'lockouts_count' => max(1, $lockoutsCount),
                    'duration_seconds' => max(0, $durationSeconds),
                    'blocked_attempts' => 0,
                    'locked_at' => $lockedAtUtc,
                    'unlock_at' => $unlockAtUtc,
                    'last_blocked_at' => null,
                ],
                ['%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s']
            );
            $wpdb->suppress_errors(false);

            self::maybeLazyPrune();
        } catch (\Throwable) {
            // Best-effort: logging must never break authentication.
        }
    }

    /**
     * Increment the blocked-retry counter on the currently active lockout log
     * row for this address (or IPv6 /64 bucket).
     */
    public static function recordBlockedAttempt(string $ip): void
    {
        try {
            global $wpdb;
            $table = Schema::logTableName();
            $bucket = Store::bucket($ip);
            $nowUtc = gmdate('Y-m-d H:i:s');

            $wpdb->suppress_errors(true);
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$table}`
                 SET blocked_attempts = blocked_attempts + 1,
                     last_blocked_at = %s
                 WHERE bucket = %s AND unlock_at > %s
                 ORDER BY id DESC
                 LIMIT 1",
                $nowUtc,
                $bucket,
                $nowUtc
            ));
            $wpdb->suppress_errors(false);
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    /**
     * Fetch recent lockout log entries, newest first.
     *
     * @return list<array{
     *   id: int,
     *   ip: string,
     *   bucket: string,
     *   username: string,
     *   gateway: string,
     *   lockouts_count: int,
     *   duration_seconds: int,
     *   blocked_attempts: int,
     *   locked_at: string,
     *   unlock_at: string,
     *   last_blocked_at: ?string
     * }>
     */
    public static function recent(int $limit = 25, int $offset = 0, string $search = ''): array
    {
        global $wpdb;
        $table = Schema::logTableName();
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $search = trim($search);

        $wpdb->suppress_errors(true);
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, ip, bucket, username, gateway, lockouts_count, duration_seconds, blocked_attempts, locked_at, unlock_at, last_blocked_at
                 FROM `{$table}`
                 WHERE ip LIKE %s OR username LIKE %s OR gateway LIKE %s
                 ORDER BY locked_at DESC, id DESC
                 LIMIT %d OFFSET %d",
                $like,
                $like,
                $like,
                $limit,
                $offset
            ), ARRAY_A);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, ip, bucket, username, gateway, lockouts_count, duration_seconds, blocked_attempts, locked_at, unlock_at, last_blocked_at
                 FROM `{$table}`
                 ORDER BY locked_at DESC, id DESC
                 LIMIT %d OFFSET %d",
                $limit,
                $offset
            ), ARRAY_A);
        }
        $wpdb->suppress_errors(false);

        if (! is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $out[] = [
                'id' => (int) ($row['id'] ?? 0),
                'ip' => (string) ($row['ip'] ?? ''),
                'bucket' => (string) ($row['bucket'] ?? ''),
                'username' => (string) ($row['username'] ?? ''),
                'gateway' => (string) ($row['gateway'] ?? self::GATEWAY_WP_LOGIN),
                'lockouts_count' => (int) ($row['lockouts_count'] ?? 1),
                'duration_seconds' => (int) ($row['duration_seconds'] ?? 0),
                'blocked_attempts' => (int) ($row['blocked_attempts'] ?? 0),
                'locked_at' => (string) ($row['locked_at'] ?? ''),
                'unlock_at' => (string) ($row['unlock_at'] ?? ''),
                'last_blocked_at' => isset($row['last_blocked_at']) && $row['last_blocked_at'] !== '' ? (string) $row['last_blocked_at'] : null,
            ];
        }

        return $out;
    }

    /**
     * Total matching rows for pagination.
     */
    public static function totalCount(string $search = ''): int
    {
        global $wpdb;
        $table = Schema::logTableName();
        $search = trim($search);

        $wpdb->suppress_errors(true);
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM `{$table}` WHERE ip LIKE %s OR username LIKE %s OR gateway LIKE %s",
                $like,
                $like,
                $like
            ));
        } else {
            $count = $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
        }
        $wpdb->suppress_errors(false);

        return max(0, (int) $count);
    }

    /**
     * Summary counts for the admin dashboard strip.
     *
     * @return array{last_24h: int, last_7d: int, last_30d: int, blocked_retries_24h: int}
     */
    public static function stats(): array
    {
        global $wpdb;
        $table = Schema::logTableName();
        $now = time();
        $cut24h = gmdate('Y-m-d H:i:s', $now - 86400);
        $cut7d = gmdate('Y-m-d H:i:s', $now - (7 * 86400));
        $cut30d = gmdate('Y-m-d H:i:s', $now - (30 * 86400));

        $wpdb->suppress_errors(true);
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT
                 SUM(CASE WHEN locked_at >= %s THEN 1 ELSE 0 END) AS last_24h,
                 SUM(CASE WHEN locked_at >= %s THEN 1 ELSE 0 END) AS last_7d,
                 SUM(CASE WHEN locked_at >= %s THEN 1 ELSE 0 END) AS last_30d,
                 COALESCE(SUM(CASE WHEN locked_at >= %s THEN blocked_attempts ELSE 0 END), 0) AS blocked_retries_24h
             FROM `{$table}`",
            $cut24h,
            $cut7d,
            $cut30d,
            $cut24h
        ), ARRAY_A);
        $wpdb->suppress_errors(false);

        if (! is_array($row)) {
            return [
                'last_24h' => 0,
                'last_7d' => 0,
                'last_30d' => 0,
                'blocked_retries_24h' => 0,
            ];
        }

        return [
            'last_24h' => max(0, (int) ($row['last_24h'] ?? 0)),
            'last_7d' => max(0, (int) ($row['last_7d'] ?? 0)),
            'last_30d' => max(0, (int) ($row['last_30d'] ?? 0)),
            'blocked_retries_24h' => max(0, (int) ($row['blocked_retries_24h'] ?? 0)),
        ];
    }

    /**
     * Delete all lockout log entries.
     */
    public static function clear(): void
    {
        global $wpdb;
        $table = Schema::logTableName();

        $wpdb->suppress_errors(true);
        $wpdb->query("TRUNCATE TABLE `{$table}`");
        $wpdb->suppress_errors(false);
    }

    /**
     * Enforce age and row-count retention limits.
     */
    public static function prune(): void
    {
        global $wpdb;
        $table = Schema::logTableName();
        $cutoff = gmdate('Y-m-d H:i:s', time() - (self::RETENTION_DAYS * 86400));

        $wpdb->suppress_errors(true);
        $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$table}` WHERE locked_at < %s",
            $cutoff
        ));

        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
        if ($count > self::CAP_ROWS) {
            $excess = $count - self::CAP_ROWS;
            $wpdb->query($wpdb->prepare(
                "DELETE FROM `{$table}` ORDER BY locked_at ASC, id ASC LIMIT %d",
                $excess
            ));
        }
        $wpdb->suppress_errors(false);
    }

    /**
     * Format a lockout duration in seconds for compact display (e.g. "20 min", "24 hr").
     */
    public static function formatDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '—';
        }
        if ($seconds >= 3600 && ($seconds % 3600) === 0) {
            return (int) ($seconds / 3600) . ' hr';
        }
        if ($seconds >= 3600) {
            return round($seconds / 3600, 1) . ' hr';
        }
        if ($seconds >= 60) {
            return (int) max(1, round($seconds / 60)) . ' min';
        }

        return $seconds . ' sec';
    }

    private static function maybeLazyPrune(): void
    {
        try {
            if (random_int(1, self::PRUNE_EVERY_N) === 1) {
                self::prune();
            }
        } catch (\Throwable) {
            // Never let prune scheduling break auth.
        }
    }
}

