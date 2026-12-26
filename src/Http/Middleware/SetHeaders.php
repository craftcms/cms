<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Http\ResponseHeaders;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Applies robots and control panel security headers, followed by pending {@see ResponseHeaders} and `X-Powered-By`.
 *
 * {@see StartLazySession} needs the pending headers to check for the CSRF token.
 * {@see CollectCacheDependencies} runs after the session middleware finishes.
 *
 * @since 6.0.0
 */
class SetHeaders
{
    private const string WRAPPING_ATTRIBUTE = 'craft.setHeaders.wrapping';

    /**
     * Whether the request is running inside this middleware, which applies the pending {@see ResponseHeaders} once the
     * rest of the request returns.
     *
     * @internal
     */
    public static function isWrapping(Request $request): bool
    {
        return $request->attributes->getBoolean(self::WRAPPING_ATTRIBUTE);
    }

    public function __construct(
        private readonly GeneralConfig $generalConfig,
        private readonly ResponseHeaders $responseHeaders,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $request->attributes->set(self::WRAPPING_ATTRIBUTE, true);

        try {
            $response = $next($request);
        } finally {
            $request->attributes->remove(self::WRAPPING_ATTRIBUTE);
        }

        if (! $response instanceof SymfonyResponse) {
            return $response;
        }

        // Tell bots not to index/follow control panel and tokenized pages
        if (
            $this->generalConfig->disallowRobots ||
            $request->isCpRequest() ||
            $request->getHadToken() ||
            $request->getHadSiteToken() ||
            $request->isActionRequest()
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

        // Headers the page set before it failed are meant for the page, not its error page.
        // Error templates set their own, which ErrorPages applies.
        if ($this->isErrorResponse($response)) {
            $this->responseHeaders->reset();
        }

        $this->responseHeaders->applyTo($response, $request);

        $this->setPoweredByHeader($response);

        return $response;
    }

    /**
     * Whether the response was rendered for an exception the request threw, such as an error page.
     *
     * An {@see HttpResponseException} doesn’t count. It carries the response the page chose, such as the redirect
     * that `{% redirect %}` throws, so headers set before it still apply. Twig wraps exceptions thrown while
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
