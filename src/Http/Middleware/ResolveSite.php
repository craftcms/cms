<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Config as ConfigHelper;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use CraftCms\Cms\Update\Updates;
use ErrorException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * @since 6.0.0
 */
readonly class ResolveSite
{
    public const string HAD_SITE_TOKEN_KEY = 'craft.siteToken.hadToken';

    /**
     * The path the site is resolved from when a middleware rewrote the request URI,
     * such as an `action` param or a token route on a subpath site. See {@see requestPath()}.
     */
    public const string REQUEST_PATH_ATTRIBUTE = 'craft.resolveSite.requestPath';

    public function __construct(
        private Sites $sites,
        private Updates $updates,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (($site = $this->requestedSite($request)) !== null) {
            $this->sites->setCurrentSite($site);

            // requestedSite() rejects invalid site tokens, so a token selected this site
            if (filled($request->siteToken())) {
                Context::addHidden(self::HAD_SITE_TOKEN_KEY, true);
            }
        }

        $response = $next($request);

        // A site token can select a disabled site, so caches must not serve its response to visitors without the token.
        if ($response instanceof Response && Context::getHidden(self::HAD_SITE_TOKEN_KEY) === true) {
            ResponseHeaders::preventCaching($response);
        }

        return $response;
    }

    /**
     * Returns the site a site request is for, or `null` for control panel requests and when Craft
     * isn’t installed or has an update pending.
     *
     * @throws HttpException if the request has an invalid site token or `X-Craft-Site` header
     */
    public function requestedSite(Request $request): ?Site
    {
        if (
            ! Cms::isInstalled() ||
            $this->updates->isCraftUpdatePending() ||
            $request->isCpRequest()
        ) {
            return null;
        }

        if (($site = $this->siteFromToken($request)) !== null) {
            return $site;
        }

        if (($siteId = $request->header('X-Craft-Site')) !== null) {
            $site = is_numeric($siteId)
                ? $this->sites->getSiteById((int) $siteId, false)
                : $this->sites->getSiteByHandle((string) $siteId, false);

            abort_if($site === null, 400, 'Invalid site: '.$siteId);

            return $site;
        }

        return $this->siteForPath($request, self::requestPath($request));
    }

    /**
     * Returns the request’s path from the root of its host, which sites’ base URLs are compared with, such as
     * `craft/fr/news` for an app in a `craft` folder.
     */
    public static function requestPath(Request $request): string
    {
        return (string) ($request->attributes->get(self::REQUEST_PATH_ATTRIBUTE)
            ?? trim(rawurldecode($request->getBasePath()).'/'.$request->decodedPath(), '/'));
    }

    /**
     * Returns the site whose base URL best matches the request host and the given path from the host’s root.
     */
    public function siteForPath(Request $request, string $path): Site
    {
        return $this->sites->getAllSites(false)
            ->sortByDesc(fn (Site $site): int => $this->scoreSite($site, $request, $path))
            ->first() ?? $this->sites->getPrimarySite();
    }

    private function siteFromToken(Request $request): ?Site
    {
        $siteToken = $request->siteToken();

        if ($siteToken === null || $siteToken === '') {
            return null;
        }

        try {
            /** @throws DecryptException|ErrorException if the token can’t be decrypted or unserialized */
            $data = Crypt::decrypt($siteToken);
        } catch (DecryptException|ErrorException) {
            abort(400, 'Invalid site token');
        }

        // Site tokens contain the site ID and the Unix timestamp they were created at
        [$siteId, $timestamp] = array_pad(explode(':', is_string($data) ? $data : '', 2), 2, null);

        if (! is_numeric($siteId) || ! is_numeric($timestamp)) {
            abort(400, 'Invalid site token');
        }

        abort_if(
            time() - (int) $timestamp > ConfigHelper::durationInSeconds(Cms::config()->security->defaultTokenDuration),
            400,
            'Expired site token',
        );

        $site = $this->sites->getSiteById((int) $siteId, true);

        abort_if($site === null, 400, 'Invalid site ID: '.$siteId);

        return $site;
    }

    private function scoreSite(Site $site, Request $request, string $path): int
    {
        $score = $site->getBaseUrl()
            ? $this->scoreUrl($site->getBaseUrl(), $request, $path)
            : 0;

        if ($site->primary) {
            $score++;
        }

        return $score;
    }

    private function scoreUrl(string $url, Request $request, string $path): int
    {
        $parsed = parse_url($url);

        if ($parsed === false) {
            Log::info("Unable to parse the URL: $url");

            return 0;
        }

        $host = $request->getHost();

        if (
            ! empty($parsed['host']) &&
            $host !== '' &&
            strcasecmp($parsed['host'], $host) !== 0
        ) {
            return 0;
        }

        $parsedPath = trim(rawurldecode((string) ($parsed['path'] ?? '')), '/');
        $requestPath = trim($path, '/');

        if ($parsedPath !== '' && ! str_starts_with($requestPath.'/', $parsedPath.'/')) {
            return 0;
        }

        $score = 1000 + strlen($parsedPath) * 100;
        $scheme = $request->getScheme();
        $port = $request->getPort();
        $parsedScheme = strtolower((string) ($parsed['scheme'] ?? $scheme));
        $parsedPort = (int) ($parsed['port'] ?? ($parsedScheme === 'https' ? 443 : 80));

        if ($parsedPort === $port) {
            $score += 100;
        }

        if ($parsedScheme === $scheme) {
            $score += 10;
        }

        return $score;
    }
}
