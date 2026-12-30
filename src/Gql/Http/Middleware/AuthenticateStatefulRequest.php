<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\Middleware\AuthenticateStatefulRequest as BaseAuthenticateStatefulRequest;
use Illuminate\Http\Request;

/**
 * Lets the GraphQL API’s requests from first-party front ends listed in the `security.statefulDomains` config
 * setting run with the session.
 *
 * GraphQL requests can run mutations, so those requests must be `POST` requests, which have their CSRF token verified.
 * Requests with a GraphQL token or an access token use it instead, unless they select a schema with an
 * `X-Craft-Gql-Schema` header, which only admins’ sessions can.
 *
 * @since 6.0.0
 */
class AuthenticateStatefulRequest extends BaseAuthenticateStatefulRequest
{
    /** @param Closure(Request): mixed $next */
    public function handle(Request $request, Closure $next): mixed
    {
        // CSRF verification skips reads, so schema overrides, which use the session, must be POST requests
        abort_if(
            $request->headers->has('X-Craft-Gql-Schema') && ! $request->isMethod('POST') && $request->isFromStatefulDomain(),
            400,
            'Requests from stateful domains must use POST to send an X-Craft-Gql-Schema header.',
        );

        return parent::handle($request, $next);
    }

    protected function isStatefulRequest(Request $request): bool
    {
        return $request->isMethod('POST') && parent::isStatefulRequest($request);
    }

    protected function sendsToken(Request $request): bool
    {
        // Admins’ X-Craft-Gql-Schema requests use the session, whatever tokens they also send
        return ! $request->headers->has('X-Craft-Gql-Schema') &&
            ($request->headers->has('X-Craft-Gql-Token') || parent::sendsToken($request));
    }
}
