<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Settings;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\SelectOptions;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Route\Data\Route;
use CraftCms\Cms\Route\Exceptions\InvalidRouteException;
use CraftCms\Cms\Route\RouteDestination;
use CraftCms\Cms\Route\Routes;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class RoutesController
{
    use RespondsWithFlash;

    public function __construct(
        private Routes $routes,
        private Sites $sites,
    ) {}

    public function index(): CpScreenResponse
    {
        return new CpScreenResponse()
            ->title(t('Routes'))
            ->crumbs([
                new ActionItem()->label(t('Settings'))->href(Url::cpUrl('settings')),
                new ActionItem()->label(t('Routes')),
            ])
            ->inertiaPage('settings/routes/Index', [
                'readOnly' => ! Cms::config()->allowAdminChanges,
                'routes' => $this->routes->getProjectConfigRoutes()->values(),
            ]);
    }

    public function create(): CpScreenResponse
    {
        return $this->editResponse(new Route(uriParts: [''], template: ''), isNew: true);
    }

    public function edit(string $uid): CpScreenResponse
    {
        $route = $this->routes->getProjectConfigRoutes()->firstWhere('uid', $uid);

        abort_if($route === null, 404, 'Route not found');

        return $this->editResponse($route, isNew: false);
    }

    public function store(Request $request): Response
    {
        return $this->saveRoute($this->routeFromRequest($request));
    }

    public function update(Request $request, string $uid): Response
    {
        return $this->saveRoute($this->routeFromRequest($request, $uid));
    }

    public function destroy(string $uid): Response
    {
        $this->routes->deleteRouteByUid($uid);

        return $this->asSuccess(t('Route deleted.'), redirect: route('craft.cp.settings.routes.index'));
    }

    public function reorder(Request $request): Response
    {
        $routeUids = $request->validate([
            'routeUids' => ['required', 'array'],
            'routeUids.*' => ['required', 'string'],
        ])['routeUids'];

        $this->routes->updateRouteOrder($routeUids);

        return $this->asSuccess(t('New route order saved.'));
    }

    private function editResponse(Route $route, bool $isNew): CpScreenResponse
    {
        $title = $isNew
            ? t('Create a new route')
            : t('Edit Route');

        return new CpScreenResponse()
            ->title($title)
            ->crumbs([
                new ActionItem()->label(t('Settings'))->href(Url::cpUrl('settings')),
                new ActionItem()->label(t('Routes'))->href(Url::cpUrl('settings/routes')),
                new ActionItem()->label($title),
            ])
            ->redirectUrl('settings/routes')
            ->inertiaPage('settings/routes/Edit', [
                'route' => $route,
                'readOnly' => ! Cms::config()->allowAdminChanges,
                'tokens' => $this->tokenProps(),
                'sites' => $this->siteProps(),
                'destinationOptions' => [
                    ...SelectOptions::getTemplateSuggestions(),
                    ...SelectOptions::getControllerActionSuggestions(),
                ],
            ]);
    }

    private function saveRoute(Route $route): Response
    {
        $isNew = $route->uid === null;

        try {
            $uid = $this->routes->saveRoute($route);
        } catch (InvalidRouteException $exception) {
            $errors = $exception->errors();
            $destinationErrors = [...$errors['template'] ?? [], ...$errors['route'] ?? []];
            unset($errors['template'], $errors['route']);

            throw ValidationException::withMessages([
                ...$errors,
                ...($destinationErrors !== [] ? ['destination' => $destinationErrors] : []),
            ]);
        }

        return $this->asSuccess(
            t('Route saved.'),
            redirect: $isNew ? $this->createdRedirectUrl(route('craft.cp.settings.routes.edit', ['uid' => $uid])) : null,
        );
    }

    private function routeFromRequest(Request $request, ?string $routeUid = null): Route
    {
        $data = $request->validate([
            'uriParts' => ['present', 'array'],
            'destination' => ['present', 'nullable', 'string'],
            'siteUid' => ['nullable', 'string'],
        ]);

        $destination = trim($data['destination'] ?? '');
        $isController = RouteDestination::isController($destination);

        return new Route(
            uriParts: $data['uriParts'],
            template: $isController ? '' : $destination,
            siteUid: $data['siteUid'] ?? null,
            uid: $routeUid,
            route: $isController ? $destination : null,
        );
    }

    /** @return list<array{label:string, value:string}> */
    private function tokenProps(): array
    {
        return collect($this->routes->tokens)
            ->map(fn (string $value, string $label): array => [
                'label' => $label,
                'value' => $value,
            ])
            ->values()
            ->all();
    }

    /** @return list<array{label:string, value:string}> */
    private function siteProps(): array
    {
        return collect([[
            'value' => '',
            'label' => t('Global'),
        ]])
            ->merge($this->sites->getAllSites()->map(fn (Site $site): array => [
                'value' => $site->uid,
                'label' => t($site->getName(), category: 'site'),
            ]))
            ->values()
            ->all();
    }
}
