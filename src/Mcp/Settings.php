<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

use CraftCms\Cms\Auth\OAuthServer\OAuthResource;
use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Mcp\Enums\McpScope;
use CraftCms\Cms\Mcp\Validation\EndpointRule;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Validation\Validator;

/**
 * @since 6.0.0
 */
class Settings extends Component
{
    /** Whether the authenticated MCP server is enabled. */
    public bool $enabled = false;

    /** The authenticated MCP server's app-relative path. */
    public string $route = '/mcp';

    /** The app-relative path that always requires authentication, so OAuth clients can discover it. */
    public string $authorizationRoute = '/mcp/auth';

    public bool $publicEnabled = false;

    public string $publicRoute = '/mcp';

    /** @var list<string> */
    public array $publicSiteHandles = [];

    /** @var list<string> */
    public array $publicSectionHandles = [];

    /** @var list<string> */
    public array $publicNestedEntryFieldHandles = [];

    /** @var list<string> */
    public array $publicVolumeHandles = [];

    /** @var list<string> */
    public array $publicUserGroupHandles = [];

    /** @var list<string> */
    public array $publicElementTypes = [];

    public bool $publicAllowDrafts = false;

    public bool $publicAllowRevisions = false;

    public bool $publicAllowInactive = false;

    /** @var list<string> */
    public array $publicTools = [];

    /** @var list<string> */
    public array $publicResources = [];

    /** @var list<string> */
    public array $publicResourceTemplates = [];

    /** @var list<string> */
    public array $publicPrompts = [];

    /** @return array<string, mixed> */
    public function getRules(): array
    {
        return [
            'enabled' => ['boolean'],
            'route' => ['required', 'string', 'max:255', new EndpointRule],
            'authorizationRoute' => ['required', 'string', 'max:255', new EndpointRule],
            'publicEnabled' => ['boolean'],
            'publicRoute' => ['required', 'string', 'max:255', new EndpointRule(public: true)],
            'publicSiteHandles' => ['array'],
            'publicSiteHandles.*' => ['string', 'max:512'],
            'publicSectionHandles' => ['array'],
            'publicSectionHandles.*' => ['string', 'max:512'],
            'publicNestedEntryFieldHandles' => ['array'],
            'publicNestedEntryFieldHandles.*' => ['string', 'max:512'],
            'publicVolumeHandles' => ['array'],
            'publicVolumeHandles.*' => ['string', 'max:512'],
            'publicUserGroupHandles' => ['array'],
            'publicUserGroupHandles.*' => ['string', 'max:512'],
            'publicElementTypes' => ['array'],
            'publicElementTypes.*' => ['string', 'max:512'],
            'publicAllowDrafts' => ['boolean'],
            'publicAllowRevisions' => ['boolean'],
            'publicAllowInactive' => ['boolean'],
            'publicTools' => ['array'],
            'publicTools.*' => ['string', 'max:512'],
            'publicResources' => ['array'],
            'publicResources.*' => ['string', 'max:512'],
            'publicResourceTemplates' => ['array'],
            'publicResourceTemplates.*' => ['string', 'max:512'],
            'publicPrompts' => ['array'],
            'publicPrompts.*' => ['string', 'max:512'],
        ];
    }

    public function afterValidate(?Validator $validator = null): void
    {
        if (! Cms::isInstalled()) {
            return;
        }

        $this->validateHandles($this->publicSiteHandles, 'publicSiteHandles', static fn (string $handle): mixed => Sites::getSiteByHandle($handle, true));
        $this->validateHandles($this->publicSectionHandles, 'publicSectionHandles', Sections::getSectionByHandle(...));
        $this->validateHandles($this->publicNestedEntryFieldHandles, 'publicNestedEntryFieldHandles', $this->nestedEntryFieldByHandle(...));
        $this->validateHandles($this->publicVolumeHandles, 'publicVolumeHandles', Volumes::getVolumeByHandle(...));
        $this->validateHandles($this->publicUserGroupHandles, 'publicUserGroupHandles', static fn (string $handle): mixed => UserGroups::getGroupByHandle($handle));
        $this->validateHandles($this->publicElementTypes, 'publicElementTypes', $this->elementTypeByName(...));

        if (! $this->errors()->has('authorizationRoute')) {
            $conflict = app(OAuthResources::class)->conflict($this->oauthResource(), 'mcp');

            if ($conflict !== null) {
                $this->errors()->add('authorizationRoute', $conflict);
            }
        }
    }

