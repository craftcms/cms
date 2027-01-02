<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\OAuthServer;

use Closure;
use CraftCms\Cms\User\Contracts\CraftUser;
use League\OAuth2\Server\Entities\ScopeEntityInterface;

/**
 * An API that OAuth clients can register for and request access to, such as the authenticated MCP server or the
 * GraphQL API.
 *
 * Its scopes are access levels, ordered from narrowest to broadest. Each level includes the ones before it, and the
 * user chooses one on the consent screen. Scopes only narrow what the user’s permissions already allow, and users
 * without the resource’s permissions can’t authorize clients for it or use its tokens.
 *
 * @since 6.0.0
 */
readonly class OAuthResource
{
    /**
     * How clients can authenticate with the token endpoint. Public clients use `none`, and confidential clients send
     * their secret in the request body or an HTTP basic auth header.
     */
    public const array TOKEN_ENDPOINT_AUTH_METHODS = ['none', 'client_secret_basic', 'client_secret_post'];

    /**
     * @param  string  $handle  The resource’s handle, which its OAuth route names include.
     * @param  array<string, array{label: string, description: string}>  $levels  The scopes, narrowest first.
     * @param  string  $resourceUrl  The URL of the protected API.
     * @param  string  $authorizationRoute  The path that the registration and authorization endpoints are under.
     * @param  string  $baseUrl  The URL that `$authorizationRoute` and the endpoints are relative to.
     * @param  (Closure(CraftUser): list<string>)|null  $userLevels  Returns the scopes a user may grant. All of them by default.
     * @param  string  $routeName  The prefix for the OAuth route names.
     * @param  list<string>  $permissions  The permissions users need to use the resource. Admins have them all.
     * @param  list<string>  $additionalResourceUrls  Other URLs that serve the same API. Each gets its own protected resource metadata, which clients that connect to it can discover. Internal for now, so it may change.
     */
    public function __construct(
        public string $handle,
        public array $levels,
        public string $resourceUrl,
        public string $authorizationRoute,
        public string $baseUrl,
        public ?Closure $userLevels = null,
        public string $routeName = '',
        public array $permissions = [],
        /** @internal */
        public array $additionalResourceUrls = [],
    ) {}

    /** Whether the user has the permissions the resource requires. */
    public function allows(CraftUser $user): bool
    {
        return array_all($this->permissions, fn (string $permission): bool => $user->can($permission));
    }

    /** @return list<string> */
    public function scopes(): array
    {
        return array_keys($this->levels);
    }

    public function owns(string $scope): bool
    {
        return isset($this->levels[$scope]);
    }

    /**
     * The levels a user may choose between when approving a client that requested `$requested`.
     *
     * @param  list<string>  $requested
     * @return list<string>
     */
    public function choices(array $requested, CraftUser $user): array
    {
        if (! $this->allows($user)) {
            return [];
        }

        $allowed = $this->userLevels ? ($this->userLevels)($user) : $this->scopes();

        return array_values(array_filter(
            $this->scopes(),
            fn (string $scope): bool => in_array($scope, $requested, true) && in_array($scope, $allowed, true),
        ));
    }

    /**
     * The broadest level in `$scopes`.
     *
     * @param  list<string>  $scopes
     */
    public function highestIn(array $scopes): ?string
    {
        return collect($this->scopes())->last(fn (string $scope): bool => in_array($scope, $scopes, true));
    }

    /**
     * The scopes granted by choosing `$level`: it and the narrower ones.
     *
     * @return list<string>
     */
    public function grantedBy(string $level): array
    {
        $index = array_search($level, $this->scopes(), true);

        return $index === false ? [] : array_slice($this->scopes(), 0, $index + 1);
    }

    /**
     * The scopes that satisfy `$level`: it and the broader ones.
     *
     * @return list<string>
     */
    public function satisfying(string $level): array
    {
        $index = array_search($level, $this->scopes(), true);

        return $index === false ? [] : array_slice($this->scopes(), $index);
    }

    /**
     * Removes the requested levels that `$level` doesn’t grant, keeping scopes that belong to other APIs.
     *
     * @param  list<ScopeEntityInterface>  $scopes
     * @return list<ScopeEntityInterface>
     */
    public function narrow(array $scopes, ?string $level): array
    {
        $granted = $level !== null ? $this->grantedBy($level) : [];

        return array_values(array_filter(
            $scopes,
            fn (ScopeEntityInterface $scope): bool => ! $this->owns($scope->getIdentifier())
                || in_array($scope->getIdentifier(), $granted, true),
        ));
    }

    /**
     * Whether earlier grants cover the requested scopes: scopes from other APIs must all have been granted, and the
     * requested levels must overlap the ones granted by the broadest level chosen before.
     *
     * @param  list<string>  $granted
     * @param  list<string>  $requested
     */
    public function grantsCover(array $granted, array $requested): bool
    {
        $level = $this->highestIn($granted);
        $requestedLevels = array_values(array_filter($requested, $this->owns(...)));

        if (array_diff($requested, $requestedLevels, $granted) !== []) {
            return false;
        }

        return $requestedLevels === [] || ($level !== null && array_intersect($requestedLevels, $this->grantedBy($level)) !== []);
    }

    public function issuer(): string
    {
        return $this->url($this->authorizationRoute);
    }

    /** The URL for a path, relative to the resource’s base URL. */
    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }

    /**
     * The URLs of the protected API: `$resourceUrl` and the additional ones, one per path.
     *
     * Metadata routes are matched by path alone, so an additional URL with the same path as an earlier one is left out.
     *
     * @return list<string>
     *
     * @internal
     */
    public function resourceUrls(): array
    {
        $urls = [];

        foreach ([$this->resourceUrl, ...$this->additionalResourceUrls] as $url) {
            $urls[self::path($url)] ??= $url;
        }

        return array_values($urls);
    }

    /**
     * The resource URL that `$url`, such as the URL of a request, refers to, or `$resourceUrl` if none matches.
     *
     * Clients require the resource in the metadata a challenge names to be the URL they requested.
     * Laravel routes paths with a trailing slash or percent-encoded characters, such as `/mcp/` or `/m%63p`, to the
     * same route, so those variants keep the requested path, on the resource URL’s origin.
     *
     * @internal
     */
    public function resourceUrlFor(string $url): string
    {
        $path = self::path($url);
        $resourceUrl = array_find($this->resourceUrls(), fn (string $resourceUrl): bool => self::path($resourceUrl) === $path);

        if ($resourceUrl === null) {
            return $this->resourceUrl;
        }

        $requestedPath = (string) parse_url($url, PHP_URL_PATH);

        if (ltrim($requestedPath, '/') === ltrim((string) parse_url($resourceUrl, PHP_URL_PATH), '/')) {
            return $resourceUrl;
        }

        return self::origin($resourceUrl).$requestedPath;
    }

    public function resourceMetadataUrl(): string
    {
        return $this->wellKnownUrl('oauth-protected-resource', $this->resourceUrl);
    }

    /**
     * The URL of the protected resource metadata for one of the resource URLs.
     *
     * @internal
     */
    public function resourceMetadataUrlFor(string $resourceUrl): string
    {
        return $resourceUrl === $this->resourceUrl
            ? $this->resourceMetadataUrl()
            : $this->wellKnownUrl('oauth-protected-resource', $resourceUrl);
    }

    public function authorizationServerMetadataUrl(): string
    {
        return $this->wellKnownUrl('oauth-authorization-server', $this->issuer());
    }

    /** The `WWW-Authenticate` header for requests without a valid access token. */
    public function challenge(?string $error = null): string
    {
        return $this->bearerChallenge($this->resourceMetadataUrl(), $error);
    }

    /**
     * The `WWW-Authenticate` header for a request to `$url` without a valid access token, which names the metadata
     * for the resource URL it refers to.
     *
     * @internal
     */
    public function challengeFor(string $url, ?string $error = null): string
    {
        $resourceUrl = $this->resourceUrlFor($url);

        return $resourceUrl === $this->resourceUrl
            ? $this->challenge($error)
            : $this->bearerChallenge($this->resourceMetadataUrlFor($resourceUrl), $error);
    }

    /** @return array<string, mixed> */
    public function protectedResourceMetadata(): array
    {
        return [
            'resource' => $this->resourceUrl,
            'authorization_servers' => [$this->issuer()],
            'scopes_supported' => $this->scopes(),
            'bearer_methods_supported' => ['header'],
        ];
    }

    /**
     * The protected resource metadata for one of the resource URLs, which names it as the resource.
     *
     * @return array<string, mixed>
     *
     * @internal
     */
    public function protectedResourceMetadataFor(string $resourceUrl): array
    {
        return $resourceUrl === $this->resourceUrl
            ? $this->protectedResourceMetadata()
            : array_replace($this->protectedResourceMetadata(), ['resource' => $resourceUrl]);
    }

    /** @return array<string, mixed> */
    public function authorizationServerMetadata(): array
    {
        return [
            'issuer' => $this->issuer(),
            'authorization_endpoint' => $this->routeUrl('authorize'),
            'token_endpoint' => $this->url(route('passport.token', absolute: false)),
            'registration_endpoint' => $this->routeUrl('register'),
            'token_endpoint_auth_methods_supported' => self::TOKEN_ENDPOINT_AUTH_METHODS,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'scopes_supported' => $this->scopes(),
            'code_challenge_methods_supported' => ['S256'],
        ];
    }

    /** The URL of one of the resource’s OAuth routes, such as `authorize` or `register`. */
    public function routeUrl(string $name): string
    {
        return $this->url(route("$this->routeName.$name", absolute: false));
    }

    private function bearerChallenge(string $resourceMetadataUrl, ?string $error): string
    {
        return sprintf(
            'Bearer %sresource_metadata="%s", scope="%s"',
            $error !== null ? "error=\"$error\", " : '',
            $resourceMetadataUrl,
            implode(' ', $this->scopes()),
        );
    }

    /** The URL’s path as Laravel matches it against routes. */
    private static function path(string $url): string
    {
        return rawurldecode(trim((string) parse_url($url, PHP_URL_PATH), '/'));
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ":{$parts['port']}" : '');
    }

    /**
     * RFC 9728 and RFC 8414 insert the well-known path between the host and the path, keeping a trailing slash,
     * except for a path that’s only a slash.
     */
    private function wellKnownUrl(string $suffix, string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return self::origin($url)."/.well-known/$suffix".($path === '/' ? '' : $path);
    }
}
