<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use Illuminate\Http\Request;

/**
 * Keeps browsers and shared caches from storing responses that don't set their own cache directives.
 * Craft adds it to the `craft.cp` group, and other routes in the `craft` group can opt in with
 * `->middleware(PreventResponseCachingByDefault::class)`.
 *
 * It sets `ResponseHeaders::cacheControl(default: true)`, so a response that sets `Cache-Control` or `Expires`,
 * such as a file icon that browsers may cache, keeps its own. That includes file responses, which Symfony makes
 * `public`. Defaults combine, so another default, such as an integration’s `public` lifetime, is still sent with
 * `no-store`.
 *
 * It only sets the default directives. The `craft` group’s `SetHeaders` middleware applies them.
 *
 * @since 6.0.0
 */
readonly class PreventResponseCachingByDefault
{
    public function handle(Request $request, Closure $next): mixed
    {
        ResponseHeaders::cacheControl(default: true)->preventCaching();

        return $next($request);
    }
}
