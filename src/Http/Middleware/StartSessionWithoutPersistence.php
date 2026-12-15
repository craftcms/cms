<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the session without extending it.
 *
 * Safe requests without a session cookie start a lazy session so first-time visitors can use the CSRF token.
 *
 * @since 6.0.0
 */
readonly class StartSessionWithoutPersistence
{
    public function __construct(
        private SessionManager $manager,
        private StartLazySession $startLazySession,
    ) {}

    /**
     * Route metadata that keeps first-time visitors' sessions from being saved, for streamed responses that can't
     * be scanned for a CSRF token.
     *
     * @internal
     */
    public const string NEVER_SAVE = 'craft.sessionWithoutPersistence.neverSave';

    public function handle(Request $request, Closure $next): mixed
    {
        $config = $this->manager->getSessionConfig();

        if (($config['driver'] ?? null) === null) {
            return $next($request);
        }

        // Without a session cookie there's no session to keep from being extended, and a CSRF token
        // returned to the visitor (such as by `users/session-info`) only works if its session is saved.
        // Unsafe requests, such as polling, never persist a session.
        if (
            $request->isMethodSafe() &&
            $request->cookies->get($config['cookie']) === null &&
            $request->route()?->getMetadata(self::NEVER_SAVE) !== true
        ) {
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
