<?php

namespace ClockworkCompanion\AbuseDetector;

use ClockworkCompanion\ActionLog\Repository as ActionLogRepository;
use WP_User;

/**
 * Per-user sliding-window counters for the REST abuse detector.
 *
 * Bucket: the authenticated user ID. Two independent signals are tracked
 * within the same window and either one can trigger a flag:
 *  - error_count: distinct URLs answered with 401/403/404 — forbidden, or
 *    probing routes/resources that don't exist. Retrying one failing URL
 *    counts once: that is a broken widget or a stale tab, not a scan.
 *  - routes_seen: distinct REST route *patterns* hit (not literal URLs, so
 *    /groups/123/members and /groups/456/members count as one route) — the
 *    endpoint-breadth/scanning signal. Weak on its own: starting a mobile app
 *    or opening the block editor hits a dozen or more within seconds.
 *
 * Once flagged, a user's row is left untouched (flag is sticky) so the
 * evidence survives until an admin explicitly resets it; recordRequest()
 * becomes a no-op for that user in the meantime. Companion does not itself
 * decide what a flag means for the account — it only detects and records,
 * then fires an action other code (e.g. a site-specific user-role plugin)
 * can act on.
 */
class Store
{
    public const PRUNE_HOOK = 'clockwork_abuse_detector_prune';

    /** Routes kept per user, newest activity last; bounds row size under a sustained scan. */
    public const MAX_STORED_ROUTES = 200;

    /** Failing URLs kept per user; also the highest usable error_threshold. */
    public const MAX_STORED_ERROR_PATHS = 200;

