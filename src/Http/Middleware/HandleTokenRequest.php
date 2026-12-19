<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Http\PreviewRequestPreparer;
use CraftCms\Cms\Http\Routing\ActionRoute;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * @since 6.0.0
 */
readonly class HandleTokenRequest
{
    public const string TOKEN_KEY = 'craft.token';

    public const string HAD_TOKEN_KEY = 'craft.token.hadToken';

    public const string IS_PREVIEW_KEY = 'craft.token.isPreview';

    public const string TOKEN_HEADER = 'X-Craft-Token';

    public const string ROUTE_RESOLVED_ATTRIBUTE = 'craft.token.routeResolved';

    public function __construct(
        private GeneralConfig $generalConfig,
        private RouteTokens $tokens,
        private PreviewRequestPreparer $previews,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        // Only the query string, so form posts with their own `token` field (such as OAuth token revocation) pass through
        $token = $request->query($this->generalConfig->routing->tokenParam, $request->header(self::TOKEN_HEADER));

        if (! $token) {
            return $next($request);
        }

        abort_unless(is_string($token) && preg_match('/^[A-Za-z0-9_-]+$/', $token), 400, 'Invalid token');

        $tokenRoute = $this->tokens->getTokenRoute($token);

        // Unknown and expired tokens too, so a stale tokenized URL isn't served as if it had no token
        abort_if($tokenRoute === false, 400, 'Invalid token');

        Context::addHidden(self::TOKEN_KEY, $token);
        Context::addHidden(self::HAD_TOKEN_KEY, true);

        $originalUri = $request->uri()->withoutQuery([
            $this->generalConfig->routing->tokenParam,
        ]);

        if ($this->isPreviewRoute((string) $tokenRoute[0])) {
            // The token is how the rest of the request knows it's a preview (`Request::isPreview()`)
            Context::addHidden(self::IS_PREVIEW_KEY, true);
            $this->previews->prepare((array) ($tokenRoute[1] ?? []));

            $newRequest = $request->duplicateWithUri(
                $originalUri->value(),
                $originalUri->query()->all(),
            );
        } else {
            $newRequest = $request->duplicateWithUri((string) $tokenRoute[0], $tokenRoute[1] ?? []);
            $newRequest->attributes->set(self::ROUTE_RESOLVED_ATTRIBUTE, true);
            $newRequest->attributes->set('isCpRequest', $request->isCpRequest());
            $newRequest->attributes->set(ResolveSite::REQUEST_PATH_ATTRIBUTE, ResolveSite::requestPath($request));
        }

        app()->instance('request', $newRequest);
        $response = $next($newRequest);

        // Without these, a cache could serve a token's response to requests for the same URL without the token,
        // such as when the token came in a header. SetHeaders can't set them, as token routes can be outside the
        // `craft` group.
        if ($response instanceof Response) {
            ResponseHeaders::preventCaching($response);
        }

        return $response;
    }

    private function isPreviewRoute(string $route): bool
    {
        return '/'.trim($route, '/') === ActionRoute::uriForSegments(['preview', 'preview'], false);
    }
}
