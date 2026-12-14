<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the session without extending it. Use `:lazy` on routes that return a CSRF token
 * to first-time visitors so the token has a saved session.
 *
 * @since 6.0.0
 */
readonly class StartSessionWithoutPersistence
{
    public function __construct(
        private SessionManager $manager,
        private StartLazySession $startLazySession,
    ) {}

    public function handle(Request $request, Closure $next, ?string $mode = null): mixed
    {
        $config = $this->manager->getSessionConfig();

        if (($config['driver'] ?? null) === null) {
            return $next($request);
        }

        if ($mode === 'lazy' && $request->isMethodSafe() && $request->cookies->get($config['cookie']) === null) {
            return $this->startLazySession->handle($request, $next);
        }

        $session = $this->manager->driver();
        $session->setId($request->cookies->get($session->getName()));
        $session->setRequestOnHandler($request);
        $session->start();
        $request->setLaravelSession($session);

        $response = $next($request);

        // Keep CSRF validation without refreshing the cookie on every read.
        if ($response instanceof Response) {
            $response->headers->removeCookie('XSRF-TOKEN', $config['path'], $config['domain']);
        }

        return $response;
    }
}
