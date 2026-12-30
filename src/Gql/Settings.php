<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql;

use CraftCms\Cms\Auth\OAuthServer\OAuthResource;
use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Http\Controllers\Gql\ApiController;
use CraftCms\Cms\Mcp\Validation\EndpointRule;
use CraftCms\Cms\Support\Env;
use Illuminate\Routing\Router;
use Illuminate\Validation\Validator;

use function CraftCms\Cms\t;

/**
 * The GraphQL API’s status and endpoint, stored in the project config’s `graphql` key.
 *
 * @since 6.0.0
 */
class Settings extends Component
{
    /** The route default that marks the GraphQL endpoint’s routes. */
    public const string ROUTE_MARKER = 'graphql';

    /** Whether the GraphQL API is enabled. */
    public bool $enabled = false;

    /** Whether users can query the API with OAuth access tokens, which get a schema built from their permissions. */
    public bool $authenticatedEnabled = false;

    /** The GraphQL API’s app-relative path. */
    public string $route = '/graphql';

    /** The project config keys that hold the settings. */
    public const array CONFIG_KEYS = ['enabled', 'authenticatedEnabled', 'route'];

    /** @return array<string, mixed> */
    public function getRules(): array
    {
        return [
            'enabled' => ['boolean'],
            'authenticatedEnabled' => ['boolean'],
            'route' => [
                'required',
                'string',
                'max:255',
                // No route is registered at the endpoint while the API is disabled, so conflicts are only checked once it's enabled
                ...($this->enabled ? [new EndpointRule(
                    label: 'GraphQL',
                    marker: self::ROUTE_MARKER,
                    methods: Router::$verbs,
                    // A custom route to the API keeps serving the endpoint until it's removed, with a deprecation warning
                    controller: ApiController::class,
                )] : []),
            ],
        ];
    }

    public function afterValidate(?Validator $validator = null): void
    {
        // The OAuth routes are only registered while authenticated access is enabled
        if (! $this->oauthEnabled() || $this->errors()->has('route')) {
            return;
        }

        $conflict = app(OAuthResources::class)->conflict($this->oauthResource(), self::ROUTE_MARKER);

        if ($conflict !== null) {
            $this->errors()->add('route', $conflict);
        }
    }

    /**
     * Returns the scopes that tokens for the API can have, with their descriptions.
     *
     * @return array<string, string>
     */
    public static function scopes(): array
    {
        return [
            Gql::SCOPE_READ => t('Query content you have access to.'),
            Gql::SCOPE_WRITE => t('Create, edit, and delete content you have access to.'),
        ];
    }

    /** Whether the API accepts OAuth access tokens, which needs both the API and authenticated access enabled. */
    public function oauthEnabled(): bool
    {
        return $this->enabled && $this->authenticatedEnabled;
    }

    /** Returns the OAuth resource that clients authorize to access the API. */
    public function oauthResource(): OAuthResource
    {
        $scopes = self::scopes();

        return new OAuthResource(
            handle: 'graphql',
            levels: [
                Gql::SCOPE_READ => ['label' => t('Read only'), 'description' => $scopes[Gql::SCOPE_READ]],
                Gql::SCOPE_WRITE => ['label' => t('Read and write'), 'description' => $scopes[Gql::SCOPE_WRITE]],
            ],
            resourceUrl: $this->url(),
            authorizationRoute: trim($this->route, '/'),
            baseUrl: $this->baseUrl(),
            routeName: 'craft.graphql.oauth',
            permissions: ['accessGraphql'],
        );
    }

    /** @return array<string, string> */
    public function attributeLabels(): array
    {
        return [
            'route' => 'GraphQL endpoint',
        ];
    }

    /** Whether the endpoint begins with the control panel trigger. */
    public function isCpRoute(): bool
    {
        $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');

        return $cpTrigger !== '' && str_starts_with(trim($this->route, '/').'/', $cpTrigger.'/');
    }

    /**
     * Returns the endpoint’s absolute URL.
     *
     * Clients discover OAuth endpoints from it, so it comes from the configured base URLs rather than the request's
     * host.
     */
    public function url(): string
    {
        return rtrim($this->baseUrl(), '/').'/'.trim($this->route, '/');
    }

    /**
     * Returns the configured base URL for the endpoint.
     *
     * Without a control panel trigger, every request is a control panel request, so the endpoint is on the control
     * panel’s base URL, which can be its own domain.
     */
    public function baseUrl(): string
    {
        $cp = $this->isCpRoute() || trim((string) Cms::config()->routing->cpTrigger, '/') === '';
        $baseUrl = $cp ? Env::parse(Cms::config()->routing->baseCpUrl) : null;

        return (string) ($baseUrl ?? config('app.url'));
    }
}
