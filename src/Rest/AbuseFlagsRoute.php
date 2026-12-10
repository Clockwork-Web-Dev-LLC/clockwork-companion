<?php

namespace ClockworkCompanion\Rest;

use ClockworkCompanion\AbuseDetector\Store;
use ClockworkCompanion\Auth\HmacVerifier;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET    /wp-json/clockwork/v1/abuse-flags           — list flagged users.
 * DELETE /wp-json/clockwork/v1/abuse-flags?user_id=x — clear one user's flag.
 *
 * Clears Companion's own detector state only; does not touch whatever role
 * or restriction a site-specific consumer of
 * `clockwork_companion_user_flagged_abusive` applied to the account.
 */
class AbuseFlagsRoute
{
    public function register(): void
    {
        register_rest_route(CLOCKWORK_COMPANION_NAMESPACE, '/abuse-flags', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'handle'],
                'permission_callback' => [HmacVerifier::class, 'verify'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'handleDelete'],
                'permission_callback' => [HmacVerifier::class, 'verify'],
            ],
        ]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        $flagged = Store::flaggedUsers();

        $users = array_map(static function (array $row): array {
            $user = get_userdata($row['user_id']);

            return [
                'user_id' => $row['user_id'],
                'user_login' => $user ? $user->user_login : null,
                'user_email' => $user ? $user->user_email : null,
                'flagged_at' => $row['flagged_at'],
                'reason' => $row['reason'],
            ];
        }, $flagged);

        return new WP_REST_Response(['ok' => true, 'flagged_users' => $users]);
    }

    public function handleDelete(WP_REST_Request $request): WP_REST_Response
    {
        $userId = (int) $request->get_param('user_id');
        if ($userId <= 0) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid user_id.'], 400);
        }

        Store::resetUser($userId);

        return new WP_REST_Response(['ok' => true, 'user_id' => $userId]);
    }
}
