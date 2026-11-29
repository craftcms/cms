<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Http\Controllers\Auth\LoginController;
use CraftCms\Cms\Http\ResponseHeaders;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Applies Craft’s robots and control panel security headers, then the headers queued with {@see ResponseHeaders}, then
 * `X-Powered-By`.
 *
 * It runs inside the session middleware, so {@see StartLazySession} sees the queued headers when it checks the
 * response for the CSRF token. {@see RestrictCacheControl} decides which responses caches may store, once the session
 * is saved.
 *
 * @since 6.0.0
 */
class SetHeaders
{
    public function __construct(
        private readonly GeneralConfig $generalConfig,
        private readonly ResponseHeaders $responseHeaders,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);

        if (! $response instanceof SymfonyResponse) {
            return $response;
        }

        // Tell bots not to index/follow control panel and tokenized pages
        if (
            $this->generalConfig->disallowRobots ||
            $request->isCpRequest() ||
            $request->getHadToken() ||
            Context::getHidden(ResolveSite::HAD_SITE_TOKEN_KEY) === true ||
            $request->previewParam() !== null ||
            ($request->isActionRequest() && ! ($request->route()?->getActionName() === LoginController::class && $request->isMethod('GET')))
        ) {
            $response->headers->set('X-Robots-Tag', 'none');
        }

        // Prevent some possible XSS attack vectors
        if ($request->isCpRequest()) {
            $response->headers->set('Content-Security-Policy', "frame-ancestors 'self'", replace: false);

            if (! $response->headers->has('X-Frame-Options')) {
                $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
            }

            $response->headers->set('X-Content-Type-Options', 'nosniff');
        }

        // Headers the page queued before it failed are meant for the page, not its error page.
        // Error templates queue their own, which ErrorPages applies.
        if ($this->isErrorResponse($response)) {
            $this->responseHeaders->reset();
        }

        $this->responseHeaders->applyTo($response);

        $this->setPoweredByHeader($response);

        return $response;
    }

    /**
     * Whether the response was rendered for an exception the request threw, such as an error page.
     *
     * An {@see HttpResponseException} doesn’t count. It carries the response the page chose, such as the redirect
     * that `{% redirect %}` throws, so headers queued before it still apply. Twig wraps exceptions thrown while
     * rendering, and Laravel attaches the wrapped exception to the response, so this checks the whole chain.
     */
    private function isErrorResponse(SymfonyResponse $response): bool
    {
        $exception = $response instanceof Response || $response instanceof JsonResponse || $response instanceof RedirectResponse
            ? $response->exception
            : null;

        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof HttpResponseException) {
                return false;
            }
        }

        return $exception !== null;
    }

    private function setPoweredByHeader(SymfonyResponse $response): void
    {
        if (! $this->generalConfig->sendPoweredByHeader) {
            $response->headers->remove('X-Powered-By');

            return;
        }

        $header = str($response->headers->get('X-Powered-By', ''))
            ->explode(',')
            ->add('Craft CMS')
            ->unique()
            ->filter()
            ->join(',');

        $response->headers->set('X-Powered-By', $header);
    }
}