    /**
     * Records one authenticated REST response and flags the user if either
     * threshold is crossed. No-ops once a user is already flagged.
     *
     * @param string|null $route Registered route pattern, null when the request matched no endpoint.
     * @param string|null $path  The URL's actual route; defaults to $route.
     */
    public static function recordRequest(int $userId, ?string $route, int $statusCode, ?string $path = null): void
    {
        global $wpdb;
        $table = Schema::tableName();
        $settings = Settings::get();
        $windowSeconds = (int) $settings['window_seconds'];
        $now = gmdate('Y-m-d H:i:s');
        $windowCutoff = gmdate('Y-m-d H:i:s', time() - $windowSeconds);

        $wpdb->suppress_errors(true);
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT routes_seen, error_paths, window_start, flagged_at FROM `{$table}` WHERE user_id = %d LIMIT 1",
            $userId
        ), ARRAY_A);
        $wpdb->suppress_errors(false);

        if (is_array($row) && ! empty($row['flagged_at'])) {
            return;
        }

        $windowStart = is_array($row) ? (string) ($row['window_start'] ?? '') : '';
        $windowExpired = $windowStart === '' || $windowStart < $windowCutoff;

        $routes = $windowExpired ? [] : self::decodeList($row['routes_seen'] ?? null);
        $errorPaths = $windowExpired ? [] : self::decodeList($row['error_paths'] ?? null);

        if ($route !== null) {
            $routes = self::addDistinct($routes, $route, self::MAX_STORED_ROUTES);
        }
        if (in_array($statusCode, [401, 403, 404], true)) {
            $errorPaths = self::addDistinct($errorPaths, (string) ($path ?? $route), self::MAX_STORED_ERROR_PATHS);
        }
        $errorCount = count($errorPaths);

        $newWindowStart = $windowExpired ? $now : $windowStart;

        $wpdb->suppress_errors(true);
        $wpdb->query($wpdb->prepare(
            "INSERT INTO `{$table}` (user_id, error_count, routes_seen, error_paths, window_start, created_at, updated_at)
             VALUES (%d, %d, %s, %s, %s, %s, %s)
             ON DUPLICATE KEY UPDATE
                 error_count = VALUES(error_count),
                 routes_seen = VALUES(routes_seen),
                 error_paths = VALUES(error_paths),
                 window_start = VALUES(window_start),
                 updated_at = VALUES(updated_at)",
            $userId,
            $errorCount,
            wp_json_encode($routes),
            wp_json_encode($errorPaths),
            $newWindowStart,
            $now,
            $now
        ));
        $wpdb->suppress_errors(false);

        self::maybeLazyPrune();

        $reasons = [];
        if ($errorCount >= min(self::MAX_STORED_ERROR_PATHS, (int) $settings['error_threshold'])) {
            $reasons[] = 'error_rate';
        }
        if (count($routes) >= min(self::MAX_STORED_ROUTES, (int) $settings['route_breadth_threshold'])) {
            $reasons[] = 'route_breadth';
        }

        if (! empty($reasons)) {
            self::flag($userId, $reasons, $errorPaths, $routes, $windowSeconds);
        }
    }

    /**
     * @param mixed $json
     * @return list<string>
     */
    private static function decodeList($json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    /**
     * @param list<string> $list
     * @return list<string>
     */
    private static function addDistinct(array $list, string $value, int $max): array
    {
        if (strlen($value) > 190) {
            // Keeps rows small while long URLs stay distinguishable.
            $value = substr((string) preg_replace('/[^\x20-\x7E]/', '?', $value), 0, 150).'#'.md5($value);
        }
        if (! in_array($value, $list, true)) {
            $list[] = $value;
        }

        return array_slice($list, -$max);
    }

    /**
     * Transitions a user into the flagged state, logs it, and fires the
     * action other code hooks to act on the account.
     *
     * @param list<string> $reasons
     * @param list<string> $errorPaths
     * @param list<string> $routes
     */
    private static function flag(int $userId, array $reasons, array $errorPaths, array $routes, int $windowSeconds): void
    {
        global $wpdb;
        $table = Schema::tableName();
        $now = gmdate('Y-m-d H:i:s');

        $reasonPayload = [
            'reasons' => $reasons,
            'error_count' => count($errorPaths),
            'route_count' => count($routes),
            'window_seconds' => $windowSeconds,
            'routes' => array_slice($routes, -50),
            'error_paths' => array_slice($errorPaths, -50),
        ];

        $wpdb->suppress_errors(true);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE `{$table}` SET flagged_at = %s, flagged_reason = %s, updated_at = %s WHERE user_id = %d AND flagged_at IS NULL",
            $now,
            wp_json_encode($reasonPayload),
            $now,
            $userId
        ));
        $wpdb->suppress_errors(false);

        // Another request already flagged this user between the SELECT and
        // here: only the request that wins the UPDATE logs and fires.
        if ((int) $updated === 0) {
            return;
        }

        $user = get_userdata($userId);
        $summary = sprintf(
            'User #%d (%s) flagged for abusive REST activity: %s',
            $userId,
            $user instanceof WP_User ? $user->user_login : 'unknown',
            implode(', ', $reasons)
        );

        ActionLogRepository::insert([
            'action_type' => 'user_flagged_abusive',
            'target' => (string) $userId,
            'summary' => $summary,
            'details' => $reasonPayload,
            'ok' => false,
            'actor' => 'abuse-detector',
        ]);

        /**
         * Fires once when a logged-in user crosses the REST-abuse threshold.
         *
         * Companion deliberately has no opinion here about what happens to
         * the account — that is site-specific (e.g. a GaDOE property hooks
         * this to set its own "inactive" user role). Companion's job ends at
         * detecting and recording the abuse.
         *
         * Before restricting an account, check that `reasons` contains
         * 'error_rate'. 'route_breadth' alone means "worth a look": legitimate
         * apps and editors can be broad too.
         *
         * @param int $userId
         * @param array{reasons: list<string>, error_count: int, route_count: int, window_seconds: int, routes: list<string>, error_paths: list<string>} $reason
         */
        do_action('clockwork_companion_user_flagged_abusive', $userId, $reasonPayload);
    }

    public static function isFlagged(int $userId): bool
    {
        global $wpdb;
        $table = Schema::tableName();

        $wpdb->suppress_errors(true);
        $flaggedAt = $wpdb->get_var($wpdb->prepare(
            "SELECT flagged_at FROM `{$table}` WHERE user_id = %d LIMIT 1",
            $userId
        ));
        $wpdb->suppress_errors(false);

        return ! empty($flaggedAt);
    }

    /**
     * Clears a user's counters/flag so detection starts fresh for them.
     * Does not touch the account's role — callers that flip a role on flag
     * are responsible for reversing that themselves.
     */
    public static function resetUser(int $userId): void
    {
        global $wpdb;
        $table = Schema::tableName();

        $wpdb->suppress_errors(true);
        $wpdb->delete($table, ['user_id' => $userId]);
        $wpdb->suppress_errors(false);
    }

    /**
     * @return array<int, array{user_id: int, flagged_at: string, reason: array<string, mixed>}>
     */
    public static function flaggedUsers(): array
    {
        global $wpdb;
        $table = Schema::tableName();

        $wpdb->suppress_errors(true);
        $rows = $wpdb->get_results(
            "SELECT user_id, flagged_at, flagged_reason FROM `{$table}` WHERE flagged_at IS NOT NULL ORDER BY flagged_at DESC",
            ARRAY_A
        );
        $wpdb->suppress_errors(false);

        if (! is_array($rows)) {
            return [];
        }

        return array_map(static function (array $row): array {
            $reason = json_decode((string) ($row['flagged_reason'] ?? ''), true);

            return [
                'user_id' => (int) $row['user_id'],
                'flagged_at' => (string) $row['flagged_at'],
                'reason' => is_array($reason) ? $reason : [],
            ];
        }, $rows);
    }

    public static function maybeSchedulePrune(): void
    {
        if (! function_exists('add_action')) {
            return;
        }

        add_action(self::PRUNE_HOOK, [self::class, 'prune']);

        if (! function_exists('wp_next_scheduled') || ! function_exists('wp_schedule_event')) {
            return;
        }

        if (! wp_next_scheduled(self::PRUNE_HOOK)) {
            wp_schedule_event(time() + 3600, 'hourly', self::PRUNE_HOOK);
        }
    }

    public static function unschedulePrune(): void
    {
        if (! function_exists('wp_clear_scheduled_hook')) {
            return;
        }

        wp_clear_scheduled_hook(self::PRUNE_HOOK);
    }

    /**
     * Deletes unflagged rows whose window has long expired. Flagged rows are
     * kept indefinitely — they are the audit trail — until resetUser() clears
     * them explicitly.
     */
    public static function prune(): void
    {
        global $wpdb;
        $table = Schema::tableName();
        $windowSeconds = (int) Settings::get()['window_seconds'];
        $keep = max(48 * 3600, $windowSeconds);
        $cutoff = gmdate('Y-m-d H:i:s', time() - $keep);

        $wpdb->suppress_errors(true);
        $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$table}` WHERE flagged_at IS NULL AND updated_at < %s",
            $cutoff
        ));
        $wpdb->suppress_errors(false);
    }

    private static function maybeLazyPrune(): void
    {
        try {
            if (random_int(1, 50) === 1) {
                self::prune();
            }
        } catch (\Throwable) {
            // random_int can throw; never let prune scheduling break detection.
        }
    }
}
