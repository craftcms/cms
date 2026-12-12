<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Redirects GET and HEAD requests that have an `x-craft-preview` or `x-craft-live-preview` param but no valid token to
 * the same URL without the param, or the expired token, so leaked preview URLs end up at a page shared caches can store.
 *
 * It runs inside {@see SetHeaders}, so the redirect gets the same cache and robots headers as any other response.
 *
 * @since 6.0.0
 */
readonly class RedirectPreviewParams
{
    private const array PREVIEW_PARAMS = ['x-craft-preview', 'x-craft-live-preview'];

    public function __construct(
        private GeneralConfig $generalConfig,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (
            ! in_array($request->getMethod(), ['GET', 'HEAD'], true) ||
            $request->getHadToken() ||
            ! array_any(self::PREVIEW_PARAMS, fn (string $param): bool => $request->query->has($param))
        ) {
            return $next($request);
        }

        $url = Url::removeParam($request->getRequestUri(), [
            ...self::PREVIEW_PARAMS,
            $this->generalConfig->routing->tokenParam,
        ]);

        // Keep the Location relative, so a spoofed Host header can't end up in a cacheable redirect, with a single
        // leading slash, so `//evil.example/` can't turn it into a protocol-relative URL
        return new RedirectResponse((string) preg_replace('/^[\/\\\\\s\x00-\x1f]+/', '/', $url), 301);
    }
}
