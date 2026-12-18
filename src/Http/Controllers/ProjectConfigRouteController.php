<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers;

use CraftCms\Cms\Route\ProjectConfigRoutes;
use CraftCms\Cms\Route\RouteDestination;
use CraftCms\Cms\Route\TemplateRoute;
use CraftCms\Cms\Site\Sites;
use Illuminate\Http\Request;
use Illuminate\Routing\Contracts\ControllerDispatcher;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders the current site’s template, or calls its controller action, for a route from Settings → Routes.
 *
 * @internal
 *
 * @since 6.0.0
 */
readonly class ProjectConfigRouteController
{
    public function __construct(
        private ProjectConfigRoutes $projectConfigRoutes,
        private Sites $sites,
    ) {}

    public function __invoke(Request $request): Response
    {
        [, $configRoute] = $this->projectConfigRoutes->match($request, $this->sites->getCurrentSite()->uid) ?? abort(404);

        $route = $request->route();

        if ($configRoute->route === null) {
            return new TemplateRoute($configRoute->template, $route->parameters(), publicOnly: false)->handle($request);
        }

        [$class, $method] = RouteDestination::controllerAction($configRoute->route);

        return Router::toResponse(
            $request,
            app(ControllerDispatcher::class)->dispatch($route, app()->make($class), $method),
        );
    }
}
