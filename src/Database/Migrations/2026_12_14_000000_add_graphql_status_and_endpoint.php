<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Http\Controllers\Gql\ApiController;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Str;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * Moves the GraphQL API’s status and endpoint into the project config.
 *
 * The API stays enabled only if the `gql.enabled` config setting isn’t `false` and the site uses it: its public
 * schema is enabled, or it has another schema. Authenticated access, which users have had since Craft 5.12, stays
 * enabled with it if a user group has the `accessGraphql` permission. Its endpoint comes from a custom route to the
 * GraphQL API, if there is one.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->changeProjectConfig(function (ProjectConfig $projectConfig): void {
            $schemas = $projectConfig->get(ProjectConfig::PATH_GRAPHQL_SCHEMAS) ?? [];
            $hasPrivateSchema = array_any(
                is_array($schemas) ? $schemas : [],
                fn (mixed $schema): bool => is_array($schema) && ! ($schema['isPublic'] ?? false),
            );
            $publicSchemaEnabled = (bool) ($projectConfig->get(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN.'.enabled') ?? false);

            $enabled = Cms::config()->gql->enabled && ($publicSchemaEnabled || $hasPrivateSchema);
            $groups = $projectConfig->get(ProjectConfig::PATH_USER_GROUPS) ?? [];
            $groupHasAccess = array_any(
                is_array($groups) ? $groups : [],
                fn (mixed $group): bool => is_array($group) && in_array('accessgraphql', array_map(
                    fn (mixed $permission): string => Str::lower((string) $permission),
                    is_array($group['permissions'] ?? null) ? $group['permissions'] : [],
                ), true),
            );

            $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.enabled', $enabled);
            $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.authenticatedEnabled', $enabled && $groupHasAccess);
            $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.route', '/'.($this->laravelRoute() ?? $this->craft5Route() ?? 'graphql'));
        });
    }

    public function down(): void {}

    /** A path that a Laravel route outside Craft’s own sends to the GraphQL API. */
    private function laravelRoute(): ?string
    {
        foreach (app(Router::class)->getRoutes()->getRoutes() as $route) {
            if (
                $route->getControllerClass() === ApiController::class &&
                ! str_starts_with((string) $route->getName(), 'craft.') &&
                $this->isPlainRoute($route->uri(), $route)
            ) {
                return trim($route->uri(), '/');
            }
        }

        return null;
    }

    /** A path that Craft 5’s `config/craft/routes.php` sends to the GraphQL API, in case it hasn’t been ported yet. */
    private function craft5Route(): ?string
    {
        $file = config_path('craft/routes.php');

        if (! is_file($file)) {
            return null;
        }

        try {
            $routes = require $file;
        } catch (Throwable) {
            return null;
        }

        return is_array($routes) ? $this->findCraft5Route($routes) : null;
    }

    /** @param array<mixed> $routes Routes, or site handles mapped to their routes. */
    private function findCraft5Route(array $routes): ?string
    {
        foreach ($routes as $pattern => $target) {
            if (is_array($target)) {
                if (array_key_exists('route', $target)) {
                    $target = $target['route'];
                } elseif (! array_key_exists('template', $target)) {
                    // A site handle's routes
                    if (($path = $this->findCraft5Route($target)) !== null) {
                        return $path;
                    }

                    continue;
                }
            }

            if (! is_string($pattern) || ! is_string($target) || trim($target, '/') !== 'graphql/api') {
                continue;
            }

            // Patterns can begin with the HTTP methods they're limited to, such as `POST api`
            $pattern = (string) preg_replace('/^(?:(?:GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS),)*(?:GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS)\s+/', '', $pattern);

            if ($this->isPlainRoute($pattern)) {
                return trim($pattern, '/');
            }
        }

        return null;
    }

    /** Whether a route has a path without parameters or a domain, which the endpoint can be set to. */
    private function isPlainRoute(string $uri, ?Route $route = null): bool
    {
        return trim($uri, '/') !== '' && ! preg_match('/[<{]/', $uri) && $route?->getDomain() === null;
    }
};
