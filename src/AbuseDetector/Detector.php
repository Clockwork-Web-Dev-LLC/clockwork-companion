<?php

namespace ClockworkCompanion\AbuseDetector;

use ClockworkCompanion\Support\RestRequest;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Observes the REST requests a logged-in client actually sends and hands them
 * to Store for counting. Requests WordPress makes to itself are not the
 * user's doing and are skipped: block editor preloads, rest_do_request()
 * calls from plugins, and `_embed` lookups. Never blocks or alters the response — this is detection only;
 * whatever happens to a flagged account is left to a site-specific
 * consumer of the `clockwork_companion_user_flagged_abusive` action.
 */
class Detector
{
    public static function register(): void
    {
        // Not rest_request_after_callbacks: that one also fires for every
        // internal rest_do_request(), and never learns the matched route.
        add_filter('rest_post_dispatch', [self::class, 'observe'], 999, 3);
    }

    /**
     * @param mixed $response
     * @param mixed $server
     * @return mixed
     */
    public static function observe($response, $server, $request)
    {
        if (! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || ! Settings::enabled()) {
            return $response;
        }

        $userId = get_current_user_id();
        if ($userId <= 0) {
            return $response;
        }

        $dispatched = RestRequest::dispatchedRoute();
        $path = self::trimRoute((string) $request->get_route());
        if (! self::sentByClient($dispatched, $path)) {
            return $response;
        }

        // Never flag activity against Companion's own control-plane routes —
        // checked against the actually-dispatched route, not a URL substring,
        // so nothing can spoof its way to an exemption.
        if (RestRequest::inNamespace($dispatched, [CLOCKWORK_COMPANION_NAMESPACE])) {
            return $response;
        }

        if (Settings::isExempt($userId)) {
            return $response;
        }

        $statusCode = (int) $response->get_status();
        Store::recordRequest($userId, self::routePattern($response, $path, $statusCode), $statusCode, $path);

        return $response;
    }

    /**
     * True for the request the client made over HTTP, and for each item of a
     * batch it sent — otherwise a scanner could hide inside one batch call.
     */
    private static function sentByClient(?string $dispatched, string $path): bool
    {
        if ($dispatched === null) {
            return false; // Not a REST page load, e.g. the editor preloading data.
        }

        return strcasecmp($dispatched, $path) === 0
            || preg_match('#/batch(?:/v\d+)?$#i', $dispatched) === 1;
    }

    /**
     * The registered pattern, so /members/1 and /members/2 are one endpoint.
     * Responses served from a cache carry no matched route: there, numeric
     * segments are collapsed instead. Null when no endpoint was reached.
     */
    private static function routePattern(WP_REST_Response $response, string $path, int $statusCode): ?string
    {
        $matched = $response->get_matched_route();
        if (is_string($matched) && $matched !== '') {
            return $matched;
        }

        return $statusCode < 400 ? (string) preg_replace('#/\d+(?=/|$)#', '/{id}', $path) : null;
    }

    private static function trimRoute(string $route): string
    {
        $route = rtrim($route, '/');

        return $route === '' ? '/' : $route;
    }
}
