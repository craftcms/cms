<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

/**
 * @since 6.0.0
 */
readonly class RequireToken
{
    public function handle(Request $request, Closure $next): mixed
    {
        $token = Context::pullHidden(HandleTokenRequest::TOKEN_KEY);

        abort_if($token === null, 401, 'Valid token required');

        $request->headers->remove(HandleTokenRequest::TOKEN_HEADER);

        return $next($request);
    }
}
