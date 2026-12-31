<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Cms;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends CORS headers that allow credentials to site requests from the first-party front ends listed in the
 * `security.statefulDomains` config setting, and answers their preflight requests.
 *
 * Laravel Sanctum leaves this to Laravel’s `HandleCors` middleware and `config/cors.php`. Craft sends the headers
 * itself, so listing a domain is all a front end needs. These headers replace any that `HandleCors` sends.
 *
 * @since 6.0.0
 */
class HandleStatefulCors
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (Cms::config()->security->statefulDomains === [] || ! $request->isSiteRequest()) {
            return $next($request);
        }

        $origin = $request->headers->get('Origin');

        // Same-origin requests and navigations don't need CORS headers
        $allowed = $origin !== null && $origin !== 'null' && $request->isFromStatefulDomain();

        $response = $allowed && $request->isMethod('OPTIONS') && $request->headers->has('Access-Control-Request-Method')
            ? $this->preflightResponse($request)
            : $next($request);

        // Responses differ by origin, so caches must not reuse one for requests from another origin
        $response->setVary('Origin', false);

        if ($allowed) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
            $response->headers->set('Access-Control-Allow-Credentials', 'true');
        }

        return $response;
    }

    private function preflightResponse(Request $request): Response
    {
        return new Response(status: 204, headers: [
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => $request->headers->get('Access-Control-Request-Headers')
                ?? 'Accept, Content-Type, X-CSRF-Token, X-XSRF-Token',
            'Access-Control-Max-Age' => '600',
        ]);
    }
}
