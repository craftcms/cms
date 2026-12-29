<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;

/**
 * Lets the GraphQL API’s requests from first-party front ends listed in the `security.statefulDomains` config
 * setting run with the session, like Laravel Sanctum’s `EnsureFrontendRequestsAreStateful` middleware.
 *
 * Those requests must be `POST` requests with a valid CSRF token, as any other session request from another origin
 * must. Requests with a GraphQL token or an access token use it instead, and guests that send no CSRF token are
 * treated like any other public request.
 *
 * @since 6.0.0
 */
readonly class AuthenticateStatefulRequest
{
    /** The request attribute that’s `true` when the request runs with the session. */
    public const string SESSION_ATTRIBUTE = 'craft.gqlSession';

    public function __construct(
        private PreventRequestForgery $preventRequestForgery,
    ) {}

    /** @param Closure(Request): mixed $next */
    public function handle(Request $request, Closure $next): mixed
    {
        if (! $this->isSessionRequest($request)) {
            return $next($request);
        }

        $request->attributes->set(self::SESSION_ATTRIBUTE, true);

        return $this->preventRequestForgery->handle($request, $next);
    }

    private function isSessionRequest(Request $request): bool
    {
        if (
            ! $request->isMethod('POST') ||
            $request->headers->has('X-Craft-Gql-Token') ||
            $request->bearerToken() !== null ||
            ! $request->isFromStatefulDomain()
        ) {
            return false;
        }

        // Guests that send no CSRF token, such as cookie-less public queries, are treated like any other request
        return $request->craftUser() !== null ||
            $request->input('_token') !== null ||
            $request->headers->has('X-CSRF-TOKEN') ||
            $request->headers->has('X-XSRF-TOKEN');
    }
}
