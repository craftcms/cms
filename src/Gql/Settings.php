<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Http\Controllers\Gql\ApiController;
use CraftCms\Cms\Mcp\Validation\EndpointRule;
use CraftCms\Cms\Support\Env;
use Illuminate\Routing\Router;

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

    /** The GraphQL API’s app-relative path. */
    public string $route = '/graphql';

    /** @return array<string, mixed> */
    public function getRules(): array
    {
        return [
            'enabled' => ['boolean'],
            'route' => ['required', 'string', 'max:255', new EndpointRule(
                label: 'GraphQL',
                marker: self::ROUTE_MARKER,
                methods: Router::$verbs,
                // A custom route to the API keeps serving the endpoint until it's removed, with a deprecation warning
                controller: ApiController::class,
            )],
        ];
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