    /** Returns the OAuth resource for the authenticated server. */
    public function oauthResource(): OAuthResource
    {
        return new OAuthResource(
            handle: 'mcp',
            levels: collect(McpScope::cases())
                ->mapWithKeys(fn (McpScope $scope): array => [$scope->value => ['label' => $scope->label(), 'description' => $scope->description()]])
                ->all(),
            resourceUrl: $this->url($this->authorizationRoute),
            authorizationRoute: $this->authorizationRoute,
            baseUrl: $this->baseUrl($this->authorizationRoute),
            userLevels: fn (CraftUser $user): array => $user->isAdmin() ? McpScope::values() : [McpScope::Read->value, McpScope::Write->value],
            routeName: 'craft.mcp.oauth',
            permissions: ['accessMcp'],
            // Clients that connect to the endpoint itself can discover how to sign in there, too, unless only one of the
            // endpoints is in the control panel, whose front-end metadata would reveal the control panel trigger, or
            // RouteRegistrar skipped the endpoint because another route serves it. It registers the endpoint before the
            // OAuth routes, so a named route lookup suffices.
            additionalResourceUrls: $this->isCpRoute($this->authorizationRoute) !== $this->isCpRoute($this->route)
                || ! app(Router::class)->getRoutes()->hasNamedRoute('craft.mcp.server') ? [] : [$this->url($this->route)],
        );
    }

    /** @return array<string, string> */
    public function attributeLabels(): array
    {
        return [
            'route' => 'MCP endpoint',
            'authorizationRoute' => 'MCP authorization endpoint',
            'publicRoute' => 'Public MCP endpoint',
            'publicSiteHandles' => 'Public site handles',
            'publicSectionHandles' => 'Public section handles',
            'publicNestedEntryFieldHandles' => 'Public nested entry field handles',
            'publicVolumeHandles' => 'Public volume handles',
            'publicUserGroupHandles' => 'Public user group handles',
            'publicElementTypes' => 'Public element types',
        ];
    }

    /** Whether a route begins with the control panel trigger. */
    public function isCpRoute(string $route): bool
    {
        $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');

        return $cpTrigger !== '' && str_starts_with(trim($route, '/').'/', $cpTrigger.'/');
    }

    /**
     * Returns the servers that `/.well-known/ai-catalog.json` advertises, as app-relative paths mapped to whether
     * each is the public server.
     *
     * Servers on control panel URLs are never advertised, and the authenticated server is only advertised when
     * people can register for an account on the front end.
     *
     * @return array<string, bool>
     */
    public function discoverableServers(): array
    {
        $servers = [];

        if ($this->publicEnabled && $this->isDiscoverable($this->publicRoute)) {
            $servers[trim($this->publicRoute, '/')] = true;
        }

        if (
            $this->enabled &&
            app(ProjectConfig::class)->get('users.allowPublicRegistration') &&
            $this->isDiscoverable($this->authorizationRoute) &&
            app(OAuthResources::class)->conflict($this->oauthResource(), 'mcp') === null
        ) {
            $servers[trim($this->authorizationRoute, '/')] ??= false;
        }

        return $servers;
    }

    /** Returns the name MCP clients should give a server. */
    public function serverName(bool $isPublic): string
    {
        return (Str::slug(Cms::systemName()) ?: 'craft').($isPublic ? '' : '-admin');
    }

    /** Whether both servers are enabled and share an endpoint. */
    public function sharesEndpoint(): bool
    {
        return $this->enabled && $this->publicEnabled && trim($this->route, '/') === trim($this->publicRoute, '/');
    }

    /**
     * Returns the absolute URL for a route.
     *
     * Clients discover OAuth endpoints from these URLs, so they come from the configured base URLs rather than the
     * request's host.
     */
    public function url(string $route): string
    {
        return rtrim($this->baseUrl($route), '/').'/'.trim($route, '/');
    }

    /**
     * Returns the configured base URL for a route, without its control panel trigger.
     *
     * Without a control panel trigger, every request is a control panel request, so every route is on the control
     * panel’s base URL, which can be its own domain.
     */
    public function baseUrl(string $route): string
    {
        $cp = $this->isCpRoute($route) || trim((string) Cms::config()->routing->cpTrigger, '/') === '';
        $baseUrl = $cp ? Env::parse(Cms::config()->routing->baseCpUrl) : null;

        return (string) ($baseUrl ?? config('app.url'));
    }

    /** Whether a route has an endpoint and a request to its URL wouldn't be a control panel request. */
    private function isDiscoverable(string $route): bool
    {
        $path = trim($route, '/');

        return $path !== ''
            && app(EndpointConflicts::class)->find($path) === null
            && ! Request::create($this->url($route))->isCpRequest();
    }

    private function nestedEntryFieldByHandle(string $handle): mixed
    {
        $field = Fields::getFieldByHandle($handle);

        if (! $field instanceof ElementContainerFieldInterface) {
            return null;
        }

        return Fields::getNestedEntryFieldTypes()->contains($field::class) ? $field : null;
    }

    /** @return class-string|null */
    private function elementTypeByName(string $name): ?string
    {
        return app(PublicElementTypes::class)->resolve($name);
    }

    /**
     * @param  list<string>  $handles
     * @param  callable(string): mixed  $resolver
     */
    private function validateHandles(array $handles, string $attribute, callable $resolver): void
    {
        foreach ($handles as $handle) {
            if ($resolver($handle)) {
                continue;
            }

            $label = $this->getAttributeLabel($attribute);
            $this->errors()->add($attribute, "{$label} contains an unknown handle [{$handle}].");
        }
    }
}
