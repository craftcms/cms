<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql;

use CraftCms\Cms\Auth\OAuthServer\OAuthResource;
use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Auth\PersonalAccessTokens\PersonalAccessTokens;
use CraftCms\Cms\Auth\PersonalAccessTokens\ScopeGroup;
use CraftCms\Cms\Cp\Settings as CpSettings;
use CraftCms\Cms\Gql\Commands\CreateTokenCommand;
use CraftCms\Cms\Gql\Commands\DumpSchemaCommand;
use CraftCms\Cms\Gql\Commands\ListSchemasCommand;
use CraftCms\Cms\Gql\Commands\PrintSchemaCommand;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
use Laravel\Passport\Scope;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class GqlServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Settings::class, function (): Settings {
            $config = $this->app->make(ProjectConfig::class)->get(ProjectConfig::PATH_GRAPHQL) ?? [];

            return new Settings(array_intersect_key($config, array_flip(['enabled', 'route'])));
        });
    }

    public function boot(
        PersonalAccessTokens $personalAccessTokens,
        OAuthResources $oauthResources,
        CpSettings $cpSettings,
        RouteRegistrar $routes,
    ): void {
        $this->commands([
            ListSchemasCommand::class,
            PrintSchemaCommand::class,
            DumpSchemaCommand::class,
            CreateTokenCommand::class,
        ]);

        $scopes = fn (): array => [
            Gql::SCOPE_READ => t('Query content you have access to.'),
            Gql::SCOPE_WRITE => t('Create, edit, and delete content you have access to.'),
        ];

        // Passport only issues tokens with known scopes, and the API can be enabled after the app boots
        $this->app->booted(fn () => Passport::tokensCan([
            ...$scopes(),
            ...Passport::scopes()->mapWithKeys(fn (Scope $scope): array => [$scope->id => $scope->description])->all(),
        ]));

        // These factories resolve the settings from the current app, not `$this->app`, which is an Octane worker's
        // root app and keeps the settings it resolved at boot.
        // Users with the GraphQL API’s permission can create personal access tokens for it while it’s enabled
        $personalAccessTokens->registerScopeGroup('graphql', fn (): ?ScopeGroup => app(Settings::class)->enabled ? new ScopeGroup(
            handle: 'graphql',
            label: t('GraphQL API'),
            scopes: $scopes(),
            userScopes: fn (User $user, array $scopes): array => $oauthResources->get('graphql')?->allows($user) ? $scopes : [],
        ) : null);

        // …and authorize OAuth clients to access it on their behalf
        $oauthResources->register('graphql', function () use ($scopes): ?OAuthResource {
            $settings = app(Settings::class);

            if (! $settings->enabled) {
                return null;
            }

            return new OAuthResource(
                handle: 'graphql',
                levels: [
                    Gql::SCOPE_READ => ['label' => t('Read only'), 'description' => $scopes()[Gql::SCOPE_READ]],
                    Gql::SCOPE_WRITE => ['label' => t('Read and write'), 'description' => $scopes()[Gql::SCOPE_WRITE]],
                ],
                resourceUrl: $settings->url(),
                authorizationRoute: trim($settings->route, '/'),
                baseUrl: $settings->baseUrl(),
                routeName: 'craft.graphql.oauth',
                permissions: ['accessGraphql'],
            );
        });

        $setting = static fn (): array => [
            'label' => 'GraphQL',
            'url' => route('craft.cp.settings.graphql.index'),
            'iconName' => 'custom-icons/graphql',
        ];
        $cpSettings->registerSetting('Extend', 'graphql', $setting);
        $cpSettings->registerReadOnlySetting('Extend', 'graphql', $setting);

        $this->app->booted(function () use ($routes): void {
            // GraphQL routes are registered at runtime so cached routes cannot retain stale project config.
            if (! $this->app->runningConsoleCommand('route:cache')) {
                $routes->register();
            }
        });
    }
}
