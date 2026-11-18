<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\MarkdownResponses\MarkdownResponses;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Strips `.md` from request URLs before routing, so `about.md` routes to `about` and `index.md` to the home page.
 * `ProvideMarkdownResponse` then converts the page.
 *
 * @since 6.0.0
 */
readonly class HandleMarkdownRequest
{
    public function __construct(
        private MarkdownResponses $markdownResponses,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $path = $request->getPathInfo();

        if (
            ! str_ends_with($path, '.md') ||
            ! Cms::config()->markdownResponses->detectViaMdSuffix ||
            ! $this->markdownResponses->handles($request)
        ) {
            return $next($request);
        }

        $path = substr($path, 0, -3);

        if ($path === '/index' || str_ends_with($path, '/index')) {
            $path = substr($path, 0, -5);
        }

        $query = $request->getQueryString();
        $newRequest = $request->duplicateWithUri($request->getBaseUrl().$path.($query !== null ? "?$query" : ''));
        $newRequest->attributes->set(MarkdownResponses::SUFFIX_ATTRIBUTE, true);
        app()->instance('request', $newRequest);

        $response = $next($newRequest);

        // A `.md` URL returns 404 unless the page was converted. This check covers routes outside `craft.web`,
        // where `ProvideMarkdownResponse` doesn't run.
        if (
            $response instanceof Response &&
            $response->isSuccessful() &&
            ! str_starts_with((string) $response->headers->get('Content-Type'), 'text/markdown')
        ) {
            abort(404);
        }

        return $response;
    }
}
