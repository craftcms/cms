<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;

/**
 * Lets requests from the first-party front ends listed in the `security.statefulDomains` config setting authenticate
 * with the session on routes whose clients otherwise send tokens, like Laravel Sanctum’s
 * `EnsureFrontendRequestsAreStateful` middleware.
 *
 * Those routes skip CSRF verification, as token requests can’t send a CSRF token. Requests from stateful domains that
 * don’t send a bearer token run with the session instead, so their CSRF token is verified, as it is for any other
 * session request that changes data. Guests that send no CSRF token are treated like any other request.
 *
 * Requests that run with the session have the {@see self::ATTRIBUTE} request attribute set to `true`.
 *
 * ```php
 * Route::post('my-plugin/api', ApiController::class)
 *     ->withoutMiddleware(PreventRequestForgery::class)
 *     ->middleware(AuthenticateStatefulRequest::class);
 * ```
 *
 * @since 6.0.0
 */
class AuthenticateStatefulRequest
{
    /** The request attribute that’s `true` when the request runs with the session. */
    public const string ATTRIBUTE = 'craft.stateful';

    public function __construct(
        private readonly PreventRequestForgery $preventRequestForgery,
    ) {}

    /** @param Closure(Request): mixed $next */
    public function handle(Request $request, Closure $next): mixed
    {
        if (! $this->isStatefulRequest($request)) {
            return $next($request);
        }

        $request->attributes->set(self::ATTRIBUTE, true);

        return $this->preventRequestForgery->handle($request, $next);
    }

    /** Whether the request runs with the session. */
    protected function isStatefulRequest(Request $request): bool
    {
        if (! $request->isFromStatefulDomain() || $this->sendsToken($request)) {
            return false;
        }

        // Guests that send no CSRF token, such as cookie-less public requests, are treated like any other request
        return $request->craftUser() !== null ||
            $request->input('_token') !== null ||
            $request->headers->has('X-CSRF-TOKEN') ||
            $request->headers->has('X-XSRF-TOKEN');
    }

    /** Whether the request sends a token to authenticate with, rather than the session. */
    protected function sendsToken(Request $request): bool
    {
        return $request->bearerToken() !== null;
    }
}
