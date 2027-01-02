<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

use CraftCms\Cms\Auth\DefaultRateLimit;
use CraftCms\Cms\Auth\OAuthServer\Http\Middleware\AddOAuthChallenge;
use CraftCms\Cms\Auth\OAuthServer\Http\Responses\AuthorizationView;
use CraftCms\Cms\Auth\OAuthServer\OAuthResource;
use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Auth\PersonalAccessTokens\PersonalAccessTokens;
use CraftCms\Cms\Auth\PersonalAccessTokens\ScopeGroup;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Console\Commands\RouteCacheCommand;
use CraftCms\Cms\Cp\Settings as CpSettings;
use CraftCms\Cms\Mcp\Commands\ServeCommand;
use CraftCms\Cms\Mcp\Enums\McpScope;
use CraftCms\Cms\Mcp\Http\Middleware\AcceptJson;
use CraftCms\Cms\Mcp\Http\Middleware\ChallengeWithoutOAuthKeys;
use CraftCms\Cms\Mcp\Http\Middleware\ReorderJsonAccept;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Passport;
use Laravel\Passport\Scope;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class McpServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, AddOAuthChallenge::class);
        $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, AcceptJson::class);
        $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, ReorderJsonAccept::class);
        $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, ChallengeWithoutOAuthKeys::class);

        $this->app->scoped(Settings::class, function (): Settings {
            $projectConfig = $this->app->make(ProjectConfig::class);
            $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');
            // Without public registration, the authenticated server defaults to the control panel, so the public
            // server can have `/mcp`.
            $defaults = $cpTrigger !== '' && ! $projectConfig->get('users.allowPublicRegistration')
                ? ['route' => "/{$cpTrigger}/mcp", 'authorizationRoute' => "/{$cpTrigger}/mcp/auth"]
                : [];

            return new Settings([...$defaults, ...($projectConfig->get('mcp') ?? [])]);
        });

        if ($this->app->bound(AuthorizationViewResponse::class)) {
            return;
        }

        Passport::authorizationView(
            fn (array $parameters): Response => $this->app->make(AuthorizationView::class)($parameters),
        );
    }

    public function boot(
        CpSettings $cpSettings,
        RouteRegistrar $mcpRoutes,
        OAuthResources $oauthResources,
        PersonalAccessTokens $personalAccessTokens,
    ): void {
        $this->commands([
            ServeCommand::class,
        ]);

        // Like other default rate limits, each discovery route tracks its own requests
        RateLimiter::for(RouteRegistrar::DISCOVERY_RATE_LIMITER, function (Request $request): Limit {
            $limit = DefaultRateLimit::for($request);

            return $limit?->by($limit->key.'|'.$request->route()?->getName()) ?? Limit::none();
        });

        $this->app->booted(function (): void {
            $scopes = Passport::scopes()
                ->mapWithKeys(fn (Scope $scope): array => [$scope->id => $scope->description])
                ->all();

            Passport::tokensCan([
                ...$scopes,
                ...collect(McpScope::cases())
                    ->mapWithKeys(fn (McpScope $scope): array => [$scope->value => $scope->description()])
                    ->all(),
            ]);
        });

        // These factories resolve the settings from the current app, not `$this->app`, which is an Octane worker's
        // root app and keeps the settings it resolved at boot.
        $oauthResources->register('mcp', fn (): OAuthResource => app(Settings::class)->oauthResource());

        // Users can grant personal access tokens the MCP levels they could approve on the consent screen, except
        // `mcp:admin`, which only MCP clients can get. MCP clients the user has authorized are listed here too.
        $personalAccessTokens->registerScopeGroup('mcp', fn (): ?ScopeGroup => app(Settings::class)->enabled ? new ScopeGroup(
            handle: 'mcp',
            label: t('MCP'),
            scopes: collect(McpScope::cases())
                ->mapWithKeys(fn (McpScope $scope): array => [$scope->value => $scope->description()])
                ->all(),
            userScopes: fn (User $user, array $scopes): array => array_values(array_diff(
                $oauthResources->get('mcp')?->choices($scopes, $user) ?? [],
                [McpScope::Admin->value],
            )),
        ) : null);

        $settings = static fn (): array => [
            'label' => t('MCP'),
            'url' => route('craft.cp.settings.mcp.index'),
            'iconName' => 'robot',
        ];
        $cpSettings->registerSetting('Extend', 'mcp', $settings);
        $cpSettings->registerReadOnlySetting('Extend', 'mcp', $settings);

        $this->app->booted(function () use ($mcpRoutes): void {
            // MCP routes are registered at runtime so cached routes cannot retain stale project config.
            if (! RouteCacheCommand::isCachingRoutes()) {
                $mcpRoutes->register();
            }
        });
    }
}
