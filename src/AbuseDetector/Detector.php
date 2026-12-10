<?php

namespace ClockworkCompanion\AbuseDetector;

use ClockworkCompanion\Support\RestRequest;
use WP_Error;
use WP_REST_Request;

/**
 * Observes every authenticated REST response and hands it to Store for
 * counting. Never blocks or alters the response — this is detection only;
 * whatever happens to a flagged account is left to a site-specific
 * consumer of the `clockwork_companion_user_flagged_abusive` action.
 */
class Detector
{
    public static function register(): void
    {
        add_filter('rest_request_after_callbacks', [self::class, 'observe'], 999, 3);
    }

    /**
     * @param mixed $response
     * @param array<string, mixed> $handler
     */
    public static function observe($response, $handler, WP_REST_Request $request)
    {
        if (! Settings::enabled()) {
            return $response;
        }

        $userId = get_current_user_id();
        if ($userId <= 0) {
            return $response;
        }

        $route = is_array($handler) && isset($handler['route']) && is_string($handler['route'])
            ? $handler['route']
            : $request->get_route();

        // Never flag activity against Companion's own control-plane routes —
        // checked against the actually-dispatched route, not a URL substring,
        // so nothing can spoof its way to an exemption.
        if (RestRequest::inNamespace(RestRequest::dispatchedRoute(), [CLOCKWORK_COMPANION_NAMESPACE])) {
            return $response;
        }

        if (Settings::isExempt($userId)) {
            return $response;
        }

        $statusCode = self::statusCode($response);
        if ($statusCode === null) {
            return $response;
        }

        Store::recordRequest($userId, $route, $statusCode);

        return $response;
    }

    /**
     * @param mixed $response
     */
    private static function statusCode($response): ?int
    {
        if ($response instanceof WP_Error) {
            $data = $response->get_error_data();
            if (is_array($data) && isset($data['status'])) {
                return (int) $data['status'];
            }
            // Associative array of code => data on multi-error WP_Error.
            foreach ($response->get_error_codes() as $code) {
                $codeData = $response->get_error_data($code);
                if (is_array($codeData) && isset($codeData['status'])) {
                    return (int) $codeData['status'];
                }
            }

            return 500;
        }

        if (is_object($response) && method_exists($response, 'get_status')) {
            return (int) $response->get_status();
        }

        return null;
    }
}
