<?php

namespace ClockworkCompanion\AbuseDetector;

/**
 * Policy for the REST abuse detector.
 *
 * Single-site only (no multisite network option, unlike Gatekeeper): a
 * logged-in user's REST activity on one site has no bearing on any other
 * site, so there is nothing to share across a network here.
 */
class Settings
{
    public const OPTION = 'clockwork_abuse_detector_settings';

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            // Sliding window the two signals below are measured over.
            'window_seconds' => 120,
            // Distinct URLs answered 401/403/404 in-window at or above this
            // count flags the user. Retries of one URL count once.
            'error_threshold' => 8,
            // Distinct REST routes (patterns, not literal URLs) hit in-window
            // at or above this count flags the user — the endpoint-scanning
            // signal (members, groups, newsletters, plugin probes, etc. in
            // quick succession). Starting the BuddyBoss app or opening the
            // block editor takes 12+, so this has to sit well above that.
            'route_breadth_threshold' => 60,
            // Roles never flagged, regardless of activity.
            'exempt_roles' => ['administrator'],
            // Specific user IDs never flagged (service accounts, etc.).
            'ignore_user_ids' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function get(): array
    {
        $stored = self::stored();

        return array_merge(self::defaults(), is_array($stored) ? $stored : []);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function stored(): ?array
    {
        $value = get_option(self::OPTION, null);

        return is_array($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function update(array $payload): void
    {
        $current = self::get();

        $merged = array_merge($current, [
            'enabled' => isset($payload['enabled']) ? (bool) $payload['enabled'] : $current['enabled'],
            'window_seconds' => isset($payload['window_seconds']) ? max(10, min(3600, (int) $payload['window_seconds'])) : $current['window_seconds'],
            'error_threshold' => isset($payload['error_threshold']) ? max(1, min(Store::MAX_STORED_ERROR_PATHS, (int) $payload['error_threshold'])) : $current['error_threshold'],
            'route_breadth_threshold' => isset($payload['route_breadth_threshold']) ? max(1, min(Store::MAX_STORED_ROUTES, (int) $payload['route_breadth_threshold'])) : $current['route_breadth_threshold'],
            'exempt_roles' => isset($payload['exempt_roles']) && is_array($payload['exempt_roles'])
                ? array_values(array_filter(array_map('sanitize_key', $payload['exempt_roles'])))
                : $current['exempt_roles'],
            'ignore_user_ids' => isset($payload['ignore_user_ids']) && is_array($payload['ignore_user_ids'])
                ? array_values(array_filter(array_map('intval', $payload['ignore_user_ids'])))
                : $current['ignore_user_ids'],
        ]);

        // Autoloaded deliberately: Detector::observe() reads this on every
        // authenticated REST request, so it belongs in the single preloaded
        // options blob rather than behind WordPress's per-option cache +
        // "notoptions" negative-cache, which some object-cache setups can
        // resurrect to a stale "doesn't exist" state after this option is
        // first created.
        update_option(self::OPTION, $merged, true);
    }

    public static function enabled(): bool
    {
        if (defined('CLOCKWORK_ABUSE_DETECTOR_DISABLE') && constant('CLOCKWORK_ABUSE_DETECTOR_DISABLE')) {
            return false;
        }

        $settings = self::get();

        return (bool) ($settings['enabled'] ?? false);
    }

    public static function isExempt(int $userId): bool
    {
        $settings = self::get();

        if (in_array($userId, (array) ($settings['ignore_user_ids'] ?? []), true)) {
            return true;
        }

        $exemptRoles = (array) ($settings['exempt_roles'] ?? []);
        if (empty($exemptRoles)) {
            return false;
        }

        $user = get_userdata($userId);
        if (! $user instanceof \WP_User) {
            return false;
        }

        return (bool) array_intersect($exemptRoles, (array) $user->roles);
    }
}
