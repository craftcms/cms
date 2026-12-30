<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Redirects GET and HEAD requests that have an `x-craft-preview` or `x-craft-live-preview` param but no token to the
 * same URL without the param, so leaked preview URLs end up at a page shared caches can store. {@see HandleTokenRequest}
 * rejects unknown and expired tokens before this runs.
 *
 * Skips actions because {@see HandleActionRequest} may have rewritten their URI, and control panel requests, whose
 * responses shouldn't be stored.
 *
 * @since 6.0.0
 */
readonly class RedirectPreviewParams
{
    private const array PREVIEW_PARAMS = ['x-craft-preview', 'x-craft-live-preview'];

    public function handle(Request $request, Closure $next): mixed
    {
        if (
            ! in_array($request->getMethod(), ['GET', 'HEAD'], true) ||
            $request->getHadToken() ||
            $request->isActionRequest() ||
            $request->isCpRequest() ||
            ! array_any(self::PREVIEW_PARAMS, fn (string $param): bool => $request->query->has($param))
        ) {
            return $next($request);
        }

        // Only the preview params go, and the rest of the query string stays byte for byte, so signed URLs still match.
        // PHP parses each segment's name, as it does for the query bag, so every name it reads as a preview param goes,
        // and the redirect can't point back to itself.
        [$path, $query] = array_pad(explode('?', $request->getRequestUri(), 2), 2, '');
        $params = array_filter(explode('&', $query), function (string $param): bool {
            // An over-nested name, which PHP drops, gets a warning that Laravel would turn into an exception
            @parse_str($param, $parsed);

            return array_intersect(array_keys($parsed), self::PREVIEW_PARAMS) === [];
        });
        $url = implode('', $params) === '' ? $path : $path.'?'.implode('&', $params);

        // Keep the Location relative, so a spoofed Host header can't end up in a cacheable redirect, with a single
        // leading slash, so `//evil.example/` can't turn it into a protocol-relative URL
        $response = new RedirectResponse((string) preg_replace('/^[\/\\\\\s\x00-\x1f]+/', '/', $url), 301);

        // ResolveSite still prevents caching site token responses.
        return $response->setPublic();
    }
}
