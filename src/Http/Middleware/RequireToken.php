<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\Routing\ActionRoute;
use CraftCms\Cms\Http\Routing\ActionRouteResolver;
use CraftCms\Cms\RouteToken\RouteTokens;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

/**
 * Only lets a request through if it has a token that was created for the action being run, and gives the action
 * the token's params in place of the request's.
 *
 * @since 6.0.0
 */
readonly class RequireToken
{
    public function __construct(
        private RouteTokens $tokens,
        private ActionRouteResolver $actionRoutes,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $token = Context::pullHidden(HandleTokenRequest::TOKEN_KEY);

        abort_if(is_null($token), 401, 'Valid token required');

        // Already resolved by HandleTokenRequest, so this doesn't use the token again
        $tokenRoute = $this->tokens->getTokenRoute($token);
        $actionRoute = $this->actionRoutes->resolve($request);
        // Token routes use the front end's action path, even for control panel requests
        $route = $actionRoute
            ? ActionRoute::uriForSegments($actionRoute->segments, false)
            : '/'.trim($request->path(), '/');

        // A preview token keeps the URL it was sent to, so any token could otherwise reach any token-only route
        abort_if(
            $tokenRoute === false || '/'.trim((string) $tokenRoute[0], '/') !== $route,
            400,
            'Valid token required',
        );

        // Body params would take precedence over the token's
        $request->replace((array) ($tokenRoute[1] ?? []));
        $request->headers->remove(HandleTokenRequest::TOKEN_HEADER);

        return $next($request);
    }
}
